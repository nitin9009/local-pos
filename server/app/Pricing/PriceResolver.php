<?php

declare(strict_types=1);

namespace App\Pricing;

use App\Items\ItemService;
use App\Support\Decimal;
use App\Support\Ratio;

/**
 * The price of a variant, or of a pack of it, for a customer on a price
 * list or on none (ADR 0030 §3). Pure: plain values in, a price and its
 * source out, never a query. The offline counter runs the same rules, and
 * tests/Fixtures/price-rules.json holds the cases both must pass.
 *
 * One base unit, the first that applies:
 *  1. the list's fixed price for the variant;
 *  2. the sale price less the list's percentage;
 *  3. the sale price.
 *
 * A pack, the first that applies:
 *  1. the list's fixed price for the pack;
 *  2. the list's fixed price for the variant × the pack's factor;
 *  3. the normal pack price less the list's percentage;
 *  4. the normal pack price: the pack's own, or the sale price × factor.
 *
 * Rounding: half up to the paisa. With the list's "nearest ₹1", prices the
 * list works out (not those typed into it) go half up to the rupee
 * instead, in one step; never down to ₹0, and a percentage off never ends
 * above the normal price.
 */
final class PriceResolver
{
    public static function resolve(VariantPrice $variant, ?PackPrice $pack = null, ?ListPrices $list = null): ResolvedPrice
    {
        [$normal, $normalSource] = self::normal($variant, $pack);
        $fixed = $list?->fixed($variant->variantId, $pack?->packId);

        if ($list === null) {
            return new ResolvedPrice($normal, $normalSource, null, $normal);
        }

        if ($fixed !== null) {
            return new ResolvedPrice($fixed, $pack === null ? PriceSource::ListItem : PriceSource::ListPack, $list->id, $normal);
        }

        $single = $pack === null ? null : $list->fixed($variant->variantId);

        if ($pack !== null && $single !== null) {
            $price = self::worked($single, Decimal::scaled($pack->factor, 3), 1000, $list->roundToRupee);

            return new ResolvedPrice($price, PriceSource::ListItemTimesPack, $list->id, $normal);
        }

        if ($list->discountBasisPoints !== null) {
            $price = self::worked($normal, 10_000 - $list->discountBasisPoints, 10_000, $list->roundToRupee);

            return new ResolvedPrice(min($price, $normal), PriceSource::ListPercentage, $list->id, $normal);
        }

        return new ResolvedPrice($normal, $normalSource, null, $normal);
    }

    /**
     * What a customer on no list pays.
     *
     * @return array{int, PriceSource}
     */
    private static function normal(VariantPrice $variant, ?PackPrice $pack): array
    {
        return match (true) {
            $pack === null => [$variant->salePaise, PriceSource::Item],
            $pack->pricePaise !== null => [$pack->pricePaise, PriceSource::Pack],
            default => [self::worked($variant->salePaise, Decimal::scaled($pack->factor, 3), 1000, false), PriceSource::ItemTimesPack],
        };
    }

    /**
     * $paise × $numerator ÷ $denominator, rounded once. No price is above
     * the largest an item may have.
     */
    private static function worked(int $paise, int $numerator, int $denominator, bool $toRupee): int
    {
        $price = min(Ratio::halfUp($paise, $numerator, $denominator), ItemService::PAISE_MAX);

        if (! $toRupee) {
            return $price;
        }

        // From the exact amount, not from the rounded paise: ₹10.495 is ₹10.
        $rupees = Ratio::halfUp($paise, $numerator, $denominator * 100);

        return $rupees === 0 ? $price : min($rupees, intdiv(ItemService::PAISE_MAX, 100)) * 100;
    }
}
