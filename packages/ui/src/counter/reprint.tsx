import { useEffect, useId, useRef, useState } from 'react';
import { useUiText } from '../text';
import type { CopyMark } from './copy-mark';
import type { PageSize } from './invoice-page';

const button =
    'inline-flex h-10 items-center justify-center rounded-md border border-border px-4 text-sm font-medium outline-none hover:bg-accent focus-visible:ring-2 focus-visible:ring-ring disabled:opacity-50';
const primary =
    'inline-flex h-10 items-center justify-center rounded-md bg-primary px-4 text-sm font-medium text-primary-foreground outline-none hover:bg-primary/90 focus-visible:ring-2 focus-visible:ring-ring disabled:opacity-50';

/** A document saved at the counter, to print again. */
export type ReprintDocument = {
    document: 'invoice' | 'credit_note';
    id: string;
};

/** A reprint as the server recorded it. */
export type ReprintRecorded = {
    /** The server's time of the reprint, formatted for the band. */
    printed: string;
    /** How many times the document has printed now: the original once, then every reprint. */
    prints: number;
};

/**
 * Records a reprint before it prints (A1b-1, ADR 0047 §5): who, when,
 * which document, and the count. Throws when it can't be recorded; then
 * nothing prints.
 */
export type RecordReprint = (
    document: ReprintDocument,
) => Promise<ReprintRecorded>;

/**
 * Thrown by an `onReprint` that was refused for a reason the user should
 * read (already translated), such as the counter app's printer being off.
 * Anything else thrown shows the general "couldn't be recorded" sentence.
 */
export class ReprintRefusal extends Error {
    constructor(
        message: string,
        /** The refusal's key, where the counter app's printing gave one. */
        readonly key?: string,
    ) {
        super(message);
    }
}

/**
 * Whether a refused print left its token to use again (A5-2): a reprint
 * pressed too soon, a window not in front, or another print still going.
 * Any other refusal spent it.
 */
export function keptToken(key: string | undefined): boolean {
    return key === 'too_soon' || key === 'not_in_front' || key === 'busy';
}

/** A bill the counter app printed, or whose page copy opens to print. */
export type BillPrinted = {
    /** How many times the bill has printed now: 1 for the original. */
    prints: number;
    /** When, as a reprint shows it. */
    printed: string;
    /** Whether the job opened the cash drawer. */
    drawer: boolean;
};

/**
 * The counter app's printing (A5-2): receipts on its receipt printer, and
 * A4 or A5 copies through the page's print dialog, each recorded on the
 * PC. `begin` starts an action from the click or key that asked for it
 * (or as the reprint question opens); `print` prints with its token, and
 * answers once the printer has the receipt. Both throw a `ReprintRefusal`
 * with the reason, already translated.
 */
export type ReceiptPrinter = {
    begin: (purpose: 'print' | 'reprint', billId: string) => Promise<string>;
    print: (job: {
        token: string;
        purpose: 'print' | 'reprint';
        billId: string;
        format: 'receipt' | PageSize;
        nothingCameOut: boolean;
    }) => Promise<BillPrinted>;
};

/**
 * What an exchange's job printed on the counter app (A7-2b): each
 * document's count, or null for the one that didn't print.
 */
export type ExchangePrinted = {
    note: BillPrinted | null;
    bill: BillPrinted | null;
};

/**
 * The counter app's printing of a saved exchange (A7-2b): both documents
 * in one job (the credit note, cut, then the new bill), or either one on
 * its own. `begin` starts the action for the document it prints: the
 * note's ID for both or the note, the bill's for the bill alone. Throws a
 * `ReprintRefusal`, already translated.
 */
export type ExchangePrinter = {
    begin: (
        purpose: 'print' | 'reprint',
        documentId: string,
    ) => Promise<string>;
    print: (job: {
        token: string;
        purpose: 'print' | 'reprint';
        documents: 'both' | 'note' | 'bill';
        noteId: string;
        billId: string;
        format: 'receipt' | PageSize;
        nothingCameOut: boolean;
    }) => Promise<ExchangePrinted>;
};

/** A saved document printing on the counter app's receipt printer, or why it didn't. */
export type ReceiptPrintState =
    | { kind: 'printing' }
    | {
          kind: 'failed';
          /** Why, already translated. */
          reason: string;
          /** Cash moved: the drawer didn't open either. */
          drawer: boolean;
      }
    | null;

/** The promise, with its refusal caught where it is awaited later. */
export function quietly<T>(promise: Promise<T>): Promise<T> {
    promise.catch(() => undefined);

    return promise;
}

/** A reprint's marking: a plain copy, with the band's time. */
export function reprintMark(recorded: ReprintRecorded): CopyMark {
    return { kind: 'copy', printed: recorded.printed };
}

/**
 * Whether a saved document may print by itself: only while the counter's
 * window is in front and has the keyboard (ADR 0047 §5). A bill saved
 * while the cashier is in another window waits for "Print".
 */
export function mayPrintNow(): boolean {
    return document.visibilityState !== 'hidden' && document.hasFocus();
}

/**
 * "Print again", asked then recorded: `ask(what, button)` opens the
 * question (and calls `onAsk`, where the counter app starts its print),
 * `confirm(nothingCameOut)` records and prints through `onReprint`, and
 * focus goes back to the button once the question closes. A reprint that
 * can't be recorded prints nothing, and the question says so.
 */
export function useReprintAsk<T extends string>(
    onReprint:
        ((what: T, nothingCameOut: boolean) => Promise<void>) | undefined,
    onAsk?: (what: T) => void,
) {
    const { t } = useUiText();
    const returnFocus = useRef<HTMLElement | null>(null);
    const [asking, setAsking] = useState<T | null>(null);
    const [recording, setRecording] = useState(false);
    const [refusal, setRefusal] = useState<string | null>(null);
    // What last printed again, until the next question opens.
    const [done, setDone] = useState<T | null>(null);

    const ask = (what: T, from: HTMLElement) => {
        returnFocus.current = from;
        setRefusal(null);
        setDone(null);
        setAsking(what);
        onAsk?.(what);
    };

    const close = () => {
        const back = returnFocus.current;
        setAsking(null);
        setRefusal(null);
        window.setTimeout(() => back?.focus(), 0);
    };

    const confirm = async (nothingCameOut = false) => {
        if (asking === null || onReprint === undefined) {
            return;
        }

        setRecording(true);
        setRefusal(null);

        try {
            await onReprint(asking, nothingCameOut);
            setDone(asking);
            close();
        } catch (error) {
            setRefusal(
                error instanceof ReprintRefusal
                    ? error.message
                    : t(
                          'The reprint couldn’t be recorded, so nothing was printed. Try again.',
                      ),
            );
        } finally {
            setRecording(false);
        }
    };

    return { asking, recording, refusal, done, ask, close, confirm };
}

/**
 * "Print again" asks first (A1b-1): how many times the document has
 * printed, and that the reprint is marked and recorded. Focus starts on
 * Cancel, and Escape cancels, so a stray Enter prints nothing.
 *
 * With `onNothingCameOut` (the counter app, A5-2) the cashier can also
 * say nothing came out of the last print: on many receipt printers the
 * app can't tell. That answer is recorded with the reprint, which is
 * still marked as one.
 */
export function ReprintConfirm({
    counts,
    busy,
    refusal,
    onConfirm,
    onNothingCameOut,
    onCancel,
}: {
    /** One sentence per document that would print again. */
    counts: string[];
    busy: boolean;
    /** Why the last try printed nothing. */
    refusal: string | null;
    onConfirm: () => void;
    /** Offers "Nothing came out: print again". */
    onNothingCameOut?: () => void;
    onCancel: () => void;
}) {
    const { t } = useUiText();
    const id = useId();
    const cancelRef = useRef<HTMLButtonElement>(null);

    useEffect(() => {
        cancelRef.current?.focus();
    }, []);

    return (
        <div
            role="alertdialog"
            aria-labelledby={`${id}-title`}
            aria-describedby={`${id}-text`}
            className="w-full space-y-2 rounded-md border border-border p-3"
            onKeyDown={(event) => {
                if (event.key === 'Escape') {
                    event.preventDefault();
                    event.stopPropagation();
                    onCancel();
                }
            }}
        >
            <h3 id={`${id}-title`} className="text-sm font-medium">
                {t('Print again?')}
            </h3>
            <div id={`${id}-text`} className="space-y-1 text-sm">
                {counts.map((count) => (
                    <p key={count}>{count}</p>
                ))}
                <p>
                    {t(
                        'The reprint is marked “DUPLICATE / REPRINT” with the time, and recorded under your name.',
                    )}
                </p>
            </div>
            {refusal !== null && (
                <p role="status" className="text-sm text-destructive">
                    {refusal}
                </p>
            )}
            <div className="flex flex-wrap gap-2">
                <button
                    type="button"
                    className={primary}
                    disabled={busy}
                    onClick={onConfirm}
                >
                    {busy ? t('Recording…') : t('Yes, print again')}
                </button>
                {onNothingCameOut !== undefined && (
                    <button
                        type="button"
                        className={button}
                        disabled={busy}
                        onClick={onNothingCameOut}
                    >
                        {t('Nothing came out: print again')}
                    </button>
                )}
                <button
                    ref={cancelRef}
                    type="button"
                    className={button}
                    onClick={onCancel}
                >
                    {t('Cancel')}
                </button>
            </div>
        </div>
    );
}
