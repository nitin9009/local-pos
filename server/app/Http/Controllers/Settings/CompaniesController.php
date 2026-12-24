<?php

declare(strict_types=1);

namespace App\Http\Controllers\Settings;

use App\Accounting\FinancialYears;
use App\Business\CompanyDirectors;
use App\Business\CompanyService;
use App\Http\Controllers\Concerns\AttemptsChanges;
use App\Http\Controllers\Controller;
use App\Models\Branch;
use App\Models\Company;
use App\Models\CompanyDirector;
use App\Models\FinancialYear;
use App\Models\GstState;
use App\Models\User;
use App\Settings\Settings;
use App\Settings\SettingsService;
use App\Shifts\OwnerCash;
use App\Tax\TaxRates;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Contracts\Auth\Access\Gate;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Companies and branches (ADR 0045): the business's companies with their
 * GSTIN, state, the day their books begin and their branches. A company is
 * added only through CompanyService::create (companies.manage for the
 * whole business), which installs its chart of accounts and financial
 * years; a branch only through createBranch (branches.manage at the
 * company), which makes its main godown. Nothing is changed or archived
 * here: a company's details stay in Business settings.
 *
 * A company owned by directors lists its directors, each with their own
 * loan account (CompanyDirectors, companies.manage at the company; ADR
 * 0044 D2), and says while the shared Directors' loan account of S7b-3b
 * still holds a balance to split by journal (D6).
 */
final class CompaniesController extends Controller
{
    use AttemptsChanges;

    public function __construct(
        private readonly CompanyService $companies,
        private readonly FinancialYears $years,
        private readonly Gate $gate,
        private readonly SettingsService $settings,
        private readonly Settings $values,
        private readonly CompanyDirectors $directors,
        private readonly OwnerCash $ownerCash,
    ) {}

    /**
     * A fixed number of queries, however many companies and branches.
     */
    public function index(#[CurrentUser] User $user): Response
    {
        $gate = $this->gate->forUser($user);
        // companies.view held somewhere opens the page; each company is checked itself.
        $companies = Company::query()->whereNull('archived_at')->orderBy('created_at')
            ->get(['id', 'tenant_id', 'name', 'legal_name', 'gstin', 'state_code', 'created_at'])
            ->filter(fn (Company $company): bool => $gate->allows('companies.view', [$company]))
            ->values();
        $ids = $companies->modelKeys();

        $branches = $ids === [] ? collect() : Branch::query()->whereIn('company_id', $ids)->whereNull('archived_at')
            ->orderBy('name')->get(['id', 'company_id', 'name', 'code'])->groupBy('company_id');
        $years = $ids === [] ? collect() : FinancialYear::query()->whereIn('company_id', $ids)->orderBy('starts_on')->get()->groupBy('company_id');
        $stateNames = GstState::query()->whereIn('code', $companies->pluck('state_code')->unique()->values()->all())->pluck('name', 'code');
        $directors = $ids === [] ? collect() : CompanyDirector::query()->whereIn('company_id', $ids)
            ->orderByRaw('archived_at IS NOT NULL')->orderBy('name')->orderBy('id')->get()->groupBy('company_id');
        $shared = $this->ownerCash->sharedBalances(array_values(array_map('strval', $ids)), TaxRates::today()->toDateString());

        return Inertia::render('companies/index', [
            'companies' => $companies->map(fn (Company $company): array => [
                'id' => $company->id,
                'name' => $company->name,
                'legal_name' => $company->legal_name,
                'gstin' => $company->gstin,
                'state' => (string) ($stateNames[$company->state_code] ?? $company->state_code),
                'books_begin_on' => $this->years->beginOf($years->get($company->id, collect())),
                // Its bills print "No address set" until it has one (Business settings, its profile).
                'has_address' => trim((string) $this->values->get('business.address', $company)) !== '',
                'branches' => $branches->get($company->id, collect())->map(fn (Branch $branch): array => [
                    'id' => $branch->id,
                    'name' => $branch->name,
                    'code' => $branch->code,
                ])->values()->all(),
                'can_add_branch' => $gate->allows('branches.manage', [$company]),
                // ADR 0044 D2, D6: its directors, and the shared account's leftover.
                'by_directors' => $this->ownerCash->byDirectors($company),
                'directors' => $directors->get($company->id, collect())->map(fn (CompanyDirector $director): array => [
                    'id' => $director->id,
                    'name' => $director->name,
                    'din' => $director->din,
                    'archived' => $director->isArchived(),
                ])->values()->all(),
                'can_manage_directors' => $this->directors->mayManage($user, $company),
                'shared_loan_paise' => $shared[$company->id] ?? 0,
                'can_post_journal' => $gate->allows('vouchers.post', [$company]),
            ])->all(),
            'canAdd' => $this->companies->canCreate($user),
            // Without a GSTIN, a new company's state: real states and union territories only.
            'states' => GstState::query()->forCompanies()->whereNotIn('code', CompanyService::NOT_FOR_NEW_COMPANIES)
                ->orderBy('name')->get(['code', 'name'])
                ->map(fn (GstState $state): array => ['code' => $state->code, 'name' => $state->name])->all(),
            // The first day of the current financial year (1 April 2026 until 31 March 2027).
            'defaultBooksBegin' => FinancialYear::spanStarting(FinancialYears::currentStartYear())['starts_on'],
        ]);
    }

    /**
     * Adds a company. With a GSTIN, its state is the GSTIN's (the state sent
     * is ignored), and its address is needed: a tax invoice and a credit
     * note print the supplier's (CGST Rules 46(a) and 53(1A)(a)). The
     * address is the company's "Address printed on bills" setting, saved
     * through SettingsService in the same transaction.
     */
    public function store(Request $request, #[CurrentUser] User $user): RedirectResponse
    {
        $input = $request->validate([
            'name' => ['required', 'string', 'max:150'],
            'legal_name' => ['nullable', 'string', 'max:200'],
            'gstin' => ['nullable', 'string', 'max:15'],
            'state_code' => ['nullable', 'string', 'max:2'],
            'address' => ['nullable', 'string', 'max:200'],
            'books_begin_on' => ['required', 'string', 'max:10'],
        ]);
        $gstin = trim((string) ($input['gstin'] ?? ''));
        $address = trim((string) ($input['address'] ?? ''));
        $data = [
            'name' => (string) $input['name'],
            'legal_name' => isset($input['legal_name']) ? (string) $input['legal_name'] : null,
            'gstin' => $gstin === '' ? null : $gstin,
            'state_code' => $gstin === '' ? (string) ($input['state_code'] ?? '') : '',
        ];

        // Every problem at once, by its field.
        $refused = $this->companies->refusalsForNew($data);

        if ($gstin !== '' && $address === '') {
            $refused['address'] = (string) __('Give the company’s address: its tax invoices and credit notes print it (CGST Rules 46 and 53).');
        }

        if ($refused !== []) {
            return back()->withErrors($refused);
        }

        return $this->attemptChange(fn () => DB::transaction(function () use ($user, $data, $address, $input): void {
            $company = $this->companies->create($user, $data, (string) $input['books_begin_on']);

            if ($address !== '') {
                $this->settings->set($user, 'business.address', $company, $address);
            }
        }), __('Company added, with its chart of accounts and financial years.'), 'company');
    }

    /** Adds a director to a company, with their own loan account (ADR 0044 D2). */
    public function storeDirector(Request $request, #[CurrentUser] User $user): RedirectResponse
    {
        $input = $request->validate([
            'company_id' => ['required', 'uuid'],
            'name' => ['required', 'string', 'max:'.CompanyDirector::NAME_MAX],
            'din' => ['nullable', 'string', 'max:8'],
        ]);
        $company = Company::query()->whereNull('archived_at')->find((string) $input['company_id']);

        if (! $company instanceof Company) {
            return back()->withErrors(['company_id' => __('Choose a company.')]);
        }

        return $this->attemptChange(
            fn () => $this->directors->add($user, $company, (string) $input['name'], isset($input['din']) ? (string) $input['din'] : null),
            __('Director added, with their own loan account under Directors’ loan accounts.'),
            'director',
        );
    }

    /** Archives a director; their account too, once its balance is nil. */
    public function archiveDirector(#[CurrentUser] User $user, string $director): RedirectResponse
    {
        $found = CompanyDirector::query()->findOrFail($director);

        return $this->attemptChange(fn () => $this->directors->archive($user, $found), __('Director archived.'), 'director');
    }

    /** Restores a director, with their account. */
    public function restoreDirector(#[CurrentUser] User $user, string $director): RedirectResponse
    {
        $found = CompanyDirector::query()->findOrFail($director);

        return $this->attemptChange(fn () => $this->directors->restore($user, $found), __('Director restored.'), 'director');
    }

    /**
     * Adds a branch to a company, with its main godown.
     */
    public function storeBranch(Request $request, #[CurrentUser] User $user): RedirectResponse
    {
        $input = $request->validate([
            'company_id' => ['required', 'uuid'],
            'branch_name' => ['required', 'string', 'max:150'],
            'branch_code' => ['required', 'string', 'max:10'],
        ]);
        $company = Company::query()->whereNull('archived_at')->find((string) $input['company_id']);

        if (! $company instanceof Company) {
            return back()->withErrors(['company_id' => __('Choose a company.')]);
        }

        return $this->attemptChange(
            fn () => $this->companies->createBranch($user, $company, (string) $input['branch_name'], (string) $input['branch_code']),
            __('Branch added, with its main godown.'),
            'branch',
        );
    }
}
