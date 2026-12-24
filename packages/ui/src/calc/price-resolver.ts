import { big, halfUp, scaled, small } from './numbers';

/**
 * The price of a variant, or of a pack of it, for a customer on a price
 * list or on none (ADR 0030 §3), as the server's App\Pricing\PriceResolver
 * finds it, rule for rule. Pure: the cases are
 * server/tests/Fixtures/price-rules.json, which both must pass.
 *
 * One base unit, the first that applies: the list's fixed price for the
 * variant; the sale price less the list's percentage; the sale price.
 *
 * A pack, the first that applies: the list's fixed price for the pack;
 * the list's fixed price for the variant × the pack's factor; the normal
 * pack price less the list's percentage; the normal pack price (the
 * pack's own, or the sale price × factor).
 *
 * Rounding: half up to the paisa. With the list's "nearest ₹1", prices the
 * list works out (not those typed into it) go half up to the rupee
 * instead, in one step; never down to ₹0, and a percentage off never ends
 * above the normal price.
 */

/** Stored on invoice lines and counters: never renamed. */
export type PriceSource =
    | 'item_price'
    | 'pack_price'
    | 'item_price_times_pack'
    | 'list_item_price'
    | 'list_pack_price'
    | 'list_item_price_times_pack'
    | 'list_percentage';

/** The largest price an item may have (ItemService::PAISE_MAX). */
export const PRICE_PAISE_MAX = 9_999_999_999_999;

export type VariantPrice = { variantId: string; salePaise: number };

export type PackPrice = {
    packId: string;
    /** A decimal with up to 3 places. */
    factor: string;
    pricePaise: number | null;
};

export type ListPrices = {
    id: string;
    discountBasisPoints: number | null;
    roundToRupee: boolean;
    /** Paise by variant ID, then by pack ID, or '' for one base unit. */
    fixed: Record<string, Record<string, number>>;
};

export type ResolvedPrice = {
    pricePaise: number;
    source: PriceSource;
    /** The list that set the price; null when it is the normal price. */
    priceListId: string | null;
    /** What a customer on no list pays. */
    normalPaise: number;
};

/** Whether a price list set it: the line then stores the list too. */
export function isFromList(source: PriceSource): boolean {
    return source.startsWith('list_');
}

export function resolvePrice(
    variant: VariantPrice,
    pack: PackPrice | null = null,
    list: ListPrices | null = null,
): ResolvedPrice {
    const [normal, normalSource] = normalPrice(variant, pack);

    if (list === null) {
        return result(normal, normalSource, null, normal);
    }

    const fixed = fixedPrice(list, variant.variantId, pack?.packId ?? null);

    if (fixed !== null) {
        return result(
            fixed,
            pack === null ? 'list_item_price' : 'list_pack_price',
            list.id,
            normal,
        );
    }

    const single =
        pack === null ? null : fixedPrice(list, variant.variantId, null);

    if (pack !== null && single !== null) {
        const price = worked(
            single,
            scaled(pack.factor, 3),
            1000n,
            list.roundToRupee,
        );

        return result(price, 'list_item_price_times_pack', list.id, normal);
    }

    if (list.discountBasisPoints !== null) {
        const price = worked(
            normal,
            10_000n - big(list.discountBasisPoints),
            10_000n,
            list.roundToRupee,
        );

        return result(
            Math.min(price, normal),
            'list_percentage',
            list.id,
            normal,
        );
    }

    return result(normal, normalSource, null, normal);
}

function result(
    pricePaise: number,
    source: PriceSource,
    priceListId: string | null,
    normalPaise: number,
): ResolvedPrice {
    return { pricePaise, source, priceListId, normalPaise };
}

function fixedPrice(
    list: ListPrices,
    variantId: string,
    packId: string | null,
): number | null {
    return list.fixed[variantId]?.[packId ?? ''] ?? null;
}

/** What a customer on no list pays. */
function normalPrice(
    variant: VariantPrice,
    pack: PackPrice | null,
): [number, PriceSource] {
    if (pack === null) {
        return [variant.salePaise, 'item_price'];
    }

    if (pack.pricePaise !== null) {
        return [pack.pricePaise, 'pack_price'];
    }

    return [
        worked(variant.salePaise, scaled(pack.factor, 3), 1000n, false),
        'item_price_times_pack',
    ];
}

/**
 * `paise` × `numerator` ÷ `denominator`, rounded once. No price is above
 * the largest an item may have.
 */
function worked(
    paise: number,
    numerator: bigint,
    denominator: bigint,
    toRupee: boolean,
): number {
    const max = big(PRICE_PAISE_MAX);
    const exact = halfUp(big(paise), numerator, denominator);
    const price = exact < max ? exact : max;

    if (!toRupee) {
        return small(price);
    }

    // From the exact amount, not from the rounded paise: ₹10.495 is ₹10.
    const rupees = halfUp(big(paise), numerator, denominator * 100n);
    const maxRupees = max / 100n;

    return rupees === 0n
        ? small(price)
        : small((rupees < maxRupees ? rupees : maxRupees) * 100n);
}
