import { Head, Link } from '@inertiajs/react';
import {
    InvoicePage,
    PAGE_STYLES,
    ReceiptPreview,
    UiTextProvider,
    originalFor,
} from '@local-pos/ui';
import type {
    CopyKind,
    DocumentKind,
    PreviewBill,
    ReceiptHeader,
} from '@local-pos/ui';
import { useMemo } from 'react';
import { INVOICE_KIND_LABELS } from '@/components/bills/bill-types';
import CopyPrinter, { pageSize } from '@/components/bills/copy-printer';
import DeviceFigures from '@/components/bills/device-figures';
import type { DeviceFiguresData } from '@/components/bills/device-figures';
import type { DocumentAround } from '@/components/bills/document-details';
import DocumentDetails, { Row } from '@/components/bills/document-details';
import Heading from '@/components/heading';
import { Badge } from '@/components/ui/badge';
import { formatCalendarDate } from '@/lib/dates';
import { tk, useTrans } from '@/lib/i18n';
import { formatRupees } from '@/lib/money';
import { creditNote, index, invoiceCopies } from '@/routes/bills';

type Props = {
    document: DocumentAround & {
        kind: DocumentKind;
        /** It printed "Original for recipient" when saved (Rule 48). */
        printed_original: boolean;
        /** A counter app's bill whose figures differ from the server's (ADR 0044). */
        device_figures: DeviceFiguresData | null;
        header: ReceiptHeader;
        bill: PreviewBill;
        payments: {
            mode: string;
            amount_paise: number;
            tendered_paise: number | null;
            credit_note_number: string | null;
        }[];
        /** Returned against it, newest first. */
        credit_notes: {
            id: string;
            number: string;
            document_date: string;
            total_paise: number;
        }[];
        /** An exchange's new bill: the credit notes that paid part or all of it. */
        exchange_notes: { id: string; number: string }[];
        copies: CopyKind[];
    };
};

/**
 * One bill in the back office (ADR 0043, S8): as it printed, with the
 * shop's details as issued, and around it the counter, shift, voucher,
 * review flags, credit notes against it, and the copies printed since.
 * A copy is marked and recorded before it prints.
 */
export default function InvoiceView({ document }: Props) {
    const { t, tc, locale } = useTrans();
    const text = useMemo(() => ({ t, tc }), [t, tc]);
    const formatDate = (date: string) => formatCalendarDate(date, locale);
    const modeLabels: Record<string, string> = {
        cash: t('Cash'),
        upi: t('UPI'),
        card: t('Card'),
        credit: t('Credit (pay later)'),
    };
    const payments = document.payments.map((payment) => ({
        modeLabel:
            payment.mode === 'exchange'
                ? t('Credit note :number', {
                      number: payment.credit_note_number ?? '',
                  })
                : (modeLabels[payment.mode] ?? payment.mode),
        amountPaise: payment.amount_paise,
        tenderedPaise: payment.tendered_paise,
    }));
    const title = t('Bill :number', { number: document.number });

    return (
        <UiTextProvider text={text}>
            <Head title={title} />
            <div className="flex flex-1 flex-col gap-6 p-4 md:p-6 print:p-0">
                <div className="flex flex-wrap items-start justify-between gap-4 print:hidden">
                    <Heading
                        title={title}
                        description={t(INVOICE_KIND_LABELS[document.kind])}
                    />
                    {document.exchange_notes.length > 0 && (
                        <Badge variant="secondary">{t('Exchange')}</Badge>
                    )}
                </div>
                <div className="flex flex-col gap-6 print:hidden">
                    <DocumentDetails document={document}>
                        <Row term={t('Total (₹)')}>
                            <span className="text-lg font-semibold tabular-nums">
                                {formatRupees(document.bill.totals.total_paise)}
                            </span>
                        </Row>
                        {document.exchange_notes.length > 0 && (
                            <Row
                                term={
                                    paidByNotesAlone(document)
                                        ? t('Paid in full by')
                                        : t('Part paid by')
                                }
                            >
                                <NoteLinks notes={document.exchange_notes} />
                            </Row>
                        )}
                    </DocumentDetails>

                    {document.device_figures && (
                        <DeviceFigures figures={document.device_figures} />
                    )}

                    {document.credit_notes.length > 0 && (
                        <section
                            aria-labelledby="bill-returns"
                            className="space-y-2"
                        >
                            <h2 id="bill-returns" className="font-semibold">
                                {t('Credit notes against this bill')}
                            </h2>
                            <ul className="grid gap-1 text-sm">
                                {document.credit_notes.map((note) => (
                                    <li key={note.id}>
                                        <Link
                                            href={creditNote.url(note.id)}
                                            className="underline underline-offset-4"
                                        >
                                            {note.number}
                                        </Link>{' '}
                                        {t(':date, ₹:amount', {
                                            date: formatDate(
                                                note.document_date,
                                            ),
                                            amount: formatRupees(
                                                note.total_paise,
                                            ),
                                        })}
                                    </li>
                                ))}
                            </ul>
                        </section>
                    )}

                    <section aria-labelledby="bill-as-printed">
                        <h2 id="bill-as-printed" className="mb-2 font-semibold">
                            {t('As it printed')}
                        </h2>
                        <div className="max-w-sm rounded-md border p-3">
                            <ReceiptPreview
                                header={document.header}
                                bill={document.bill}
                                counterName={document.counter.name}
                                paper="80mm"
                                number={document.number}
                                payments={payments}
                                formatDate={formatDate}
                                copy={
                                    document.printed_original
                                        ? originalFor(document.kind)
                                        : undefined
                                }
                            />
                        </div>
                    </section>
                </div>

                {document.may_reprint && (
                    <CopyPrinter
                        allowed={document.copies}
                        defaultPaper={document.paper}
                        printed={document.printed}
                        url={invoiceCopies.url(document.id)}
                        render={(copy, paper) =>
                            paper === 'a4' || paper === 'a5' ? (
                                <>
                                    <style>
                                        {PAGE_STYLES[pageSize(paper)]}
                                    </style>
                                    <InvoicePage
                                        header={document.header}
                                        bill={document.bill}
                                        number={document.number}
                                        counterName={document.counter.name}
                                        payments={payments}
                                        size={pageSize(paper)}
                                        formatDate={formatDate}
                                        copy={copy}
                                    />
                                </>
                            ) : (
                                <>
                                    <style>{'@page { margin: 0; }'}</style>
                                    <ReceiptPreview
                                        header={document.header}
                                        bill={document.bill}
                                        counterName={document.counter.name}
                                        paper={paper}
                                        number={document.number}
                                        payments={payments}
                                        formatDate={formatDate}
                                        copy={copy}
                                    />
                                </>
                            )
                        }
                    />
                )}
            </div>
        </UiTextProvider>
    );
}

/**
 * An exchange's new bill paid in full by its credit notes (an even exchange,
 * or one where the return was the larger) says "Paid in full by", not
 * "Part paid by".
 */
function paidByNotesAlone(document: Props['document']): boolean {
    const byNotes = document.payments
        .filter((payment) => payment.mode === 'exchange')
        .reduce((sum, payment) => sum + payment.amount_paise, 0);

    return byNotes === document.bill.totals.total_paise;
}

function NoteLinks({ notes }: { notes: { id: string; number: string }[] }) {
    return (
        <span className="flex flex-wrap gap-2">
            {notes.map((note) => (
                <Link
                    key={note.id}
                    href={creditNote.url(note.id)}
                    className="underline underline-offset-4"
                >
                    {note.number}
                </Link>
            ))}
        </span>
    );
}

InvoiceView.layout = {
    breadcrumbs: [{ title: tk('Bills'), href: index() }],
};
