<?php

declare(strict_types=1);

namespace App\Http\Controllers\Masters;

use App\Http\Controllers\Controller;
use App\Masters\DefaultMasters;
use App\Masters\MasterAccess;
use App\Models\TaxRate;
use App\Models\TaxRateVersion;
use App\Models\User;
use App\Support\Decimal;
use App\Tax\TaxRates;
use App\Tax\TaxRateService;
use Closure;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use InvalidArgumentException;

/**
 * Tax rates and their dated versions (ADR 0026 §3). The page needs
 * taxes.view; changes need taxes.manage, then a role for the whole
 * business (MasterAccess, in TaxRateService).
 */
final class TaxRatesController extends Controller
{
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
            ->with('versions:id,tax_rate_id,effective_from,rate')
            ->orderByRaw('archived_at IS NOT NULL')
            ->orderBy('name')
            ->get(['id', 'name', 'kind', 'system_key', 'archived_at']);

        return Inertia::render('masters/tax-rates', [
            'rates' => $rates->map(function (TaxRate $rate) use ($today): array {
                $versions = $rate->versions->map(fn (TaxRateVersion $version): array => [
                    'id' => $version->id,
                    'rate' => Decimal::trim($version->rate),
                    'effective_from' => $version->effective_from->toDateString(),
                    'in_effect' => $version->effective_from->toDateString() <= $today,
                ])->values();
                $current = $versions->where('in_effect', true)->last();
                $default = DefaultMasters::defaultName('tax_rates', $rate->system_key);

                return [
                    'id' => $rate->id,
                    'name' => $default !== null && $default === $rate->name ? (string) __($default) : $rate->name,
                    'kind' => $rate->kind,
                    'is_default' => $rate->system_key !== null,
                    'archived' => $rate->isArchived(),
                    'current' => $current,
                    'versions' => $versions->all(),
                ];
            })->values()->all(),
            'today' => $today,
            'canManage' => $this->access->canManage($user, 'taxes.manage'),
        ]);
    }

    public function store(Request $request, #[CurrentUser] User $user): RedirectResponse
    {
        $input = $request->validate([
            'name' => ['required', 'string', 'max:60'],
            'kind' => ['required', 'string', Rule::in(TaxRate::KINDS)],
            'rate' => ['nullable', 'string', 'max:10'],
            'effective_from' => ['required', 'string', 'max:10'],
        ]);

        return $this->attempt(fn () => $this->rates->create(
            $user,
            (string) $input['name'],
            (string) $input['kind'],
            (string) ($input['rate'] ?? '0'),
            (string) $input['effective_from'],
        ), __('Tax rate added.'));
    }

    public function rename(Request $request, #[CurrentUser] User $user, string $taxRate): RedirectResponse
    {
        $input = $request->validate(['name' => ['required', 'string', 'max:60']]);
        $found = TaxRate::query()->findOrFail($taxRate);

        return $this->attempt(fn () => $this->rates->rename($user, $found, (string) $input['name']), __('Tax rate saved.'));
    }

    public function archive(#[CurrentUser] User $user, string $taxRate): RedirectResponse
    {
        $found = TaxRate::query()->findOrFail($taxRate);

        return $this->attempt(fn () => $this->rates->archive($user, $found), __('Tax rate archived.'));
    }

    public function storeVersion(Request $request, #[CurrentUser] User $user, string $taxRate): RedirectResponse
    {
        $input = $this->versionInput($request);
        $found = TaxRate::query()->findOrFail($taxRate);

        return $this->attempt(fn () => $this->rates->addVersion($user, $found, $input['rate'], $input['effective_from']), __('Rate change scheduled.'));
    }

    public function updateVersion(Request $request, #[CurrentUser] User $user, string $version): RedirectResponse
    {
        $input = $this->versionInput($request);
        $found = TaxRateVersion::query()->with('taxRate')->findOrFail($version);

        return $this->attempt(fn () => $this->rates->changeVersion($user, $found, $input['rate'], $input['effective_from']), __('Rate change saved.'));
    }

    /**
     * @return array{rate: string, effective_from: string}
     */
    private function versionInput(Request $request): array
    {
        $input = $request->validate([
            'rate' => ['required', 'string', 'max:10'],
            'effective_from' => ['required', 'string', 'max:10'],
        ]);

        return ['rate' => (string) $input['rate'], 'effective_from' => (string) $input['effective_from']];
    }

    /**
     * @param  Closure(): mixed  $change
     */
    private function attempt(Closure $change, string $done): RedirectResponse
    {
        try {
            $change();
        } catch (AuthorizationException|InvalidArgumentException $e) {
            // The services give translated reasons (ADR 0019).
            return back()->withErrors(['taxRates' => $e->getMessage()]);
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => $done]);

        return back();
    }
}
