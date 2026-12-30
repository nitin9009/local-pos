import { useId } from 'react';
import type { CSSProperties } from 'react';
import { cn } from '../cn';
import { useUiText } from '../text';
import { CreditNotePage, CreditNoteReceipt } from './credit-note';
import { originalFor } from './copy-mark';
import type { CopyMark } from './copy-mark';
import { InvoicePage, PAGE_STYLES } from './invoice-page';
import type { PageSize } from './invoice-page';
import { ReceiptPreview } from './receipt-preview';
import { ReprintConfirm, useReprintAsk } from './reprint';
import type {
    CounterCustomer,
    CounterLookup,
    ExchangeSaveAnswer,
    ExchangeSaveRequest,
    PreviewAnswer,
    PreviewRequest,
    SavedExchange,
    BillingTill,
} from './types';

const button =
    'inline-flex h-10 items-center justify-center rounded-md border border-border px-4 text-sm font-medium outline-none hover:bg-accent focus-visible:ring-2 focus-visible:ring-ring disabled:opacity-50';
const primary =
    'inline-flex h-10 items-center justify-center rounded-md bg-primary px-4 text-sm font-medium text-primary-foreground outline-none hover:bg-primary/90 focus-visible:ring-2 focus-visible:ring-ring disabled:opacity-50';

/**
 * What the return screen needs to take an exchange (W2b-2): the billing
 * screen's own calls for the new bill, the returned bill's customer, and
 * the save of both documents. Given only where the user may also bill.
 */
export type ExchangeTools = {
    lookup: (text: string) => Promise<CounterLookup>;
    preview: (request: PreviewRequest) => Promise<PreviewAnswer>;
    upiQr: (amountPaise: number) => Promise<string | null>;
    /** The returned bill's customer, with GSTIN and state, never the phone. */
    customerOf: (invoiceId: string) => Promise<CounterCustomer | null>;
    save: (request: ExchangeSaveRequest) => Promise<ExchangeSaveAnswer>;
};

/** Which of an exchange's documents print, and how. */
export type ExchangePrint = {
    documents: 'both' | 'note' | 'bill';
    format: 'receipt' | PageSize;
    /** Asking again prints again. */
    count: number;
    /** A reprinted document's marking (A1b-1); none on an original. */
    copies?: { note?: CopyMark; bill?: CopyMark };
};

/** How many times each of an exchange's documents has printed. */
export type ExchangePrints = { note: number; bill: number };

/**
 * A saved exchange: the credit note, then the new bill, on screen and in
 * one print job, with a page break between them (`break-after: page`) so
 * the roll is cut or fed between the two. Either one prints again on its
 * own, the new bill too in case the break doesn't cut cleanly; A4 and A5
 * copies print both.
 *
 * Focus starts on "New return" (A1b-1). Not yet printed, "Print both"
 * prints the originals; after that, each "Print …" asks first and prints
 * copies once `onReprint` has recorded each document.
 */
export function SavedExchangeView({
    saved,
    till,
    job,
    prints,
    onPrint,
    onReprint,
    onNewReturn,
    onClose,
    formatDate,
}: {
    saved: SavedExchange;
    till: BillingTill;
    job: ExchangePrint | null;
    prints: ExchangePrints;
    onPrint: (
        documents: ExchangePrint['documents'],
        format: ExchangePrint['format'],
    ) => void;
    /** Records and prints a reprint; without it, none is offered. */
    onReprint?: (documents: ExchangePrint['documents']) => Promise<void>;
    onNewReturn: () => void;
    onClose: () => void;
    formatDate: (date: string) => string;
}) {
    const { t, tc } = useUiText();
    const id = useId();
    const again = useReprintAsk<ExchangePrint['documents']>(onReprint);
    const printed = prints.note > 0 || prints.bill > 0;
    const asked = again.asking;
    const noteCount = tc(
        'This credit note has printed :count time.|This credit note has printed :count times.',
        prints.note,
    );
    const billCount = tc(
        'This bill has printed :count time.|This bill has printed :count times.',
        prints.bill,
    );
    const { note, invoice } = saved;
    const format = job?.format ?? 'receipt';
    const documents = job?.documents ?? 'both';
    const printsNote = documents !== 'bill';
    const printsBill = documents !== 'note';
    const registered = (invoice.bill.buyer?.gstin ?? null) !== null;
    const modeLabels: Record<string, string> = {
        cash: t('Cash'),
        upi: t('UPI'),
        card: t('Card'),
        credit: t('Credit (pay later)'),
    };
    const payments = invoice.payments.map((payment) => ({
        modeLabel:
            payment.mode === 'exchange'
                ? t('Credit note :number', {
                      number: payment.credit_note_number ?? note.number,
                  })
                : (modeLabels[payment.mode] ?? payment.mode),
        amountPaise: payment.amount_paise,
        tenderedPaise: payment.tendered_paise,
    }));
    // Between the two documents when both print: the roll is cut or fed.
    const pageBreak: CSSProperties =
        documents === 'both' ? { breakAfter: 'page' } : {};

    return (
        <section
            aria-labelledby={id}
            className="rounded-md border border-border p-3 print:border-0 print:p-0"
        >
            <style>
                {format === 'receipt'
                    ? '@page { margin: 0; }'
                    : PAGE_STYLES[format]}
            </style>
            <div className="mb-2 flex flex-wrap items-center justify-between gap-2 print:hidden">
                <div role="status">
                    <h2 id={id} className="text-sm font-medium">
                        {t('Saved: credit note :note and bill :bill', {
                            note: note.number,
                            bill: invoice.number,
                        })}
                    </h2>
                    {registered && (
                        <p className="text-sm">
                            {t(
                                'A bill to a GST-registered buyer: print an A4 copy for them to sign.',
                            )}
                        </p>
                    )}
                    {!printed && (
                        <p className="text-sm">
                            {t(
                                'Not printed: the counter wasn’t the window in front when the exchange was saved.',
                            )}
                        </p>
                    )}
                </div>
                <div className="flex flex-wrap gap-2">
                    {!printed ? (
                        <button
                            type="button"
                            className={button}
                            onClick={() => onPrint('both', 'receipt')}
                        >
                            {t('Print both')}
                        </button>
                    ) : (
                        onReprint !== undefined && (
                            <>
                                <button
                                    type="button"
                                    className={button}
                                    aria-expanded={asked === 'both'}
                                    onClick={(event) =>
                                        again.ask('both', event.currentTarget)
                                    }
                                >
                                    {t('Print both again')}
                                </button>
                                <button
                                    type="button"
                                    className={button}
                                    aria-expanded={asked === 'bill'}
                                    onClick={(event) =>
                                        again.ask('bill', event.currentTarget)
                                    }
                                >
                                    {t('Print the new bill')}
                                </button>
                                <button
                                    type="button"
                                    className={button}
                                    aria-expanded={asked === 'note'}
                                    onClick={(event) =>
                                        again.ask('note', event.currentTarget)
                                    }
                                >
                                    {t('Print the credit note')}
                                </button>
                            </>
                        )
                    )}
                    <button
                        type="button"
                        className={registered ? primary : button}
                        onClick={() => onPrint('both', 'A4')}
                    >
                        {t('Print A4 copies')}
                    </button>
                    <button
                        type="button"
                        className={button}
                        onClick={() => onPrint('both', 'A5')}
                    >
                        {t('Print A5 copies')}
                    </button>
                    <button
                        type="button"
                        autoFocus
                        className={registered ? button : primary}
                        onClick={onNewReturn}
                    >
                        {t('New return')}
                    </button>
                    <button type="button" className={button} onClick={onClose}>
                        {t('Back to billing')}
                    </button>
                </div>
                {asked !== null && (
                    <ReprintConfirm
                        counts={[
                            ...(asked === 'bill' ? [] : [noteCount]),
                            ...(asked === 'note' ? [] : [billCount]),
                        ]}
                        busy={again.recording}
                        refusal={again.refusal}
                        onConfirm={() => void again.confirm()}
                        onCancel={again.close}
                    />
                )}
            </div>
            <div className="flex flex-wrap items-start gap-4 print:block">
                <div
                    data-document="note"
                    className={cn(
                        (format !== 'receipt' || !printsNote) && 'print:hidden',
                    )}
                    style={pageBreak}
                >
                    <CreditNoteReceipt
                        note={note}
                        levy={till.receipt.intra_state_levy}
                        counterName={till.name}
                        paper={till.paper}
                        formatDate={formatDate}
                        copy={job?.copies?.note}
                    />
                </div>
                <div
                    data-document="bill"
                    className={cn(
                        (format !== 'receipt' || !printsBill) && 'print:hidden',
                    )}
                >
                    <ReceiptPreview
                        header={till.receipt}
                        bill={invoice.bill}
                        counterName={till.name}
                        paper={till.paper}
                        number={invoice.number}
                        payments={payments}
                        formatDate={formatDate}
                        copy={
                            job?.copies?.bill ??
                            originalFor(invoice.bill.document_kind)
                        }
                    />
                </div>
            </div>
            {format !== 'receipt' && (
                <>
                    <div className="hidden print:block" style={pageBreak}>
                        <CreditNotePage
                            note={note}
                            levy={till.receipt.intra_state_levy}
                            counterName={till.name}
                            size={format}
                            formatDate={formatDate}
                        />
                    </div>
                    <InvoicePage
                        header={till.receipt}
                        bill={invoice.bill}
                        number={invoice.number}
                        counterName={till.name}
                        payments={payments}
                        size={format}
                        formatDate={formatDate}
                        className="hidden print:block"
                        copy={originalFor(invoice.bill.document_kind)}
                    />
                </>
            )}
        </section>
    );
}
