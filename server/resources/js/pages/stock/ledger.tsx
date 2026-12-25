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
import { formatCalendarDate } from '@/lib/dates';
import { tk, useTrans } from '@/lib/i18n';
import { formatRupees } from '@/lib/money';
import { formatQuantity, signedQuantity } from '@/lib/quantity';
import { cn } from '@/lib/utils';
import type { VoucherKind } from '@/pages/accounting/vouchers';
import { kindLabel } from '@/pages/accounting/vouchers';
import { index, ledger } from '@/routes/stock';
import { show } from '@/routes/vouchers';

type Subject = {
    variant_id: string;
    item_id: string;
    item: string;
    variant: string | null;
    sku: string | null;
    unit: string;
    /** The unit for exactly one: "pc". */
    per_unit: string;
    archived: boolean;
};

type Line = {
    id: string;
    posting_date: string;
    document_date: string;
    reported_late: boolean;
    voucher_id: string;
    number: string;
    kind: VoucherKind;
    link: boolean;
    godown: string;
    /** Signed: in above zero, out below. */
    quantity: string;
    /** A value written down or back: no quantity, neither in nor out (ADR 0032, #121). */
    value_only: 'down' | 'up' | null;
    balance: string;
    /** Signed, as the quantity; null without the right to see costs. */
    value_paise: number | null;
    /** The value on hand after this move. */
    value_balance_paise: number | null;
};

type Statement = {
    branch_id: string;
    from: string;
    to: string;
    today: string;
    opening: string;
    opening_value_paise: number | null;
    brought_forward: string | null;
    brought_forward_value_paise: number | null;
    in: string;
    out: string;
    closing: string;
    closing_value_paise: number | null;
    lines: Line[];
    next: { date: string; id: string } | null;
};

type Props = {
    branches: BranchOption[];
    subject: Subject;
    statement: Statement | null;
    canSeeCost: boolean;
};

/**
 * A variant's stock ledger at a branch (ADR 0032): every move in or out
 * between two days by posting date, with what was on hand before, a
 * running balance and the totals, a hundred lines a page.
 */
export default function StockLedgerPage({
    branches,
    subject,
    statement,
    canSeeCost,
}: Props) {
    const { t, locale } = useTrans();
    const name =
        subject.variant === null
            ? subject.item
            : t(':item (:variant)', {
                  item: subject.item,
                  variant: subject.variant,
              });
    const title = t('Stock ledger: :name', { name });
    const amount = (quantity: string) =>
        formatQuantity(quantity, subject.unit, subject.per_unit);
    const money = (paise: number | null) =>
        paise === null ? '' : formatRupees(paise);

    setLayoutProps({
        breadcrumbs: [
            {
                title: tk('Stock summary'),
                href: index.url(
                    statement === null
                        ? {}
                        : { query: { branch: statement.branch_id } },
                ),
            },
            {
                title,
                href: ledger.url(
                    subject.variant_id,
                    statement === null
                        ? {}
                        : { query: { branch: statement.branch_id } },
                ),
            },
        ],
    });

    const heading = (
        <Heading
            title={title}
            description={[
                subject.sku === null
                    ? null
                    : t('SKU :sku', { sku: subject.sku }),
                t('Counted in :unit', { unit: subject.unit }),
            ]
                .filter((part) => part !== null)
                .join(' · ')}
        />
    );

    if (statement === null) {
        return (
            <>
                <Head title={title} />
                <div className="flex flex-1 flex-col gap-6 p-4 md:p-6">
                    {heading}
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

    const url = (more: Record<string, string> = {}) =>
        ledger.url(subject.variant_id, {
            query: {
                branch: statement.branch_id,
                from: statement.from,
                to: statement.to,
                ...more,
            },
        });
    const first = statement.brought_forward === null;

    return (
        <>
            <Head title={title} />
            <div className="flex flex-1 flex-col gap-6 p-4 md:p-6">
                <div className="flex flex-wrap items-start gap-3">
                    {heading}
                    {subject.archived && (
                        <Badge variant="outline">{t('Archived')}</Badge>
                    )}
                </div>
                <BranchPicker
                    branches={branches}
                    current={statement.branch_id}
                    href={(id) =>
                        ledger.url(subject.variant_id, {
                            query: {
                                branch: id,
                                from: statement.from,
                                to: statement.to,
                            },
                        })
                    }
                />

                <Form
                    noValidate
                    {...ledger.form(subject.variant_id)}
                    className="flex flex-wrap items-end gap-4"
                >
                    {({ processing, errors }) => (
                        <>
                            <FormErrors errors={errors} />
                            <input
                                type="hidden"
                                name="branch"
                                value={statement.branch_id}
                            />
                            <DateField
                                id="stock-ledger-from"
                                name="from"
                                label={t('From')}
                                defaultValue={statement.from}
                                shown={(date) => t('From :date', { date })}
                                error={errors.from}
                            />
                            <DateField
                                id="stock-ledger-to"
                                name="to"
                                label={t('To')}
                                defaultValue={statement.to}
                                shown={(date) =>
                                    t('Up to and including :date', { date })
                                }
                                error={errors.to}
                            />
                            <div className="pb-7">
                                <Button type="submit" disabled={processing}>
                                    {t('Show')}
                                </Button>
                            </div>
                        </>
                    )}
                </Form>

                <p className="text-sm text-muted-foreground">
                    {t(
                        'By the day each move was posted to the books, in :unit.',
                        { unit: subject.unit },
                    )}{' '}
                    {t('A voucher reported late shows its own date beside it.')}
                    {canSeeCost &&
                        ' ' +
                            t(
                                'Values are at cost: what came in adds to the value on hand, what went out takes from it.',
                            )}
                </p>

                <dl
                    className={cn(
                        'grid grid-cols-2 gap-4 rounded-xl border p-4 text-sm md:grid-cols-4',
                        canSeeCost && 'lg:grid-cols-5',
                    )}
                >
                    <Figure
                        label={t('On hand before')}
                        value={amount(statement.opening)}
                    />
                    <Figure label={t('In')} value={amount(statement.in)} />
                    <Figure label={t('Out')} value={amount(statement.out)} />
                    <Figure
                        label={t('On hand at the end')}
                        value={amount(statement.closing)}
                        below={statement.closing.startsWith('-')}
                    />
                    {statement.closing_value_paise !== null && (
                        <Figure
                            label={t('Value at the end (₹)')}
                            value={money(statement.closing_value_paise)}
                            below={statement.closing_value_paise < 0}
                        />
                    )}
                </dl>

                {statement.lines.length === 0 ? (
                    <EmptyState
                        icon={<Warehouse />}
                        title={t('No stock moves in these days')}
                        description={t('Choose other days or another branch.')}
                    />
                ) : (
                    <div className="overflow-x-auto rounded-xl border">
                        <table className="w-full text-left text-sm">
                            <caption className="sr-only">
                                {t('Stock moves in the order they were posted')}
                            </caption>
                            <thead className="bg-muted text-muted-foreground">
                                <tr>
                                    <th
                                        scope="col"
                                        className="px-2 py-2 font-medium"
                                    >
                                        {t('Date')}
                                    </th>
                                    <th
                                        scope="col"
                                        className="hidden px-2 py-2 font-medium sm:table-cell"
                                    >
                                        {t('Voucher')}
                                    </th>
                                    <th
                                        scope="col"
                                        className="px-2 py-2 text-right font-medium whitespace-nowrap"
                                    >
                                        {t('In (:unit)', {
                                            unit: subject.unit,
                                        })}
                                    </th>
                                    <th
                                        scope="col"
                                        className="px-2 py-2 text-right font-medium whitespace-nowrap"
                                    >
                                        {t('Out (:unit)', {
                                            unit: subject.unit,
                                        })}
                                    </th>
                                    <th
                                        scope="col"
                                        className="px-2 py-2 text-right font-medium whitespace-nowrap"
                                    >
                                        {t('Balance (:unit)', {
                                            unit: subject.unit,
                                        })}
                                    </th>
                                    {canSeeCost && (
                                        <>
                                            <th
                                                scope="col"
                                                className="hidden px-2 py-2 text-right font-medium md:table-cell"
                                            >
                                                {t('Value (₹)')}
                                            </th>
                                            <th
                                                scope="col"
                                                className="hidden px-2 py-2 text-right font-medium md:table-cell"
                                            >
                                                {t('Value on hand (₹)')}
                                            </th>
                                        </>
                                    )}
                                </tr>
                            </thead>
                            <tbody>
                                <SummaryRow
                                    date={first ? statement.from : null}
                                    label={
                                        first
                                            ? t('On hand before')
                                            : t(
                                                  'Brought forward from the page before',
                                              )
                                    }
                                    canSeeCost={canSeeCost}
                                    balance={signedQuantity(
                                        statement.brought_forward ??
                                            statement.opening,
                                    )}
                                    worth={money(
                                        first
                                            ? statement.opening_value_paise
                                            : statement.brought_forward_value_paise,
                                    )}
                                    className="bg-muted/40"
                                />
                                {statement.lines.map((line) => {
                                    const out = line.quantity.startsWith('-');
                                    const size = out
                                        ? line.quantity.slice(1)
                                        : line.quantity;
                                    const voucher = (
                                        <>
                                            {line.link ? (
                                                <Link
                                                    href={show.url(
                                                        line.voucher_id,
                                                    )}
                                                    className="font-medium whitespace-nowrap underline-offset-4 hover:underline"
                                                >
                                                    {line.number}
                                                </Link>
                                            ) : (
                                                <span className="font-medium whitespace-nowrap">
                                                    {line.number}
                                                </span>
                                            )}
                                            {/* The kind and godown go under the number, and wrap, so the table fits a 1024px window. */}
                                            <span className="block text-muted-foreground">
                                                {t(kindLabel(line.kind))}
                                                {' · '}
                                                {line.godown}
                                            </span>
                                        </>
                                    );

                                    return (
                                        <tr
                                            key={line.id}
                                            className="border-t align-top"
                                        >
                                            <td className="px-2 py-2">
                                                <span className="whitespace-nowrap">
                                                    {formatCalendarDate(
                                                        line.posting_date,
                                                        locale,
                                                    )}
                                                </span>
                                                {line.reported_late && (
                                                    <span className="mt-1 block">
                                                        <Badge
                                                            variant="outline"
                                                            className="whitespace-normal"
                                                        >
                                                            {t(
                                                                'Dated :date, reported late',
                                                                {
                                                                    date: formatCalendarDate(
                                                                        line.document_date,
                                                                        locale,
                                                                    ),
                                                                },
                                                            )}
                                                        </Badge>
                                                    </span>
                                                )}
                                                <span className="mt-1 block sm:hidden">
                                                    {voucher}
                                                </span>
                                            </td>
                                            <td className="hidden px-2 py-2 sm:table-cell">
                                                {voucher}
                                            </td>
                                            {line.value_only !== null ? (
                                                <td
                                                    colSpan={2}
                                                    className="px-2 py-2 text-right text-muted-foreground"
                                                >
                                                    {line.value_only === 'down'
                                                        ? t(
                                                              'Value written down',
                                                          )
                                                        : t(
                                                              'Value written back',
                                                          )}
                                                </td>
                                            ) : (
                                                <>
                                                    <td className="px-2 py-2 text-right whitespace-nowrap tabular-nums">
                                                        {out ? '' : size}
                                                    </td>
                                                    <td className="px-2 py-2 text-right whitespace-nowrap tabular-nums">
                                                        {out ? size : ''}
                                                    </td>
                                                </>
                                            )}
                                            <td
                                                className={cn(
                                                    'px-2 py-2 text-right whitespace-nowrap tabular-nums',
                                                    line.balance.startsWith(
                                                        '-',
                                                    ) &&
                                                        'font-semibold text-destructive',
                                                )}
                                            >
                                                {signedQuantity(line.balance)}
                                            </td>
                                            {canSeeCost && (
                                                <>
                                                    <td className="hidden px-2 py-2 text-right whitespace-nowrap tabular-nums md:table-cell">
                                                        {money(
                                                            line.value_paise,
                                                        )}
                                                    </td>
                                                    <td
                                                        className={cn(
                                                            'hidden px-2 py-2 text-right whitespace-nowrap tabular-nums md:table-cell',
                                                            (line.value_balance_paise ??
                                                                0) < 0 &&
                                                                'text-destructive',
                                                        )}
                                                    >
                                                        {money(
                                                            line.value_balance_paise,
                                                        )}
                                                    </td>
                                                </>
                                            )}
                                        </tr>
                                    );
                                })}
                            </tbody>
                            {statement.next === null && (
                                <tfoot>
                                    <SummaryRow
                                        date={statement.to}
                                        label={t('On hand at the end')}
                                        canSeeCost={canSeeCost}
                                        quantityIn={statement.in}
                                        quantityOut={statement.out}
                                        balance={signedQuantity(
                                            statement.closing,
                                        )}
                                        worth={money(
                                            statement.closing_value_paise,
                                        )}
                                        className="font-semibold"
                                    />
                                </tfoot>
                            )}
                        </table>
                    </div>
                )}

                {(!first || statement.next !== null) && (
                    <nav
                        aria-label={t('Pages of the stock ledger')}
                        className="flex gap-3 text-sm"
                    >
                        {!first && (
                            <Link
                                href={url()}
                                className="underline underline-offset-4"
                            >
                                {t('First page')}
                            </Link>
                        )}
                        {statement.next !== null && (
                            <Link
                                href={url({
                                    after_date: statement.next.date,
                                    after: statement.next.id,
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

/**
 * The opening (or brought forward) and closing rows: the same cells as a
 * line, with the label where the voucher goes, and under the date below
 * sm, where the voucher column is hidden.
 */
function SummaryRow({
    date,
    label,
    canSeeCost,
    quantityIn = '',
    quantityOut = '',
    balance,
    worth,
    className,
}: {
    date: string | null;
    label: string;
    canSeeCost: boolean;
    quantityIn?: string;
    quantityOut?: string;
    balance: string;
    /** The value on hand, for those who can see costs. */
    worth: string;
    className?: string;
}) {
    const { locale } = useTrans();

    return (
        <tr className={cn('border-t align-top', className)}>
            <td className="px-2 py-2">
                {date !== null && (
                    <span className="whitespace-nowrap">
                        {formatCalendarDate(date, locale)}
                    </span>
                )}
                <span className="block font-medium sm:hidden">{label}</span>
            </td>
            <th
                scope="row"
                className="hidden px-2 py-2 font-medium sm:table-cell"
            >
                {label}
            </th>
            <td className="px-2 py-2 text-right whitespace-nowrap tabular-nums">
                {quantityIn}
            </td>
            <td className="px-2 py-2 text-right whitespace-nowrap tabular-nums">
                {quantityOut}
            </td>
            <td
                className={cn(
                    'px-2 py-2 text-right whitespace-nowrap tabular-nums',
                    balance.startsWith('−') && 'text-destructive',
                )}
            >
                {balance}
            </td>
            {canSeeCost && (
                <>
                    <td className="hidden md:table-cell" />
                    <td
                        className={cn(
                            'hidden px-2 py-2 text-right whitespace-nowrap tabular-nums md:table-cell',
                            worth.startsWith('−') && 'text-destructive',
                        )}
                    >
                        {worth}
                    </td>
                </>
            )}
        </tr>
    );
}

function Figure({
    label,
    value,
    below = false,
}: {
    label: string;
    value: string;
    below?: boolean;
}) {
    return (
        <div>
            <dt className="text-muted-foreground">{label}</dt>
            <dd
                className={cn(
                    'text-base font-semibold tabular-nums',
                    below && 'text-destructive',
                )}
            >
                {value}
            </dd>
        </div>
    );
}

StockLedgerPage.layout = {
    breadcrumbs: [{ title: tk('Stock summary'), href: index() }],
};
