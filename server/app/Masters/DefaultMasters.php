<?php

declare(strict_types=1);

namespace App\Masters;

use App\Audit\Actor;
use App\Audit\AuditLogger;
use App\Models\TaxRate;
use App\Models\TaxRateVersion;
use App\Models\Unit;
use App\Models\UnitConversion;
use App\Tax\TaxRateService;
use App\Tenancy\TenantContext;
use Illuminate\Database\DatabaseManager;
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
        'bag' => ['Bag', 'bag', 'BAG', 0],
        'pack' => ['Pack', 'pack', 'PAC', 0],
        'pair' => ['Pair', 'pair', 'PRS', 0],
        'set' => ['Set', 'set', 'SET', 0],
        'bottle' => ['Bottle', 'btl', 'BTL', 0],
    ];

    /** system_key => the plural, for sentences: "Kilograms in one pack". */
    public const UNIT_PLURALS = [
        'pcs' => 'Pieces',
        'nos' => 'Numbers',
        'kg' => 'Kilograms',
        'g' => 'Grams',
        'l' => 'Litres',
        'ml' => 'Millilitres',
        'm' => 'Metres',
        'cm' => 'Centimetres',
        'dozen' => 'Dozens',
        'box' => 'Boxes',
        'bag' => 'Bags',
        'pack' => 'Packs',
        'pair' => 'Pairs',
        'set' => 'Sets',
        'bottle' => 'Bottles',
    ];

    /**
     * system_key => the symbol for one, where it differs: "₹300 / pc", not
     * "₹300 / pcs".
     */
    public const UNIT_SINGULAR_SYMBOLS = [
        'pcs' => 'pc',
        'nos' => 'no.',
    ];

    /** system_key => [from unit, to unit, factor]: 1 from = factor to. */
    public const CONVERSIONS = [
        'kg_g' => ['kg', 'g', '1000'],
        'l_ml' => ['l', 'ml', '1000'],
        'm_cm' => ['m', 'cm', '100'],
        'dozen_pcs' => ['dozen', 'pcs', '12'],
    ];

    /**
     * system_key => [name, kind, versions, slab unit (piece if left out)].
     * Each version is [effective from, rate, slab threshold in paise or null,
     * rate above or null], in the order they are installed: the latest
     * first, then older ones, which extend the history backwards (ADR 0026
     * amendment of 8 Dec 2026).
     */
    public const TAX_RATES = [
        'gst_0' => ['GST 0%', 'taxable', [['2017-07-01', '0', null, null]]],
        'gst_5' => ['GST 5%', 'taxable', [['2017-07-01', '5', null, null]]],
        'gst_18' => ['GST 18%', 'taxable', [['2017-07-01', '18', null, null]]],
        // The 40% slab arrived with the rate changes of 22 Sep 2025.
        'gst_40' => ['GST 40%', 'taxable', [['2025-09-22', '40', null, null]]],
        // Precious metals and stones.
        'gst_3' => ['GST 3%', 'taxable', [['2017-07-01', '3', null, null]]],
        'gst_0_25' => ['GST 0.25%', 'taxable', [['2017-07-01', '0.25', null, null]]],
        'exempt' => ['Exempt', 'exempt', [['2017-07-01', '0', null, null]]],
        'nil_rated' => ['Nil-rated', 'nil_rated', [['2017-07-01', '0', null, null]]],
        'non_gst' => ['Non-GST', 'non_gst', [['2017-07-01', '0', null, null]]],
        // Priced per piece after discount: since 22 Sep 2025, 5% up to ₹2,500
        // and 18% above; before it, 5% up to ₹1,000 and 12% above.
        'apparel' => ['Apparel (5% up to ₹2,500 a piece, 18% above)', 'taxable', [
            ['2025-09-22', '5', 250_000, '18'],
            ['2017-07-01', '5', 100_000, '12'],
        ]],
        // Priced per pair after discount, since 22 Sep 2025. Footwear's
        // earlier limits differed from apparel's (₹500, later ₹1,000, with
        // 18% above; from 1 Jan 2022, 12% up to ₹1,000): that history is left
        // to "Add an earlier rate" or the Phase 6 import, checked against the
        // notifications (ADR 0026 amendment of 8 Dec 2026).
        'footwear' => ['Footwear (5% up to ₹2,500 a pair, 18% above)', 'taxable', [
            ['2025-09-22', '5', 250_000, '18'],
        ], 'pair'],
    ];

    public function __construct(
        private AuditLogger $audit,
        private TenantContext $tenants,
        private TaxRateService $taxRates,
        private DatabaseManager $db,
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
     * A default the business hasn't renamed, in the reader's language;
     * anything else as the business wrote it.
     */
    public static function shownName(string $table, ?string $systemKey, string $name): string
    {
        $default = self::defaultName($table, $systemKey);

        return $default !== null && $default === $name ? (string) __($default) : $name;
    }

    /**
     * A unit's plural for sentences ("Kilograms in one pack"), in the
     * reader's language. A unit the business named is as it wrote it: only
     * the defaults have a plural.
     */
    public static function shownPlural(?string $systemKey, string $name): string
    {
        $default = self::defaultName('units', $systemKey);

        return $default !== null && $default === $name && isset(self::UNIT_PLURALS[$systemKey])
            ? (string) __(self::UNIT_PLURALS[$systemKey])
            : $name;
    }

    /**
     * A unit's symbol for after a number ("25 kg"), in the reader's
     * language while it is the default's; otherwise as the business wrote
     * it. Never send it to a form that saves the symbol.
     */
    public static function shownSymbol(?string $systemKey, string $symbol): string
    {
        $default = $systemKey === null ? null : (self::UNITS[$systemKey][1] ?? null);

        return $default !== null && $default === $symbol ? (string) __($default) : $symbol;
    }

    /**
     * A unit's symbol after "/" in a rate ("₹300 / pc"): the singular for a
     * default that has one, otherwise as shownSymbol().
     */
    public static function shownPerSymbol(?string $systemKey, string $symbol): string
    {
        $default = $systemKey === null ? null : (self::UNITS[$systemKey][1] ?? null);

        return $default !== null && $default === $symbol && isset(self::UNIT_SINGULAR_SYMBOLS[$systemKey])
            ? (string) __(self::UNIT_SINGULAR_SYMBOLS[$systemKey])
            : self::shownSymbol($systemKey, $symbol);
    }

    /**
     * The audit entries a full install writes: one per unit, conversion and
     * rate, plus one tax_rate.history_extended per older version.
     */
    public static function auditEntries(): int
    {
        $versions = array_sum(array_map(fn (array $rate): int => count($rate[2]), self::TAX_RATES));

        return count(self::UNITS) + count(self::CONVERSIONS) + $versions;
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

        foreach (self::TAX_RATES as $key => $default) {
            [$name, $kind, $versions] = $default;
            $slabUnit = $default[3] ?? 'piece';

            if (in_array($key, $existing, true) || isset($names[mb_strtolower($name)])) {
                continue;
            }

            $this->db->connection()->transaction(function () use ($actor, $key, $name, $kind, $versions, $slabUnit): void {
                $taxRate = new TaxRate(['name' => $name, 'kind' => $kind, 'slab_unit' => $slabUnit]);
                $taxRate->system_key = $key;
                $taxRate->save();

                [$from, $rate, $threshold, $above] = $versions[0];
                $version = new TaxRateVersion([
                    'tax_rate_id' => $taxRate->id,
                    'effective_from' => $from,
                    'rate' => $rate,
                    'slab_threshold_paise' => $threshold,
                    'rate_above' => $above,
                ]);
                $version->save();

                $this->audit->record('tax_rate.created', $taxRate, null, [
                    'name' => $name,
                    'kind' => $kind,
                    'system_key' => $key,
                    'slab_unit' => $slabUnit,
                    'version_id' => $version->id,
                    'rate' => $rate,
                    'effective_from' => $from,
                    'slab_threshold_paise' => $threshold,
                    'rate_above' => $above,
                ], null, $actor);

                // Older versions extend the history backwards, audited as
                // tax_rate.history_extended.
                foreach (array_slice($versions, 1) as [$olderFrom, $olderRate, $olderThreshold, $olderAbove]) {
                    $this->taxRates->prependVersion($taxRate, $olderRate, $olderFrom, [$olderThreshold, $olderAbove], null, $actor);
                }
            });
            $created++;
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
