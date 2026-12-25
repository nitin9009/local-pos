<?php

declare(strict_types=1);

namespace App\Stock;

use App\Masters\DefaultMasters;
use App\Models\Branch;
use App\Models\ItemVariant;
use App\Sales\TaxTerms;
use App\Support\Ratio;
use App\Support\Rupees;
use App\Tax\TaxRates;

/**
 * What a write-down or write-back to net realisable value reads (ADR 0032
 * amendment of 25 Dec 2026, #121): the variants with their items, their
 * tax terms on the day, the sale price without GST, and the quantity and
 * value held at the branch. A fixed number of queries whatever the lines.
 */
final readonly class NrvInputs
{
    public function __construct(
        private StockLedger $ledger,
        private TaxRates $taxRates,
    ) {}

    /**
     * @param  list<string>  $ids
     * @return array<string, ItemVariant>
     */
    public function variants(array $ids): array
    {
        if ($ids === []) {
            return [];
        }

        return ItemVariant::query()
            ->whereIn('id', $ids)
            ->with(['item:id,tenant_id,name,kind,tax_rate_id,prices_include_tax,base_unit_id', 'item.baseUnit:id,symbol,system_key', 'item.taxRate:id,kind'])
            ->get()
            ->keyBy('id')
            ->all();
    }

    /**
     * Each variant's tax terms on $day, by tax rate ID; a rate without GST
     * has none. One query.
     *
     * @param  array<string, ItemVariant>  $variants
     * @return array<string, TaxTerms|null>
     */
    public function terms(array $variants, string $day): array
    {
        $rateIds = [];

        foreach ($variants as $variant) {
            $rateIds[$variant->item->tax_rate_id] = true;
        }

        $versions = $this->taxRates->onMany(array_keys($rateIds), $day);
        $terms = [];

        foreach (array_keys($rateIds) as $rateId) {
            $version = $versions[$rateId] ?? null;
            $terms[$rateId] = $version === null ? null : TaxTerms::of($version);
        }

        return $terms;
    }

    /**
     * A variant's sale price per base unit without GST; null when its rate
     * charges GST but has no version in force on the day.
     *
     * @param  array<string, TaxTerms|null>  $terms
     */
    public static function price(ItemVariant $variant, array $terms): ?int
    {
        $taxable = $variant->item->taxRate->kind === 'taxable';
        $found = $terms[$variant->item->tax_rate_id] ?? null;

        if ($taxable && $found === null && $variant->item->prices_include_tax) {
            return null;
        }

        return NetRealisableValue::priceWithoutTax($variant->sale_price_paise, $variant->item->prices_include_tax, $taxable ? $found : null);
    }

    /**
     * Quantity (thousandths) and value of each variant at the branch on $day.
     *
     * @param  list<string>  $ids
     * @return array<string, array{0: int, 1: int}>
     */
    public function positions(array $ids, Branch $branch, string $day): array
    {
        $found = [];

        foreach ($this->ledger->onHandAt($ids, [$branch], $day) as $row) {
            $found[$row['variant_id']] = [$row['quantity'], $row['value_paise']];
        }

        return $found;
    }

    /**
     * Each variant's moves out at the branch after $after (StockLedger::outflows).
     *
     * @param  list<string>  $ids
     * @return array<string, list<array{0: string, 1: int, 2: int}>>
     */
    public function outflows(array $ids, Branch $branch, string $after): array
    {
        return $this->ledger->outflows($branch, $ids, $after);
    }

    /**
     * A variant as a page shows it.
     *
     * @return array{variant_id: string, item: string, variant: string|null, unit: string, per_unit: string}
     */
    public static function describe(ItemVariant $variant): array
    {
        $unit = $variant->item->baseUnit;

        return [
            'variant_id' => $variant->id,
            'item' => $variant->item->name,
            'variant' => $variant->options === [] ? null : implode(', ', array_values($variant->options)),
            'unit' => DefaultMasters::shownSymbol($unit->system_key, $unit->symbol),
            'per_unit' => DefaultMasters::shownPerSymbol($unit->system_key, $unit->symbol),
        ];
    }

    /**
     * A value per base unit, for a sentence's "₹:rate / :per" ("₹90 / kg").
     *
     * @return array{rate: string, per: string}
     */
    public static function perUnit(ItemVariant $variant, int $valuePaise, int $milli): array
    {
        $unit = $variant->item->baseUnit;

        return [
            'rate' => Rupees::shown(Ratio::halfUp($valuePaise, 1000, $milli)),
            'per' => DefaultMasters::shownPerSymbol($unit->system_key, $unit->symbol),
        ];
    }
}
