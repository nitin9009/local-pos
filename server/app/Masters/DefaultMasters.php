<?php

declare(strict_types=1);

namespace App\Masters;

use App\Audit\Actor;
use App\Audit\AuditLogger;
use App\Models\TaxRate;
use App\Models\TaxRateVersion;
use App\Models\Unit;
use App\Models\UnitConversion;
use App\Tenancy\TenantContext;
use LogicException;

/**
 * Installs the default units, conversions and tax rates in the current
 * tenant (ADR 0026 §3). Idempotent, keyed on system_key, like SystemRoles:
 *  - a missing default is created and audited;
 *  - one the business renamed, changed or archived is left as it is;
 *  - one whose name the business already uses for its own is skipped.
 *
 * Called by TenantService::create and, for every tenant, by permissions:sync
 * on every deploy.
 */
final readonly class DefaultMasters
{
    /** system_key => [name, symbol, UQC, decimals] */
    public const UNITS = [
        'pcs' => ['Pieces', 'pcs', 'PCS', 0],
        'nos' => ['Numbers', 'nos', 'NOS', 0],
        'kg' => ['Kilogram', 'kg', 'KGS', 3],
        'g' => ['Gram', 'g', 'GMS', 0],
        'l' => ['Litre', 'l', 'LTR', 3],
        'ml' => ['Millilitre', 'ml', 'MLT', 0],
        'm' => ['Metre', 'm', 'MTR', 2],
        'cm' => ['Centimetre', 'cm', 'CMS', 0],
        'dozen' => ['Dozen', 'doz', 'DOZ', 0],
        'box' => ['Box', 'box', 'BOX', 0],
        'pack' => ['Pack', 'pack', 'PAC', 0],
        'pair' => ['Pair', 'pair', 'PRS', 0],
        'set' => ['Set', 'set', 'SET', 0],
        'bottle' => ['Bottle', 'btl', 'BTL', 0],
    ];

    /** system_key => [from unit, to unit, factor]: 1 from = factor to. */
    public const CONVERSIONS = [
        'kg_g' => ['kg', 'g', '1000'],
        'l_ml' => ['l', 'ml', '1000'],
        'm_cm' => ['m', 'cm', '100'],
        'dozen_pcs' => ['dozen', 'pcs', '12'],
    ];

    /** system_key => [name, kind, rate, effective from] */
    public const TAX_RATES = [
        'gst_0' => ['GST 0%', 'taxable', '0', '2017-07-01'],
        'gst_5' => ['GST 5%', 'taxable', '5', '2017-07-01'],
        'gst_18' => ['GST 18%', 'taxable', '18', '2017-07-01'],
        // The 40% slab arrived with the rate changes of 22 Sep 2025.
        'gst_40' => ['GST 40%', 'taxable', '40', '2025-09-22'],
        // Precious metals and stones.
        'gst_3' => ['GST 3%', 'taxable', '3', '2017-07-01'],
        'gst_0_25' => ['GST 0.25%', 'taxable', '0.25', '2017-07-01'],
        'exempt' => ['Exempt', 'exempt', '0', '2017-07-01'],
        'nil_rated' => ['Nil-rated', 'nil_rated', '0', '2017-07-01'],
        'non_gst' => ['Non-GST', 'non_gst', '0', '2017-07-01'],
    ];

    public function __construct(
        private AuditLogger $audit,
        private TenantContext $tenants,
    ) {}

    /**
     * The English name of a default, for showing it translated while the
     * business hasn't renamed it.
     */
    public static function defaultName(string $table, ?string $systemKey): ?string
    {
        if ($systemKey === null) {
            return null;
        }

        return match ($table) {
            'units' => self::UNITS[$systemKey][0] ?? null,
            'tax_rates' => self::TAX_RATES[$systemKey][0] ?? null,
            default => null,
        };
    }

    /**
     * @return array{units: int, conversions: int, tax_rates: int} defaults created
     */
    public function install(?Actor $actor = null): array
    {
        if ($this->tenants->id() === null) {
            throw new LogicException('Default masters are installed inside a tenant context (TenantContext::run).');
        }

        $actor ??= Actor::system();

        return [
            'units' => $this->installUnits($actor),
            'conversions' => $this->installConversions($actor),
            'tax_rates' => $this->installTaxRates($actor),
        ];
    }

    private function installUnits(Actor $actor): int
    {
        $existing = Unit::query()->whereNotNull('system_key')->pluck('system_key')->all();
        $names = $this->namesInUse(Unit::query()->whereNull('archived_at')->pluck('name')->all());
        $created = 0;

        foreach (self::UNITS as $key => [$name, $symbol, $uqc, $decimals]) {
            if (in_array($key, $existing, true) || isset($names[mb_strtolower($name)])) {
                continue;
            }

            $unit = new Unit(['name' => $name, 'symbol' => $symbol, 'uqc_code' => $uqc, 'decimals' => $decimals]);
            $unit->system_key = $key;
            $unit->save();
            $created++;

            $this->audit->record('unit.created', $unit, null, [
                'name' => $name,
                'symbol' => $symbol,
                'uqc_code' => $uqc,
                'decimals' => $decimals,
                'system_key' => $key,
            ], null, $actor);
        }

        return $created;
    }

    private function installConversions(Actor $actor): int
    {
        $existing = UnitConversion::query()->whereNotNull('system_key')->pluck('system_key')->all();
        $units = Unit::query()->whereNotNull('system_key')->whereNull('archived_at')->get()->keyBy('system_key');
        $pairs = [];
        foreach (UnitConversion::query()->whereNull('archived_at')->get(['from_unit_id', 'to_unit_id']) as $conversion) {
            $pairs[self::pair($conversion->from_unit_id, $conversion->to_unit_id)] = true;
        }
        $created = 0;

        foreach (self::CONVERSIONS as $key => [$fromKey, $toKey, $factor]) {
            $from = $units->get($fromKey);
            $to = $units->get($toKey);

            if (in_array($key, $existing, true) || ! $from instanceof Unit || ! $to instanceof Unit || isset($pairs[self::pair($from->id, $to->id)])) {
                continue;
            }

            $conversion = new UnitConversion(['from_unit_id' => $from->id, 'to_unit_id' => $to->id, 'factor' => $factor]);
            $conversion->system_key = $key;
            $conversion->save();
            $created++;

            $this->audit->record('unit_conversion.created', $conversion, null, [
                'from_unit_id' => $from->id,
                'to_unit_id' => $to->id,
                'factor' => $factor,
                'system_key' => $key,
            ], null, $actor);
        }

        return $created;
    }

    private function installTaxRates(Actor $actor): int
    {
        $existing = TaxRate::query()->whereNotNull('system_key')->pluck('system_key')->all();
        $names = $this->namesInUse(TaxRate::query()->whereNull('archived_at')->pluck('name')->all());
        $created = 0;

        foreach (self::TAX_RATES as $key => [$name, $kind, $rate, $from]) {
            if (in_array($key, $existing, true) || isset($names[mb_strtolower($name)])) {
                continue;
            }

            $taxRate = new TaxRate(['name' => $name, 'kind' => $kind]);
            $taxRate->system_key = $key;
            $taxRate->save();

            $version = new TaxRateVersion(['tax_rate_id' => $taxRate->id, 'effective_from' => $from, 'rate' => $rate]);
            $version->save();
            $created++;

            $this->audit->record('tax_rate.created', $taxRate, null, [
                'name' => $name,
                'kind' => $kind,
                'system_key' => $key,
                'version_id' => $version->id,
                'rate' => $rate,
                'effective_from' => $from,
            ], null, $actor);
        }

        return $created;
    }

    /**
     * @param  array<array-key, mixed>  $names
     * @return array<string, true>
     */
    private function namesInUse(array $names): array
    {
        $inUse = [];
        foreach ($names as $name) {
            $inUse[mb_strtolower((string) $name)] = true;
        }

        return $inUse;
    }

    private static function pair(string $a, string $b): string
    {
        return $a < $b ? "{$a}:{$b}" : "{$b}:{$a}";
    }
}
