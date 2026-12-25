import { EmptyState } from '@local-pos/ui';
import { Form, Head, Link, setLayoutProps } from '@inertiajs/react';
import { Warehouse } from 'lucide-react';
import type { BranchOption } from '@/components/branch-picker';
import BranchPicker from '@/components/branch-picker';
import DateField from '@/components/date-field';
import FormErrors from '@/components/form-errors';
import Heading from '@/components/heading';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { formatCalendarDate } from '@/lib/dates';
import { tk, useTrans } from '@/lib/i18n';
import { formatRupees } from '@/lib/money';
import { formatQuantity } from '@/lib/quantity';
import { cn } from '@/lib/utils';
import { index, ledger } from '@/routes/stock';

type Row = {
    variant_id: string;
    item: string;
    variant: string | null;
    sku: string | null;
    unit: string;
    /** The unit for exactly one: "pc". */
    per_unit: string;
    quantity: string;
    below_zero: boolean;
    archived: boolean;
    value_paise: number | null;
};

type Summary = {
    branch_id: string;
    company: string | null;
    as_on: string;
    today: string;
    search: string;
    /** How many items the search narrowed to, when it found more. */
    search_limited: number | null;
    below_zero: boolean;
    below_zero_count: number;
    rows: Row[];
    next: string | null;
    later_page: boolean;
};

type Props = {
    branches: BranchOption[];
    summary: Summary | null;
    canSeeCost: boolean;
};

/**
 * Stock → Stock summary (ADR 0032): what a branch has on hand on a day,
 * each variant in its item's base unit, a hundred a page; or only those
 * below zero, where more went out than came in.
 */
export default function StockSummaryPage({
    branches,
    summary,
    canSeeCost,
}: Props) {
    const { t, locale } = useTrans();

    setLayoutProps({
        breadcrumbs: [{ title: tk('Stock summary'), href: index() }],
    });

    if (summary === null) {
        return (
            <>
                <Head title={t('Stock summary')} />
                <div className="flex flex-1 flex-col gap-6 p-4 md:p-6">
                    <Heading title={t('Stock summary')} />
                    <EmptyState
                        icon={<Warehouse />}
                        title={t('No branch whose stock you can see')}
                        description={t(
                            'Ask an Admin for the right to see stock at a branch.',
                        )}
                    />
                </div>
            </>
        );
    }

    const query = (more: Record<string, string | null> = {}) => {
        const all: Record<string, string | null> = {
            branch: summary.branch_id,
            as_on: summary.as_on === summary.today ? null : summary.as_on,
            search: summary.search === '' ? null : summary.search,
            below_zero: summary.below_zero ? '1' : null,
            ...more,
        };

        return Object.fromEntries(
            Object.entries(all).filter(
                (entry): entry is [string, string] => entry[1] !== null,
            ),
        );
    };
    const onDay = formatCalendarDate(summary.as_on, locale);

    return (
        <>
            <Head title={t('Stock summary')} />
            <div className="flex flex-1 flex-col gap-6 p-4 md:p-6">
                <Heading
                    title={t('Stock summary')}
                    description={
                        summary.company === null
                            ? t('On hand on :date', { date: onDay })
                            : t(':company, on hand on :date', {
                                  company: summary.company,
                                  date: onDay,
                              })
                    }
                />
                <BranchPicker
                    branches={branches}
                    current={summary.branch_id}
                    href={(id) =>
                        index.url({
                            query: {
                                branch: id,
                                ...(summary.as_on === summary.today
                                    ? {}
                                    : { as_on: summary.as_on }),
                            },
                        })
                    }
                />

                <Form
                    noValidate
                    {...index.form()}
                    className="flex flex-wrap items-end gap-4 rounded-xl border p-4"
                    role="search"
                    aria-label={t('Find stock')}
                >
                    {({ processing, errors }) => (
                        <>
                            <FormErrors errors={errors} />
                            <input
                                type="hidden"
                                name="branch"
                                value={summary.branch_id}
                            />
                            {summary.below_zero && (
                                <input
                                    type="hidden"
                                    name="below_zero"
                                    value="1"
                                />
                            )}
                            <div className="grid gap-2 pb-7">
                                <Label htmlFor="stock-search">
                                    {t('Name, barcode or SKU')}
                                </Label>
                                <Input
                                    id="stock-search"
                                    name="search"
                                    type="search"
                                    maxLength={60}
                                    defaultValue={summary.search}
                                    aria-invalid={
                                        errors.search === undefined
                                            ? undefined
                                            : true
                                    }
                                />
                            </div>
                            <DateField
                                id="stock-as-on"
                                name="as_on"
                                label={t('On hand on')}
                                max={summary.today}
                                defaultValue={summary.as_on}
                                shown={(date) =>
                                    t('At the end of :date', { date })
                                }
                                error={errors.as_on}
                            />
                            <div className="pb-7">
                                <Button
                                    type="submit"
                                    variant="secondary"
                                    disabled={processing}
                                >
                                    {t('Show')}
                                </Button>
                            </div>
                        </>
                    )}
                </Form>

                {summary.search_limited !== null && (
                    <p role="status" className="text-sm">
                        {t(
                            'Showing stock for the first :count items the search found. Search for something more exact to see the rest.',
                            { count: String(summary.search_limited) },
                        )}
                    </p>
                )}

                <nav aria-label={t('Which stock')} className="text-sm">
                    <ul className="flex flex-wrap gap-2">
                        <li>
                            <FilterLink
                                href={index.url({
                                    query: query({ below_zero: null }),
                                })}
                                current={!summary.below_zero}
                            >
                                {t('Everything with stock moves')}
                            </FilterLink>
                        </li>
                        <li>
                            <FilterLink
                                href={index.url({
                                    query: query({ below_zero: '1' }),
                                })}
                                current={summary.below_zero}
                            >
                                {t('Below zero (:count)', {
                                    count: String(summary.below_zero_count),
                                })}
                            </FilterLink>
                        </li>
                    </ul>
                </nav>

                {summary.rows.length === 0 ? (
                    <EmptyState
                        icon={<Warehouse />}
                        title={
                            summary.below_zero
                                ? t('Nothing below zero')
                                : summary.search !== ''
                                  ? t('No stock found')
                                  : t('No stock yet')
                        }
                        description={
                            summary.below_zero
                                ? t(
                                      'No variant at this branch had less than nothing on this day.',
                                  )
                                : summary.search !== ''
                                  ? t(
                                        'Nothing the search found has come in or gone out at this branch by this day.',
                                    )
                                  : t(
                                        'Stock shows here once opening stock is entered for this branch.',
                                    )
                        }
                    />
                ) : (
                    <div className="overflow-x-auto rounded-xl border">
                        <table className="w-full text-left text-sm">
                            <caption className="sr-only">
                                {summary.below_zero
                                    ? t('Variants below zero')
                                    : t('Stock on hand')}
                            </caption>
                            <thead className="bg-muted text-muted-foreground">
                                <tr>
                                    <th
                                        scope="col"
                                        className="px-3 py-2 font-medium"
                                    >
                                        {t('Item')}
                                    </th>
                                    <th
                                        scope="col"
                                        className="px-3 py-2 text-right font-medium whitespace-nowrap"
                                    >
                                        {t('On hand')}
                                    </th>
                                    {canSeeCost && (
                                        <th
                                            scope="col"
                                            className="px-3 py-2 text-right font-medium whitespace-nowrap"
                                        >
                                            {t('Value (₹)')}
                                        </th>
                                    )}
                                </tr>
                            </thead>
                            <tbody>
                                {summary.rows.map((row) => (
                                    <tr
                                        key={row.variant_id}
                                        className="border-t align-top"
                                    >
                                        <th
                                            scope="row"
                                            className="px-3 py-2 font-normal"
                                        >
                                            <Link
                                                href={ledger.url(
                                                    row.variant_id,
                                                    {
                                                        query: {
                                                            branch: summary.branch_id,
                                                        },
                                                    },
                                                )}
                                                className="font-medium underline-offset-4 hover:underline"
                                            >
                                                {row.variant === null
                                                    ? row.item
                                                    : t(':item (:variant)', {
                                                          item: row.item,
                                                          variant: row.variant,
                                                      })}
                                            </Link>
                                            {row.sku !== null && (
                                                <span className="block text-muted-foreground">
                                                    {t('SKU :sku', {
                                                        sku: row.sku,
                                                    })}
                                                </span>
                                            )}
                                            {row.archived && (
                                                <Badge
                                                    variant="outline"
                                                    className="mt-1"
                                                >
                                                    {t('Archived')}
                                                </Badge>
                                            )}
                                        </th>
                                        <td
                                            className={cn(
                                                'px-3 py-2 text-right whitespace-nowrap tabular-nums',
                                                row.below_zero &&
                                                    'font-semibold text-destructive',
                                            )}
                                        >
                                            {formatQuantity(
                                                row.quantity,
                                                row.unit,
                                                row.per_unit,
                                            )}
                                            {row.below_zero && (
                                                <span className="block text-xs font-normal">
                                                    {t('Below zero')}
                                                </span>
                                            )}
                                        </td>
                                        {canSeeCost && (
                                            <td className="px-3 py-2 text-right whitespace-nowrap tabular-nums">
                                                {row.value_paise === null
                                                    ? ''
                                                    : formatRupees(
                                                          row.value_paise,
                                                      )}
                                            </td>
                                        )}
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    </div>
                )}

                {canSeeCost && summary.rows.length > 0 && (
                    <p className="text-sm text-muted-foreground">
                        {t(
                            'Value is what the stock cost when it came in, less what has gone out and any write-down to net realisable value, plus any write-back.',
                        )}
                    </p>
                )}

                {(summary.next !== null || summary.later_page) && (
                    <nav
                        aria-label={t('Pages of the stock summary')}
                        className="flex gap-3 text-sm"
                    >
                        <Link
                            href={index.url({ query: query() })}
                            className="underline underline-offset-4"
                        >
                            {t('First page')}
                        </Link>
                        {summary.next !== null && (
                            <Link
                                href={index.url({
                                    query: query({ after: summary.next }),
                                })}
                                className="underline underline-offset-4"
                            >
                                {t('Next page')}
                            </Link>
                        )}
                    </nav>
                )}
            </div>
        </>
    );
}

function FilterLink({
    href,
    current,
    children,
}: {
    href: string;
    current: boolean;
    children: React.ReactNode;
}) {
    return (
        <Link
            href={href}
            aria-current={current ? 'page' : undefined}
            className={cn(
                'inline-flex rounded-md border px-3 py-1.5 underline-offset-4 hover:underline',
                current && 'border-primary bg-primary/10 font-medium',
            )}
        >
            {children}
        </Link>
    );
}

StockSummaryPage.layout = {
    breadcrumbs: [{ title: tk('Stock summary'), href: index() }],
};
