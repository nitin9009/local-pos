import {
    keptToken,
    ReprintConfirm,
    ReprintRefusal,
    useReprintAsk,
    useUiText,
} from '@local-pos/ui';
import type { ExchangePrinter, ReceiptPrinter } from '@local-pos/ui';
import { useId, useMemo, useRef, useState } from 'react';
import {
    beginPrint,
    billPrint,
    exchangePrint,
    notePrint,
    PrintRefused,
    refusalText as printRefusalText,
} from './printer';
import type { LastBill } from './printer';

/**
 * Printing saved bills (A5-2; ADR 0047 amendment "printing bills"). Rust
 * prints the receipt on the receipt printer off the screen's thread and
 * answers once the printer has it; it records every print, and an A4 or
 * A5 copy as its dialog opens. A reprint is asked first, and the question
 * lets the cashier say nothing came out: on many USB receipt printers the
 * app can't tell.
 */

type Translate = (text: string, replace?: Record<string, string>) => string;

/** A refusal from Rust as the screens show it, translated. */
function refused(
    error: unknown,
    t: Translate,
    document: 'invoice' | 'credit_note' | 'exchange' = 'invoice',
): ReprintRefusal {
    const key = error instanceof PrintRefused ? error.key : 'unreachable';

    return new ReprintRefusal(t(printRefusalText(key, document)), key);
}

/**
 * The counter app's printing for BillingScreen, or for ReturnScreen's
 * credit notes (A7-1c); `after` runs after every print.
 */
export function useReceiptPrinter(
    after: () => void,
    document: 'invoice' | 'credit_note' = 'invoice',
): ReceiptPrinter {
    const { t } = useUiText();

    return useMemo<ReceiptPrinter>(
        () => ({
            begin: async (purpose, billId) => {
                try {
                    return await beginPrint(purpose, billId);
                } catch (error) {
                    throw refused(error, t, document);
                }
            },
            print: async (job) => {
                const printSaved =
                    document === 'credit_note' ? notePrint : billPrint;
                try {
                    return await printSaved(
                        job.token,
                        job.purpose,
                        job.billId,
                        job.format,
                        job.nothingCameOut,
                    );
                } catch (error) {
                    throw refused(error, t, document);
                } finally {
                    after();
                }
            },
        }),
        [t, after, document],
    );
}

/**
 * The counter app's printing of a saved exchange (A7-2b): both documents in
 * one job through `exchange_print`, or either one on its own as a bill or
 * a note prints. `after` runs after every print.
 */
export function useExchangePrinter(after: () => void): ExchangePrinter {
    const { t } = useUiText();

    return useMemo<ExchangePrinter>(
        () => ({
            begin: async (purpose, documentId) => {
                try {
                    return await beginPrint(purpose, documentId);
                } catch (error) {
                    throw refused(error, t, 'exchange');
                }
            },
            print: async (job) => {
                const { token, purpose, format, nothingCameOut } = job;
                try {
                    switch (job.documents) {
                        case 'both':
                            return await exchangePrint(
                                token,
                                purpose,
                                job.noteId,
                                format,
                                nothingCameOut,
                            );
                        case 'note':
                            return {
                                note: await notePrint(
                                    token,
                                    purpose,
                                    job.noteId,
                                    format,
                                    nothingCameOut,
                                ),
                                bill: null,
                            };
                        case 'bill':
                            return {
                                note: null,
                                bill: await billPrint(
                                    token,
                                    purpose,
                                    job.billId,
                                    format,
                                    nothingCameOut,
                                ),
                            };
                    }
                } catch (error) {
                    throw refused(
                        error,
                        t,
                        job.documents === 'both'
                            ? 'exchange'
                            : job.documents === 'note'
                              ? 'credit_note'
                              : 'invoice',
                    );
                } finally {
                    after();
                }
            },
        }),
        [t, after],
    );
}

const button =
    'inline-flex h-10 items-center justify-center rounded-md border border-border px-4 text-sm font-medium outline-none hover:bg-accent focus-visible:ring-2 focus-visible:ring-ring disabled:opacity-50';

/**
 * The last bill saved on this PC, to print after a restart or once "New
 * bill" has closed it: "Print the bill" until it has printed, then "Print
 * again", asked first. Older bills are reprinted from the back office once
 * they reach it (A6).
 */
export function LastBillStrip({
    last,
    printer,
}: {
    last: LastBill;
    printer: ReceiptPrinter;
}) {
    const { t, tc } = useUiText();
    const id = useId();
    const [status, setStatus] = useState<string | null>(null);
    const [printing, setPrinting] = useState(false);
    const token = useRef<Promise<string> | null>(null);
    // A reprint starts as its question opens, so its confirm waits a moment.
    const startReprint = () => {
        token.current = printer.begin('reprint', last.id);
        token.current.catch(() => undefined);
    };

    const again = useReprintAsk<'receipt'>(
        async (_what, nothingCameOut) => {
            const pending = token.current ?? printer.begin('reprint', last.id);
            token.current = pending;
            let started: string;

            try {
                started = await pending;
            } catch (error) {
                // Refused as it started: the next press starts again.
                token.current = null;
                throw error;
            }

            try {
                await printer.print({
                    token: started,
                    purpose: 'reprint',
                    billId: last.id,
                    format: 'receipt',
                    nothingCameOut,
                });
                token.current = null;
                setStatus(t('Printed again.'));
            } catch (error) {
                // A token a failed print took is spent: start another.
                if (!(
                    error instanceof ReprintRefusal && keptToken(error.key)
                )) {
                    startReprint();
                }

                throw error;
            }
        },
        () => startReprint(),
    );

    const printOriginal = async () => {
        // Started in the click, while the window has the keyboard.
        const started = printer.begin('print', last.id);
        setPrinting(true);
        setStatus(t('Printing…'));

        try {
            await printer.print({
                token: await started,
                purpose: 'print',
                billId: last.id,
                format: 'receipt',
                nothingCameOut: false,
            });
            setStatus(null);
        } catch (error) {
            setStatus(
                error instanceof ReprintRefusal
                    ? error.message
                    : t(
                          'The app couldn’t reach its printing. Close it and open it again.',
                      ),
            );
        } finally {
            setPrinting(false);
        }
    };

    return (
        <section
            aria-labelledby={id}
            className="space-y-2 text-sm print:hidden"
        >
            <div className="flex flex-wrap items-center justify-between gap-3">
                <h2 id={id} className="font-medium">
                    {t('Last bill on this PC: :number', {
                        number: last.number,
                    })}
                </h2>
                {!last.printable ? null : last.prints === 0 ? (
                    <button
                        type="button"
                        className={button}
                        disabled={printing}
                        onClick={() => void printOriginal()}
                    >
                        {t('Print the bill')}
                    </button>
                ) : (
                    <button
                        type="button"
                        className={button}
                        aria-expanded={again.asking !== null}
                        onClick={(event) =>
                            again.ask('receipt', event.currentTarget)
                        }
                    >
                        {t('Print again')}
                    </button>
                )}
            </div>
            {!last.printable && (
                <p>
                    {t(
                        'This bill was saved before printing came. Reprint it from the back office once it reaches the server.',
                    )}
                </p>
            )}
            <p role="status" className="empty:hidden">
                {status}
            </p>
            {again.asking !== null && (
                <ReprintConfirm
                    counts={[
                        tc(
                            'This bill has printed :count time.|This bill has printed :count times.',
                            last.prints,
                        ),
                    ]}
                    busy={again.recording}
                    refusal={again.refusal}
                    onConfirm={() => void again.confirm()}
                    onNothingCameOut={() => void again.confirm(true)}
                    onCancel={again.close}
                />
            )}
        </section>
    );
}
