import { Form, Head, Link, router, usePage } from '@inertiajs/react';
import { useEffect, useState } from 'react';
import Heading from '@/components/heading';
import InputError from '@/components/input-error';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { formatCalendarDate } from '@/lib/dates';
import { useTrans } from '@/lib/i18n';
import {
    archive as archiveItem,
    index as itemsIndex,
    store as storeItem,
    update as updateItem,
} from '@/routes/items';
import {
    archive as archiveBarcode,
    store as storeBarcode,
} from '@/routes/items/barcodes';
import {
    archive as archivePack,
    store as storePack,
    update as updatePack,
} from '@/routes/items/packs';
import {
    archive as archiveVariant,
    store as storeVariant,
    update as updateVariant,
} from '@/routes/items/variants';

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
type Variant = {
    id: string;
    is_default: boolean;
    sku: string | null;
    options: Record<string, string> | [];
    mrp: string;
    sale_price: string;
    cost?: string;
    barcodes: Barcode[];
};
type Pack = {
    id: string;
    unit: string;
    factor: string;
    purpose: 'sale' | 'purchase' | 'both';
    price: string;
};
type Unit = { id: string; name: string; symbol: string; decimals: number };
type Item = {
    id: string;
    name: string;
    kind: 'goods' | 'service';
    category_id: string | null;
    brand_id: string | null;
    hsn_code: string | null;
    hsn: HsnRow | null;
    tax_rate_id: string;
    base_unit: Unit;
    prices_include_tax: boolean;
    archived: boolean;
    variants: Variant[];
    packs: Pack[];
};
type Props = {
    item: Item | null;
    pricesIncludeTax: boolean;
    categories: Option[];
    brands: Option[];
    taxRates: (Option & { rate_today: string | null })[];
    units: Unit[];
    canManage: boolean;
    canManageWholeBusiness: boolean;
    canSeeCost: boolean;
    hsnLookup?: HsnLookup;
};

const selectClass =
    'h-9 w-full rounded-md border border-input bg-background px-3 text-sm focus-visible:ring-[3px] focus-visible:ring-ring/50 focus-visible:outline-none';

/**
 * One item (ADR 0028): its details, then its variants with their prices
 * and barcodes, then its packs. A new item is saved with its main variant
 * first; variants, packs and more barcodes are added after.
 *
 * Changing a price, the tax rate, the HSN code or "prices include tax" of
 * an existing item, and archiving, need items.manage for the whole
 * business: without it those fields are shown read-only.
 */
export default function ItemPage(props: Props) {
    const { t } = useTrans();
    const { item, canManage, canManageWholeBusiness } = props;
    const { errors } = usePage().props as { errors?: Record<string, string> };
    const title = item === null ? t('Add an item') : item.name;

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

                {errors?.items && (
                    <p
                        role="alert"
                        className="rounded-md border border-destructive-foreground/40 px-4 py-3 text-sm text-destructive-foreground"
                    >
                        {errors.items}
                    </p>
                )}

                {item?.archived && (
                    <p role="status" className="text-sm text-muted-foreground">
                        {t('This item is archived.')}
                    </p>
                )}

                <ItemDetails {...props} />

                {item !== null && !item.archived && (
                    <>
                        <Variants
                            item={item}
                            canManage={canManage}
                            canManageWholeBusiness={canManageWholeBusiness}
                            canSeeCost={props.canSeeCost}
                        />
                        {item.kind === 'goods' && (
                            <Packs
                                item={item}
                                units={props.units}
                                canManage={canManage}
                                canManageWholeBusiness={canManageWholeBusiness}
                            />
                        )}
                        {canManageWholeBusiness && (
                            <Form
                                {...archiveItem.form(item.id)}
                                options={{ preserveScroll: true }}
                            >
                                {({ processing }) => (
                                    <Button
                                        type="submit"
                                        variant="secondary"
                                        disabled={processing}
                                    >
                                        {t('Archive this item')}
                                    </Button>
                                )}
                            </Form>
                        )}
                    </>
                )}
            </div>
        </>
    );
}

function ItemDetails({
    item,
    pricesIncludeTax,
    categories,
    brands,
    taxRates,
    units,
    canManage,
    canManageWholeBusiness,
    canSeeCost,
    hsnLookup,
}: Props) {
    const { t } = useTrans();
    const creating = item === null;
    // Tax fields of an existing item need the whole business.
    const taxLocked = !creating && !canManageWholeBusiness;
    const readOnly = !canManage || item?.archived === true;
    const [kind, setKind] = useState<'goods' | 'service'>(
        item?.kind ?? 'goods',
    );
    const [taxRateId, setTaxRateId] = useState(item?.tax_rate_id ?? '');
    const [includesTax, setIncludesTax] = useState(
        item?.prices_include_tax ?? pricesIncludeTax,
    );
    const [hsn, setHsn] = useState(item?.hsn_code ?? '');
    const [hsnTouched, setHsnTouched] = useState(false);

    useEffect(() => {
        if (!hsnTouched) {
            return;
        }

        const code = hsn.replace(/\s+/g, '');
        const timer = setTimeout(() => {
            if (/^\d{2,8}$/.test(code)) {
                router.reload({ only: ['hsnLookup'], data: { hsn: code } });
            }
        }, 400);

        return () => clearTimeout(timer);
    }, [hsn, hsnTouched]);

    const form = creating ? storeItem.form() : updateItem.form(item.id);

    return (
        <Form
            {...form}
            options={{ preserveScroll: true }}
            className="grid gap-4 rounded-xl border p-4"
        >
            {({ processing, errors }) => (
                <fieldset className="grid gap-4" disabled={readOnly}>
                    <legend className="text-base font-semibold">
                        {t('Item details')}
                    </legend>

                    <div className="grid gap-3 sm:grid-cols-2">
                        <Field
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
                        </Field>

                        <Field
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
                        </Field>

                        <Field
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
                        </Field>

                        <Field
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
                        </Field>

                        <Field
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
                                    defaultValue=""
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
                        </Field>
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
                            <Field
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
                                    {t('4, 6 or 8 digits.')}
                                </p>
                            </Field>

                            <Field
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
                                            {rate.name}
                                            {rate.rate_today === null
                                                ? ''
                                                : ` (${rate.rate_today})`}
                                        </option>
                                    ))}
                                </select>
                            </Field>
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
                        <label className="flex items-center gap-2 text-sm">
                            <input
                                type="checkbox"
                                checked={includesTax}
                                disabled={taxLocked}
                                onChange={(event) =>
                                    setIncludesTax(event.target.checked)
                                }
                            />
                            {t('Prices include tax')}
                        </label>
                        <InputError message={errors.prices_include_tax} />
                    </fieldset>

                    {creating && (
                        <fieldset className="grid gap-3 rounded-lg border p-3">
                            <legend className="px-1 text-sm font-semibold">
                                {t('Price and barcode')}
                            </legend>
                            <PriceFields
                                idPrefix="new-item"
                                canSeeCost={canSeeCost}
                                errors={errors}
                            />
                            <div className="grid gap-3 sm:grid-cols-2">
                                <Field
                                    id="new-item-sku"
                                    label={t('SKU (optional)')}
                                    error={errors.sku}
                                >
                                    <Input
                                        id="new-item-sku"
                                        name="sku"
                                        maxLength={40}
                                    />
                                </Field>
                                <Field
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
                                </Field>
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
    variant,
    canSeeCost,
    locked = false,
    errors,
}: {
    idPrefix: string;
    variant?: Variant;
    canSeeCost: boolean;
    locked?: boolean;
    errors: Record<string, string>;
}) {
    const { t } = useTrans();

    return (
        <div className="grid gap-3 sm:grid-cols-3">
            <Field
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
            </Field>
            <Field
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
            </Field>
            {canSeeCost && (
                <Field
                    id={`${idPrefix}-cost`}
                    label={t('Cost (₹, optional)')}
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
                </Field>
            )}
        </div>
    );
}

function OptionFields({
    idPrefix,
    variant,
}: {
    idPrefix: string;
    variant?: Variant;
}) {
    const { t } = useTrans();
    const existing = Object.entries(variant?.options ?? {});

    return (
        <fieldset className="grid gap-2">
            <legend className="text-sm font-medium">
                {t('Options, such as Size: M or Colour: Red')}
            </legend>
            {[0, 1, 2].map((row) => (
                <div key={row} className="grid gap-2 sm:grid-cols-2">
                    <Input
                        name={`options[${row}][name]`}
                        maxLength={30}
                        aria-label={t('Option :number name', {
                            number: row + 1,
                        })}
                        placeholder={row === 0 ? t('Size') : undefined}
                        defaultValue={existing[row]?.[0]}
                        id={`${idPrefix}-option-${row}-name`}
                    />
                    <Input
                        name={`options[${row}][value]`}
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
                            <OptionFields idPrefix="new-variant" />
                            <PriceFields
                                idPrefix="new-variant"
                                canSeeCost={canSeeCost}
                                errors={errors}
                            />
                            <Field
                                id="new-variant-sku"
                                label={t('SKU (optional)')}
                                error={errors.sku}
                            >
                                <Input
                                    id="new-variant-sku"
                                    name="sku"
                                    maxLength={40}
                                />
                            </Field>
                            <div>
                                <Button type="submit" disabled={processing}>
                                    {t('Add variant')}
                                </Button>
                            </div>
                        </fieldset>
                    )}
                </Form>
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
    const options = Object.entries(variant.options);
    const label = variant.is_default
        ? t('Main variant')
        : options.map(([name, value]) => `${name}: ${value}`).join(', ');
    const nameId = `variant-${variant.id}-name`;

    return (
        <li className="grid gap-3 rounded-xl border p-4">
            <div className="flex flex-wrap items-center gap-2">
                <span id={nameId} className="font-medium">
                    {label}
                </span>
                {variant.sku !== null && (
                    <span className="font-mono text-sm text-muted-foreground">
                        {variant.sku}
                    </span>
                )}
            </div>

            {canManage && (
                <Form
                    {...updateVariant.form(variant.id)}
                    options={{ preserveScroll: true }}
                    className="grid gap-3"
                >
                    {({ processing, errors }) => (
                        <>
                            {!variant.is_default && (
                                <OptionFields
                                    idPrefix={`variant-${variant.id}`}
                                    variant={variant}
                                />
                            )}
                            <PriceFields
                                idPrefix={`variant-${variant.id}`}
                                variant={variant}
                                canSeeCost={canSeeCost}
                                locked={!canManageWholeBusiness}
                                errors={errors}
                            />
                            <Field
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
                            </Field>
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
                                        {packLabel(item, barcode.pack_id)}
                                    </Badge>
                                )}
                                {canManage && (
                                    <Form
                                        {...archiveBarcode.form(barcode.id)}
                                        options={{ preserveScroll: true }}
                                    >
                                        {({ processing }) => (
                                            <Button
                                                type="submit"
                                                size="sm"
                                                variant="secondary"
                                                disabled={processing}
                                                aria-describedby={`barcode-${barcode.id}`}
                                            >
                                                {t('Archive')}
                                            </Button>
                                        )}
                                    </Form>
                                )}
                            </li>
                        ))}
                    </ul>
                )}
                {canManage && (
                    <Form
                        {...storeBarcode.form(variant.id)}
                        options={{ preserveScroll: true }}
                        resetOnSuccess
                        className="flex flex-wrap items-end gap-3"
                    >
                        {({ processing, errors }) => (
                            <>
                                <Field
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
                                </Field>
                                {item.packs.length > 0 && (
                                    <Field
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
                                                {t('One :unit', {
                                                    unit: item.base_unit.symbol,
                                                })}
                                            </option>
                                            {item.packs.map((pack) => (
                                                <option
                                                    key={pack.id}
                                                    value={pack.id}
                                                >
                                                    {packLabel(item, pack.id)}
                                                </option>
                                            ))}
                                        </select>
                                    </Field>
                                )}
                                <Button
                                    type="submit"
                                    size="sm"
                                    disabled={processing}
                                    aria-describedby={nameId}
                                >
                                    {t('Add barcode')}
                                </Button>
                            </>
                        )}
                    </Form>
                )}
            </div>

            {canManageWholeBusiness && !variant.is_default && (
                <Form
                    {...archiveVariant.form(variant.id)}
                    options={{ preserveScroll: true }}
                >
                    {({ processing }) => (
                        <Button
                            type="submit"
                            size="sm"
                            variant="secondary"
                            disabled={processing}
                            aria-describedby={nameId}
                        >
                            {t('Archive variant')}
                        </Button>
                    )}
                </Form>
            )}
        </li>
    );
}

function packLabel(item: Item, packId: string): string {
    const pack = item.packs.find((candidate) => candidate.id === packId);

    return pack === undefined
        ? '?'
        : `${pack.unit} × ${pack.factor} ${item.base_unit.symbol}`;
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

    return (
        <section aria-labelledby="packs-heading" className="grid gap-4">
            <h2 id="packs-heading" className="text-lg font-semibold">
                {t('Packs')}
            </h2>
            <p className="text-sm text-muted-foreground">
                {t(
                    'A box, carton or other pack, and how many :unit it holds. Between units with a fixed conversion, such as kg and g, the conversion decides.',
                    { unit: item.base_unit.symbol },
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
                                    {t('1 :pack = :factor :unit', {
                                        pack: pack.unit,
                                        factor: pack.factor,
                                        unit: item.base_unit.symbol,
                                    })}
                                    <span className="ml-2 text-sm text-muted-foreground">
                                        {purposes[pack.purpose]}
                                    </span>
                                </p>
                                {canManageWholeBusiness ? (
                                    <div className="flex flex-wrap items-end gap-3">
                                        <Form
                                            {...updatePack.form(pack.id)}
                                            options={{ preserveScroll: true }}
                                            className="flex flex-wrap items-end gap-3"
                                        >
                                            {({ processing, errors }) => (
                                                <>
                                                    <Field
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
                                                    </Field>
                                                    <Button
                                                        type="submit"
                                                        size="sm"
                                                        disabled={processing}
                                                        aria-describedby={
                                                            nameId
                                                        }
                                                    >
                                                        {t('Save')}
                                                    </Button>
                                                </>
                                            )}
                                        </Form>
                                        <Form
                                            {...archivePack.form(pack.id)}
                                            options={{ preserveScroll: true }}
                                        >
                                            {({ processing }) => (
                                                <Button
                                                    type="submit"
                                                    size="sm"
                                                    variant="secondary"
                                                    disabled={processing}
                                                    aria-describedby={nameId}
                                                >
                                                    {t('Archive')}
                                                </Button>
                                            )}
                                        </Form>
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
                            <div className="grid gap-3 sm:grid-cols-2">
                                <Field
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
                                        {units
                                            .filter(
                                                (unit) =>
                                                    unit.id !==
                                                    item.base_unit.id,
                                            )
                                            .map((unit) => (
                                                <option
                                                    key={unit.id}
                                                    value={unit.id}
                                                >
                                                    {unit.name} ({unit.symbol})
                                                </option>
                                            ))}
                                    </select>
                                </Field>
                                <Field
                                    id="new-pack-factor"
                                    label={t(':unit in one pack', {
                                        unit: item.base_unit.symbol,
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
                                </Field>
                                <Field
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
                                </Field>
                                <Field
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
                                </Field>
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
        </section>
    );
}

function Field({
    id,
    label,
    error,
    children,
}: {
    id: string;
    label: string;
    error?: string;
    children: React.ReactNode;
}) {
    return (
        <div className="grid gap-2">
            <Label htmlFor={id}>{label}</Label>
            {children}
            <InputError message={error} />
        </div>
    );
}
