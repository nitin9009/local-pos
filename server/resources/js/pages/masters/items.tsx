import { EmptyState } from '@local-pos/ui';
import { Form, Head, Link } from '@inertiajs/react';
import { Package } from 'lucide-react';
import Heading from '@/components/heading';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { tk, useTrans } from '@/lib/i18n';
import { formatRupees } from '@/lib/money';
import { create, edit, index } from '@/routes/items';

type Match = {
    is_default: boolean;
    options: Record<string, string>;
    sku: string | null;
    sale_price_paise: number;
    mrp_paise: number | null;
    cost_paise?: number | null;
    pack: {
        unit: string;
        factor: string;
        base_unit: string;
        price_paise: number | null;
    } | null;
};

type ItemRow = {
    id: string;
    match: Match | null;
    name: string;
    kind: 'goods' | 'service';
    category: string | null;
    brand: string | null;
    hsn_code: string | null;
    hsn_retired: boolean;
    tax_rate: string;
    rate_today: string | null;
    unit: string;
    sku: string | null;
    sale_price_paise: number | null;
    mrp_paise: number | null;
    cost_paise?: number | null;
    variants: number;
    archived: boolean;
};

type Option = { id: string; name: string };

type Props = {
    items: ItemRow[];
    next: string | null;
    hasArchived: boolean;
    filters: {
        q: string;
        category: string | null;
        brand: string | null;
        archived: boolean;
        after: string | null;
    };
    categories: Option[];
    brands: Option[];
    canManage: boolean;
    canSeeCost: boolean;
};

const selectClass =
    'h-9 w-full rounded-md border border-input bg-background px-3 text-sm focus-visible:ring-[3px] focus-visible:ring-ring/50 focus-visible:outline-none';

/**
 * Masters → Items (ADR 0028). A barcode or SKU typed in the search finds
 * its item exactly; anything else searches names. Pages go newest first,
 * 50 at a time ("Next page"), without page numbers: keyset pagination.
 */
export default function ItemsIndex({
    items,
    next,
    hasArchived,
    filters,
    categories,
    brands,
    canManage,
    canSeeCost,
}: Props) {
    const { t } = useTrans();
    const query = {
        ...(filters.q !== '' ? { q: filters.q } : {}),
        ...(filters.category ? { category: filters.category } : {}),
        ...(filters.brand ? { brand: filters.brand } : {}),
        ...(filters.archived ? { archived: '1' } : {}),
    };

    return (
        <>
            <Head title={t('Items')} />
            <div className="flex flex-1 flex-col gap-6 p-4 md:p-6">
                <div className="flex flex-wrap items-start justify-between gap-4">
                    <Heading
                        title={t('Items')}
                        description={t(
                            'What you sell and buy, with prices, tax, packs and barcodes.',
                        )}
                    />
                    {canManage && (
                        <Button asChild>
                            <Link href={create.url()}>{t('Add an item')}</Link>
                        </Button>
                    )}
                </div>

                <Form
                    noValidate
                    {...index.form()}
                    className="grid gap-3 rounded-xl border p-4 sm:grid-cols-2 lg:grid-cols-[2fr_1fr_1fr_auto_auto] lg:items-end"
                    role="search"
                    aria-label={t('Find items')}
                >
                    <div className="grid gap-2">
                        <Label htmlFor="items-q">
                            {t('Name, barcode or SKU')}
                        </Label>
                        <Input
                            id="items-q"
                            name="q"
                            type="search"
                            maxLength={100}
                            defaultValue={filters.q}
                        />
                    </div>
                    <div className="grid gap-2">
                        <Label htmlFor="items-category">{t('Category')}</Label>
                        <select
                            id="items-category"
                            name="category"
                            className={selectClass}
                            defaultValue={filters.category ?? ''}
                        >
                            <option value="">{t('Any category')}</option>
                            {categories.map((category) => (
                                <option key={category.id} value={category.id}>
                                    {category.name}
                                </option>
                            ))}
                        </select>
                    </div>
                    <div className="grid gap-2">
                        <Label htmlFor="items-brand">{t('Brand')}</Label>
                        <select
                            id="items-brand"
                            name="brand"
                            className={selectClass}
                            defaultValue={filters.brand ?? ''}
                        >
                            <option value="">{t('Any brand')}</option>
                            {brands.map((brand) => (
                                <option key={brand.id} value={brand.id}>
                                    {brand.name}
                                </option>
                            ))}
                        </select>
                    </div>
                    <div className="flex h-9 items-center gap-2 text-sm">
                        <input
                            id="items-archived"
                            type="checkbox"
                            name="archived"
                            value="1"
                            defaultChecked={filters.archived}
                        />
                        <Label htmlFor="items-archived">
                            {t('Show archived items')}
                        </Label>
                    </div>
                    <Button type="submit" variant="secondary">
                        {t('Find')}
                    </Button>
                </Form>

                {items.length === 0 ? (
                    <EmptyState
                        icon={<Package />}
                        title={
                            filters.q !== '' ||
                            filters.category ||
                            filters.brand ||
                            filters.archived
                                ? t('No items match')
                                : hasArchived
                                  ? t('No active items')
                                  : t('No items yet')
                        }
                        description={
                            hasArchived
                                ? t(
                                      'Every item is archived. Open the archived items to restore one.',
                                  )
                                : t(
                                      'Add the goods and services you sell. Each item gets a main variant for its price and barcode.',
                                  )
                        }
                        action={
                            hasArchived ? (
                                <Button asChild variant="secondary">
                                    <Link
                                        href={index.url({
                                            query: { archived: '1' },
                                        })}
                                    >
                                        {t('Show archived items')}
                                    </Link>
                                </Button>
                            ) : undefined
                        }
                    />
                ) : (
                    <ul className="grid gap-3" aria-label={t('Items')}>
                        {items.map((item) => (
                            <ItemCard
                                key={item.id}
                                item={item}
                                canSeeCost={canSeeCost}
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
                            <Link href={index.url({ query })}>
                                {t('First page')}
                            </Link>
                        </Button>
                    )}
                    {next !== null && (
                        <Button asChild variant="secondary">
                            <Link
                                href={index.url({
                                    query: { ...query, after: next },
                                })}
                            >
                                {t('Next page')}
                            </Link>
                        </Button>
                    )}
                </nav>
            </div>
        </>
    );
}

function ItemCard({
    item,
    canSeeCost,
}: {
    item: ItemRow;
    canSeeCost: boolean;
}) {
    const { t } = useTrans();
    // A barcode or SKU found a variant or a pack: its own prices, not the
    // main variant's.
    const match = item.match;
    const prices = match ?? {
        sale_price_paise: item.sale_price_paise,
        mrp_paise: item.mrp_paise,
        cost_paise: item.cost_paise,
    };
    const options = Object.entries(match?.options ?? {});

    return (
        <li className="grid gap-2 rounded-xl border p-4">
            <div className="flex flex-wrap items-center gap-2">
                <Link
                    href={edit.url(item.id)}
                    className="font-medium underline-offset-4 hover:underline"
                >
                    {item.name}
                </Link>
                {item.kind === 'service' && (
                    <Badge variant="secondary">{t('Service')}</Badge>
                )}
                {item.archived && (
                    <Badge variant="secondary">{t('Archived')}</Badge>
                )}
                {item.variants > 1 && (
                    <Badge variant="outline">
                        {t(':count variants', { count: item.variants })}
                    </Badge>
                )}
            </div>
            {match !== null && (options.length > 0 || match.pack !== null) && (
                <p className="text-sm" role="status">
                    {t('The search found')}{' '}
                    <span className="font-medium">
                        {match.pack !== null
                            ? t(':pack of :factor :unit', {
                                  pack: match.pack.unit,
                                  factor: match.pack.factor,
                                  unit: match.pack.base_unit,
                              })
                            : options
                                  .map(([name, value]) => `${name}: ${value}`)
                                  .join(', ')}
                    </span>
                    {match.pack !== null && options.length > 0 && (
                        <>
                            {' · '}
                            {options
                                .map(([name, value]) => `${name}: ${value}`)
                                .join(', ')}
                        </>
                    )}
                    {match.pack !== null && (
                        <>
                            {' · '}
                            {t('Pack price')}:{' '}
                            {match.pack.price_paise === null
                                ? '—'
                                : `₹${formatRupees(match.pack.price_paise)}`}
                        </>
                    )}
                </p>
            )}
            <dl className="grid gap-1 text-sm sm:grid-cols-2 lg:grid-cols-4">
                <Detail term={t('Sale price')}>
                    {prices.sale_price_paise === null
                        ? '—'
                        : `₹${formatRupees(prices.sale_price_paise)}`}
                    {' / '}
                    {item.unit}
                </Detail>
                <Detail term={t('MRP')}>
                    {prices.mrp_paise === null
                        ? '—'
                        : `₹${formatRupees(prices.mrp_paise)}`}
                </Detail>
                {canSeeCost && (
                    <Detail term={t('Cost')}>
                        {prices.cost_paise === null ||
                        prices.cost_paise === undefined
                            ? '—'
                            : `₹${formatRupees(prices.cost_paise)}`}
                    </Detail>
                )}
                <Detail term={t('Tax rate')}>
                    {item.tax_rate}
                    {item.rate_today === null ? (
                        <span className="ml-2 text-destructive-foreground">
                            {t('No rate in force today')}
                        </span>
                    ) : (
                        <span className="ml-2 text-muted-foreground">
                            ({item.rate_today})
                        </span>
                    )}
                </Detail>
                <Detail term={t('HSN or SAC')}>
                    {item.hsn_code ?? '—'}
                    {item.hsn_retired && (
                        <Badge variant="destructive" className="ml-2">
                            {t('Code retired')}
                        </Badge>
                    )}
                </Detail>
                <Detail term={t('SKU')}>
                    {(match !== null ? match.sku : item.sku) ?? '—'}
                </Detail>
                <Detail term={t('Category')}>{item.category ?? '—'}</Detail>
                <Detail term={t('Brand')}>{item.brand ?? '—'}</Detail>
            </dl>
        </li>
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

ItemsIndex.layout = {
    breadcrumbs: [
        {
            title: tk('Items'),
            href: index(),
        },
    ],
};
