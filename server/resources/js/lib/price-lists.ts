import { formatRupees } from '@/lib/money';
import type { useTrans } from '@/lib/i18n';

/**
 * Prices on a price list (ADR 0030), as App\Pricing\PriceRows sends them:
 * a row for each variant of an item, and for each of its packs.
 */
export type PriceRow = {
    variant_id: string;
    pack_id: string | null;
    is_default: boolean;
    options: Record<string, string> | [];
    sku: string | null;
    pack: { unit: string; factor: string } | null;
    normal_paise: number;
    mrp_paise: number | null;
    /** The list's own price, as typed; '' for none. */
    fixed: string;
    price_paise: number;
    source: PriceSource;
    from_list: boolean;
    with_tax_paise: number | null;
    without_tax_paise: number | null;
    above_mrp: boolean;
    /** Only for someone who may see cost. */
    cost_paise?: number | null;
    margin_paise?: number | null;
};

/** App\Pricing\PriceSource. */
export type PriceSource =
    | 'item_price'
    | 'pack_price'
    | 'item_price_times_pack'
    | 'list_item_price'
    | 'list_pack_price'
    | 'list_item_price_times_pack'
    | 'list_percentage';

type Translate = ReturnType<typeof useTrans>['t'];

/** "Size: M, Colour: Red" */
function optionText(options: PriceRow['options']): string {
    return Object.entries(options)
        .map(([name, value]) => `${name}: ${value}`)
        .join(', ');
}

/**
 * What a row is the price of: "Main variant", "Size: M", or a pack of it:
 * "Size: M · Box of 10 pcs".
 */
export function rowLabel(
    row: Pick<PriceRow, 'is_default' | 'options' | 'pack'>,
    baseUnit: string,
    t: Translate,
): string {
    const options = optionText(row.options);
    const variant = options === '' ? t('Main variant') : options;

    return row.pack === null
        ? variant
        : `${variant} · ${t(':pack of :factor :unit', {
              pack: row.pack.unit,
              factor: row.pack.factor,
              unit: baseUnit,
          })}`;
}

/** How a list came to a price. */
export function sourceText(
    row: Pick<PriceRow, 'source' | 'pack'>,
    discount: string,
    t: Translate,
): string {
    const factor = row.pack?.factor ?? '1';

    switch (row.source) {
        case 'item_price':
            return t('Normal price');
        case 'pack_price':
            return t('Normal pack price');
        case 'item_price_times_pack':
            return t('Normal price × :factor', { factor });
        case 'list_item_price':
            return t('Fixed price');
        case 'list_pack_price':
            return t('Fixed pack price');
        case 'list_item_price_times_pack':
            return t('Fixed price × :factor', { factor });
        case 'list_percentage':
            return t(':percent% off', { percent: discount });
    }
}

/** "₹1,234.50"; "−₹20" below nothing; "—" when not known. */
export function rupees(paise: number | null | undefined): string {
    if (paise === null || paise === undefined) {
        return '—';
    }

    return `${paise < 0 ? '−' : ''}₹${formatRupees(Math.abs(paise))}`;
}
