import { Head, Link } from '@inertiajs/react';
import {
    CreditNotePage,
    CreditNoteReceipt,
    PAGE_STYLES,
    UiTextProvider,
} from '@local-pos/ui';
import type { CopyKind, CreditNote, PageSize } from '@local-pos/ui';
import { useMemo } from 'react';
import { NOTE_KIND_LABELS } from '@/components/bills/bill-types';
import type { NoteKind } from '@/components/bills/bill-types';
import CopyPrinter from '@/components/bills/copy-printer';
import DeviceFigures from '@/components/bills/device-figures';
import type { DeviceFiguresData } from '@/components/bills/device-figures';
import type { DocumentAround } from '@/components/bills/document-details';
import DocumentDetails, { Row } from '@/components/bills/document-details';
import Heading from '@/components/heading';
import { formatCalendarDate } from '@/lib/dates';
import { tk, useTrans } from '@/lib/i18n';
import { formatRupees } from '@/lib/money';
import { creditNoteCopies, creditNotes, invoice } from '@/routes/bills';

type Props = {
    document: DocumentAround & {
        note: CreditNote;
        /** SGST, or UTGST in a union territory. */
        levy: string;
        invoice_id: string;
        kind: NoteKind;
        /** An exchange's new bill, which this note paid part of. */
        settled_bill: { id: string; number: string } | null;
        copies: CopyKind[];
        /** Where a counter app's figures and the server's part (ADR 0044). */
        device_figures: DeviceFiguresData | null;
    };
};

/**
 * One credit note in the back office (ADR 0043, S8): as it printed, the
 * bill it was against, an exchange's new bill, and around it the counter,
 * shift, voucher and review flags. A copy is marked "Copy" and recorded
 * before it prints.
 */
export default function CreditNoteView({ document }: Props) {
    const { t, tc, locale } = useTrans();
    const text = useMemo(() => ({ t, tc }), [t, tc]);
    const formatDate = (date: string) => formatCalendarDate(date, locale);
    const note = document.note;
    const title = t('Credit note :number', { number: document.number });

    return (
        <UiTextProvider text={text}>
            <Head title={title} />
            <div className="flex flex-1 flex-col gap-6 p-4 md:p-6 print:p-0">
                <div className="flex flex-col gap-6 print:hidden">
                    <Heading
                        title={title}
                        description={
                            document.settled_bill === null
                                ? t('A return')
                                : t('An exchange')
                        }
                    />
                    <DocumentDetails document={document}>
                        <Row term={t('Against bill')}>
                            <Link
                                href={invoice.url(document.invoice_id)}
                                className="underline underline-offset-4"
                            >
                                {note.original.number}
                            </Link>
                            <span className="block text-muted-foreground">
                                {formatDate(note.original.date)}
                            </span>
                        </Row>
                        {document.settled_bill !== null && (
                            <Row term={t('Exchanged for')}>
                                <Link
                                    href={invoice.url(document.settled_bill.id)}
                                    className="underline underline-offset-4"
                                >
                                    {document.settled_bill.number}
                                </Link>
                            </Row>
                        )}
                        <Row term={t('GST')}>
                            {t(NOTE_KIND_LABELS[document.kind])}
                        </Row>
                        <Row term={t('Total (₹)')}>
                            <span className="text-lg font-semibold tabular-nums">
                                {formatRupees(note.totals.total_paise)}
                            </span>
                        </Row>
                    </DocumentDetails>

                    {document.device_figures && (
                        <DeviceFigures figures={document.device_figures} note />
                    )}

                    <section aria-labelledby="note-as-printed">
                        <h2 id="note-as-printed" className="mb-2 font-semibold">
                            {t('As it printed')}
                        </h2>
                        <div className="max-w-sm rounded-md border p-3">
                            <CreditNoteReceipt
                                note={note}
                                levy={document.levy}
                                counterName={document.counter.name}
                                paper="80mm"
                                formatDate={formatDate}
                            />
                        </div>
                    </section>
                </div>

                {document.may_reprint && (
                    <CopyPrinter
                        allowed={document.copies}
                        defaultPaper={document.paper}
                        printed={document.printed}
                        url={creditNoteCopies.url(document.id)}
                        render={(copy, paper) =>
                            paper === 'a4' || paper === 'a5' ? (
                                <>
                                    <style>
                                        {PAGE_STYLES[paper as PageSize]}
                                    </style>
                                    <CreditNotePage
                                        note={note}
                                        levy={document.levy}
                                        counterName={document.counter.name}
                                        size={paper as PageSize}
                                        formatDate={formatDate}
                                        copy={copy}
                                    />
                                </>
                            ) : (
                                <>
                                    <style>{'@page { margin: 0; }'}</style>
                                    <CreditNoteReceipt
                                        note={note}
                                        levy={document.levy}
                                        counterName={document.counter.name}
                                        paper={paper}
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

CreditNoteView.layout = {
    breadcrumbs: [{ title: tk('Credit notes'), href: creditNotes() }],
};
