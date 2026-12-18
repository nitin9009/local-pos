import { EmptyState } from '@local-pos/ui';
import { Form, Head, Link, setLayoutProps } from '@inertiajs/react';
import { Package } from 'lucide-react';
import { ActionButton, ConfirmAction } from '@/components/confirm-action';
import FormErrors from '@/components/form-errors';
import FormField from '@/components/form-field';
import Heading from '@/components/heading';
import PriceDetails from '@/components/price-details';
import PriceListFields from '@/components/price-list-fields';
import SaveWarnings from '@/components/save-warnings';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { tk, useTrans } from '@/lib/i18n';
import type { PriceRow } from '@/lib/price-lists';
import { rowLabel, rupees } from '@/lib/price-lists';
import { edit as editItem } from '@/routes/items';
import { archive, index, restore, show, update } from '@/routes/price-lists';
import {
    remove as removeGroup,
    store as storeGroup,
} from '@/routes/price-lists/groups';
import { update as updatePrices } from '@/routes/price-lists/prices';

type List = {
    id: string;
    name: string;
    /** "10", or '' for none. */
    discount: string;
    round_to_rupee: boolean;
    archived: boolean;
    groups: { id: string; name: string; archived: boolean }[];
};

type PricedItem = {
    id: string;
    name: string;
    unit: string;
    prices_include_tax: boolean;
    rows: PriceRow[];
};

/** A price just saved that is above the MRP, or below cost (flash). */
type PriceWarning = Pick<PriceRow, 'is_default' | 'options' | 'pack'> & {
    item: string;
    unit: string;
    price_paise: number;
    above_mrp: boolean;
};

type Props = {
    list: List;
    /** In use, not on this list: with the list each would leave. */
    otherGroups: { id: string; name: string; list: string | null }[];
    items: PricedItem[];
    next: string | null;
    filters: {
        q: string;
        fixed: boolean;
        item: string | null;
        after: string | null;
    };
    nameMax: number;
    canManage: boolean;
};

const selectClass =
    'h-9 w-full rounded-md border border-input bg-background px-3 text-sm focus-visible:ring-[3px] focus-visible:ring-ring/50 focus-visible:outline-none';

/**
 * One price list (ADR 0030): its percentage and rounding, the customer
 * groups on it, and every item's price on it, with and without tax. A
 * fixed price overrides the percentage; taking it out brings the
 * percentage back. Changing anything needs a role for the whole business.
 */
export default function PriceListPage({
    list,
    otherGroups,
    items,
    next,
    filters,
    nameMax,
    canManage,
}: Props) {
    const { t } = useTrans();
    const canChange = canManage && !list.archived;

    setLayoutProps({
        breadcrumbs: [
            { title: tk('Price lists'), href: index() },
            { title: list.name, href: show(list.id) },
        ],
    });

    return (
        <>
            <Head title={list.name} />
            <div className="flex flex-1 flex-col gap-8 p-4 md:p-6">
                <div className="flex flex-wrap items-start justify-between gap-4">
                    <Heading
                        title={list.name}
                        description={t(
                            'What customers in the groups on this list pay.',
                        )}
                    />
                    <Link
                        href={index.url()}
                        className="text-sm underline-offset-4 hover:underline"
                    >
                        {t('All price lists')}
                    </Link>
                </div>

                {list.archived && (
                    <div className="flex flex-wrap items-center justify-between gap-3 rounded-md border bg-muted px-4 py-3">
                        <p role="status" className="text-sm font-semibold">
                            {t('This price list is archived.')}{' '}
                            <span className="font-normal text-muted-foreground">
                                {t('No customer group can use it.')}
                            </span>
                        </p>
                        {canManage && (
                            <ActionButton
                                form={restore.form(list.id)}
                                label={t('Restore this price list')}
                                size="default"
                            />
                        )}
                    </div>
                )}

                <SaveWarnings<PriceWarning>
                    from="priceWarnings"
                    title={t('Saved. Please check these prices:')}
                >
                    {(row) => (
                        <>
                            {row.item}: {rowLabel(row, row.unit, t)},{' '}
                            {rupees(row.price_paise)} ·{' '}
                            {row.above_mrp
                                ? t('Above the MRP')
                                : t('Below cost')}
                        </>
                    )}
                </SaveWarnings>

                <Terms list={list} nameMax={nameMax} canChange={canChange} />
                <Groups
                    list={list}
                    otherGroups={otherGroups}
                    canChange={canChange}
                />
                <Prices
                    list={list}
                    items={items}
                    next={next}
                    filters={filters}
                    canChange={canChange}
                />

                {canChange && (
                    <div>
                        <ConfirmAction
                            form={archive.form(list.id)}
                            size="default"
                            label={t('Archive this price list')}
                            title={t('Archive “:name”?', { name: list.name })}
                            description={t(
                                'Its prices are kept, and come back if you restore it.',
                            )}
                            confirmLabel={t('Archive the price list')}
                        />
                    </div>
                )}
            </div>
        </>
    );
}

function Terms({
    list,
    nameMax,
    canChange,
}: {
    list: List;
    nameMax: number;
    canChange: boolean;
}) {
    const { t } = useTrans();

    if (!canChange) {
        return (
            <section
                aria-labelledby="terms-heading"
                className="grid gap-2 rounded-xl border p-4 text-sm"
            >
                <h2 id="terms-heading" className="text-base font-semibold">
                    {t('How this list sets prices')}
                </h2>
                <p>
                    {list.discount === ''
                        ? t(
                              'Items without a fixed price are at the normal price.',
                          )
                        : t(
                              ':percent% off the normal price, except items with a fixed price.',
                              { percent: list.discount },
                          )}{' '}
                    {list.round_to_rupee &&
                        t('Worked-out prices are rounded to the nearest ₹1.')}
                </p>
            </section>
        );
    }

    return (
        <Form
            noValidate
            {...update.form(list.id)}
            options={{ preserveScroll: true }}
            className="rounded-xl border p-4"
        >
            {({ processing, errors }) => (
                <fieldset className="grid gap-3">
                    <legend className="text-base font-semibold">
                        {t('How this list sets prices')}
                    </legend>
                    <FormErrors errors={errors} />
                    <p className="text-sm text-muted-foreground">
                        {t(
                            'The percentage comes off every item’s normal price, except where you fix a price below. Rounding never changes a fixed price.',
                        )}
                    </p>
                    <PriceListFields
                        idPrefix="list"
                        list={list}
                        nameMax={nameMax}
                        errors={errors}
                    />
                    <div>
                        <Button type="submit" disabled={processing}>
                            {t('Save')}
                        </Button>
                    </div>
                </fieldset>
            )}
        </Form>
    );
}

function Groups({
    list,
    otherGroups,
    canChange,
}: {
    list: List;
    otherGroups: Props['otherGroups'];
    canChange: boolean;
}) {
    const { t } = useTrans();

    return (
        <section aria-labelledby="groups-heading" className="grid gap-3">
            <h2 id="groups-heading" className="text-lg font-semibold">
                {t('Customer groups on this list')}
            </h2>
            {list.groups.length === 0 ? (
                <p className="text-sm text-muted-foreground">
                    {t('No customer group is on this list yet.')}
                </p>
            ) : (
                <ul className="grid gap-2">
                    {list.groups.map((group) => (
                        <li
                            key={group.id}
                            className="flex flex-wrap items-center gap-3"
                        >
                            <span
                                id={`group-${group.id}`}
                                className="font-medium"
                            >
                                {group.name}
                            </span>
                            {group.archived && (
                                <Badge variant="secondary">
                                    {t('Archived')}
                                </Badge>
                            )}
                            {canChange && (
                                <ConfirmAction
                                    form={removeGroup.form({
                                        list: list.id,
                                        group: group.id,
                                    })}
                                    label={t('Take off this list')}
                                    describedBy={`group-${group.id}`}
                                    title={t('Take “:name” off this list?', {
                                        name: group.name,
                                    })}
                                    description={t(
                                        'Its customers will pay the normal price.',
                                    )}
                                    confirmLabel={t('Take off the list')}
                                />
                            )}
                        </li>
                    ))}
                </ul>
            )}
            {canChange && otherGroups.length > 0 && (
                <Form
                    noValidate
                    {...storeGroup.form(list.id)}
                    options={{ preserveScroll: true }}
                    resetOnSuccess
                    className="flex flex-wrap items-end gap-3 rounded-xl border p-4"
                >
                    {({ processing, errors }) => (
                        <>
                            <div className="basis-full">
                                <FormErrors errors={errors} />
                            </div>
                            <FormField
                                id="list-group"
                                label={t('Customer group')}
                                error={errors.group_id}
                            >
                                <select
                                    id="list-group"
                                    name="group_id"
                                    required
                                    className={selectClass}
                                    defaultValue=""
                                >
                                    <option value="">
                                        {t('Choose a customer group')}
                                    </option>
                                    {otherGroups.map((group) => (
                                        <option key={group.id} value={group.id}>
                                            {group.list === null
                                                ? group.name
                                                : t(':group (now on :list)', {
                                                      group: group.name,
                                                      list: group.list,
                                                  })}
                                        </option>
                                    ))}
                                </select>
                            </FormField>
                            <Button type="submit" disabled={processing}>
                                {t('Put on this list')}
                            </Button>
                        </>
                    )}
                </Form>
            )}
        </section>
    );
}

function Prices({
    list,
    items,
    next,
    filters,
    canChange,
}: {
    list: List;
    items: PricedItem[];
    next: string | null;
    filters: Props['filters'];
    canChange: boolean;
}) {
    const { t } = useTrans();
    const query = {
        ...(filters.q !== '' ? { q: filters.q } : {}),
        ...(filters.fixed ? { fixed: '1' } : {}),
        ...(filters.item !== null ? { item: filters.item } : {}),
    };
    const filtered = Object.keys(query).length > 0;

    return (
        <section aria-labelledby="prices-heading" className="grid gap-4">
            <h2 id="prices-heading" className="text-lg font-semibold">
                {t('Prices')}
            </h2>

            <Form
                noValidate
                {...show.form(list.id)}
                className="grid gap-3 rounded-xl border p-4 sm:grid-cols-[2fr_auto_auto] sm:items-end"
                role="search"
                aria-label={t('Find items')}
            >
                <div className="grid gap-2">
                    <Label htmlFor="prices-q">
                        {t('Name, barcode or SKU')}
                    </Label>
                    <Input
                        id="prices-q"
                        name="q"
                        type="search"
                        maxLength={100}
                        defaultValue={filters.q}
                    />
                </div>
                <div className="flex h-9 items-center gap-2 text-sm">
                    <input
                        id="prices-fixed"
                        type="checkbox"
                        name="fixed"
                        value="1"
                        defaultChecked={filters.fixed}
                    />
                    <Label htmlFor="prices-fixed">
                        {t('Only items with a fixed price')}
                    </Label>
                </div>
                <Button type="submit" variant="secondary">
                    {t('Find')}
                </Button>
            </Form>

            {filters.item !== null && (
                <p className="text-sm">
                    <Link
                        href={show.url(list.id)}
                        className="underline underline-offset-4"
                    >
                        {t('Show every item')}
                    </Link>
                </p>
            )}

            {items.length === 0 ? (
                <EmptyState
                    icon={<Package />}
                    title={filtered ? t('No items match') : t('No items yet')}
                    description={
                        filtered
                            ? t('Try another name, or clear the search.')
                            : t('Add items first, then set their prices here.')
                    }
                />
            ) : (
                <ul className="grid gap-3" aria-label={t('Prices')}>
                    {items.map((item) => (
                        <ItemPrices
                            key={item.id}
                            list={list}
                            item={item}
                            canChange={canChange}
                        />
                    ))}
                </ul>
            )}

            <nav
                className="flex flex-wrap gap-3"
                aria-label={t('Pages of items')}
            >
                {filters.after !== null && (
                    <Button asChild variant="secondary">
                        <Link href={show.url(list.id, { query })}>
                            {t('First page')}
                        </Link>
                    </Button>
                )}
                {next !== null && (
                    <Button asChild variant="secondary">
                        <Link
                            href={show.url(list.id, {
                                query: { ...query, after: next },
                            })}
                        >
                            {t('Next page')}
                        </Link>
                    </Button>
                )}
            </nav>
        </section>
    );
}

/**
 * One item's prices on the list: a row for each variant and each pack,
 * saved together. A blank field is no fixed price.
 */
function ItemPrices({
    list,
    item,
    canChange,
}: {
    list: List;
    item: PricedItem;
    canChange: boolean;
}) {
    const { t } = useTrans();
    const nameId = `item-${item.id}`;
    const rowId = (row: PriceRow) =>
        `price-${row.variant_id}-${row.pack_id ?? 'unit'}`;

    return (
        <li className="grid gap-3 rounded-xl border p-4">
            <div className="flex flex-wrap items-baseline gap-x-3">
                <h3 id={nameId} className="font-medium">
                    <Link
                        href={editItem.url(item.id)}
                        className="underline-offset-4 hover:underline"
                    >
                        {item.name}
                    </Link>
                </h3>
                <span className="text-sm text-muted-foreground">
                    {item.prices_include_tax
                        ? t('Its prices are typed with tax')
                        : t('Its prices are typed without tax')}
                </span>
            </div>

            {canChange ? (
                <Form
                    noValidate
                    {...updatePrices.form({ list: list.id, item: item.id })}
                    options={{ preserveScroll: true }}
                    className="grid gap-4"
                >
                    {({ processing, errors }) => (
                        <>
                            <FormErrors errors={errors} />
                            {item.rows.map((row, number) => (
                                <div
                                    key={rowId(row)}
                                    className="grid gap-2 border-t pt-3 sm:grid-cols-[12rem_1fr] sm:gap-4"
                                >
                                    <input
                                        type="hidden"
                                        name={`prices[${number}][variant_id]`}
                                        value={row.variant_id}
                                    />
                                    <input
                                        type="hidden"
                                        name={`prices[${number}][pack_id]`}
                                        value={row.pack_id ?? ''}
                                    />
                                    <FormField
                                        id={rowId(row)}
                                        label={t('Fixed price (₹)')}
                                        error={errors[`prices.${number}.price`]}
                                    >
                                        <Input
                                            id={rowId(row)}
                                            name={`prices[${number}][price]`}
                                            inputMode="decimal"
                                            maxLength={20}
                                            defaultValue={row.fixed}
                                            aria-describedby={`${nameId} ${rowId(row)}-name`}
                                        />
                                    </FormField>
                                    <div className="grid content-start gap-2">
                                        <p
                                            id={`${rowId(row)}-name`}
                                            className="text-sm font-medium"
                                        >
                                            {rowLabel(row, item.unit, t)}
                                        </p>
                                        <PriceDetails
                                            row={row}
                                            discount={list.discount}
                                        />
                                    </div>
                                </div>
                            ))}
                            <div>
                                <Button
                                    type="submit"
                                    size="sm"
                                    disabled={processing}
                                    aria-describedby={nameId}
                                >
                                    {t('Save prices')}
                                </Button>
                            </div>
                        </>
                    )}
                </Form>
            ) : (
                <ul className="grid gap-3">
                    {item.rows.map((row) => (
                        <li
                            key={rowId(row)}
                            className="grid gap-2 border-t pt-3"
                        >
                            <p className="text-sm font-medium">
                                {rowLabel(row, item.unit, t)}
                            </p>
                            <PriceDetails row={row} discount={list.discount} />
                        </li>
                    ))}
                </ul>
            )}
        </li>
    );
}

PriceListPage.layout = {
    breadcrumbs: [
        {
            title: tk('Price lists'),
            href: index(),
        },
    ],
};
