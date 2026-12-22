import { Form, Head, Link, router, setLayoutProps } from '@inertiajs/react';
import { useEffect, useState } from 'react';
import { ActionButton, ConfirmAction } from '@/components/confirm-action';
import FormErrors from '@/components/form-errors';
import SaveWarnings from '@/components/save-warnings';
import PriceDetails from '@/components/price-details';
import FormField from '@/components/form-field';
import Heading from '@/components/heading';
import InputError from '@/components/input-error';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { formatCalendarDate } from '@/lib/dates';
import { tk, useTrans } from '@/lib/i18n';
import { formatRupees } from '@/lib/money';
import { formatQuantity } from '@/lib/quantity';
import type { PriceRow } from '@/lib/price-lists';
import { rowLabel, rupees } from '@/lib/price-lists';
import { cn } from '@/lib/utils';
import {
    archive as archiveItem,
    create as createItem,
    edit as editItem,
    index as itemsIndex,
    restore as restoreItem,
    store as storeItem,
    update as updateItem,
} from '@/routes/items';
import {
    archive as archiveBarcode,
    store as storeBarcode,
} from '@/routes/items/barcodes';
import {
    archive as archivePack,
    restore as restorePack,
    store as storePack,
    update as updatePack,
} from '@/routes/items/packs';
import { ledger as stockLedger } from '@/routes/stock';
import {
    archive as archiveVariant,
    restore as restoreVariant,
    store as storeVariant,
    update as updateVariant,
} from '@/routes/items/variants';
import { show as showPriceList } from '@/routes/price-lists';
import { selectClass } from '@/lib/select';

type Option = { id: string; name: string };
type HsnRow = {
    code: string;
    kind: 'hsn' | 'sac';
    description: string;
    retired: boolean;
};
type HsnLookup = {
    query: string;
    code: HsnRow | null;
    under: HsnRow[];
    suggestion: {
        code: string;
        rate: string;
        source: string;
        effective_from: string;
        tax_rate: Option | null;
    } | null;
} | null;
type Barcode = {
    id: string;
    barcode: string;
    symbology: string;
    pack_id: string | null;
};
type Options = Record<string, string> | [];
type Variant = {
    id: string;
    is_default: boolean;
    sku: string | null;
    options: Options;
    mrp: string;
    sale_price: string;
    cost?: string;
    barcodes: Barcode[];
};
type Pack = {
    id: string;
    unit: string;
    symbol: string;
    factor: string;
    purpose: 'sale' | 'purchase' | 'both';
    price: string;
};
type Unit = {
    id: string;
    name: string;
    symbol: string;
    /** After "per" or "/": "pc" where symbol is "pcs". */
    per_symbol: string;
    decimals: number;
    kind: UnitKind;
};
type UnitKind = 'count' | 'weight' | 'volume' | 'length' | 'area';
type Item = {
    id: string;
    name: string;
    kind: 'goods' | 'service';
    category_id: string | null;
    brand_id: string | null;
    category: string | null;
    brand: string | null;
    tax_rate: string;
    hsn_code: string | null;
    hsn: HsnRow | null;
    tax_rate_id: string;
    base_unit: Unit & { plural: string };
    prices_include_tax: boolean;
    archived: boolean;
    main_needs_options: boolean;
    archived_variants: { id: string; sku: string | null; options: Options }[];
    archived_packs: { id: string; symbol: string; factor: string }[];
    variants: Variant[];
    packs: Pack[];
};
/** A price list with what this item costs on it. */
type ItemPriceList = {
    id: string;
    name: string;
    discount: string;
    rows: PriceRow[];
};
/** A list's price above the MRP, after the MRP changed (flash). */
type AboveMrp = Pick<PriceRow, 'is_default' | 'options' | 'pack'> & {
    list_id: string;
    list: string;
    price_paise: number;
    mrp_paise: number;
};
/** A price in the band above its tax rate's price slab (ADR 0030). */
type InBand = Pick<PriceRow, 'is_default' | 'options' | 'pack'> & {
    price_paise: number;
    rate: string;
    lower_rate: string;
    lower_up_to_paise: number;
    clear_from_paise: number;
};
type Props = {
    item: Item | null;
    pricesIncludeTax: boolean;
    /** Null without "See price lists". */
    priceLists?: ItemPriceList[] | null;
    categories: Option[];
    brands: Option[];
    taxRates: (Option & { rate_today: string | null })[];
    units: Unit[];
    hsnLibraryLoaded: boolean;
    canManage: boolean;
    canManageWholeBusiness: boolean;
    canSeeCost: boolean;
    hsnLookup?: HsnLookup;
    /** Goods only, and null without the right to see stock anywhere. */
    stock?: ItemStock | null;
};
/** On hand today at each branch whose stock the user can see (ADR 0032). */
type ItemStock = {
    unit: string;
    /** The unit for exactly one: "pc". */
    per_unit: string;
    rows: {
        branch_id: string;
        branch: string;
        variant_id: string;
        variant: string | null;
        quantity: string;
        below_zero: boolean;
        value_paise: number | null;
    }[];
};

/** "Size: M, Colour: Red" */
function optionText(options: Options): string {
    return Object.entries(options)
        .map(([name, value]) => `${name}: ${value}`)
        .join(', ');
}

/**
 * A rate's name, with today's rate after it only when the name doesn't
 * already say it: "GST 5%", not "GST 5% (5%)". Long names get cut off in
 * a select, so nothing is repeated.
 */
export function rateOption(name: string, rateToday: string | null): string {
    if (rateToday === null) {
        return name;
    }

    const inName = rateToday
        .split(' / ')
        .every((part) =>
            new RegExp(`(^|[^\\d.])${part.replace('.', '\\.')}`).test(name),
        );

    return inName ? name : `${name} (${rateToday})`;
}

/**
 * One item (ADR 0028): its details, then its variants with their prices
 * and barcodes, then its packs. A new item is saved with its main variant
 * first; variants, packs and more barcodes are added after.
 *
 * Changing a price, the tax rate, the HSN code or "prices include tax" of
 * an existing item, archiving and restoring, need items.manage for the
 * whole business: without it those fields are shown read-only. An
 * archived item is shown read-only, with Restore.
 */
export default function ItemPage(props: Props) {
    const { t } = useTrans();
    const { item, canManageWholeBusiness } = props;
    const title = item === null ? t('Add an item') : item.name;
    setLayoutProps({
        breadcrumbs: [
            { title: tk('Items'), href: itemsIndex() },
            {
                title,
                href: item === null ? createItem() : editItem(item.id),
            },
        ],
    });

    return (
        <>
            <Head title={title} />
            <div className="flex flex-1 flex-col gap-8 p-4 md:p-6">
                <div className="flex flex-wrap items-start justify-between gap-4">
                    <Heading
                        title={title}
                        description={
                            item === null
                                ? t(
                                      'Save the item with its main price first; add variants, packs and more barcodes after.',
                                  )
                                : undefined
                        }
                    />
                    <Link
                        href={itemsIndex.url()}
                        className="text-sm underline-offset-4 hover:underline"
                    >
                        {t('All items')}
                    </Link>
                </div>

                <SaveWarnings<string>
                    from="notRestored"
                    title={t('Restored, except:')}
                >
                    {(line) => line}
                </SaveWarnings>

                {item !== null && (
                    <SaveWarnings<AboveMrp>
                        from="aboveMrp"
                        title={t(
                            'Saved. These price lists are now above the MRP, so billing will charge the MRP:',
                        )}
                    >
                        {(row) => (
                            <>
                                {props.priceLists ? (
                                    <Link
                                        href={showPriceList.url(row.list_id, {
                                            query: { item: item.id },
                                        })}
                                        className="underline underline-offset-4"
                                    >
                                        {row.list}
                                    </Link>
                                ) : (
                                    row.list
                                )}
                                {': '}
                                {t(':what, :price (MRP :mrp)', {
                                    what: rowLabel(
                                        row,
                                        item.base_unit.symbol,
                                        t,
                                    ),
                                    price: rupees(row.price_paise),
                                    mrp: rupees(row.mrp_paise),
                                })}
                            </>
                        )}
                    </SaveWarnings>
                )}

                {item !== null && (
                    <SaveWarnings<InBand>
                        from="inBand"
                        title={t(
                            'Saved. Check the tax on these prices, which include tax:',
                        )}
                    >
                        {(row) => (
                            <>
                                {t(':what, :price.', {
                                    what: rowLabel(
                                        row,
                                        item.base_unit.symbol,
                                        t,
                                    ),
                                    price: rupees(row.price_paise),
                                })}{' '}
                                {t(
                                    'At this price the :rate% rate applies. :below or less is taxed at :low_rate%; :clear or more is clear of the band.',
                                    {
                                        rate: row.rate,
                                        below: rupees(row.lower_up_to_paise),
                                        low_rate: row.lower_rate,
                                        clear: rupees(row.clear_from_paise),
                                    },
                                )}
                            </>
                        )}
                    </SaveWarnings>
                )}

                {item?.archived ? (
                    <ArchivedItem
                        item={item}
                        canRestore={canManageWholeBusiness}
                        canSeeCost={props.canSeeCost}
                    />
                ) : (
                    <>
                        <ItemDetails {...props} />

                        {item !== null && (
                            <>
                                <Variants
                                    item={item}
                                    canManage={props.canManage}
                                    canManageWholeBusiness={
                                        canManageWholeBusiness
                                    }
                                    canSeeCost={props.canSeeCost}
                                />
                                {item.kind === 'goods' && (
                                    <Packs
                                        item={item}
                                        units={props.units}
                                        canManage={props.canManage}
                                        canManageWholeBusiness={
                                            canManageWholeBusiness
                                        }
                                    />
                                )}
                                {props.priceLists &&
                                    props.priceLists.length > 0 && (
                                        <ItemPriceLists
                                            item={item}
                                            lists={props.priceLists}
                                        />
                                    )}
                                {props.stock && (
                                    <StockOnHand
                                        item={item}
                                        stock={props.stock}
                                    />
                                )}
                                {canManageWholeBusiness && (
                                    <div>
                                        <ConfirmAction
                                            form={archiveItem.form(item.id)}
                                            size="default"
                                            label={t('Archive this item')}
                                            title={t('Archive “:name”?', {
                                                name: item.name,
                                            })}
                                            description={t(
                                                'It can’t be sold or bought until it’s restored. Its barcodes are archived with it; restoring brings back those no other item has taken.',
                                            )}
                                            confirmLabel={t('Archive the item')}
                                        />
                                    </div>
                                )}
                            </>
                        )}
                    </>
                )}
            </div>
        </>
    );
}

/**
 * What the item has on hand today at each branch the user can see stock
 * at, each variant a row, with a link to its stock ledger there.
 */
function StockOnHand({ item, stock }: { item: Item; stock: ItemStock }) {
    const { t } = useTrans();
    const showVariant = stock.rows.some((row) => row.variant !== null);
    const showValue = stock.rows.some((row) => row.value_paise !== null);

    return (
        <section aria-labelledby="item-stock" className="grid gap-3">
            <h2 id="item-stock" className="text-lg font-semibold">
                {t('Stock on hand')}
            </h2>
            {stock.rows.length === 0 ? (
                <p className="text-sm text-muted-foreground">
                    {t(
                        'No stock has come in or gone out at the branches you can see.',
                    )}
                </p>
            ) : (
                <div className="overflow-x-auto rounded-xl border">
                    <table className="w-full text-left text-sm">
                        <caption className="sr-only">
                            {t('On hand today at each branch')}
                        </caption>
                        <thead className="bg-muted text-muted-foreground">
                            <tr>
                                <th
                                    scope="col"
                                    className="px-3 py-2 font-medium"
                                >
                                    {t('Branch')}
                                </th>
                                {showVariant && (
                                    <th
                                        scope="col"
                                        className="px-3 py-2 font-medium"
                                    >
                                        {t('Variant')}
                                    </th>
                                )}
                                <th
                                    scope="col"
                                    className="px-3 py-2 text-right font-medium"
                                >
                                    {t('On hand')}
                                </th>
                                {showValue && (
                                    <th
                                        scope="col"
                                        className="px-3 py-2 text-right font-medium"
                                    >
                                        {t('Value (₹)')}
                                    </th>
                                )}
                                <th scope="col" className="px-3 py-2">
                                    <span className="sr-only">
                                        {t('Stock ledger')}
                                    </span>
                                </th>
                            </tr>
                        </thead>
                        <tbody>
                            {stock.rows.map((row) => {
                                const what =
                                    row.variant === null
                                        ? row.branch
                                        : t(':variant at :branch', {
                                              variant: row.variant,
                                              branch: row.branch,
                                          });

                                return (
                                    <tr
                                        key={`${row.branch_id}-${row.variant_id}`}
                                        className="border-t"
                                    >
                                        <td className="px-3 py-2">
                                            {row.branch}
                                        </td>
                                        {showVariant && (
                                            <td className="px-3 py-2">
                                                {row.variant ?? ''}
                                            </td>
                                        )}
                                        <td
                                            className={cn(
                                                'px-3 py-2 text-right whitespace-nowrap tabular-nums',
                                                row.below_zero &&
                                                    'font-semibold text-destructive',
                                            )}
                                        >
                                            {formatQuantity(
                                                row.quantity,
                                                stock.unit,
                                                stock.per_unit,
                                            )}
                                            {row.below_zero && (
                                                <span className="block text-xs font-normal">
                                                    {t('Below zero')}
                                                </span>
                                            )}
                                        </td>
                                        {showValue && (
                                            <td className="px-3 py-2 text-right whitespace-nowrap tabular-nums">
                                                {row.value_paise === null
                                                    ? ''
                                                    : formatRupees(
                                                          row.value_paise,
                                                      )}
                                            </td>
                                        )}
                                        <td className="px-3 py-2 text-right">
                                            <Link
                                                href={stockLedger.url(
                                                    row.variant_id,
                                                    {
                                                        query: {
                                                            branch: row.branch_id,
                                                        },
                                                    },
                                                )}
                                                aria-label={t(
                                                    'Stock ledger of :item, :what',
                                                    { item: item.name, what },
                                                )}
                                                className="underline underline-offset-4"
                                            >
                                                {t('Stock ledger')}
                                            </Link>
                                        </td>
                                    </tr>
                                );
                            })}
                        </tbody>
                    </table>
                </div>
            )}
        </section>
    );
}

ItemPage.layout = {
    breadcrumbs: [
        {
            title: tk('Items'),
            href: itemsIndex(),
        },
    ],
};

/**
 * What customers on each price list pay for the item (ADR 0030), with a
 * link to set it there.
 */
function ItemPriceLists({
    item,
    lists,
}: {
    item: Item;
    lists: ItemPriceList[];
}) {
    const { t } = useTrans();

    return (
        <section aria-labelledby="price-lists-heading" className="grid gap-3">
            <h2 id="price-lists-heading" className="text-lg font-semibold">
                {t('Price lists')}
            </h2>
            <ul className="grid gap-3">
                {lists.map((list) => (
                    <li
                        key={list.id}
                        className="grid gap-3 rounded-xl border p-4"
                    >
                        <h3 className="font-medium">
                            <Link
                                href={showPriceList.url(list.id, {
                                    query: { item: item.id },
                                })}
                                className="underline underline-offset-4"
                            >
                                {list.name}
                            </Link>
                        </h3>
                        <ul className="grid gap-3">
                            {list.rows.map((row) => (
                                <li
                                    key={`${row.variant_id}-${row.pack_id}`}
                                    className="grid gap-1 border-t pt-3"
                                >
                                    <p className="text-sm font-medium">
                                        {rowLabel(
                                            row,
                                            item.base_unit.symbol,
                                            t,
                                        )}
                                    </p>
                                    <PriceDetails
                                        row={row}
                                        discount={list.discount}
                                    />
                                </li>
                            ))}
                        </ul>
                    </li>
                ))}
            </ul>
        </section>
    );
}

/**
 * An archived item, read-only: what it was, with Restore for someone who
 * may archive it.
 */
function ArchivedItem({
    item,
    canRestore,
    canSeeCost,
}: {
    item: Item;
    canRestore: boolean;
    canSeeCost: boolean;
}) {
    const { t } = useTrans();

    return (
        <>
            <div className="flex flex-wrap items-center justify-between gap-3 rounded-md border bg-muted px-4 py-3">
                <p role="status" className="text-sm font-semibold">
                    {t('This item is archived.')}{' '}
                    <span className="font-normal text-muted-foreground">
                        {t('It can’t be sold or bought until it’s restored.')}
                    </span>
                </p>
                {canRestore && (
                    <ActionButton
                        form={restoreItem.form(item.id)}
                        label={t('Restore this item')}
                        size="default"
                    />
                )}
            </div>

            <section
                aria-labelledby="item-details-heading"
                className="grid gap-3 rounded-xl border p-4"
            >
                <h2
                    id="item-details-heading"
                    className="text-base font-semibold"
                >
                    {t('Item details')}
                </h2>
                <dl className="grid gap-2 text-sm sm:grid-cols-2">
                    <Detail term={t('Goods or service')}>
                        {item.kind === 'goods' ? t('Goods') : t('Service')}
                    </Detail>
                    <Detail term={t('Category')}>{item.category ?? '—'}</Detail>
                    <Detail term={t('Brand')}>{item.brand ?? '—'}</Detail>
                    <Detail term={t('Unit the item is counted in')}>
                        {item.base_unit.name}
                    </Detail>
                    <Detail
                        term={
                            item.kind === 'service'
                                ? t('SAC code')
                                : t('HSN code')
                        }
                    >
                        {item.hsn_code ?? '—'}
                    </Detail>
                    <Detail term={t('Tax rate')}>{item.tax_rate}</Detail>
                    <Detail term={t('Prices include tax')}>
                        {item.prices_include_tax ? t('Yes') : t('No')}
                    </Detail>
                </dl>
            </section>

            <section aria-labelledby="variants-heading" className="grid gap-3">
                <h2 id="variants-heading" className="text-lg font-semibold">
                    {t('Variants, prices and barcodes')}
                </h2>
                <ul className="grid gap-3">
                    {item.variants.map((variant) => (
                        <li
                            key={variant.id}
                            className="grid gap-2 rounded-xl border p-4 text-sm"
                        >
                            <p className="font-medium">
                                {variant.is_default
                                    ? t('Main variant')
                                    : optionText(variant.options)}
                                {variant.sku !== null && (
                                    <span className="ml-2 font-mono text-muted-foreground">
                                        {variant.sku}
                                    </span>
                                )}
                            </p>
                            <dl className="grid gap-1 sm:grid-cols-3">
                                <Detail term={t('Sale price')}>
                                    ₹{variant.sale_price}
                                </Detail>
                                <Detail term={t('MRP')}>
                                    {variant.mrp === ''
                                        ? '—'
                                        : `₹${variant.mrp}`}
                                </Detail>
                                {canSeeCost && (
                                    <Detail term={t('Cost')}>
                                        {variant.cost === undefined ||
                                        variant.cost === ''
                                            ? '—'
                                            : `₹${variant.cost}`}
                                    </Detail>
                                )}
                            </dl>
                        </li>
                    ))}
                </ul>
            </section>

            {item.packs.length > 0 && (
                <section aria-labelledby="packs-heading" className="grid gap-3">
                    <h2 id="packs-heading" className="text-lg font-semibold">
                        {t('Packs')}
                    </h2>
                    <ul className="grid gap-2 text-sm">
                        {item.packs.map((pack) => (
                            <li key={pack.id}>{packSize(item, pack, t)}</li>
                        ))}
                    </ul>
                </section>
            )}
        </>
    );
}

function Detail({
    term,
    children,
}: {
    term: string;
    children: React.ReactNode;
}) {
    return (
        <div className="flex flex-wrap gap-x-2">
            <dt className="text-muted-foreground">{term}</dt>
            <dd>{children}</dd>
        </div>
    );
}

function ItemDetails({
    item,
    pricesIncludeTax,
    categories,
    brands,
    taxRates,
    units,
    hsnLibraryLoaded,
    canManage,
    canManageWholeBusiness,
    canSeeCost,
    hsnLookup,
}: Props) {
    const { t } = useTrans();
    const creating = item === null;
    // Tax fields of an existing item need the whole business.
    const taxLocked = !creating && !canManageWholeBusiness;
    const readOnly = !canManage;
    const [kind, setKind] = useState<'goods' | 'service'>(
        item?.kind ?? 'goods',
    );
    const [taxRateId, setTaxRateId] = useState(item?.tax_rate_id ?? '');
    const [unitId, setUnitId] = useState('');
    const [includesTax, setIncludesTax] = useState(
        item?.prices_include_tax ?? pricesIncludeTax,
    );
    const [hsn, setHsn] = useState(item?.hsn_code ?? '');
    const [hsnTouched, setHsnTouched] = useState(false);

    useEffect(() => {
        if (!hsnTouched || !hsnLibraryLoaded) {
            return;
        }

        const code = hsn.replace(/\s+/g, '');
        const timer = setTimeout(() => {
            if (/^\d{2,8}$/.test(code)) {
                router.reload({ only: ['hsnLookup'], data: { hsn: code } });
            }
        }, 400);

        return () => clearTimeout(timer);
    }, [hsn, hsnTouched, hsnLibraryLoaded]);

    const form = creating ? storeItem.form() : updateItem.form(item.id);

    return (
        <Form
            noValidate
            {...form}
            // A new item opens at the top of its page; a refused one stays
            // where it was, and FormErrors moves to the first error.
            options={{ preserveScroll: creating ? 'errors' : true }}
            className="grid gap-4 rounded-xl border p-4"
        >
            {({ processing, errors }) => (
                <fieldset className="grid gap-4" disabled={readOnly}>
                    <legend className="text-base font-semibold">
                        {t('Item details')}
                    </legend>

                    <FormErrors errors={errors} />

                    <div className="grid gap-3 sm:grid-cols-2">
                        <FormField
                            id="item-name"
                            label={t('Name')}
                            error={errors.name}
                        >
                            <Input
                                id="item-name"
                                name="name"
                                required
                                maxLength={120}
                                defaultValue={item?.name}
                            />
                        </FormField>

                        <FormField
                            id="item-kind"
                            label={t('Goods or service')}
                            error={errors.kind}
                        >
                            {creating ? (
                                <select
                                    id="item-kind"
                                    name="kind"
                                    className={selectClass}
                                    value={kind}
                                    onChange={(event) =>
                                        setKind(
                                            event.target.value as
                                                'goods' | 'service',
                                        )
                                    }
                                >
                                    <option value="goods">{t('Goods')}</option>
                                    <option value="service">
                                        {t('Service')}
                                    </option>
                                </select>
                            ) : (
                                <p id="item-kind" className="text-sm">
                                    {kind === 'goods'
                                        ? t('Goods')
                                        : t('Service')}
                                </p>
                            )}
                        </FormField>

                        <FormField
                            id="item-category"
                            label={t('Category')}
                            error={errors.category_id}
                        >
                            <select
                                id="item-category"
                                name="category_id"
                                className={selectClass}
                                defaultValue={item?.category_id ?? ''}
                            >
                                <option value="">{t('No category')}</option>
                                {categories.map((category) => (
                                    <option
                                        key={category.id}
                                        value={category.id}
                                    >
                                        {category.name}
                                    </option>
                                ))}
                            </select>
                        </FormField>

                        <FormField
                            id="item-brand"
                            label={t('Brand')}
                            error={errors.brand_id}
                        >
                            <select
                                id="item-brand"
                                name="brand_id"
                                className={selectClass}
                                defaultValue={item?.brand_id ?? ''}
                            >
                                <option value="">{t('No brand')}</option>
                                {brands.map((brand) => (
                                    <option key={brand.id} value={brand.id}>
                                        {brand.name}
                                    </option>
                                ))}
                            </select>
                        </FormField>

                        <FormField
                            id="item-unit"
                            label={t('Unit the item is counted in')}
                            error={errors.base_unit_id}
                        >
                            {creating ? (
                                <select
                                    id="item-unit"
                                    name="base_unit_id"
                                    required
                                    className={selectClass}
                                    value={unitId}
                                    onChange={(event) =>
                                        setUnitId(event.target.value)
                                    }
                                >
                                    <option value="" disabled>
                                        {t('Choose the unit')}
                                    </option>
                                    {units.map((unit) => (
                                        <option key={unit.id} value={unit.id}>
                                            {unit.name} ({unit.symbol})
                                        </option>
                                    ))}
                                </select>
                            ) : (
                                <p id="item-unit" className="text-sm">
                                    {item.base_unit.name} (
                                    {item.base_unit.symbol})
                                </p>
                            )}
                        </FormField>
                    </div>

                    <fieldset className="grid gap-3 rounded-lg border p-3">
                        <legend className="px-1 text-sm font-semibold">
                            {t('Tax')}
                        </legend>
                        {taxLocked && (
                            <p className="text-sm text-muted-foreground">
                                {t(
                                    'Changing the tax of an existing item needs “Add and change items, variants and barcodes” for the whole business.',
                                )}
                            </p>
                        )}
                        <div className="grid gap-3 sm:grid-cols-2">
                            <FormField
                                id="item-hsn"
                                label={
                                    kind === 'service'
                                        ? t('SAC code')
                                        : t('HSN code')
                                }
                                error={errors.hsn_code}
                            >
                                <Input
                                    id="item-hsn"
                                    name="hsn_code"
                                    inputMode="numeric"
                                    maxLength={8}
                                    readOnly={taxLocked}
                                    value={hsn}
                                    onChange={(event) => {
                                        setHsnTouched(true);
                                        setHsn(event.target.value);
                                    }}
                                    aria-describedby="item-hsn-help"
                                />
                                <p
                                    id="item-hsn-help"
                                    className="text-xs text-muted-foreground"
                                >
                                    {hsnLibraryLoaded
                                        ? t('4, 6 or 8 digits.')
                                        : t(
                                              'The HSN library hasn’t been loaded yet, so leave this blank for now.',
                                          )}
                                </p>
                            </FormField>

                            <FormField
                                id="item-tax-rate"
                                label={t('Tax rate')}
                                error={errors.tax_rate_id}
                            >
                                {taxLocked && (
                                    <input
                                        type="hidden"
                                        name="tax_rate_id"
                                        value={taxRateId}
                                    />
                                )}
                                <select
                                    id="item-tax-rate"
                                    name={taxLocked ? undefined : 'tax_rate_id'}
                                    data-field="tax_rate_id"
                                    required
                                    disabled={taxLocked}
                                    className={selectClass}
                                    value={taxRateId}
                                    onChange={(event) =>
                                        setTaxRateId(event.target.value)
                                    }
                                >
                                    <option value="" disabled>
                                        {t('Choose the tax rate')}
                                    </option>
                                    {taxRates.map((rate) => (
                                        <option key={rate.id} value={rate.id}>
                                            {rateOption(
                                                rate.name,
                                                rate.rate_today,
                                            )}
                                        </option>
                                    ))}
                                </select>
                            </FormField>
                        </div>

                        <HsnPanel
                            item={item}
                            lookup={hsnTouched ? (hsnLookup ?? null) : null}
                            canUse={!taxLocked && !readOnly}
                            onUseRate={setTaxRateId}
                        />

                        <input
                            type="hidden"
                            name="prices_include_tax"
                            value={includesTax ? '1' : '0'}
                        />
                        <div className="flex items-center gap-2 text-sm">
                            <input
                                id="item-prices-include-tax"
                                type="checkbox"
                                data-field="prices_include_tax"
                                checked={includesTax}
                                disabled={taxLocked}
                                onChange={(event) =>
                                    setIncludesTax(event.target.checked)
                                }
                            />
                            <Label htmlFor="item-prices-include-tax">
                                {t('Prices include tax')}
                            </Label>
                        </div>
                        <InputError
                            id="item-prices-include-tax-error"
                            message={errors.prices_include_tax}
                        />
                    </fieldset>

                    {creating && (
                        <fieldset className="grid gap-3 rounded-lg border p-3">
                            <legend className="px-1 text-sm font-semibold">
                                {t('Price and barcode')}
                            </legend>
                            <PriceFields
                                idPrefix="new-item"
                                unit={
                                    units.find((unit) => unit.id === unitId)
                                        ?.per_symbol
                                }
                                canSeeCost={canSeeCost}
                                errors={errors}
                            />
                            <div className="grid gap-3 sm:grid-cols-2">
                                <FormField
                                    id="new-item-sku"
                                    label={t('SKU (optional)')}
                                    error={errors.sku}
                                >
                                    <Input
                                        id="new-item-sku"
                                        name="sku"
                                        maxLength={40}
                                    />
                                </FormField>
                                <FormField
                                    id="new-item-barcode"
                                    label={t('Barcode (optional)')}
                                    error={errors.barcode}
                                >
                                    <Input
                                        id="new-item-barcode"
                                        name="barcode"
                                        maxLength={40}
                                        inputMode="numeric"
                                    />
                                </FormField>
                            </div>
                        </fieldset>
                    )}

                    {!readOnly && (
                        <div>
                            <Button type="submit" disabled={processing}>
                                {creating ? t('Add item') : t('Save')}
                            </Button>
                        </div>
                    )}
                </fieldset>
            )}
        </Form>
    );
}

/**
 * The code as saved, and what the library says about the code being typed.
 * A suggested rate is shown with its source and date; it is applied only
 * by "Use this rate" (ADR 0028 §4).
 */
function HsnPanel({
    item,
    lookup,
    canUse,
    onUseRate,
}: {
    item: Item | null;
    lookup: HsnLookup;
    canUse: boolean;
    onUseRate: (id: string) => void;
}) {
    const { t, locale } = useTrans();
    const saved = item?.hsn ?? null;

    return (
        <div className="grid gap-2 text-sm" aria-live="polite">
            {lookup === null && saved !== null && (
                <p>
                    <span className="font-mono">{saved.code}</span> ·{' '}
                    {saved.description}
                    {saved.retired && (
                        <Badge variant="destructive" className="ml-2">
                            {t('Code retired')}
                        </Badge>
                    )}
                </p>
            )}
            {lookup !== null && (
                <>
                    {lookup.code !== null ? (
                        <p>
                            <span className="font-mono">
                                {lookup.code.code}
                            </span>{' '}
                            · {lookup.code.description}
                            {lookup.code.retired && (
                                <Badge variant="destructive" className="ml-2">
                                    {t('Code retired')}
                                </Badge>
                            )}
                        </p>
                    ) : (
                        lookup.query.length >= 4 && (
                            <p className="text-muted-foreground">
                                {t('This code isn’t in the code library.')}
                            </p>
                        )
                    )}
                    {lookup.under.length > 0 && (
                        <details>
                            <summary className="cursor-pointer">
                                {t('Codes under :code', { code: lookup.query })}
                            </summary>
                            <ul className="mt-2 grid gap-1">
                                {lookup.under.map((row) => (
                                    <li key={row.code}>
                                        <span className="font-mono">
                                            {row.code}
                                        </span>{' '}
                                        · {row.description}
                                    </li>
                                ))}
                            </ul>
                        </details>
                    )}
                    {lookup.suggestion !== null && (
                        <div className="grid gap-2 rounded-md bg-muted p-3">
                            <p>
                                {t(
                                    'Suggested rate for :code: :rate%, from :source, in force from :date.',
                                    {
                                        code: lookup.suggestion.code,
                                        rate: lookup.suggestion.rate,
                                        source: lookup.suggestion.source,
                                        date: formatCalendarDate(
                                            lookup.suggestion.effective_from,
                                            locale,
                                        ),
                                    },
                                )}{' '}
                                {t(
                                    'Check it against your own advice before you use it.',
                                )}
                            </p>
                            {lookup.suggestion.tax_rate === null ? (
                                <p className="text-muted-foreground">
                                    {t(
                                        'None of your tax rates is :rate% today.',
                                        {
                                            rate: lookup.suggestion.rate,
                                        },
                                    )}
                                </p>
                            ) : (
                                canUse && (
                                    <div>
                                        <Button
                                            type="button"
                                            size="sm"
                                            variant="secondary"
                                            onClick={() =>
                                                onUseRate(
                                                    lookup.suggestion?.tax_rate
                                                        ?.id ?? '',
                                                )
                                            }
                                        >
                                            {t('Use this rate')}
                                            <span className="sr-only">
                                                {' '}
                                                (
                                                {
                                                    lookup.suggestion.tax_rate
                                                        .name
                                                }
                                                )
                                            </span>
                                        </Button>
                                    </div>
                                )
                            )}
                        </div>
                    )}
                </>
            )}
        </div>
    );
}

function PriceFields({
    idPrefix,
    unit,
    variant,
    canSeeCost,
    locked = false,
    errors,
}: {
    idPrefix: string;
    /** The base unit after "per", once known: "Cost per kg". */
    unit?: string;
    variant?: Variant;
    canSeeCost: boolean;
    locked?: boolean;
    errors: Partial<Record<string, string>>;
}) {
    const { t } = useTrans();

    return (
        <div className="grid gap-3 sm:grid-cols-3">
            <FormField
                id={`${idPrefix}-sale`}
                label={t('Sale price (₹)')}
                error={errors.sale_price}
            >
                <Input
                    id={`${idPrefix}-sale`}
                    name="sale_price"
                    required
                    inputMode="decimal"
                    maxLength={20}
                    readOnly={locked}
                    defaultValue={variant?.sale_price}
                />
            </FormField>
            <FormField
                id={`${idPrefix}-mrp`}
                label={t('MRP (₹, optional)')}
                error={errors.mrp}
            >
                <Input
                    id={`${idPrefix}-mrp`}
                    name="mrp"
                    inputMode="decimal"
                    maxLength={20}
                    readOnly={locked}
                    defaultValue={variant?.mrp}
                />
            </FormField>
            {canSeeCost && (
                <FormField
                    id={`${idPrefix}-cost`}
                    label={
                        unit === undefined
                            ? t('Cost (₹, optional)')
                            : t('Cost per :unit (₹, optional)', { unit })
                    }
                    error={errors.cost}
                >
                    <Input
                        id={`${idPrefix}-cost`}
                        name="cost"
                        inputMode="decimal"
                        maxLength={20}
                        readOnly={locked}
                        defaultValue={variant?.cost}
                    />
                </FormField>
            )}
        </div>
    );
}

/**
 * Up to three option rows, sent as field[0][name], field[0][value], … An
 * error for the field or one of its rows shows under the rows.
 */
function OptionFields({
    idPrefix,
    variant,
    field = 'options',
    legend,
    errors,
}: {
    idPrefix: string;
    variant?: Variant;
    field?: 'options' | 'main_options';
    legend: string;
    errors: Partial<Record<string, string>>;
}) {
    const { t } = useTrans();
    const existing = Object.entries(variant?.options ?? {});
    const error = Object.entries(errors).find(
        ([key]) => key === field || key.startsWith(`${field}.`),
    )?.[1];
    const errorId = `${idPrefix}-option-0-name-error`;

    return (
        <fieldset className="grid gap-2">
            <legend className="text-sm font-medium">{legend}</legend>
            {[0, 1, 2].map((row) => (
                <div key={row} className="grid gap-2 sm:grid-cols-2">
                    <Input
                        name={`${field}[${row}][name]`}
                        maxLength={30}
                        aria-label={t('Option :number name', {
                            number: row + 1,
                        })}
                        placeholder={row === 0 ? t('Size') : undefined}
                        defaultValue={existing[row]?.[0]}
                        id={`${idPrefix}-option-${row}-name`}
                    />
                    <Input
                        name={`${field}[${row}][value]`}
                        maxLength={30}
                        aria-label={t('Option :number value', {
                            number: row + 1,
                        })}
                        placeholder={row === 0 ? 'M' : undefined}
                        defaultValue={existing[row]?.[1]}
                        id={`${idPrefix}-option-${row}-value`}
                    />
                </div>
            ))}
            <InputError id={errorId} message={error} />
        </fieldset>
    );
}

function Variants({
    item,
    canManage,
    canManageWholeBusiness,
    canSeeCost,
}: {
    item: Item;
    canManage: boolean;
    canManageWholeBusiness: boolean;
    canSeeCost: boolean;
}) {
    const { t } = useTrans();

    return (
        <section aria-labelledby="variants-heading" className="grid gap-4">
            <h2 id="variants-heading" className="text-lg font-semibold">
                {t('Variants, prices and barcodes')}
            </h2>
            {!canManageWholeBusiness && canManage && (
                <p className="text-sm text-muted-foreground">
                    {t(
                        'Changing a price needs “Add and change items, variants and barcodes” for the whole business.',
                    )}
                </p>
            )}
            <ul className="grid gap-3">
                {item.variants.map((variant) => (
                    <VariantCard
                        key={variant.id}
                        item={item}
                        variant={variant}
                        canManage={canManage}
                        canManageWholeBusiness={canManageWholeBusiness}
                        canSeeCost={canSeeCost}
                    />
                ))}
            </ul>
            {canManage && (
                <Form
                    noValidate
                    {...storeVariant.form(item.id)}
                    options={{ preserveScroll: true }}
                    resetOnSuccess
                    className="grid gap-3 rounded-xl border p-4"
                >
                    {({ processing, errors }) => (
                        <fieldset className="grid gap-3">
                            <legend className="text-base font-semibold">
                                {t('Add a variant')}
                            </legend>
                            <FormErrors errors={errors} />
                            {item.main_needs_options && (
                                <div className="grid gap-2 rounded-lg bg-muted p-3">
                                    <p className="text-sm">
                                        {t(
                                            'This is the item’s first extra variant, so the main variant needs options too, to tell the two apart.',
                                        )}
                                    </p>
                                    <OptionFields
                                        idPrefix="main-variant"
                                        field="main_options"
                                        legend={t(
                                            'The main variant’s options, such as Size: M',
                                        )}
                                        errors={errors}
                                    />
                                </div>
                            )}
                            <OptionFields
                                idPrefix="new-variant"
                                legend={
                                    item.main_needs_options
                                        ? t(
                                              'The new variant’s options, such as Size: L',
                                          )
                                        : t(
                                              'Options, such as Size: M or Colour: Red',
                                          )
                                }
                                errors={errors}
                            />
                            <PriceFields
                                idPrefix="new-variant"
                                unit={item.base_unit.per_symbol}
                                canSeeCost={canSeeCost}
                                errors={errors}
                            />
                            <FormField
                                id="new-variant-sku"
                                label={t('SKU (optional)')}
                                error={errors.sku}
                            >
                                <Input
                                    id="new-variant-sku"
                                    name="sku"
                                    maxLength={40}
                                />
                            </FormField>
                            <div>
                                <Button type="submit" disabled={processing}>
                                    {t('Add variant')}
                                </Button>
                            </div>
                        </fieldset>
                    )}
                </Form>
            )}
            {item.archived_variants.length > 0 && (
                <div className="grid gap-2">
                    <h3 className="text-sm font-semibold">
                        {t('Archived variants')}
                    </h3>
                    <ul className="grid gap-2">
                        {item.archived_variants.map((variant) => (
                            <li
                                key={variant.id}
                                className="flex flex-wrap items-center gap-3 text-sm"
                            >
                                <span id={`archived-variant-${variant.id}`}>
                                    {optionText(variant.options)}
                                    {variant.sku !== null && (
                                        <span className="ml-2 font-mono text-muted-foreground">
                                            {variant.sku}
                                        </span>
                                    )}
                                </span>
                                {canManageWholeBusiness && (
                                    <ActionButton
                                        form={restoreVariant.form(variant.id)}
                                        label={t('Restore')}
                                        describedBy={`archived-variant-${variant.id}`}
                                    />
                                )}
                            </li>
                        ))}
                    </ul>
                </div>
            )}
        </section>
    );
}

function VariantCard({
    item,
    variant,
    canManage,
    canManageWholeBusiness,
    canSeeCost,
}: {
    item: Item;
    variant: Variant;
    canManage: boolean;
    canManageWholeBusiness: boolean;
    canSeeCost: boolean;
}) {
    const { t } = useTrans();
    const label = variant.is_default
        ? t('Main variant')
        : optionText(variant.options);
    const nameId = `variant-${variant.id}-name`;

    return (
        <li className="grid gap-3 rounded-xl border p-4">
            <div className="flex flex-wrap items-center gap-2">
                <span id={nameId} className="font-medium">
                    {label}
                    {variant.is_default &&
                        Object.keys(variant.options).length > 0 &&
                        ` · ${optionText(variant.options)}`}
                </span>
                {variant.sku !== null && (
                    <span className="font-mono text-sm text-muted-foreground">
                        {variant.sku}
                    </span>
                )}
            </div>

            {canManage && (
                <Form
                    noValidate
                    {...updateVariant.form(variant.id)}
                    options={{ preserveScroll: true }}
                    className="grid gap-3"
                >
                    {({ processing, errors }) => (
                        <>
                            <FormErrors errors={errors} />
                            {(!variant.is_default ||
                                Object.keys(variant.options).length > 0) && (
                                <OptionFields
                                    idPrefix={`variant-${variant.id}`}
                                    variant={variant}
                                    legend={t(
                                        'Options, such as Size: M or Colour: Red',
                                    )}
                                    errors={errors}
                                />
                            )}
                            <PriceFields
                                idPrefix={`variant-${variant.id}`}
                                unit={item.base_unit.per_symbol}
                                variant={variant}
                                canSeeCost={canSeeCost}
                                locked={!canManageWholeBusiness}
                                errors={errors}
                            />
                            <FormField
                                id={`variant-${variant.id}-sku`}
                                label={t('SKU (optional)')}
                                error={errors.sku}
                            >
                                <Input
                                    id={`variant-${variant.id}-sku`}
                                    name="sku"
                                    maxLength={40}
                                    defaultValue={variant.sku ?? ''}
                                />
                            </FormField>
                            <div>
                                <Button
                                    type="submit"
                                    size="sm"
                                    disabled={processing}
                                    aria-describedby={nameId}
                                >
                                    {t('Save')}
                                </Button>
                            </div>
                        </>
                    )}
                </Form>
            )}

            <div className="grid gap-2">
                <h3 className="text-sm font-semibold">{t('Barcodes')}</h3>
                {variant.barcodes.length === 0 ? (
                    <p className="text-sm text-muted-foreground">
                        {t('No barcodes yet.')}
                    </p>
                ) : (
                    <ul className="grid gap-2">
                        {variant.barcodes.map((barcode) => (
                            <li
                                key={barcode.id}
                                className="flex flex-wrap items-center gap-3 text-sm"
                            >
                                <span
                                    id={`barcode-${barcode.id}`}
                                    className="font-mono"
                                >
                                    {barcode.barcode}
                                </span>
                                {barcode.pack_id !== null && (
                                    <Badge variant="outline">
                                        {packLabel(item, barcode.pack_id, t)}
                                    </Badge>
                                )}
                                {canManage && (
                                    <ConfirmAction
                                        form={archiveBarcode.form(barcode.id)}
                                        label={t('Archive')}
                                        describedBy={`barcode-${barcode.id}`}
                                        title={t('Archive barcode :barcode?', {
                                            barcode: barcode.barcode,
                                        })}
                                        description={t(
                                            'It stops finding this item, and another item may then use it.',
                                        )}
                                        confirmLabel={t('Archive the barcode')}
                                    />
                                )}
                            </li>
                        ))}
                    </ul>
                )}
                {canManage && (
                    <Form
                        noValidate
                        {...storeBarcode.form(variant.id)}
                        options={{ preserveScroll: true }}
                        resetOnSuccess
                        className="grid gap-3"
                    >
                        {({ processing, errors }) => (
                            <>
                                <FormErrors errors={errors} />
                                <div className="flex flex-wrap items-end gap-3">
                                    <FormField
                                        id={`variant-${variant.id}-barcode`}
                                        label={t('Add a barcode')}
                                        error={errors.barcode}
                                    >
                                        <Input
                                            id={`variant-${variant.id}-barcode`}
                                            name="barcode"
                                            required
                                            maxLength={40}
                                            inputMode="numeric"
                                        />
                                    </FormField>
                                    {item.packs.length > 0 && (
                                        <FormField
                                            id={`variant-${variant.id}-barcode-pack`}
                                            label={t('For')}
                                            error={errors.pack_id}
                                        >
                                            <select
                                                id={`variant-${variant.id}-barcode-pack`}
                                                name="pack_id"
                                                className={selectClass}
                                                defaultValue=""
                                            >
                                                <option value="">
                                                    {t(
                                                        ':unit, the item’s own unit',
                                                        {
                                                            unit: item.base_unit
                                                                .name,
                                                        },
                                                    )}
                                                </option>
                                                {item.packs.map((pack) => (
                                                    <option
                                                        key={pack.id}
                                                        value={pack.id}
                                                    >
                                                        {packLabel(
                                                            item,
                                                            pack.id,
                                                            t,
                                                        )}
                                                    </option>
                                                ))}
                                            </select>
                                        </FormField>
                                    )}
                                    <Button
                                        type="submit"
                                        size="sm"
                                        disabled={processing}
                                        aria-describedby={nameId}
                                    >
                                        {t('Add barcode')}
                                    </Button>
                                </div>
                            </>
                        )}
                    </Form>
                )}
            </div>

            {canManageWholeBusiness && !variant.is_default && (
                <div>
                    <ConfirmAction
                        form={archiveVariant.form(variant.id)}
                        label={t('Archive variant')}
                        describedBy={nameId}
                        title={t('Archive the variant “:name”?', {
                            name: label,
                        })}
                        description={t(
                            'Its barcodes are archived with it; restoring brings back those no other item has taken.',
                        )}
                        confirmLabel={t('Archive the variant')}
                    />
                </div>
            )}
        </li>
    );
}

/** "1 bag = 25 kg", in the reader's language: symbols after numbers. */
function packSize(
    item: Item,
    pack: { symbol: string; factor: string },
    t: ReturnType<typeof useTrans>['t'],
): string {
    return t('1 :pack = :factor :unit', {
        pack: pack.symbol,
        factor: pack.factor,
        unit: item.base_unit.symbol,
    });
}

/** "Box of 10 pcs", in the reader's language. */
function packLabel(
    item: Item,
    packId: string,
    t: ReturnType<typeof useTrans>['t'],
): string {
    const pack = item.packs.find((candidate) => candidate.id === packId);

    return pack === undefined
        ? '?'
        : t(':pack of :factor :unit', {
              pack: pack.unit,
              factor: pack.factor,
              unit: item.base_unit.symbol,
          });
}

function Packs({
    item,
    units,
    canManage,
    canManageWholeBusiness,
}: {
    item: Item;
    units: Unit[];
    canManage: boolean;
    canManageWholeBusiness: boolean;
}) {
    const { t } = useTrans();
    const purposes: Record<Pack['purpose'], string> = {
        sale: t('For selling'),
        purchase: t('For buying'),
        both: t('For selling and buying'),
    };
    // A counted item packs in count units (box, dozen). A measured item
    // packs in count units too (bag, tin) or its own kind of measure (g for
    // kg), never another kind: the server refuses the rest too.
    const packUnits = units.filter(
        (unit) =>
            unit.id !== item.base_unit.id &&
            (unit.kind === 'count' || unit.kind === item.base_unit.kind),
    );

    return (
        <section aria-labelledby="packs-heading" className="grid gap-4">
            <h2 id="packs-heading" className="text-lg font-semibold">
                {t('Packs')}
            </h2>
            <p className="text-sm text-muted-foreground">
                {t(
                    'A box, carton or other pack, and how many :unit it holds. Between units with a fixed conversion, such as kg and g, the conversion decides.',
                    { unit: item.base_unit.plural.toLocaleLowerCase() },
                )}
            </p>
            {item.packs.length === 0 ? (
                <p className="text-sm text-muted-foreground">
                    {t('No packs yet.')}
                </p>
            ) : (
                <ul className="grid gap-3">
                    {item.packs.map((pack) => {
                        const nameId = `pack-${pack.id}`;

                        return (
                            <li
                                key={pack.id}
                                className="grid gap-3 rounded-xl border p-4"
                            >
                                <p id={nameId} className="font-medium">
                                    {packSize(item, pack, t)}
                                    <span className="ml-2 text-sm text-muted-foreground">
                                        {purposes[pack.purpose]}
                                    </span>
                                </p>
                                {canManageWholeBusiness ? (
                                    <div className="flex flex-wrap items-end gap-3">
                                        <Form
                                            noValidate
                                            {...updatePack.form(pack.id)}
                                            options={{ preserveScroll: true }}
                                            className="grid gap-3"
                                        >
                                            {({ processing, errors }) => (
                                                <>
                                                    <FormErrors
                                                        errors={errors}
                                                    />
                                                    <div className="flex flex-wrap items-end gap-3">
                                                        <FormField
                                                            id={`pack-${pack.id}-price`}
                                                            label={t(
                                                                'Pack price (₹, optional)',
                                                            )}
                                                            error={errors.price}
                                                        >
                                                            <Input
                                                                id={`pack-${pack.id}-price`}
                                                                name="price"
                                                                inputMode="decimal"
                                                                maxLength={20}
                                                                defaultValue={
                                                                    pack.price
                                                                }
                                                            />
                                                        </FormField>
                                                        <Button
                                                            type="submit"
                                                            size="sm"
                                                            disabled={
                                                                processing
                                                            }
                                                            aria-describedby={
                                                                nameId
                                                            }
                                                        >
                                                            {t('Save')}
                                                        </Button>
                                                    </div>
                                                </>
                                            )}
                                        </Form>
                                        <ConfirmAction
                                            form={archivePack.form(pack.id)}
                                            label={t('Archive')}
                                            describedBy={nameId}
                                            title={t('Archive this pack?')}
                                            description={t(
                                                'Barcodes for this pack are archived with it; restoring brings back those no other item has taken.',
                                            )}
                                            confirmLabel={t('Archive the pack')}
                                        />
                                    </div>
                                ) : (
                                    pack.price !== '' && (
                                        <p className="text-sm">
                                            {t('Pack price')}: ₹{pack.price}
                                        </p>
                                    )
                                )}
                            </li>
                        );
                    })}
                </ul>
            )}
            {canManage && (
                <Form
                    noValidate
                    {...storePack.form(item.id)}
                    options={{ preserveScroll: true }}
                    resetOnSuccess
                    className="grid gap-3 rounded-xl border p-4"
                >
                    {({ processing, errors }) => (
                        <fieldset className="grid gap-3">
                            <legend className="text-base font-semibold">
                                {t('Add a pack')}
                            </legend>
                            <FormErrors errors={errors} />
                            <div className="grid gap-3 sm:grid-cols-2">
                                <FormField
                                    id="new-pack-unit"
                                    label={t('Pack unit')}
                                    error={errors.unit_id}
                                >
                                    <select
                                        id="new-pack-unit"
                                        name="unit_id"
                                        required
                                        className={selectClass}
                                        defaultValue=""
                                    >
                                        <option value="" disabled>
                                            {t('Choose the unit')}
                                        </option>
                                        {packUnits.map((unit) => (
                                            <option
                                                key={unit.id}
                                                value={unit.id}
                                            >
                                                {unit.name} ({unit.symbol})
                                            </option>
                                        ))}
                                    </select>
                                </FormField>
                                <FormField
                                    id="new-pack-factor"
                                    label={t(':unit in one pack', {
                                        unit: item.base_unit.plural,
                                    })}
                                    error={errors.factor}
                                >
                                    <Input
                                        id="new-pack-factor"
                                        name="factor"
                                        required
                                        inputMode="decimal"
                                        maxLength={20}
                                    />
                                </FormField>
                                <FormField
                                    id="new-pack-purpose"
                                    label={t('Used for')}
                                    error={errors.purpose}
                                >
                                    <select
                                        id="new-pack-purpose"
                                        name="purpose"
                                        className={selectClass}
                                        defaultValue="both"
                                    >
                                        {(
                                            Object.keys(
                                                purposes,
                                            ) as Pack['purpose'][]
                                        ).map((purpose) => (
                                            <option
                                                key={purpose}
                                                value={purpose}
                                            >
                                                {purposes[purpose]}
                                            </option>
                                        ))}
                                    </select>
                                </FormField>
                                <FormField
                                    id="new-pack-price"
                                    label={t('Pack price (₹, optional)')}
                                    error={errors.price}
                                >
                                    <Input
                                        id="new-pack-price"
                                        name="price"
                                        inputMode="decimal"
                                        maxLength={20}
                                    />
                                </FormField>
                            </div>
                            <div>
                                <Button type="submit" disabled={processing}>
                                    {t('Add pack')}
                                </Button>
                            </div>
                        </fieldset>
                    )}
                </Form>
            )}
            {item.archived_packs.length > 0 && (
                <div className="grid gap-2">
                    <h3 className="text-sm font-semibold">
                        {t('Archived packs')}
                    </h3>
                    <ul className="grid gap-2">
                        {item.archived_packs.map((pack) => (
                            <li
                                key={pack.id}
                                className="flex flex-wrap items-center gap-3 text-sm"
                            >
                                <span id={`archived-pack-${pack.id}`}>
                                    {packSize(item, pack, t)}
                                </span>
                                {canManageWholeBusiness && (
                                    <ActionButton
                                        form={restorePack.form(pack.id)}
                                        label={t('Restore')}
                                        describedBy={`archived-pack-${pack.id}`}
                                    />
                                )}
                            </li>
                        ))}
                    </ul>
                </div>
            )}
        </section>
    );
}
