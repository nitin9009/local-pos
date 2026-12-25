import { useEffect, useId, useRef, useState } from 'react';
import { useUiText } from '../text';
import type { CopyMark } from './copy-mark';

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
export class ReprintRefusal extends Error {}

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
 * question, `confirm()` records and prints through `onReprint`, and
 * focus goes back to the button once the question closes. A reprint that
 * can't be recorded prints nothing, and the question says so.
 */
export function useReprintAsk<T extends string>(
    onReprint: ((what: T) => Promise<void>) | undefined,
) {
    const { t } = useUiText();
    const returnFocus = useRef<HTMLElement | null>(null);
    const [asking, setAsking] = useState<T | null>(null);
    const [recording, setRecording] = useState(false);
    const [refusal, setRefusal] = useState<string | null>(null);

    const ask = (what: T, from: HTMLElement) => {
        returnFocus.current = from;
        setRefusal(null);
        setAsking(what);
    };

    const close = () => {
        const back = returnFocus.current;
        setAsking(null);
        setRefusal(null);
        window.setTimeout(() => back?.focus(), 0);
    };

    const confirm = async () => {
        if (asking === null || onReprint === undefined) {
            return;
        }

        setRecording(true);
        setRefusal(null);

        try {
            await onReprint(asking);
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

    return { asking, recording, refusal, ask, close, confirm };
}

/**
 * "Print again" asks first (A1b-1): how many times the document has
 * printed, and that the reprint is marked and recorded. Focus starts on
 * Cancel, and Escape cancels, so a stray Enter prints nothing.
 */
export function ReprintConfirm({
    counts,
    busy,
    refusal,
    onConfirm,
    onCancel,
}: {
    /** One sentence per document that would print again. */
    counts: string[];
    busy: boolean;
    /** Why the last try printed nothing. */
    refusal: string | null;
    onConfirm: () => void;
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
