<?php

declare(strict_types=1);

namespace App\Http\Controllers\Settings;

use App\Accounting\FinancialYears;
use App\Business\CompanyService;
use App\Http\Controllers\Concerns\AttemptsChanges;
use App\Http\Controllers\Controller;
use App\Models\Branch;
use App\Models\Company;
use App\Models\FinancialYear;
use App\Models\GstState;
use App\Models\User;
use App\Settings\Settings;
use App\Settings\SettingsService;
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
