import { EmptyState } from '@local-pos/ui';
import { Head, Link } from '@inertiajs/react';
import { Receipt } from 'lucide-react';
import BillFilters, {
    ListPages,
    ReviewBadges,
} from '@/components/bills/bill-filters';
import type { BillListData, InvoiceRow } from '@/components/bills/bill-types';
import {
    INVOICE_KIND_LABELS,
    MODE_LABELS,
} from '@/components/bills/bill-types';
import type { BranchOption } from '@/components/branch-picker';
import Heading from '@/components/heading';
import { Badge } from '@/components/ui/badge';
import { formatCalendarDate, formatTime } from '@/lib/dates';
import { tk, useTrans } from '@/lib/i18n';
import { formatRupees } from '@/lib/money';
import { index, invoice } from '@/routes/bills';

type Props = {
    branches: BranchOption[];
    list: BillListData<InvoiceRow> | null;
};

/**
 * A branch's bills (ADR 0043, S8), newest first, filtered by days,
 * counter, shift, kind, payment, customer and review flags, with the
 * count and total of every bill the filters find.
 */
export default function BillsPage({ branches, list }: Props) {
    const { t, locale } = useTrans();

    return (
        <>
            <Head title={t('Bills')} />
            <div className="flex flex-1 flex-col gap-6 p-4 md:p-6">
                <Heading
                    title={t('Bills')}
                    description={t(
                        'Every bill saved at your counters. A saved bill never changes: a return or an exchange is a credit note against it.',
                    )}
                />
                {list === null ? (
                    <EmptyState
                        icon={<Receipt />}
                        title={t('No branch to show')}
                        description={t(
                            'You can see bills only at the branches or counters where your role allows it.',
                        )}
                    />
                ) : (
                    <>
                        <BillFilters
                            idPrefix="bills"
                            branches={branches}
                            list={list}
                            route={index}
                            kinds={INVOICE_KIND_LABELS}
                            modes={MODE_LABELS}
                            flags={[
                                'any',
                                'reported_late',
                                'over_credit_limit',
                                'figures_differ',
                                'cash_receipt_limit',
                                ...(list.see_cost ? ['sold_without_cost'] : []),
                            ]}
                            noun={t('Bills')}
                        />
                        {list.rows.length === 0 ? (
                            <EmptyState
                                icon={<Receipt />}
                                title={t('No bills found')}
                                description={t(
                                    'Choose other days, or fewer filters.',
                                )}
                            />
                        ) : (
                            <BillTable list={list} locale={locale} />
                        )}
                        <ListPages
                            list={list}
                            route={index}
                            label={t('Pages of bills')}
                        />
                    </>
                )}
            </div>
        </>
    );
}

function BillTable({
    list,
    locale,
}: {
    list: BillListData<InvoiceRow>;
    locale: string;
}) {
    const { t } = useTrans();
    const counterName = (id: string) =>
        list.counters.find((one) => one.id === id)?.name ?? '';

    return (
        <div className="overflow-x-auto rounded-xl border">
            <table className="w-full text-left text-sm">
                <caption className="sr-only">
                    {t('Bills, newest first')}
                </caption>
                <thead className="bg-muted text-muted-foreground">
                    <tr>
                        <th scope="col" className="px-3 py-2 font-medium">
                            {t('Number')}
                        </th>
                        <th scope="col" className="px-3 py-2 font-medium">
                            {t('Date')}
                        </th>
                        <th
                            scope="col"
                            className="hidden px-3 py-2 font-medium md:table-cell"
                        >
                            {t('Counter')}
                        </th>
                        <th scope="col" className="px-3 py-2 font-medium">
                            {t('Customer')}
                        </th>
                        <th
                            scope="col"
                            className="hidden px-3 py-2 font-medium lg:table-cell"
                        >
                            {t('Paid by')}
                        </th>
                        <th
                            scope="col"
                            className="px-3 py-2 text-right font-medium whitespace-nowrap"
                        >
                            {t('Total (₹)')}
                        </th>
                    </tr>
                </thead>
                <tbody>
                    {list.rows.map((row) => (
                        <tr key={row.id} className="border-t align-top">
                            <td className="px-3 py-2">
                                <Link
                                    href={invoice.url(row.id)}
                                    className="font-medium whitespace-nowrap underline-offset-4 hover:underline"
                                >
                                    {row.number}
                                </Link>
                                <span className="mt-1 flex flex-wrap gap-1">
                                    {row.kind !== null && (
                                        <span className="text-muted-foreground">
                                            {t(INVOICE_KIND_LABELS[row.kind])}
                                        </span>
                                    )}
                                    {row.exchange && (
                                        <Badge variant="secondary">
                                            {t('Exchange')}
                                        </Badge>
                                    )}
                                    {row.returned !== 'none' && (
                                        <Badge variant="secondary">
                                            {row.returned === 'full'
                                                ? t('Returned')
                                                : t('Partly returned')}
                                        </Badge>
                                    )}
                                    <ReviewBadges flags={row.flags} />
                                </span>
                            </td>
                            <td className="px-3 py-2 whitespace-nowrap">
                                {formatCalendarDate(row.document_date, locale)}
                                <span className="block text-muted-foreground">
                                    {formatTime(row.issued_at, locale)}
                                </span>
                            </td>
                            <td className="hidden px-3 py-2 md:table-cell">
                                {counterName(row.counter_id)}
                                {row.cashier !== null && (
                                    <span className="block text-muted-foreground">
                                        {row.cashier}
                                    </span>
                                )}
                            </td>
                            <td className="px-3 py-2">
                                {row.buyer_name ?? t('Walk-in customer')}
                                {row.buyer_gstin !== null && (
                                    <span className="block text-muted-foreground">
                                        {row.buyer_gstin}
                                    </span>
                                )}
                            </td>
                            <td className="hidden px-3 py-2 lg:table-cell">
                                {row.modes
                                    .map((mode) => t(MODE_LABELS[mode] ?? mode))
                                    .join(', ')}
                            </td>
                            <td className="px-3 py-2 text-right tabular-nums">
                                {formatRupees(row.total_paise)}
                            </td>
                        </tr>
                    ))}
                </tbody>
            </table>
        </div>
    );
}

BillsPage.layout = {
    breadcrumbs: [{ title: tk('Bills'), href: index() }],
};
