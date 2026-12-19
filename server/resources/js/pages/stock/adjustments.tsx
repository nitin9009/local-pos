import { EmptyState } from '@local-pos/ui';
import { Form, Head, Link } from '@inertiajs/react';
import { ClipboardList } from 'lucide-react';
import type { BranchOption } from '@/components/branch-picker';
import BranchPicker from '@/components/branch-picker';
import DateField from '@/components/date-field';
import FormErrors from '@/components/form-errors';
import Heading from '@/components/heading';
import InputError from '@/components/input-error';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Label } from '@/components/ui/label';
import { formatCalendarDate } from '@/lib/dates';
import { tk, useTrans } from '@/lib/i18n';
import { formatRupees } from '@/lib/money';
import { formatQuantity } from '@/lib/quantity';
import { cn } from '@/lib/utils';
import { ledger } from '@/routes/stock';
import { create, index } from '@/routes/stock-adjustments';
import { show } from '@/routes/vouchers';
import type { Reason } from './adjustment-form';

type Row = {
    id: string;
    voucher_id: string;
    number: string;
    posting_date: string;
    document_date: string;
    reported_late: boolean;
    reason: string;
    reason_label: string;
    note: string | null;
    itc: boolean;
    reversed: boolean;
    who: string | null;
    /** Whether the viewer may open the voucher (accounts.view). */
    link: boolean;
    value_paise: number | null;
    lines: {
        id: string;
        variant_id: string;
        item: string;
        variant: string | null;
        unit: string;
        /** The unit for exactly one: "pc". */
        per_unit: string;
        /** In the base unit, "-" in front for stock out. */
        quantity: string;
        value_paise: number | null;
    }[];
};

type List = {
    branch_id: string;
    from: string;
    to: string;
    today: string;
    reason: string | null;
    /** What was written off and found in the days (reversed ones left out); cost visibility only. */
    totals: { written_off_paise: number; found_paise: number } | null;
    next: { date: string; id: string } | null;
    later_page: boolean;
    rows: Row[];
};

type Props = {
    branches: BranchOption[];
    reasons: Reason[];
    list: List | null;
    canSeeCost: boolean;
    canAdjust: boolean;
};

const selectClass =
    'h-9 w-full rounded-md border border-input bg-background px-3 text-sm focus-visible:ring-[3px] focus-visible:ring-ring/50 focus-visible:outline-none';

/**
 * Stock → Stock adjustments (ADR 0032): what a branch wrote off, and why,
 * and what it found, latest first. Write-offs are where shrinkage hides.
 */
export default function AdjustmentsPage({
    branches,
    reasons,
    list,
    canSeeCost,
    canAdjust,
}: Props) {
    const { t, locale } = useTrans();

    if (list === null) {
        return (
            <>
                <Head title={t('Stock adjustments')} />
                <div className="flex flex-1 flex-col gap-6 p-4 md:p-6">
                    <Heading title={t('Stock adjustments')} />
                    <EmptyState
                        icon={<ClipboardList />}
                        title={t('No branch whose stock you can see')}
                        description={t(
                            'Ask an Admin for the right to see stock at a branch.',
                        )}
                    />
                </div>
            </>
        );
    }

    const query = (more: Record<string, string> = {}) => ({
        branch: list.branch_id,
        from: list.from,
        to: list.to,
        ...(list.reason === null ? {} : { reason: list.reason }),
        ...more,
    });

    return (
        <>
            <Head title={t('Stock adjustments')} />
            <div className="flex flex-1 flex-col gap-6 p-4 md:p-6">
                <div className="flex flex-wrap items-start justify-between gap-3">
                    <Heading
                        title={t('Stock adjustments')}
                        description={t(
                            'Stock written off, and why, and stock found in a count. By the day each was posted to the books.',
                        )}
                    />
                    {canAdjust && (
                        <Button asChild>
                            <Link
                                href={create.url({
                                    query: { branch: list.branch_id },
                                })}
                            >
                                {t('Adjust stock')}
                            </Link>
                        </Button>
                    )}
                </div>
                <BranchPicker
                    branches={branches}
                    current={list.branch_id}
                    href={(id) =>
                        index.url({ query: { ...query(), branch: id } })
                    }
                />

                <Form
                    noValidate
                    {...index.form()}
                    className="flex flex-wrap items-end gap-4"
                >
                    {({ processing, errors }) => (
                        <>
                            <FormErrors errors={errors} />
                            <input
                                type="hidden"
                                name="branch"
                                value={list.branch_id}
                            />
                            <DateField
                                id="adjustments-from"
                                name="from"
                                label={t('From')}
                                defaultValue={list.from}
                                shown={(date) => t('From :date', { date })}
                                error={errors.from}
                            />
                            <DateField
                                id="adjustments-to"
                                name="to"
                                label={t('To')}
                                defaultValue={list.to}
                                shown={(date) =>
                                    t('Up to and including :date', { date })
                                }
                                error={errors.to}
                            />
                            <div className="grid gap-2 pb-7">
                                <Label htmlFor="adjustments-reason">
                                    {t('Reason')}
                                </Label>
                                <select
                                    id="adjustments-reason"
                                    name="reason"
                                    defaultValue={list.reason ?? ''}
                                    className={selectClass}
                                >
                                    <option value="">
                                        {t('Every reason')}
                                    </option>
                                    {reasons.map((one) => (
                                        <option key={one.key} value={one.key}>
                                            {one.label}
                                        </option>
                                    ))}
                                </select>
                                <InputError
                                    id="adjustments-reason-error"
                                    message={errors.reason}
                                />
                            </div>
                            <div className="pb-7">
                                <Button type="submit" disabled={processing}>
                                    {t('Show')}
                                </Button>
                            </div>
                        </>
                    )}
                </Form>

                {list.totals !== null && (
                    <dl className="grid max-w-xl grid-cols-2 gap-4 rounded-xl border p-4 text-sm">
                        <div>
                            <dt className="text-muted-foreground">
                                {t('Written off (₹)')}
                            </dt>
                            <dd className="text-lg font-semibold tabular-nums">
                                {formatRupees(list.totals.written_off_paise)}
                            </dd>
                        </div>
                        <div>
                            <dt className="text-muted-foreground">
                                {t('Found (₹)')}
                            </dt>
                            <dd className="text-lg font-semibold tabular-nums">
                                {formatRupees(list.totals.found_paise)}
                            </dd>
                        </div>
                    </dl>
                )}

                {list.rows.length === 0 ? (
                    <EmptyState
                        icon={<ClipboardList />}
                        title={t('No stock adjustments in these days')}
                        description={t(
                            'Choose other days, another reason or another branch.',
                        )}
                    />
                ) : (
                    <div className="overflow-x-auto rounded-xl border">
                        <table className="w-full text-left text-sm">
                            <caption className="sr-only">
                                {t('Stock adjustments, latest first')}
                            </caption>
                            <thead className="bg-muted text-muted-foreground">
                                <tr>
                                    <th
                                        scope="col"
                                        className="px-3 py-2 font-medium"
                                    >
                                        {t('Date')}
                                    </th>
                                    <th
                                        scope="col"
                                        className="hidden px-3 py-2 font-medium sm:table-cell"
                                    >
                                        {t('Voucher')}
                                    </th>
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
                                        {t('Quantity')}
                                    </th>
                                    {canSeeCost && (
                                        <th
                                            scope="col"
                                            className="hidden px-3 py-2 text-right font-medium whitespace-nowrap md:table-cell"
                                        >
                                            {t('Value (₹)')}
                                        </th>
                                    )}
                                    <th
                                        scope="col"
                                        className="hidden px-3 py-2 font-medium md:table-cell"
                                    >
                                        {t('Reason')}
                                    </th>
                                    <th
                                        scope="col"
                                        className="hidden px-3 py-2 font-medium lg:table-cell"
                                    >
                                        {t('By')}
                                    </th>
                                </tr>
                            </thead>
                            {list.rows.map((row) => (
                                <AdjustmentRows
                                    key={row.id}
                                    row={row}
                                    branchId={list.branch_id}
                                    canSeeCost={canSeeCost}
                                    locale={locale}
                                />
                            ))}
                        </table>
                    </div>
                )}

                {(list.later_page || list.next !== null) && (
                    <nav
                        aria-label={t('Pages of stock adjustments')}
                        className="flex gap-3 text-sm"
                    >
                        {list.later_page && (
                            <Link
                                href={index.url({ query: query() })}
                                className="underline underline-offset-4"
                            >
                                {t('First page')}
                            </Link>
                        )}
                        {list.next !== null && (
                            <Link
                                href={index.url({
                                    query: query({
                                        after_date: list.next.date,
                                        after: list.next.id,
                                    }),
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
 * One adjustment: a row for each item, with its date, voucher, reason and
 * who posted it on the first. Below md the reason goes under the item;
 * below sm the voucher goes under the date.
 */
function AdjustmentRows({
    row,
    branchId,
    canSeeCost,
    locale,
}: {
    row: Row;
    branchId: string;
    canSeeCost: boolean;
    locale: string;
}) {
    const { t } = useTrans();
    const span = row.lines.length;
    const voucher = (
        <span className="flex flex-wrap items-center gap-2">
            {row.link ? (
                <Link
                    href={show.url(row.voucher_id)}
                    className="font-medium underline-offset-4 hover:underline"
                >
                    {row.number}
                </Link>
            ) : (
                <span className="font-medium">{row.number}</span>
            )}
            {row.reversed && <Badge variant="outline">{t('Reversed')}</Badge>}
        </span>
    );
    const reason = (
        <>
            <span className="block">{row.reason_label}</span>
            {row.note !== null && (
                <span className="block whitespace-pre-line text-muted-foreground">
                    {row.note}
                </span>
            )}
        </>
    );

    return (
        <tbody className="border-t">
            {row.lines.map((line, i) => {
                return (
                    <tr
                        key={line.id}
                        className={cn(
                            'align-top',
                            row.reversed && 'text-muted-foreground',
                        )}
                    >
                        {i === 0 && (
                            <td rowSpan={span} className="px-3 py-2">
                                <span className="whitespace-nowrap">
                                    {formatCalendarDate(
                                        row.posting_date,
                                        locale,
                                    )}
                                </span>
                                {row.reported_late && (
                                    <span className="mt-1 block">
                                        <Badge variant="outline">
                                            {t('Dated :date, reported late', {
                                                date: formatCalendarDate(
                                                    row.document_date,
                                                    locale,
                                                ),
                                            })}
                                        </Badge>
                                    </span>
                                )}
                                <span className="mt-1 block sm:hidden">
                                    {voucher}
                                </span>
                            </td>
                        )}
                        {i === 0 && (
                            <td
                                rowSpan={span}
                                className="hidden px-3 py-2 whitespace-nowrap sm:table-cell"
                            >
                                {voucher}
                            </td>
                        )}
                        <td className="px-3 py-2">
                            <Link
                                href={ledger.url(line.variant_id, {
                                    query: { branch: branchId },
                                })}
                                className="underline-offset-4 hover:underline"
                            >
                                {line.variant === null
                                    ? line.item
                                    : `${line.item} (${line.variant})`}
                            </Link>
                            {i === 0 && (
                                <span className="mt-1 block text-muted-foreground md:hidden">
                                    {reason}
                                </span>
                            )}
                        </td>
                        <td className="px-3 py-2 text-right whitespace-nowrap tabular-nums">
                            {formatQuantity(
                                line.quantity,
                                line.unit,
                                line.per_unit,
                            )}
                        </td>
                        {canSeeCost && (
                            <td className="hidden px-3 py-2 text-right whitespace-nowrap tabular-nums md:table-cell">
                                {line.value_paise === null
                                    ? ''
                                    : formatRupees(line.value_paise)}
                            </td>
                        )}
                        {i === 0 && (
                            <td
                                rowSpan={span}
                                className="hidden px-3 py-2 md:table-cell"
                            >
                                {reason}
                            </td>
                        )}
                        {i === 0 && (
                            <td
                                rowSpan={span}
                                className="hidden px-3 py-2 lg:table-cell"
                            >
                                {row.who ?? t('the system')}
                            </td>
                        )}
                    </tr>
                );
            })}
        </tbody>
    );
}

AdjustmentsPage.layout = {
    breadcrumbs: [{ title: tk('Stock adjustments'), href: index() }],
};
