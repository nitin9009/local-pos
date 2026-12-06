<?php

declare(strict_types=1);

namespace App\Http\Controllers\Settings;

use App\Http\Controllers\Controller;
use App\Models\Branch;
use App\Models\Company;
use App\Models\Counter;
use App\Models\User;
use App\Settings\SeriesCheck;
use App\Settings\Settings;
use App\Settings\SettingsCatalogue;
use App\Settings\SettingsService;
use Closure;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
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

    public function __construct(
        private readonly Settings $settings,
        private readonly SettingsCatalogue $catalogue,
        private readonly SettingsService $service,
        private readonly SeriesCheck $series,
    ) {}

    public function index(Request $request, #[CurrentUser] User $user): Response
    {
        $level = (string) $request->query('level', 'tenant');
        $scope = $this->scope($level);
        [$type] = SettingsService::scopeOf($scope);

        $companies = Company::query()->whereNull('archived_at')->orderBy('name')->get(['id', 'name']);
        $branches = Branch::query()->whereNull('archived_at')->orderBy('name')->get(['id', 'name', 'company_id', 'code']);
        $counters = Counter::query()->whereNull('archived_at')->orderBy('name')->get(['id', 'name', 'branch_id', 'code']);
        $groups = $this->catalogue->groups();

        $settings = [];
        foreach ($this->catalogue->all() as $key => $definition) {
            if (($definition['retired'] ?? false) || in_array($key, self::HIDDEN, true) || ! in_array($type, $definition['scopes'], true)) {
                continue;
            }

            $effective = $this->settings->explain($key, $scope);
            $settings[] = [
                'key' => $key,
                'label' => (string) __($definition['label']),
                'group' => (string) __($groups[$definition['group']] ?? $definition['group']),
                'type' => $definition['type'],
                'options' => array_map(fn (string $label): string => (string) __($label), $definition['options'] ?? []),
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
            'codes' => [
                'branch' => $scope instanceof Counter ? $scope->branch->code : ($scope instanceof Branch ? $scope->code : ($branches->first()->code ?? 'BR')),
                'counter' => $scope instanceof Counter ? ($scope->code ?? 'C1') : ($counters->first()->code ?? 'C1'),
            ],
            'seriesProblem' => $company === null ? null : $this->series->problem($company),
        ]);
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
