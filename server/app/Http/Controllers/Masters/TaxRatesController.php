<?php

declare(strict_types=1);

namespace App\Http\Controllers\Masters;

use App\Http\Controllers\Concerns\AttemptsChanges;
use App\Http\Controllers\Controller;
use App\Masters\DefaultMasters;
use App\Masters\MasterAccess;
use App\Models\TaxRate;
use App\Models\TaxRateVersion;
use App\Models\User;
use App\Support\Decimal;
use App\Tax\TaxRateOrder;
use App\Tax\TaxRates;
use App\Tax\TaxRateService;
use Closure;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Tax rates and their dated versions (ADR 0026 §3). The page needs
 * taxes.view; changes need taxes.manage, then a role for the whole
 * business (MasterAccess, in TaxRateService).
 */
final class TaxRatesController extends Controller
{
    use AttemptsChanges;

    public function __construct(
        private readonly TaxRateService $rates,
        private readonly MasterAccess $access,
    ) {}

    /**
     * Two queries, however many rates: rates, then all their versions.
     */
    public function index(#[CurrentUser] User $user): Response
    {
        $today = TaxRates::today()->toDateString();
        $rates = TaxRate::query()
            ->with('versions:id,tax_rate_id,effective_from,rate,slab_threshold_paise,rate_above')
            ->get(['id', 'name', 'kind', 'slab_unit', 'system_key', 'archived_at']);

        $shown = $rates->map(function (TaxRate $rate) use ($today): array {
            $all = $rate->versions->values();
            // Each version runs until the day before the next one starts.
            $versions = $all->map(fn (TaxRateVersion $version, int $index): array => [
                'id' => $version->id,
                'rate' => Decimal::trim($version->rate),
                'slab_threshold_paise' => $version->slab_threshold_paise,
                'rate_above' => $version->rate_above === null ? null : Decimal::trim($version->rate_above),
                'effective_from' => $version->effective_from->toDateString(),
                'until' => $all->get($index + 1)?->effective_from->subDay()->toDateString(),
                'in_effect' => $version->effective_from->toDateString() <= $today,
            ]);
            $current = $versions->where('in_effect', true)->last();
            $default = DefaultMasters::defaultName('tax_rates', $rate->system_key);

            return [
                'id' => $rate->id,
                'name' => $default !== null && $default === $rate->name ? (string) __($default) : $rate->name,
                'kind' => $rate->kind,
                'slab_unit' => $rate->slab_unit,
                'is_default' => $rate->system_key !== null,
                'archived' => $rate->isArchived(),
                'current' => $current,
                'versions' => $versions->all(),
            ];
        })->all();

        // In use first, then by kind and today's rate as a number.
        usort($shown, fn (array $a, array $b): int => $a['archived'] <=> $b['archived'] ?: TaxRateOrder::compare(
            ['kind' => $a['kind'], 'rate' => $a['current']['rate'] ?? null, 'name' => $a['name']],
            ['kind' => $b['kind'], 'rate' => $b['current']['rate'] ?? null, 'name' => $b['name']],
        ));

        return Inertia::render('masters/tax-rates', [
            'rates' => $shown,
            'today' => $today,
            'nameMax' => TaxRate::NAME_MAX,
            'canManage' => $this->access->canManage($user, 'taxes.manage'),
        ]);
    }

    public function store(Request $request, #[CurrentUser] User $user): RedirectResponse
    {
        $input = $request->validate([
            'name' => ['required', 'string', 'max:'.TaxRate::NAME_MAX],
            'kind' => ['required', 'string', Rule::in(TaxRate::KINDS)],
            'rate' => ['nullable', 'string', 'max:10'],
            'slab_unit' => ['nullable', 'string', Rule::in(TaxRate::SLAB_UNITS)],
            'effective_from' => ['required', 'string', 'max:10'],
            ...self::SLAB_RULES,
        ]);
        [$threshold, $above] = $this->slab($input);

        return $this->attempt(fn () => $this->rates->create(
            $user,
            (string) $input['name'],
            (string) $input['kind'],
            (string) ($input['rate'] ?? '0'),
            (string) $input['effective_from'],
            $threshold,
            $above,
            (string) ($input['slab_unit'] ?? 'piece'),
        ), __('Tax rate added.'));
    }

    public function rename(Request $request, #[CurrentUser] User $user, string $taxRate): RedirectResponse
    {
        $input = $request->validate([
            'name' => ['required', 'string', 'max:'.TaxRate::NAME_MAX],
            'slab_unit' => ['nullable', 'string', Rule::in(TaxRate::SLAB_UNITS)],
        ]);
        $found = TaxRate::query()->findOrFail($taxRate);
        $unit = isset($input['slab_unit']) ? (string) $input['slab_unit'] : null;

        return $this->attempt(fn () => $this->rates->rename($user, $found, (string) $input['name'], $unit), __('Tax rate saved.'));
    }

    public function archive(#[CurrentUser] User $user, string $taxRate): RedirectResponse
    {
        $found = TaxRate::query()->findOrFail($taxRate);

        return $this->attempt(fn () => $this->rates->archive($user, $found), __('Tax rate archived.'));
    }

    public function restore(#[CurrentUser] User $user, string $taxRate): RedirectResponse
    {
        $found = TaxRate::query()->findOrFail($taxRate);

        return $this->attempt(fn () => $this->rates->restore($user, $found), __('Tax rate restored.'));
    }

    public function storeVersion(Request $request, #[CurrentUser] User $user, string $taxRate): RedirectResponse
    {
        $input = $this->versionInput($request);
        $found = TaxRate::query()->findOrFail($taxRate);

        return $this->attempt(fn () => $this->rates->addVersion($user, $found, $input['rate'], $input['effective_from'], $input['slab'][0], $input['slab'][1]), __('Rate change scheduled.'));
    }

    /**
     * An earlier version, before the rate's earliest one (ADR 0026
     * amendment of 8 Dec 2026).
     */
    public function storeHistory(Request $request, #[CurrentUser] User $user, string $taxRate): RedirectResponse
    {
        $input = $this->versionInput($request, rateRequired: false);
        $found = TaxRate::query()->findOrFail($taxRate);

        return $this->attempt(fn () => $this->rates->extendHistory($user, $found, $input['rate'], $input['effective_from'], $input['slab'][0], $input['slab'][1]), __('Earlier rate added.'));
    }

    public function updateVersion(Request $request, #[CurrentUser] User $user, string $version): RedirectResponse
    {
        $input = $this->versionInput($request);
        $found = TaxRateVersion::query()->with('taxRate')->findOrFail($version);

        return $this->attempt(fn () => $this->rates->changeVersion($user, $found, $input['rate'], $input['effective_from'], $input['slab'][0], $input['slab'][1]), __('Rate change saved.'));
    }

    /** The optional price slab: whole rupees per piece, and the rate above. */
    private const SLAB_RULES = [
        'slab_threshold' => ['nullable', 'string', 'max:20'],
        'rate_above' => ['nullable', 'string', 'max:10'],
    ];

    /**
     * @return array{rate: string, effective_from: string, slab: array{0: int|null, 1: string|null}}
     */
    private function versionInput(Request $request, bool $rateRequired = true): array
    {
        $input = $request->validate([
            'rate' => [$rateRequired ? 'required' : 'nullable', 'string', 'max:10'],
            'effective_from' => ['required', 'string', 'max:10'],
            ...self::SLAB_RULES,
        ]);

        return [
            'rate' => (string) ($input['rate'] ?? '0'),
            'effective_from' => (string) $input['effective_from'],
            'slab' => $this->slab($input),
        ];
    }

    /**
     * Whole rupees, as typed ("₹2,500" or "2500"), to paise.
     *
     * @param  array<string, mixed>  $input
     * @return array{0: int|null, 1: string|null}
     */
    private function slab(array $input): array
    {
        $typed = trim((string) ($input['slab_threshold'] ?? ''));
        $above = trim((string) ($input['rate_above'] ?? ''));
        $threshold = null;

        if ($typed !== '') {
            $rupees = (string) preg_replace('/[₹,\s]/u', '', $typed);

            if (preg_match('/^\d{1,13}$/', $rupees) !== 1) {
                throw ValidationException::withMessages(['slab_threshold' => __('Enter the price in whole rupees.')]);
            }

            $threshold = (int) $rupees * 100;
        }

        return [$threshold, $above === '' ? null : $above];
    }

    /**
     * @param  Closure(): mixed  $change
     */
    private function attempt(Closure $change, string $done): RedirectResponse
    {
        return $this->attemptChange($change, $done, 'taxRates');
    }
}
