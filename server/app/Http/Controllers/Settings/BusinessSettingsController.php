<?php

declare(strict_types=1);

namespace App\Http\Controllers\Settings;

use App\Business\CompanyService;
use App\EInvoicing\EInvoicing;
use App\Http\Controllers\Controller;
use App\Models\Account;
use App\Models\Branch;
use App\Models\Company;
use App\Models\Counter;
use App\Models\GstState;
use App\Models\User;
use App\Settings\SeriesCheck;
use App\Settings\Settings;
use App\Settings\SettingsCatalogue;
use App\Settings\SettingsService;
use App\Shifts\PettyExpenseAccounts;
use App\Support\FieldErrors;
use App\Support\Refusals;
use Closure;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;
use InvalidArgumentException;

/**
 * The business's settings (ADR 0025 §7): every setting allowed at the level
 * being viewed (the business, a company, a branch or a counter), its
 * effective value and where it comes from, with "set here" and "reset to
 * inherited" where the user may change it.
 */
final class BusinessSettingsController extends Controller
{
    /** Settings the page doesn't show: the wizard keeps its own progress. */
    private const HIDDEN = ['setup.completed_steps'];

    /** Settings a company's business profile shows instead (a branch still overrides them in the list). */
    private const IN_PROFILE = ['business.address', 'business.signatory_name'];

    /** The profile's fields kept as settings, printed on bills: field => setting. */
    private const PROFILE_SETTINGS = ['address' => 'business.address', 'signatory_name' => 'business.signatory_name'];

    public function __construct(
        private readonly Settings $settings,
        private readonly SettingsCatalogue $catalogue,
        private readonly SettingsService $service,
        private readonly SeriesCheck $series,
        private readonly CompanyService $companies,
        private readonly EInvoicing $einvoicing,
        private readonly PettyExpenseAccounts $expenseAccounts,
    ) {}

    public function index(Request $request, #[CurrentUser] User $user): Response
    {
        $level = (string) $request->query('level', 'tenant');
        $scope = $this->scope($level);
        [$type] = SettingsService::scopeOf($scope);

        $companies = Company::query()->whereNull('archived_at')->orderBy('name')->get(['id', 'name', 'created_at']);
        $branches = Branch::query()->whereNull('archived_at')->orderBy('name')->get(['id', 'name', 'company_id', 'code']);
        $counters = Counter::query()->whereNull('archived_at')->orderBy('name')->get(['id', 'name', 'branch_id', 'code']);
        $groups = $this->catalogue->groups();

        $settings = [];
        foreach ($this->catalogue->all() as $key => $definition) {
            if (($definition['retired'] ?? false) || in_array($key, self::HIDDEN, true) || ! in_array($type, $definition['scopes'], true)
                || ($type === 'company' && in_array($key, self::IN_PROFILE, true))) {
                continue;
            }

            $effective = $this->settings->explain($key, $scope);
            $settings[] = [
                'key' => $key,
                'label' => (string) __($definition['label']),
                'group' => (string) __($groups[$definition['group']] ?? $definition['group']),
                'type' => $definition['type'],
                'options' => $definition['type'] === 'expense_accounts'
                    ? ($scope instanceof Company ? $this->expenseAccounts->eligible($scope)->mapWithKeys(fn (Account $account): array => [$account->id => $account->shownName()])->all() : [])
                    : array_map(fn (string $label): string => (string) __($label), $definition['options'] ?? []),
                'value' => $effective['value'],
                'source' => $effective['source'],
                'set_here' => $effective['source'] === $type && $effective['source_id'] === ($scope?->getKey()),
                'can_change' => $this->service->canChange($user, $key, $scope),
            ];
        }

        $company = match (true) {
            $scope instanceof Company => $scope,
            $scope instanceof Branch => $scope->company,
            $scope instanceof Counter => $scope->branch->company,
            default => null,
        };

        return Inertia::render('business-settings/index', [
            'level' => $level,
            'levels' => [
                ['value' => 'tenant', 'label' => (string) __('Whole business')],
                ...$companies->map(fn (Company $c): array => ['value' => 'company:'.$c->id, 'label' => (string) __('Company: :name', ['name' => $c->name])])->all(),
                ...$branches->map(fn (Branch $b): array => ['value' => 'branch:'.$b->id, 'label' => (string) __('Branch: :name', ['name' => $b->name])])->all(),
                ...$counters->map(fn (Counter $k): array => ['value' => 'counter:'.$k->id, 'label' => (string) __('Counter: :name', ['name' => $k->name])])->all(),
            ],
            'settings' => $settings,
            // For the invoice number preview.
            'codes' => self::sampleCodes($scope, $branches, $counters),
            'seriesProblem' => $company === null ? null : $this->series->problem($company),
            'businessProfile' => $this->profileOf($company ?? $companies->sortBy('created_at')->first(), $user, $companies->count()),
        ]);
    }

    /**
     * The branch and counter codes the number format preview shows: a
     * counter within the level shown (one with a code first), and its
     * branch; never another company's. "BR" and "C1" when the level has
     * none.
     *
     * @param  Collection<int, Branch>  $branches
     * @param  Collection<int, Counter>  $counters
     * @return array{branch: string, counter: string}
     */
    private static function sampleCodes(Company|Branch|Counter|null $scope, Collection $branches, Collection $counters): array
    {
        $inScope = $branches->filter(fn (Branch $branch): bool => match (true) {
            $scope instanceof Counter => $branch->id === $scope->branch_id,
            $scope instanceof Branch => $branch->id === $scope->id,
            $scope instanceof Company => $branch->company_id === $scope->id,
            default => true,
        })->keyBy('id');

        $counter = $scope instanceof Counter
            ? $scope
            : $counters->filter(fn (Counter $counter): bool => $inScope->has($counter->branch_id))
                ->sortBy(fn (Counter $counter): int => $counter->code === null ? 1 : 0)
                ->first();
        $branch = match (true) {
            $scope instanceof Counter => $scope->branch,
            $counter instanceof Counter => $inScope->get($counter->branch_id),
            default => $inScope->first(),
        };

        return [
            'branch' => $branch instanceof Branch ? $branch->code : 'BR',
            'counter' => $counter instanceof Counter && $counter->code !== null ? $counter->code : 'C1',
        ];
    }

    /**
     * The business profile (ADR 0035 §10): the company's name, legal name,
     * state and GSTIN, changed through CompanyService (companies.manage at
     * the company), and the address and signatory name printed on its
     * bills, through SettingsService. One transaction, each part audited.
     */
    public function profile(Request $request, #[CurrentUser] User $user, string $company): RedirectResponse
    {
        $input = $request->validate([
            'name' => ['required', 'string', 'max:150'],
            'legal_name' => ['nullable', 'string', 'max:200'],
            'gstin' => ['nullable', 'string', 'max:15'],
            'state_code' => ['required', 'string', 'size:2'],
            'address' => ['nullable', 'string', 'max:200'],
            'signatory_name' => ['nullable', 'string', 'max:60'],
        ]);
        $target = Company::query()->whereNull('archived_at')->findOrFail($company);

        try {
            DB::transaction(function () use ($user, $target, $input): void {
                $this->companies->update($user, $target, [
                    'name' => (string) $input['name'],
                    'legal_name' => isset($input['legal_name']) ? (string) $input['legal_name'] : null,
                    'gstin' => isset($input['gstin']) ? (string) $input['gstin'] : null,
                    'state_code' => (string) $input['state_code'],
                ]);

                $refusals = new Refusals;

                foreach (self::PROFILE_SETTINGS as $field => $key) {
                    $value = trim((string) ($input[$field] ?? ''));

                    if ($value !== (string) $this->settings->get($key, $target)) {
                        $refusals->check($field, fn () => $this->service->set($user, $key, $target, $value));
                    }
                }

                $refusals->throwIfAny();
            });
        } catch (FieldErrors $e) {
            return back()->withErrors($e->errors)->withInput();
        } catch (AuthorizationException $e) {
            return back()->withErrors(['profile' => $e->getMessage()])->withInput();
        } catch (InvalidArgumentException $e) {
            // Only the GSTIN is unique among a business's companies.
            return back()->withErrors(['gstin' => $e->getMessage()])->withInput();
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Business profile saved.')]);

        return back();
    }

    /**
     * @return array<string, mixed>|null
     */
    private function profileOf(?Company $company, User $user, int $companies): ?array
    {
        if ($company === null) {
            return null;
        }

        $company = Company::query()->findOrFail($company->id, ['id', 'name', 'legal_name', 'gstin', 'state_code']);
        $currentState = $company->state_code;
        $gate = Gate::forUser($user);

        return [
            'company_id' => $company->id,
            'name' => $company->name,
            'legal_name' => $company->legal_name,
            'gstin' => $company->gstin,
            'state_code' => $company->state_code,
            'address' => (string) $this->settings->get('business.address', $company),
            'signatory_name' => (string) $this->settings->get('business.signatory_name', $company),
            // HSN length goes by declared turnover (ADR 0035 §13): without a
            // declaration, a registered business is reminded to make one.
            'turnover_undeclared' => $company->gstin !== null && ! $this->einvoicing->hasDeclaration($company),
            'turnover_link' => $gate->allows('taxes.view') ? route('einvoicing.index', [], false) : null,
            // With several companies, the page says which one this is.
            'one_of' => $companies,
            'can_change' => $gate->allows('companies.manage', [$company])
                && $this->service->canChange($user, 'business.address', $company)
                && $this->service->canChange($user, 'business.signatory_name', $company),
            // In code order, as a list. A legacy state stays on offer to the
            // company that already has it (ADR 0026 §1).
            'states' => GstState::query()
                ->where('place_of_supply_only', false)
                ->where(fn ($query) => $query->where('legacy', false)->orWhere('code', $currentState))
                ->orderBy('code')
                ->get(['code', 'name'])
                ->map(fn (GstState $state): array => ['code' => $state->code, 'name' => $state->name])
                ->all(),
        ];
    }

    public function update(Request $request, #[CurrentUser] User $user): RedirectResponse
    {
        $input = $request->validate([
            'key' => ['required', 'string', 'max:100'],
            'level' => ['required', 'string', 'max:50'],
            'value' => ['present'],
        ]);

        return $this->attempt(fn () => $this->service->set($user, (string) $input['key'], $this->scope((string) $input['level']), $input['value']), __('Setting saved. The change is in the audit log.'));
    }

    public function reset(Request $request, #[CurrentUser] User $user): RedirectResponse
    {
        $input = $request->validate([
            'key' => ['required', 'string', 'max:100'],
            'level' => ['required', 'string', 'max:50'],
        ]);

        return $this->attempt(fn () => $this->service->reset($user, (string) $input['key'], $this->scope((string) $input['level'])), __('Setting reset: the level above applies again.'));
    }

    /**
     * "tenant", or "company:{id}", "branch:{id}", "counter:{id}". Row-level
     * security keeps these to the current business.
     */
    private function scope(string $level): Company|Branch|Counter|null
    {
        if ($level === 'tenant') {
            return null;
        }

        [$type, $id] = array_pad(explode(':', $level, 2), 2, '');
        abort_unless(preg_match('/^[0-9a-f-]{36}$/', $id) === 1, 404);

        return match ($type) {
            'company' => Company::query()->findOrFail($id),
            'branch' => Branch::query()->with('company')->findOrFail($id),
            'counter' => Counter::query()->with('branch.company')->findOrFail($id),
            default => abort(404),
        };
    }

    /**
     * @param  Closure(): mixed  $change
     */
    private function attempt(Closure $change, string $done): RedirectResponse
    {
        try {
            $change();
        } catch (AuthorizationException|InvalidArgumentException $e) {
            return back()->withErrors(['settings' => $e->getMessage()]);
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => $done]);

        return back();
    }
}
