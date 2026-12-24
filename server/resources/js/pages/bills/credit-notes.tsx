import { EmptyState, REFUND_LABELS } from '@local-pos/ui';
import { Head, Link } from '@inertiajs/react';
import { ReceiptText } from 'lucide-react';
import BillFilters, {
    ListPages,
    ReviewBadges,
} from '@/components/bills/bill-filters';
import type { BillListData, NoteRow } from '@/components/bills/bill-types';
import { NOTE_KIND_LABELS } from '@/components/bills/bill-types';
import type { BranchOption } from '@/components/branch-picker';
import Heading from '@/components/heading';
import { formatCalendarDate, formatTime } from '@/lib/dates';
import { tk, useTrans } from '@/lib/i18n';
import { formatRupees } from '@/lib/money';
import { creditNote, creditNotes, invoice } from '@/routes/bills';

type Props = {
    branches: BranchOption[];
    list: BillListData<NoteRow> | null;
};

/**
 * A branch's credit notes (ADR 0043, S8): returns and exchanges, newest
 * first, each with the bill it was against and, for an exchange, the new
 * bill it settled.
 */
export default function CreditNotesPage({ branches, list }: Props) {
    const { t, locale } = useTrans();

    return (
        <>
            <Head title={t('Credit notes')} />
            <div className="flex flex-1 flex-col gap-6 p-4 md:p-6">
                <Heading
                    title={t('Credit notes')}
                    description={t(
                        'Every return and exchange taken at your counters, against the bill it came from.',
                    )}
                />
                {list === null ? (
                    <EmptyState
                        icon={<ReceiptText />}
                        title={t('No branch to show')}
                        description={t(
                            'You can see bills only at the branches or counters where your role allows it.',
                        )}
                    />
                ) : (
                    <>
                        <BillFilters
                            idPrefix="notes"
                            branches={branches}
                            list={list}
                            route={creditNotes}
                            kinds={NOTE_KIND_LABELS}
                            modes={REFUND_LABELS}
                            flags={[
                                'any',
                                'reported_late',
                                'itc_reversal_pending',
                                'figures_differ',
                            ]}
                            noun={t('Credit notes')}
                        />
                        {list.rows.length === 0 ? (
                            <EmptyState
                                icon={<ReceiptText />}
                                title={t('No credit notes found')}
                                description={t(
                                    'Choose other days, or fewer filters.',
                                )}
                            />
                        ) : (
                            <NoteTable list={list} locale={locale} />
                        )}
                        <ListPages
                            list={list}
                            route={creditNotes}
                            label={t('Pages of credit notes')}
                        />
                    </>
                )}
            </div>
        </>
    );
}

function NoteTable({
    list,
    locale,
}: {
    list: BillListData<NoteRow>;
    locale: string;
}) {
    const { t } = useTrans();
    const counterName = (id: string) =>
        list.counters.find((one) => one.id === id)?.name ?? '';

    return (
        <div className="overflow-x-auto rounded-xl border">
            <table className="w-full text-left text-sm">
                <caption className="sr-only">
                    {t('Credit notes, newest first')}
                </caption>
                <thead className="bg-muted text-muted-foreground">
                    <tr>
                        <th scope="col" className="px-3 py-2 font-medium">
                            {t('Number')}
                        </th>
                        <th scope="col" className="px-3 py-2 font-medium">
                            {t('Date')}
                        </th>
                        <th scope="col" className="px-3 py-2 font-medium">
                            {t('Against bill')}
                        </th>
                        <th
                            scope="col"
                            className="hidden px-3 py-2 font-medium md:table-cell"
                        >
                            {t('Counter')}
                        </th>
                        <th
                            scope="col"
                            className="hidden px-3 py-2 font-medium md:table-cell"
                        >
                            {t('Customer')}
                        </th>
                        <th
                            scope="col"
                            className="hidden px-3 py-2 font-medium lg:table-cell"
                        >
                            {t('Refunded by')}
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
                                    href={creditNote.url(row.id)}
                                    className="font-medium whitespace-nowrap underline-offset-4 hover:underline"
                                >
                                    {row.number}
                                </Link>
                                <span className="mt-1 flex flex-wrap gap-1">
                                    <span className="text-muted-foreground">
                                        {t(NOTE_KIND_LABELS[row.kind])}
                                    </span>
                                    <ReviewBadges flags={row.flags} />
                                </span>
                            </td>
                            <td className="px-3 py-2 whitespace-nowrap">
                                {formatCalendarDate(row.document_date, locale)}
                                <span className="block text-muted-foreground">
                                    {formatTime(row.issued_at, locale)}
                                </span>
                            </td>
                            <td className="px-3 py-2">
                                <Link
                                    href={invoice.url(row.invoice.id)}
                                    className="whitespace-nowrap underline underline-offset-4"
                                >
                                    {row.invoice.number}
                                </Link>
                                {row.settled_bill !== null && (
                                    <span className="block">
                                        {t('Exchanged for')}{' '}
                                        <Link
                                            href={invoice.url(
                                                row.settled_bill.id,
                                            )}
                                            className="whitespace-nowrap underline underline-offset-4"
                                        >
                                            {row.settled_bill.number}
                                        </Link>
                                    </span>
                                )}
                            </td>
                            <td className="hidden px-3 py-2 md:table-cell">
                                {counterName(row.counter_id)}
                                {row.cashier !== null && (
                                    <span className="block text-muted-foreground">
                                        {row.cashier}
                                    </span>
                                )}
                            </td>
                            <td className="hidden px-3 py-2 md:table-cell">
                                {row.buyer_name ?? t('Walk-in customer')}
                                {row.buyer_gstin !== null && (
                                    <span className="block text-muted-foreground">
                                        {row.buyer_gstin}
                                    </span>
                                )}
                            </td>
                            <td className="hidden px-3 py-2 lg:table-cell">
                                {row.modes
                                    .map((mode) =>
                                        t(REFUND_LABELS[mode] ?? mode),
                                    )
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

CreditNotesPage.layout = {
    breadcrumbs: [{ title: tk('Credit notes'), href: creditNotes() }],
};
