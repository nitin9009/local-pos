<?php

declare(strict_types=1);

namespace App\Pricing;

use App\Items\ItemService;
use App\Masters\DefaultMasters;
use App\Models\Item;
use App\Models\ItemPack;
use App\Models\ItemVariant;
use App\Models\TaxRateVersion;
use App\Support\Decimal;
use App\Support\Ratio;
use App\Support\Rupees;

/**
 * What an item costs on a price list, for the list's page and the item's:
 * a row for each variant in use and for each of its packs that is sold,
 * with the price, where it came from, both sides of tax, the MRP, and for
 * those who may see it the cost and margin. No queries: the item comes
 * with its variants, and its packs with their units.
 */
final class PriceRows
{
    /**
     * @param  TaxRateVersion|null  $today  the item's rate in force today
     * @return list<array{variant_id: string, pack_id: string|null, is_default: bool, options: object, sku: string|null, pack: array{unit: string, factor: string}|null, normal_paise: int, mrp_paise: int|null, fixed: string, price_paise: int, source: string, from_list: bool, with_tax_paise: int|null, without_tax_paise: int|null, above_mrp: bool, cost_paise?: int|null, margin_paise?: int|null}>
     */
    public static function of(Item $item, ListPrices $list, ?TaxRateVersion $today, bool $seeCost): array
    {
        $packs = $item->packs->filter(fn (ItemPack $pack): bool => ! $pack->isArchived() && $pack->purpose !== 'purchase');
        $rows = [];

        foreach ($item->variants as $variant) {
            if ($variant->isArchived()) {
                continue;
            }

            $rows[] = self::row($item, $variant, null, $list, $today, $seeCost);

            foreach ($packs as $pack) {
                $rows[] = self::row($item, $variant, $pack, $list, $today, $seeCost);
            }
        }

        return $rows;
    }

    /** An amount for one base unit, as that of a pack: an MRP or a cost. */
    public static function forPack(?int $paise, ?ItemPack $pack): ?int
    {
        return $paise === null || $pack === null
            ? $paise
            : min(Ratio::halfUp($paise, Decimal::scaled($pack->factor, 3), 1000), ItemService::PAISE_MAX);
    }

    /**
     * @return array{variant_id: string, pack_id: string|null, is_default: bool, options: object, sku: string|null, pack: array{unit: string, factor: string}|null, normal_paise: int, mrp_paise: int|null, fixed: string, price_paise: int, source: string, from_list: bool, with_tax_paise: int|null, without_tax_paise: int|null, above_mrp: bool, cost_paise?: int|null, margin_paise?: int|null}
     */
    private static function row(Item $item, ItemVariant $variant, ?ItemPack $pack, ListPrices $list, ?TaxRateVersion $today, bool $seeCost): array
    {
        $price = PriceResolver::resolve(VariantPrice::of($variant), $pack === null ? null : PackPrice::of($pack), $list);
        $taxed = TaxedPrice::of($price->pricePaise, $item->prices_include_tax, $today, $pack === null ? '1' : $pack->factor);
        $mrp = self::forPack($variant->mrp_paise, $pack);
        $cost = self::forPack($variant->cost_paise, $pack);
        $fixed = $list->fixed($variant->id, $pack?->id);

        return [
            'variant_id' => $variant->id,
            'pack_id' => $pack?->id,
            'is_default' => $variant->is_default,
            'options' => (object) $variant->options,
            'sku' => $variant->sku,
            'pack' => $pack === null ? null : [
                'unit' => DefaultMasters::shownName('units', $pack->unit->system_key, $pack->unit->name),
                'factor' => Decimal::trim($pack->factor),
            ],
            'normal_paise' => $price->normalPaise,
            'mrp_paise' => $mrp,
            'fixed' => $fixed === null ? '' : Rupees::fromPaise($fixed),
            'price_paise' => $price->pricePaise,
            'source' => $price->source->value,
            'from_list' => $price->source->isFromList(),
            'with_tax_paise' => $taxed->withPaise,
            'without_tax_paise' => $taxed->withoutPaise,
            // The MRP includes tax, so it is compared with the price that does.
            'above_mrp' => $mrp !== null && $taxed->withPaise !== null && $taxed->withPaise > $mrp,
            ...($seeCost ? [
                'cost_paise' => $cost,
                // Before tax: the tax is the government's, not the shop's.
                'margin_paise' => $cost === null || $taxed->withoutPaise === null ? null : $taxed->withoutPaise - $cost,
            ] : []),
        ];
    }
}
