import { router } from '@inertiajs/react';
import { useState } from 'react';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import type { Replacements } from '@/lib/i18n';
import { useTrans } from '@/lib/i18n';
import { formatRupees } from '@/lib/money';

export type FoundVariant = {
    id: string;
    label: string | null;
    sku: string | null;
    cost_paise: number | null;
    has_cost: boolean;
};

export type FoundItem<V extends FoundVariant = FoundVariant> = {
    id: string;
    name: string;
    unit: string;
    /** The unit after "/" in a rate: "pc" where unit is "pcs". */
    per_unit: string;
    decimals: number;
    variants: V[];
    /** unit names the pack ("Bag"); per_unit goes after "/" ("bag"). */
    packs: { id: string; unit: string; per_unit: string; factor: string }[];
};

export type ItemLookup<V extends FoundVariant = FoundVariant> = {
    search: string;
    items: FoundItem<V>[];
};

type Translate = (text: string, replace?: Replacements) => string;

/** "Rice" or "Shirt (Red, M)". */
export function itemName(item: FoundItem, variant: FoundVariant): string {
    return variant.label === null
        ? item.name
        : `${item.name} (${variant.label})`;
}

/**
 * Finds goods for a stock entry (opening stock, stock adjustments): by
 * name, or barcode and SKU exactly, through a partial reload of the page's
 * itemLookup prop. Each variant is added on its own, as stock is kept by
 * variant.
 */
export default function ItemFinder<V extends FoundVariant>({
    branchId,
    itemLookup,
    canSeeCost,
    full,
    onAdd,
    details = () => [],
}: {
    branchId: string;
    itemLookup?: ItemLookup<V>;
    canSeeCost: boolean;
    /** No more lines may be added. */
    full: boolean;
    onAdd: (item: FoundItem<V>, variant: V) => void;
    /** More to say about a variant, after its SKU and saved cost. */
    details?: (item: FoundItem<V>, variant: V) => string[];
}) {
    const { t } = useTrans();
    const [search, setSearch] = useState('');
    const [searched, setSearched] = useState<string | null>(null);

    const find = () => {
        const text = search.trim();

        if (text === '') {
            return;
        }

        setSearched(text);
        router.reload({
            only: ['itemLookup'],
            data: { branch: branchId, item_search: text },
        });
    };

    const found =
        itemLookup !== undefined && itemLookup.search === searched
            ? itemLookup.items
            : null;

    return (
        <div className="grid max-w-xl gap-2">
            <Label htmlFor="item-search">{t('Find an item')}</Label>
            <div className="flex gap-2">
                <Input
                    id="item-search"
                    value={search}
                    maxLength={60}
                    autoComplete="off"
                    placeholder={t('Name, barcode or SKU')}
                    onChange={(event) => setSearch(event.target.value)}
                    onKeyDown={(event) => {
                        if (event.key === 'Enter') {
                            event.preventDefault();
                            find();
                        }
                    }}
                />
                <Button type="button" variant="secondary" onClick={find}>
                    {t('Find')}
                </Button>
            </div>
            {found !== null && (
                <ul aria-label={t('Matching items')} className="grid gap-1">
                    {found.length === 0 && (
                        <li className="text-sm text-muted-foreground">
                            {t('No match.')}
                        </li>
                    )}
                    {found.map((item) => (
                        <FoundItemRow
                            key={item.id}
                            item={item}
                            full={full}
                            onAdd={(variant) => onAdd(item, variant)}
                            describe={(variant, withUnit) =>
                                [
                                    ...foundDetails(
                                        item,
                                        variant,
                                        canSeeCost,
                                        t,
                                        withUnit,
                                    ),
                                    ...details(item, variant),
                                ].join(' · ')
                            }
                        />
                    ))}
                </ul>
            )}
        </div>
    );
}

/**
 * One item a search found. An item with several variants lists them under
 * its name.
 */
function FoundItemRow<V extends FoundVariant>({
    item,
    full,
    onAdd,
    describe,
}: {
    item: FoundItem<V>;
    full: boolean;
    onAdd: (variant: V) => void;
    describe: (variant: V, withUnit: boolean) => string;
}) {
    const { t } = useTrans();
    const grouped =
        item.variants.length > 1 ||
        item.variants.some((variant) => variant.label !== null);

    const addButton = (variant: V) => {
        const details = describe(variant, !grouped);

        return (
            <span className="flex flex-wrap items-center gap-x-2">
                <Button
                    type="button"
                    variant="ghost"
                    size="sm"
                    aria-describedby={
                        details === '' ? undefined : `found-${variant.id}`
                    }
                    disabled={full}
                    onClick={() => onAdd(variant)}
                >
                    {t('Add :item', { item: itemName(item, variant) })}
                </Button>
                {details !== '' && (
                    <span
                        id={`found-${variant.id}`}
                        className="text-sm text-muted-foreground"
                    >
                        {details}
                    </span>
                )}
            </span>
        );
    };

    if (!grouped) {
        return <li>{addButton(item.variants[0])}</li>;
    }

    return (
        <li className="grid gap-1 py-1">
            <p className="text-sm">
                <span className="font-medium">{item.name}</span>{' '}
                <span className="text-muted-foreground">
                    {t('Counted in :unit', { unit: item.unit })}
                </span>
            </p>
            <ul
                aria-label={t('Variants of :item', { item: item.name })}
                className="grid gap-1 ps-4"
            >
                {item.variants.map((variant) => (
                    <li key={variant.id}>{addButton(variant)}</li>
                ))}
            </ul>
        </li>
    );
}

/** "Counted in kg · SKU RICE-1 · Saved cost ₹90 / kg": tells similar items apart. */
function foundDetails(
    item: FoundItem,
    variant: FoundVariant,
    canSeeCost: boolean,
    t: Translate,
    withUnit: boolean,
): string[] {
    const parts = withUnit ? [t('Counted in :unit', { unit: item.unit })] : [];

    if (variant.sku !== null) {
        parts.push(t('SKU :sku', { sku: variant.sku }));
    }

    if (canSeeCost) {
        parts.push(
            variant.cost_paise !== null && variant.cost_paise > 0
                ? t('Saved cost ₹:amount / :unit', {
                      amount: formatRupees(variant.cost_paise),
                      unit: item.per_unit,
                  })
                : t('No saved cost'),
        );
    }

    return parts;
}
