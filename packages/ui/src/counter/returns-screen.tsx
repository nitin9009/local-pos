import {
    Fragment,
    useCallback,
    useEffect,
    useId,
    useMemo,
    useRef,
    useState,
} from 'react';
import type { FormEvent, ReactNode, RefObject } from 'react';
import { cn } from '../cn';
import { formatRupees, signedRupees } from '../money';
import { formatQuantity } from '../quantity';
import { useUiText } from '../text';
import { uuid7 } from '../uuid';
import type { BillKeeper, KeptBill } from './bill';
import { BillingScreen } from './billing-screen';
import type { CopyMark } from './copy-mark';
import { CreditNotePage, CreditNoteReceipt } from './credit-note';
import { ExchangeRefusal, SavedExchangeView } from './exchange';
import type {
    ExchangeAsk,
    ExchangePrint,
    ExchangePrints,
    ExchangeTools,
} from './exchange';
import { EDGE_PADDING, EDGE_PAGE_STYLES, PAGE_STYLES } from './invoice-page';
import type { PageSize } from './invoice-page';
import { counterAction } from './keys';
import { taxText } from './receipt-preview';
import { ReturnLimit, useRefundModes } from './refund-modes';
import type { RefundSource } from './refund-modes';
import {
    keptToken,
    mayPrintNow,
    quietly,
    ReprintConfirm,
    reprintMark,
    ReprintRefusal,
    useReprintAsk,
} from './reprint';
import type {
    BillPrinted,
    ExchangePrinter,
    ReceiptPrinter,
    ReceiptPrintState,
    RecordReprint,
} from './reprint';
import { quantityRefusal, returnErrors, returnLines } from './returns';
import type { ReturnKeeper } from './returns';
import type {
    CounterCustomer,
    CreditNote,
    CustomerLookup,
    RefundInput,
    ReturnBill,
    ReturnBillLookup,
    ReturnPreviewAnswer,
    ReturnPreviewRequest,
    ReturnSaveAnswer,
    ReturnSaveRequest,
    SaveAnswer,
    SaveRequest,
    SavedCreditNote,
    SavedExchange,
    BillingTill,
    TillReturns,
} from './types';

const field =
    'h-10 w-full rounded-md border border-input bg-background px-3 text-base outline-none focus-visible:ring-2 focus-visible:ring-ring';
const button =
    'inline-flex h-10 items-center justify-center rounded-md border border-border px-4 text-sm font-medium outline-none hover:bg-accent focus-visible:ring-2 focus-visible:ring-ring disabled:opacity-50';
const primary =
    'inline-flex h-10 items-center justify-center rounded-md bg-primary px-4 text-sm font-medium text-primary-foreground outline-none hover:bg-primary/90 focus-visible:ring-2 focus-visible:ring-ring disabled:opacity-50';

/** The browser's print dialog, or a silent print with Chrome's --kiosk-printing. */
const browserPrint = () => window.print();

/** The counter app's note or exchange as it prints on the receipt printer. */
type PrintState = ReceiptPrintState;

/** Whether an exchange moved cash either way: the drawer opens on its print. */
function cashMoved(saved: SavedExchange): boolean {
    return (
        saved.note.refunds.some(
            (refund) => refund.mode === 'cash' && refund.amount_paise > 0,
        ) ||
        saved.invoice.payments.some(
            (payment) => payment.mode === 'cash' && payment.amount_paise > 0,
        )
    );
}

/** An exchange's new bill is saved with its note, never on its own. */
const noSaleAlone = (): Promise<SaveAnswer> =>
    Promise.reject(new Error('An exchange saves its bill with the note.'));

/** An exchange's customer is the returned bill's: never searched for. */
const noCustomers = (): Promise<CustomerLookup> =>
    Promise.resolve({ customers: [], error: null });

/**
 * A return at the counter (W2b-1, ADR 0041), shared by the web counter and
 * the counter app: find the bill by its number, choose what comes back of
 * each line, see the credit note as the server works it out (`preview`,
 * read only), refund it by mode within each mode's cap and the return
 * limit, and save it (`save`), which numbers it in the counter's credit
 * note series. Nothing prints until the save answers with the note.
 *
 * The open return (its UUID, the bill's number and the quantities, never
 * the customer) is kept by `keeper` and comes back after a reload; its
 * UUID goes with it, so saving it again returns the same note.
 *
 * With `exchange` (W2b-2, ADR 0041), "Exchange for other items" takes the
 * return into a new sale on the billing screen: the returned bill's
 * customer comes along, F9 settles the difference, and the save makes the
 * credit note and the new bill together, keyed by the note's UUID. Both
 * print in one job: the note, then the new bill.
 *
 * A saved note or exchange prints by itself only while the window is in
 * front and has the keyboard (`mayPrintNow`), and focus goes to "New
 * return". "Print again" asks first, showing how many times each
 * document has printed, and records each through `recordReprint` before
 * it prints marked "DUPLICATE / REPRINT" (A1b-1, ADR 0047 §5); without
 * `recordReprint` it isn't offered.
 *
 * With `receiptPrinter` (the counter app, A7-1c) the note prints on the
 * receipt printer, started with the Save click and counted once the
 * printer has it, as the billing screen's bill does: "Printing…" while it
 * prints, or why it didn't (and that the drawer didn't open, for a cash
 * refund), with "Print the credit note" to try again. After the first
 * print, "Print again" and the A4 and A5 copies ask first, a receipt's
 * question offers "Nothing came out", and a reprint that printed says so.
 *
 * With `exchangePrinter` (the counter app, A7-2b) an exchange's two
 * documents print in one job on the receipt printer, started with the
 * Save click: the note, cut, then the new bill, with the drawer whenever
 * cash moved either way. Each prints again on its own too.
 */
export function ReturnScreen({
    till,
    returns,
    findBill,
    preview,
    save,
    keeper,
    print = browserPrint,
    recordReprint,
    receiptPrinter,
    exchangePrinter,
    formatDate,
    onClose,
    exchange,
}: {
    till: BillingTill;
    returns: TillReturns;
    findBill: (number: string) => Promise<ReturnBillLookup>;
    preview: (request: ReturnPreviewRequest) => Promise<ReturnPreviewAnswer>;
    save: (request: ReturnSaveRequest) => Promise<ReturnSaveAnswer>;
    keeper?: ReturnKeeper;
    print?: () => void;
    /** Records a reprint before it prints; without it, "Print again" isn't offered. */
    recordReprint?: RecordReprint;
    /** The counter app's printing (A7-1c): the note on its receipt printer. */
    receiptPrinter?: ReceiptPrinter;
    /** The counter app's printing of an exchange (A7-2b). */
    exchangePrinter?: ExchangePrinter;
    formatDate: (date: string) => string;
    /** Back to billing. */
    onClose: () => void;
    /** Offers an exchange (W2b-2); only where the user may also bill. */
    exchange?: ExchangeTools;
}) {
    const text = useUiText();
    const { t } = text;
    const ids = useId();
    const numberRef = useRef<HTMLInputElement>(null);
    const firstQuantityRef = useRef<HTMLInputElement>(null);
    const seq = useRef(0);
    const [kept] = useState(() => keeper?.load() ?? null);
    const [noteId, setNoteId] = useState(() => kept?.id ?? uuid7());
    const [numberText, setNumberText] = useState(kept?.number ?? '');
    const [bill, setBill] = useState<ReturnBill | null>(null);
    const [lookupError, setLookupError] = useState<string | null>(null);
    const [looking, setLooking] = useState(false);
    const [quantities, setQuantities] = useState<Record<string, string>>(
        kept?.quantities ?? {},
    );
    const [note, setNote] = useState<CreditNote | null>(null);
    const [errors, setErrors] = useState<Record<string, string> | null>(null);
    const [updating, setUpdating] = useState(false);
    const [unreachable, setUnreachable] = useState(false);
    const [refunding, setRefunding] = useState(false);
    const [saving, setSaving] = useState(false);
    const [refusal, setRefusal] = useState<string | null>(null);
    const [saved, setSaved] = useState<SavedCreditNote | null>(null);
    const [printJob, setPrintJob] = useState<{
        format: 'receipt' | PageSize;
        count: number;
        copy?: CopyMark;
    } | null>(null);
    // How many times the saved note has printed: the original, then reprints.
    const [notePrints, setNotePrints] = useState(0);
    const [printState, setPrintState] = useState<PrintState>(null);
    // The counter app's reprint, started as its question opens.
    const reprintToken = useRef<Promise<string> | null>(null);
    // The note on screen, so a print that fails after "New return" says so.
    const shownNote = useRef<string | null>(null);
    const [message, setMessage] = useState<string | null>(null);
    // The exchange's new bill, as the billing screen keeps it.
    const [newBill, setNewBill] = useState<KeptBill | null>(kept?.bill ?? null);
    const newBillRef = useRef(newBill);
    // Set while the exchange's new bill is open: its customer, fetched then.
    const [exchangeFor, setExchangeFor] = useState<{
        customer: CounterCustomer | null;
    } | null>(null);
    // An exchange open before a reload opens again once the note is back.
    const resumeExchange = useRef(kept?.exchanging === true);
    const [savedExchange, setSavedExchange] = useState<SavedExchange | null>(
        null,
    );
    const [exchangePrint, setExchangePrint] = useState<ExchangePrint | null>(
        null,
    );
    const [exchangePrints, setExchangePrints] = useState<ExchangePrints>({
        note: 0,
        bill: 0,
    });
    const [exchangePrintState, setExchangePrintState] =
        useState<PrintState>(null);
    // The counter app's exchange reprint, started as its question opens.
    const exchangeToken = useRef<Promise<string> | null>(null);
    const billKeeper = useMemo(
        (): BillKeeper => ({
            load: () => newBillRef.current,
            keep: (kept) => {
                newBillRef.current = kept;
                setNewBill(kept);
            },
            clear: () => {
                newBillRef.current = null;
                setNewBill(null);
            },
        }),
        [],
    );

    const typedRefusals = new Map(
        (bill?.lines ?? []).flatMap((line) => {
            const reason = quantityRefusal(
                quantities[line.id] ?? '',
                line,
                text,
            );

            return reason === null ? [] : [[line.id, reason] as const];
        }),
    );
    const asked = bill === null ? [] : returnLines(bill, quantities);
    const askedKey = JSON.stringify(asked);
    const sorted = returnErrors(errors, asked);
    const blocked = typedRefusals.size > 0;
    const refused = blocked || errors !== null;
    const notReady =
        bill === null
            ? t('Find the bill first.')
            : asked.length === 0
              ? t('Enter how many come back of at least one line.')
              : refused
                ? t('Correct the return first: see what needs attention.')
                : null;

    const lookUp = useCallback(
        async (number: string, restore: Record<string, string> = {}) => {
            setLooking(true);
            setLookupError(null);
            setMessage(null);

            try {
                const found = await findBill(number);

                if (found.bill === null) {
                    setBill(null);
                    setLookupError(found.error);

                    return;
                }

                setBill(found.bill);
                setNumberText(found.bill.number);
                setQuantities(restore);
                setRefunding(false);
                // The first line that can still come back, by keyboard at once.
                window.setTimeout(() => firstQuantityRef.current?.focus(), 0);
            } catch {
                setLookupError(
                    t(
                        'The server could not be reached. Check the internet connection and try again.',
                    ),
                );
            } finally {
                setLooking(false);
            }
        },
        [findBill, t],
    );

    // A return left open before a reload: its bill is looked up again.
    useEffect(() => {
        if (kept !== null && kept.number !== '') {
            void lookUp(kept.number, kept.quantities);
        }
    }, [kept, lookUp]);

    // The note as the server works it out for the latest change; an older
    // answer that arrives late is dropped.
    useEffect(() => {
        seq.current += 1;
        const mine = seq.current;
        const lines = JSON.parse(askedKey) as ReturnPreviewRequest['lines'];

        if (bill === null || lines.length === 0 || blocked) {
            setNote(null);
            setErrors(null);
            setUpdating(false);
            setUnreachable(false);

            return;
        }

        setUpdating(true);
        preview({ seq: mine, invoice_id: bill.id, lines }).then(
            (answer) => {
                if (answer.seq !== seq.current) {
                    return;
                }

                setNote(answer.note);
                setErrors(answer.errors);
                setUpdating(false);
                setUnreachable(false);
            },
            () => {
                if (mine !== seq.current) {
                    return;
                }

                setUpdating(false);
                setUnreachable(true);
            },
        );
    }, [bill, askedKey, blocked, preview]);

    // The open return is kept as it changes, so a reload finds it again.
    useEffect(() => {
        if (keeper === undefined || saved !== null || savedExchange !== null) {
            return;
        }

        if (bill === null) {
            return;
        }

        keeper.keep({
            id: noteId,
            number: bill.number,
            quantities,
            exchanging: exchangeFor !== null,
            bill: newBill,
        });
    }, [
        keeper,
        noteId,
        bill,
        quantities,
        saved,
        savedExchange,
        exchangeFor,
        newBill,
    ]);

    // A saved note's receipt prints once it is on screen; an A4 or A5
    // copy when asked for.
    useEffect(() => {
        if (printJob !== null) {
            print();
        }
    }, [printJob, print]);

    useEffect(() => {
        if (exchangePrint !== null) {
            print();
        }
    }, [exchangePrint, print]);

    const printAs = (format: 'receipt' | PageSize, copy?: CopyMark) =>
        setPrintJob((now) => ({
            format,
            count: (now?.count ?? 0) + 1,
            copy,
        }));

    // The counter app's print of `savedNote` with `token`: counted only once
    // the printer has it. A page copy opens its dialog once recorded.
    const printOnPc = async (
        token: Promise<string>,
        savedNote: SavedCreditNote,
        format: 'receipt' | PageSize,
    ) => {
        if (receiptPrinter === undefined) {
            return;
        }

        if (format === 'receipt') {
            setPrintState({ kind: 'printing' });
        }

        try {
            const printed = await receiptPrinter.print({
                token: await token,
                purpose: 'print',
                billId: savedNote.id,
                format,
                nothingCameOut: false,
            });
            setNotePrints(printed.prints);
            setPrintState(null);

            if (format !== 'receipt') {
                printAs(format);
            }
        } catch (error) {
            const reason =
                error instanceof ReprintRefusal
                    ? error.message
                    : t(
                          'The app couldn’t reach its printing. Close it and open it again.',
                      );
            const drawer =
                format === 'receipt' &&
                savedNote.refunds.some(
                    (refund) =>
                        refund.mode === 'cash' && refund.amount_paise > 0,
                );

            if (shownNote.current === savedNote.id) {
                setPrintState({ kind: 'failed', reason, drawer });
            } else {
                setMessage(
                    t(
                        'Credit note :number didn’t print. Reprint it from the back office once it reaches the server.',
                        { number: savedNote.number },
                    ),
                );
            }
        }
    };

    // The counter app's reprint: started as the question opened, recorded
    // with whether nothing came out of the last one. A page reprint opens
    // its dialog marked as a copy.
    const reprintOnPc = async (
        what: 'receipt' | PageSize,
        nothingCameOut: boolean,
    ) => {
        if (saved === null || receiptPrinter === undefined) {
            return;
        }

        const token =
            reprintToken.current ?? receiptPrinter.begin('reprint', saved.id);
        reprintToken.current = token;
        let started: string;

        try {
            started = await token;
        } catch (error) {
            // Refused as it started: the next press starts again.
            reprintToken.current = null;
            throw error;
        }

        try {
            const printed: BillPrinted = await receiptPrinter.print({
                token: started,
                purpose: 'reprint',
                billId: saved.id,
                format: what,
                nothingCameOut,
            });
            reprintToken.current = null;
            setNotePrints(printed.prints);
            setPrintState(null);

            if (what !== 'receipt') {
                printAs(what, reprintMark(printed));
            }
        } catch (error) {
            // A token taken by a print that failed is spent: start another.
            if (!(error instanceof ReprintRefusal && keptToken(error.key))) {
                reprintToken.current = quietly(
                    receiptPrinter.begin('reprint', saved.id),
                );
            }

            throw error;
        }
    };

    // The first print of the saved note: the original.
    const printNote = (format: 'receipt' | PageSize) => {
        if (receiptPrinter !== undefined) {
            if (saved !== null) {
                void printOnPc(
                    quietly(receiptPrinter.begin('print', saved.id)),
                    saved,
                    format,
                );
            }

            return;
        }

        if (format === 'receipt') {
            setNotePrints((now) => Math.max(now, 1));
        }

        printAs(format);
    };

    // Recorded first; throws, printing nothing, when it can't be.
    const reprintNote = async () => {
        if (saved === null || recordReprint === undefined) {
            return;
        }

        const recorded = await recordReprint({
            document: 'credit_note',
            id: saved.id,
        });
        setNotePrints(recorded.prints);
        printAs('receipt', reprintMark(recorded));
    };

    const printExchange = (
        documents: ExchangePrint['documents'],
        format: ExchangePrint['format'],
        copies: ExchangePrint['copies'] = {},
    ) =>
        setExchangePrint((now) => ({
            documents,
            format,
            count: (now?.count ?? 0) + 1,
            copies,
        }));

    // The counter app's first print of the saved exchange: both documents
    // in one job, counted once the printer has them. A page copy opens its
    // dialog once recorded.
    const printExchangeOnPc = async (
        token: Promise<string>,
        savedPair: SavedExchange,
        format: ExchangePrint['format'],
    ) => {
        if (exchangePrinter === undefined) {
            return;
        }

        if (format === 'receipt') {
            setExchangePrintState({ kind: 'printing' });
        }

        try {
            const printed = await exchangePrinter.print({
                token: await token,
                purpose: 'print',
                documents: 'both',
                noteId: savedPair.note.id,
                billId: savedPair.invoice.id,
                format,
                nothingCameOut: false,
            });
            setExchangePrints((now) => ({
                note: printed.note?.prints ?? now.note,
                bill: printed.bill?.prints ?? now.bill,
            }));
            setExchangePrintState(null);

            if (format !== 'receipt') {
                printExchange('both', format);
            }
        } catch (error) {
            const reason =
                error instanceof ReprintRefusal
                    ? error.message
                    : t(
                          'The app couldn’t reach its printing. Close it and open it again.',
                      );

            if (shownNote.current === savedPair.note.id) {
                setExchangePrintState({
                    kind: 'failed',
                    reason,
                    drawer: format === 'receipt' && cashMoved(savedPair),
                });
            } else {
                setMessage(
                    t(
                        'Credit note :note and bill :bill didn’t print. Reprint them from the back office once they reach the server.',
                        {
                            note: savedPair.note.number,
                            bill: savedPair.invoice.number,
                        },
                    ),
                );
            }
        }
    };

    // The document a reprint's token is begun for: the note, unless the
    // bill prints alone.
    const exchangeDocumentId = (what: ExchangeAsk): string =>
        savedExchange === null
            ? ''
            : what === 'bill'
              ? savedExchange.invoice.id
              : savedExchange.note.id;

    // The counter app's reprint: started as the question opened, recorded
    // with whether nothing came out of the last one. A page reprint of both
    // opens its dialog marked as copies.
    const reprintExchangeOnPc = async (
        what: ExchangeAsk,
        nothingCameOut: boolean,
    ) => {
        if (savedExchange === null || exchangePrinter === undefined) {
            return;
        }

        const documentId = exchangeDocumentId(what);
        const token =
            exchangeToken.current ??
            exchangePrinter.begin('reprint', documentId);
        exchangeToken.current = token;
        let started: string;

        try {
            started = await token;
        } catch (error) {
            // Refused as it started: the next press starts again.
            exchangeToken.current = null;
            throw error;
        }

        const page = what === 'A4' || what === 'A5';
        try {
            const printed = await exchangePrinter.print({
                token: started,
                purpose: 'reprint',
                documents: page ? 'both' : what,
                noteId: savedExchange.note.id,
                billId: savedExchange.invoice.id,
                format: page ? what : 'receipt',
                nothingCameOut,
            });
            exchangeToken.current = null;
            setExchangePrints((now) => ({
                note: printed.note?.prints ?? now.note,
                bill: printed.bill?.prints ?? now.bill,
            }));
            setExchangePrintState(null);

            if (page) {
                printExchange('both', what, {
                    ...(printed.note === null
                        ? {}
                        : { note: reprintMark(printed.note) }),
                    ...(printed.bill === null
                        ? {}
                        : { bill: reprintMark(printed.bill) }),
                });
            }
        } catch (error) {
            // A token taken by a print that failed is spent: start another.
            if (!(error instanceof ReprintRefusal && keptToken(error.key))) {
                exchangeToken.current = quietly(
                    exchangePrinter.begin('reprint', documentId),
                );
            }

            throw error;
        }
    };

    // The first print of the saved exchange's documents: the originals.
    const printExchangeOriginals = (
        documents: ExchangePrint['documents'],
        format: ExchangePrint['format'],
    ) => {
        if (exchangePrinter !== undefined) {
            if (savedExchange !== null) {
                void printExchangeOnPc(
                    quietly(
                        exchangePrinter.begin('print', savedExchange.note.id),
                    ),
                    savedExchange,
                    format,
                );
            }

            return;
        }

        if (format === 'receipt') {
            setExchangePrints((now) => ({
                note: documents === 'bill' ? now.note : Math.max(now.note, 1),
                bill: documents === 'note' ? now.bill : Math.max(now.bill, 1),
            }));
        }

        printExchange(documents, format);
    };

    // Each document reprinted is recorded first, the note then the bill;
    // if either can't be, nothing prints (a note already recorded still
    // counts, as a cancelled print dialog does).
    const reprintExchange = async (what: ExchangeAsk) => {
        if (savedExchange === null || recordReprint === undefined) {
            return;
        }

        // The web counter asks only about receipts.
        const documents = what === 'A4' || what === 'A5' ? 'both' : what;

        const copies: ExchangePrint['copies'] = {};

        if (documents !== 'bill') {
            const recorded = await recordReprint({
                document: 'credit_note',
                id: savedExchange.note.id,
            });
            copies.note = reprintMark(recorded);
            setExchangePrints((now) => ({ ...now, note: recorded.prints }));
        }

        if (documents !== 'note') {
            const recorded = await recordReprint({
                document: 'invoice',
                id: savedExchange.invoice.id,
            });
            copies.bill = reprintMark(recorded);
            setExchangePrints((now) => ({ ...now, bill: recorded.prints }));
        }

        printExchange(documents, 'receipt', copies);
    };

    const focusNumber = useCallback(() => {
        setRefunding(false);
        numberRef.current?.focus();
    }, []);

    const openRefund = useCallback(() => {
        setMessage(notReady);

        if (notReady === null) {
            setRefunding(true);
        }
    }, [notReady]);

    // The exchange's new bill opens with the returned bill's customer.
    const openExchange = useCallback(async () => {
        if (exchange === undefined || bill === null) {
            return;
        }

        setRefunding(false);
        setRefusal(null);

        try {
            const customer = await exchange.customerOf(bill.id);
            setMessage(null);
            setExchangeFor({ customer });
        } catch (error) {
            setMessage(
                error instanceof ExchangeRefusal
                    ? error.message
                    : t(
                          'The server could not be reached. Check the internet connection and try again.',
                      ),
            );
        }
    }, [bill, exchange, t]);

    const tryExchange = () => {
        if (notReady !== null) {
            setMessage(notReady);
        } else if (note === null || updating) {
            setMessage(t('Wait for the refund to update.'));
        } else {
            void openExchange();
        }
    };

    // An exchange left open before a reload, once its note is worked out.
    useEffect(() => {
        if (!resumeExchange.current || bill === null || updating) {
            return;
        }

        if (note !== null && errors === null) {
            resumeExchange.current = false;
            void openExchange();
        } else if (errors !== null || blocked) {
            resumeExchange.current = false;
        }
    }, [bill, blocked, errors, note, openExchange, updating]);

    // The keys on this screen: F2 or Shift+F12 to the bill's number, F9 to
    // refund, Esc to close a panel.
    useEffect(() => {
        const onKey = (event: KeyboardEvent) => {
            const action = counterAction(event);

            // The exchange's billing screen has its own keys.
            if (
                saved !== null ||
                savedExchange !== null ||
                exchangeFor !== null
            ) {
                return;
            }

            switch (action) {
                case 'scan':
                case 'takeReturn':
                    event.preventDefault();
                    focusNumber();
                    break;
                case 'payment':
                    event.preventDefault();
                    openRefund();
                    break;
                case 'close':
                    if (refunding) {
                        event.preventDefault();
                        setRefunding(false);
                        setRefusal(null);
                        firstQuantityRef.current?.focus();
                    }
                    break;
                default:
                    break;
            }
        };

        window.addEventListener('keydown', onKey);

        return () => window.removeEventListener('keydown', onKey);
    }, [exchangeFor, focusNumber, openRefund, refunding, saved, savedExchange]);

    const find = (event: FormEvent) => {
        event.preventDefault();

        if (numberText.trim() === '') {
            setLookupError(t('Type the bill’s number, as printed on it.'));

            return;
        }

        void lookUp(numberText.trim());
    };

    const startOver = () => {
        keeper?.clear();
        setBill(null);
        setQuantities({});
        setNote(null);
        setErrors(null);
        setNumberText('');
        setRefunding(false);
        setRefusal(null);
        setSaved(null);
        setPrintJob(null);
        setNotePrints(0);
        setPrintState(null);
        shownNote.current = null;
        reprintToken.current = null;
        setExchangeFor(null);
        setSavedExchange(null);
        setExchangePrint(null);
        setExchangePrints({ note: 0, bill: 0 });
        setExchangePrintState(null);
        exchangeToken.current = null;
        billKeeper.clear();
        resumeExchange.current = false;
        setNoteId(uuid7());
        window.setTimeout(() => numberRef.current?.focus(), 0);
    };

    const saveReturn = async (refunds: RefundInput[]) => {
        if (bill === null) {
            return;
        }

        setSaving(true);
        setRefusal(null);

        // The counter app's print starts with the Save click, while the
        // window is in front with the keyboard; it prints once saved.
        const token =
            receiptPrinter === undefined
                ? null
                : quietly(receiptPrinter.begin('print', noteId));

        try {
            const answer = await save({
                id: noteId,
                invoice_id: bill.id,
                lines: asked,
                refunds,
            });

            if (answer.note !== null) {
                keeper?.clear();
                setSaved(answer.note);
                setRefunding(false);
                shownNote.current = answer.note.id;
                reprintToken.current = null;
                if (token !== null) {
                    setNotePrints(0);
                    void printOnPc(token, answer.note, 'receipt');
                } else if (mayPrintNow()) {
                    // Only into a window in front; else it waits for "Print the credit note".
                    setNotePrints(1);
                    printAs('receipt');
                }

                return;
            }

            const { refunds: refundReason, ...others } = answer.errors;

            if (Object.keys(others).length > 0) {
                // What the return itself needs shows where the preview's does.
                setErrors(others);
                setRefunding(false);
                setMessage(
                    t('The return wasn’t saved: see what needs attention.'),
                );
            } else {
                setRefusal(refundReason ?? null);
            }
        } catch {
            setRefusal(
                t(
                    'The return wasn’t saved: the server could not be reached, and nothing was printed. Check the internet connection and save again.',
                ),
            );
        } finally {
            setSaving(false);
        }
    };

    // Both documents in one transaction, keyed by the note's UUID. The
    // return's own refusals take the cashier back to it; the new bill's
    // stay on the billing screen.
    const saveExchange = async (
        request: SaveRequest,
        refunds: RefundInput[],
    ): Promise<Record<string, string> | null> => {
        if (bill === null || exchange === undefined) {
            return null;
        }

        // The counter app's print starts with the Save click, while the
        // window is in front with the keyboard; both print once saved.
        const token =
            exchangePrinter === undefined
                ? null
                : quietly(exchangePrinter.begin('print', noteId));
        const answer = await exchange.save({
            id: noteId,
            bill_id: request.id,
            invoice_id: bill.id,
            lines: asked,
            sale: {
                lines: request.lines,
                bill_discount_basis_points: request.bill_discount_basis_points,
                bill_discount_paise: request.bill_discount_paise,
                buyer: request.buyer,
            },
            refunds,
            payments: request.payments,
        });

        if (answer.exchange !== null) {
            keeper?.clear();
            setExchangeFor(null);
            setSavedExchange(answer.exchange);
            shownNote.current = answer.exchange.note.id;
            exchangeToken.current = null;
            if (token !== null) {
                setExchangePrints({ note: 0, bill: 0 });
                void printExchangeOnPc(token, answer.exchange, 'receipt');
            } else if (mayPrintNow()) {
                // Only into a window in front; else they wait for "Print both".
                setExchangePrints({ note: 1, bill: 1 });
                printExchange('both', 'receipt');
            }

            return null;
        }

        const returnSide: Record<string, string> = {};
        const billSide: Record<string, string> = {};

        for (const [key, reason] of Object.entries(answer.errors)) {
            if (key.startsWith('return.')) {
                returnSide[key.slice('return.'.length)] = reason;
            } else if (key === 'id' || key === 'counter_id') {
                returnSide[key] = reason;
            } else {
                billSide[key] = reason;
            }
        }

        if (Object.keys(returnSide).length > 0) {
            setErrors(returnSide);
            setExchangeFor(null);
            setMessage(
                t(
                    'The exchange wasn’t saved: see what needs attention on the return.',
                ),
            );

            return null;
        }

        return billSide;
    };

    if (savedExchange !== null) {
        return (
            <SavedScroller>
                <SavedExchangeView
                    saved={savedExchange}
                    till={till}
                    job={exchangePrint}
                    prints={exchangePrints}
                    onPrint={printExchangeOriginals}
                    onReprint={
                        exchangePrinter !== undefined
                            ? reprintExchangeOnPc
                            : recordReprint === undefined
                              ? undefined
                              : reprintExchange
                    }
                    printState={exchangePrintState}
                    onPc={exchangePrinter !== undefined}
                    onAsk={
                        exchangePrinter === undefined
                            ? undefined
                            : (what) => {
                                  exchangeToken.current = quietly(
                                      exchangePrinter.begin(
                                          'reprint',
                                          exchangeDocumentId(what),
                                      ),
                                  );
                              }
                    }
                    onNewReturn={startOver}
                    onClose={() => {
                        startOver();
                        onClose();
                    }}
                    formatDate={formatDate}
                />
            </SavedScroller>
        );
    }

    if (
        exchange !== undefined &&
        exchangeFor !== null &&
        bill !== null &&
        note !== null
    ) {
        return (
            <BillingScreen
                till={till}
                lookup={exchange.lookup}
                preview={exchange.preview}
                save={noSaleAlone}
                upiQr={exchange.upiQr}
                creditOf={exchange.creditOf}
                findCustomers={noCustomers}
                keeper={billKeeper}
                print={print}
                formatDate={formatDate}
                exchange={{
                    billNumber: bill.number,
                    customer: exchangeFor.customer,
                    returnPaise: note.totals.total_paise,
                    refundSource: refundSource(bill, till, returns),
                    returns,
                    onBack: () => {
                        setExchangeFor(null);
                        window.setTimeout(
                            () => firstQuantityRef.current?.focus(),
                            0,
                        );
                    },
                    save: saveExchange,
                }}
            />
        );
    }

    if (saved !== null) {
        return (
            <SavedScroller>
                <SavedNote
                    note={saved}
                    till={till}
                    format={printJob?.format ?? 'receipt'}
                    copy={printJob?.copy}
                    prints={notePrints}
                    printState={printState}
                    onPc={receiptPrinter !== undefined}
                    onPrint={printNote}
                    onReprint={
                        receiptPrinter !== undefined
                            ? reprintOnPc
                            : recordReprint === undefined
                              ? undefined
                              : reprintNote
                    }
                    onAsk={
                        receiptPrinter === undefined
                            ? undefined
                            : () => {
                                  reprintToken.current = quietly(
                                      receiptPrinter.begin('reprint', saved.id),
                                  );
                              }
                    }
                    onNewReturn={startOver}
                    onClose={() => {
                        startOver();
                        onClose();
                    }}
                    formatDate={formatDate}
                />
            </SavedScroller>
        );
    }

    const totals = note?.totals ?? null;
    const stale = updating || unreachable;

    return (
        // From 768 px the screen holds still (ADR 0047 §17): the bill's lines
        // and the right-hand panel scroll within it, as the billing screen's do.
        <div className="grid grid-cols-[minmax(0,1fr)] gap-4 md:min-h-0 md:flex-1 md:grid-cols-[minmax(0,1fr)_20rem] md:grid-rows-[minmax(0,1fr)] lg:grid-cols-[minmax(0,1fr)_22rem]">
            <div className="flex flex-col gap-3 md:min-h-0">
                <div className="flex shrink-0 flex-wrap items-center justify-between gap-2">
                    <h2 className="text-base font-medium">
                        {t('Take a return')}
                    </h2>
                    <button
                        type="button"
                        className={button}
                        onClick={() => {
                            keeper?.clear();
                            onClose();
                        }}
                    >
                        {t('Back to billing')}
                    </button>
                </div>
                <form onSubmit={find} className="flex shrink-0 flex-col gap-1">
                    <label
                        htmlFor={`${ids}-number`}
                        className="text-sm font-medium"
                    >
                        {t('Bill number')}
                    </label>
                    <div className="flex gap-2">
                        <input
                            ref={numberRef}
                            id={`${ids}-number`}
                            autoFocus
                            autoComplete="off"
                            className={cn(field, 'h-12 min-w-0 text-lg')}
                            value={numberText}
                            aria-invalid={lookupError !== null}
                            aria-describedby={cn(
                                `${ids}-number-hint`,
                                lookupError !== null && `${ids}-number-error`,
                            )}
                            onChange={(event) =>
                                setNumberText(event.target.value)
                            }
                        />
                        <button
                            type="submit"
                            className={cn(
                                primary,
                                'h-12 shrink-0 whitespace-nowrap',
                            )}
                            disabled={looking}
                        >
                            {t('Find the bill')}
                        </button>
                    </div>
                    <p
                        id={`${ids}-number-hint`}
                        className="text-xs text-muted-foreground"
                    >
                        {t(
                            'As printed on the bill. This counter’s own bills can be found without its code, such as 2627/00005.',
                        )}
                        {looking && ` ${t('Searching…')}`}
                    </p>
                    <FieldError id={`${ids}-number-error`} text={lookupError} />
                </form>

                <p role="status" className="min-h-5 shrink-0 text-sm">
                    {message}
                </p>

                {bill === null ? (
                    <p className="min-h-40 shrink-0 rounded-md border border-border p-4 text-sm text-muted-foreground">
                        {t(
                            'Find the bill the goods were sold on, then choose what comes back.',
                        )}
                    </p>
                ) : (
                    <BillLines
                        bill={bill}
                        quantities={quantities}
                        typedRefusals={typedRefusals}
                        serverRefusals={sorted.byLine}
                        firstRef={firstQuantityRef}
                        formatDate={formatDate}
                        onChange={(lineId, quantity) =>
                            setQuantities((now) => ({
                                ...now,
                                [lineId]: quantity,
                            }))
                        }
                    />
                )}
            </div>

            <aside className="relative flex flex-col gap-3 md:min-h-0 md:overflow-y-auto md:p-0.5 [&>*]:shrink-0">
                <section
                    aria-labelledby={`${ids}-note`}
                    className="rounded-md border border-border p-3"
                >
                    <h2 id={`${ids}-note`} className="text-sm font-medium">
                        {t('Refund')}
                    </h2>
                    <p
                        className={cn(
                            'text-3xl font-semibold tabular-nums',
                            stale && totals !== null && 'opacity-60',
                        )}
                    >
                        {totals !== null
                            ? `₹${formatRupees(totals.total_paise)}`
                            : updating
                              ? t('Updating…')
                              : '₹0'}
                    </p>
                    {note !== null && note.notes.length > 0 && (
                        <div
                            className="mt-2 rounded-md border border-border p-2 text-sm font-medium"
                            role="note"
                        >
                            {note.notes.map((line) => (
                                <p key={line}>{line}</p>
                            ))}
                        </div>
                    )}
                    {note !== null && (
                        <NoteFigures
                            note={note}
                            levy={till.receipt.intra_state_levy}
                            stale={stale}
                        />
                    )}
                    {unreachable && (
                        <p className="mt-2 text-sm text-destructive">
                            {t(
                                'The server could not be reached, so the refund is not up to date. It updates with your next change.',
                            )}
                        </p>
                    )}
                    {!updating && sorted.general.length > 0 && (
                        <ul className="mt-2 list-disc pl-5 text-sm text-destructive">
                            {sorted.general.map((reason) => (
                                <li key={reason}>{reason}</li>
                            ))}
                        </ul>
                    )}
                    <button
                        type="button"
                        className={cn(primary, 'mt-3 w-full')}
                        aria-keyshortcuts="F9"
                        onClick={openRefund}
                    >
                        {t('Refund (F9)')}
                    </button>
                    {exchange !== undefined && (
                        <button
                            type="button"
                            className={cn(button, 'mt-2 w-full')}
                            onClick={tryExchange}
                        >
                            {t('Exchange for other items')}
                        </button>
                    )}
                </section>

                {refunding && bill !== null && (
                    <RefundPanel
                        bill={bill}
                        till={till}
                        returns={returns}
                        totalPaise={
                            updating ? null : (note?.totals.total_paise ?? null)
                        }
                        saving={saving}
                        refusal={refusal}
                        onEdit={() => setRefusal(null)}
                        onSave={(refunds) => void saveReturn(refunds)}
                        onCancel={() => {
                            setRefunding(false);
                            setRefusal(null);
                            firstQuantityRef.current?.focus();
                        }}
                    />
                )}
            </aside>
        </div>
    );
}

function FieldError({ id, text }: { id: string; text: string | null }) {
    return text === null ? null : (
        <p id={id} className="text-sm text-destructive">
            {text}
        </p>
    );
}

function PanelFrame({
    title,
    children,
}: {
    title: string;
    children: ReactNode;
}) {
    const id = useId();

    return (
        <section
            aria-labelledby={id}
            className="rounded-md border border-border p-3"
        >
            <h2 id={id} className="mb-2 text-sm font-medium">
                {title}
            </h2>
            {children}
        </section>
    );
}

/** The bill's lines: sold, back already, left, and what comes back now. */
function BillLines({
    bill,
    quantities,
    typedRefusals,
    serverRefusals,
    firstRef,
    formatDate,
    onChange,
}: {
    bill: ReturnBill;
    quantities: Record<string, string>;
    typedRefusals: Map<string, string>;
    serverRefusals: Map<string, string[]>;
    firstRef: RefObject<HTMLInputElement | null>;
    formatDate: (date: string) => string;
    onChange: (lineId: string, quantity: string) => void;
}) {
    const { t } = useUiText();
    const ids = useId();
    const firstOpen = bill.lines.find((line) => line.left !== '0')?.id;

    return (
        <section
            aria-labelledby={`${ids}-bill`}
            className="relative flex flex-col gap-2 md:min-h-0 md:overflow-y-auto"
        >
            <div className="text-sm">
                <h3 id={`${ids}-bill`} className="font-medium">
                    {t('Bill :number of :date', {
                        number: bill.number,
                        date: formatDate(bill.date),
                    })}
                </h3>
                <p className="text-muted-foreground">
                    {bill.customer === null
                        ? t('Walk-in customer')
                        : t('Customer: :name', { name: bill.customer.name })}
                    {' · '}
                    {t('Total ₹:total', {
                        total: formatRupees(bill.total_paise),
                    })}
                </p>
            </div>
            <table className="w-full border-collapse text-sm md:table-fixed">
                <caption className="sr-only">{t('Lines of the bill')}</caption>
                <thead>
                    <tr className="border-b border-border text-left">
                        <th scope="col" className="py-1 pr-2 font-medium">
                            {t('Item')}
                        </th>
                        <th
                            scope="col"
                            className="px-2 py-1 text-right font-medium md:w-24"
                        >
                            {t('Sold')}
                        </th>
                        <th
                            scope="col"
                            className="px-2 py-1 text-right font-medium max-sm:hidden md:w-24"
                        >
                            {t('Returned')}
                        </th>
                        <th
                            scope="col"
                            className="px-2 py-1 text-right font-medium md:w-24"
                        >
                            {t('Left')}
                        </th>
                        <th
                            scope="col"
                            className="py-1 pl-2 font-medium md:w-40"
                        >
                            {t('Comes back')}
                        </th>
                    </tr>
                </thead>
                <tbody>
                    {bill.lines.map((line) => {
                        const reasons = [
                            ...(typedRefusals.has(line.id)
                                ? [typedRefusals.get(line.id) ?? '']
                                : []),
                            ...(serverRefusals.get(line.id) ?? []),
                        ];
                        const inputId = `${ids}-quantity-${line.id}`;
                        const shown = (quantity: string) =>
                            formatQuantity(quantity, line.unit, line.per_unit);

                        return (
                            <tr
                                key={line.id}
                                className="border-b border-border align-top last:border-b-0"
                            >
                                <td className="py-2 pr-2 break-words">
                                    <span className="font-medium">
                                        {line.name}
                                    </span>
                                    <span className="block text-muted-foreground">
                                        {taxText(line, t)} · ₹
                                        {formatRupees(line.total_paise)}
                                    </span>
                                </td>
                                <td className="px-2 py-2 text-right tabular-nums">
                                    {shown(line.sold)}
                                </td>
                                {/* On a phone, "Left" says enough. */}
                                <td className="px-2 py-2 text-right tabular-nums max-sm:hidden">
                                    {shown(line.returned)}
                                </td>
                                <td className="px-2 py-2 text-right tabular-nums">
                                    {shown(line.left)}
                                </td>
                                <td className="py-2 pl-2">
                                    {line.left === '0' ? (
                                        <span className="text-muted-foreground">
                                            {t('All back already')}
                                        </span>
                                    ) : (
                                        <>
                                            <label
                                                htmlFor={inputId}
                                                className="sr-only"
                                            >
                                                {t(
                                                    'How many :name come back, in :unit',
                                                    {
                                                        name: line.name,
                                                        unit: line.unit,
                                                    },
                                                )}
                                            </label>
                                            <input
                                                id={inputId}
                                                ref={
                                                    line.id === firstOpen
                                                        ? firstRef
                                                        : undefined
                                                }
                                                inputMode="decimal"
                                                autoComplete="off"
                                                className={cn(
                                                    field,
                                                    'w-20 sm:w-28',
                                                )}
                                                value={
                                                    quantities[line.id] ?? ''
                                                }
                                                placeholder="0"
                                                aria-invalid={
                                                    reasons.length > 0
                                                }
                                                aria-describedby={
                                                    reasons.length > 0
                                                        ? `${inputId}-error`
                                                        : undefined
                                                }
                                                onChange={(event) =>
                                                    onChange(
                                                        line.id,
                                                        event.target.value,
                                                    )
                                                }
                                                onFocus={(event) =>
                                                    event.target.select()
                                                }
                                            />
                                            <FieldError
                                                id={`${inputId}-error`}
                                                text={
                                                    reasons.length > 0
                                                        ? reasons.join(' ')
                                                        : null
                                                }
                                            />
                                        </>
                                    )}
                                </td>
                            </tr>
                        );
                    })}
                </tbody>
            </table>
        </section>
    );
}

/** The note's figures as worked out: values, tax by rate, round-off. */
function NoteFigures({
    note,
    levy,
    stale,
}: {
    note: CreditNote;
    levy: string;
    stale: boolean;
}) {
    const { t } = useUiText();
    const totals = note.totals;
    const values: [string, number][] = [
        [
            note.gst_reduced ? t('Taxable value') : t('Value'),
            totals.taxable_paise,
        ],
        [t('Exempt'), totals.exempt_paise],
        [t('Nil-rated'), totals.nil_rated_paise],
        [t('Non-GST'), totals.non_gst_paise],
    ];

    return (
        <dl
            className={cn(
                'mt-2 grid grid-cols-[1fr_auto] gap-x-2 text-sm tabular-nums',
                stale && 'opacity-60',
            )}
        >
            {values
                .filter(([, paise], index) =>
                    index === 0
                        ? paise > 0 || values.every(([, other]) => other === 0)
                        : paise > 0,
                )
                .map(([label, paise]) => (
                    <Fragment key={label}>
                        <dt>{label}</dt>
                        <dd>₹{formatRupees(paise)}</dd>
                    </Fragment>
                ))}
            {note.gst_reduced &&
                note.tax_summary
                    .filter((row) => row.tax_kind === 'taxable')
                    .map((row) => (
                        <Fragment key={`${row.rate}|${row.cess_rate}`}>
                            {note.inter_state ? (
                                <>
                                    <dt>
                                        {t('IGST :rate%', { rate: row.rate })}
                                    </dt>
                                    <dd>₹{formatRupees(row.igst_paise)}</dd>
                                </>
                            ) : (
                                <>
                                    <dt>
                                        {t('CGST on :rate%', {
                                            rate: row.rate,
                                        })}
                                    </dt>
                                    <dd>₹{formatRupees(row.cgst_paise)}</dd>
                                    <dt>
                                        {t(':levy on :rate%', {
                                            levy,
                                            rate: row.rate,
                                        })}
                                    </dt>
                                    <dd>₹{formatRupees(row.sgst_paise)}</dd>
                                </>
                            )}
                            {row.cess_paise > 0 && (
                                <>
                                    <dt>{t('Cess')}</dt>
                                    <dd>₹{formatRupees(row.cess_paise)}</dd>
                                </>
                            )}
                        </Fragment>
                    ))}
            {totals.round_off_paise !== 0 && (
                <>
                    <dt>{t('Round off')}</dt>
                    <dd>{signedRupees(totals.round_off_paise)}</dd>
                </>
            )}
        </dl>
    );
}

/**
 * The refund by mode (W2b-1), through `useRefundModes`, with the user's
 * return limit: shown here only, as "No limit" for a role without one.
 */
function RefundPanel({
    bill,
    till,
    returns,
    totalPaise,
    saving,
    refusal,
    onEdit,
    onSave,
    onCancel,
}: {
    bill: ReturnBill;
    till: BillingTill;
    returns: TillReturns;
    totalPaise: number | null;
    saving: boolean;
    refusal: string | null;
    /** The cashier changed the refund: what the save said no longer holds. */
    onEdit: () => void;
    onSave: (refunds: RefundInput[]) => void;
    onCancel: () => void;
}) {
    const { t } = useUiText();
    const id = useId();
    const refund = useRefundModes(
        refundSource(bill, till, returns),
        totalPaise,
        false,
        onEdit,
    );

    const submit = (event: FormEvent) => {
        event.preventDefault();
        const refunds = refund.collect();

        if (refunds !== null) {
            onSave(refunds);
        }
    };

    return (
        <PanelFrame title={t('Refund the customer')}>
            <form className="flex flex-col gap-2" onSubmit={submit} noValidate>
                <p className="text-sm">
                    {totalPaise === null
                        ? t('Refund: updating…')
                        : t('Refund: ₹:total', {
                              total: formatRupees(totalPaise),
                          })}
                </p>
                <ReturnLimit returns={returns} />
                {refund.fields}
                <FieldError
                    id={`${id}-error`}
                    text={refund.formError ?? refusal}
                />
                {saving && (
                    <p role="status" className="text-sm">
                        {t('Saving…')}
                    </p>
                )}
                <div className="sticky bottom-0 z-10 flex gap-2 bg-background py-2">
                    <button type="submit" className={primary} disabled={saving}>
                        {t('Save and print')}
                    </button>
                    <button type="button" className={button} onClick={onCancel}>
                        {t('Cancel')}
                    </button>
                </div>
            </form>
        </PanelFrame>
    );
}

/** Where a return's refund may go: the bill's modes and customer. */
export function refundSource(
    bill: ReturnBill,
    till: BillingTill,
    returns: TillReturns,
): RefundSource {
    return {
        customerName: bill.customer?.name ?? null,
        refundable: bill.refundable,
        paymentModes: till.payment_modes,
        mayExceed: returns.may_exceed_mode_caps,
    };
}

/**
 * A saved credit note: its receipt on screen and on the roll, and an A4 or
 * A5 copy when asked for. Only what prints is shown to the printer. Focus
 * starts on "New return" (A1b-1). Not yet printed, "Print the credit
 * note" prints the original; after that, "Print again" asks first.
 *
 * On the PC (`onPc`, A7-1c) it says "Printing…" while the note prints, or
 * why it didn't; once printed, the A4 and A5 copies ask first like "Print
 * again", and the question offers "Nothing came out".
 */
/**
 * A saved note or exchange with its receipts: from 768 px the window holds
 * still (ADR 0047 §17), so the saved panel scrolls within the screen, as
 * the billing screen's does. Claude desktop saw the window scroll on DEV1
 * (31 Dec 2026); the layout check now looks at both saved states.
 */
function SavedScroller({ children }: { children: ReactNode }) {
    return (
        <div className="md:min-h-0 md:flex-1 md:overflow-y-auto md:p-0.5 print:overflow-visible">
            {children}
        </div>
    );
}

function SavedNote({
    note,
    till,
    format,
    copy,
    prints,
    printState = null,
    onPc = false,
    onPrint,
    onReprint,
    onAsk,
    onNewReturn,
    onClose,
    formatDate,
}: {
    note: SavedCreditNote;
    till: BillingTill;
    format: 'receipt' | PageSize;
    /** The receipt's marking when it was last printed as a reprint. */
    copy: CopyMark | undefined;
    prints: number;
    /** The counter app's receipt: printing, or why it didn't print. */
    printState?: PrintState;
    /** Printed on the PC (the counter app, A7-1c). */
    onPc?: boolean;
    onPrint: (format: 'receipt' | PageSize) => void;
    onReprint:
        | ((
              what: 'receipt' | PageSize,
              nothingCameOut: boolean,
          ) => Promise<void>)
        | undefined;
    /** As the reprint question opens: the counter app starts its print. */
    onAsk?: () => void;
    onNewReturn: () => void;
    onClose: () => void;
    formatDate: (date: string) => string;
}) {
    const { t, tc } = useUiText();
    const id = useId();
    const again = useReprintAsk<'receipt' | PageSize>(onReprint, onAsk);
    // On the PC, a copy after the first print is a reprint: asked first.
    const copyAsked = onPc && prints > 0 && onReprint !== undefined;
    const registered =
        note.recipient?.gstin !== null && note.recipient?.gstin !== undefined;

    return (
        <section
            aria-labelledby={id}
            className="rounded-md border border-border p-3 print:border-0 print:p-0"
        >
            <style>
                {format === 'receipt'
                    ? '@page { margin: 0; }'
                    : onPc
                      ? EDGE_PAGE_STYLES[format]
                      : PAGE_STYLES[format]}
            </style>
            <div className="mb-2 flex flex-wrap items-center justify-between gap-2 print:hidden">
                <div role="status">
                    <h2 id={id} className="text-sm font-medium">
                        {t('Saved: credit note :number', {
                            number: note.number,
                        })}
                    </h2>
                    {registered && (
                        <p className="text-sm">
                            {t(
                                'A credit note to a GST-registered buyer: print an A4 copy for them.',
                            )}
                        </p>
                    )}
                    {prints === 0 && !onPc && (
                        <p className="text-sm">
                            {t(
                                'Not printed: the counter wasn’t the window in front when the credit note was saved.',
                            )}
                        </p>
                    )}
                    {printState?.kind === 'printing' && (
                        <p className="text-sm">{t('Printing…')}</p>
                    )}
                    {printState?.kind === 'failed' && (
                        <>
                            <p className="text-sm text-destructive">
                                {printState.reason}
                            </p>
                            {printState.drawer && (
                                <p className="text-sm text-destructive">
                                    {t('The drawer didn’t open either.')}
                                </p>
                            )}
                        </>
                    )}
                    {onPc &&
                        again.done === 'receipt' &&
                        printState === null && (
                            <p className="text-sm">{t('Printed again.')}</p>
                        )}
                </div>
                <div className="flex flex-wrap gap-2">
                    {prints === 0 ? (
                        <button
                            type="button"
                            className={button}
                            disabled={printState?.kind === 'printing'}
                            onClick={() => onPrint('receipt')}
                        >
                            {t('Print the credit note')}
                        </button>
                    ) : (
                        onReprint !== undefined && (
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
                        )
                    )}
                    <button
                        type="button"
                        className={registered ? primary : button}
                        aria-expanded={
                            copyAsked ? again.asking === 'A4' : undefined
                        }
                        onClick={(event) =>
                            copyAsked
                                ? again.ask('A4', event.currentTarget)
                                : onPrint('A4')
                        }
                    >
                        {t('Print an A4 copy')}
                    </button>
                    <button
                        type="button"
                        className={button}
                        aria-expanded={
                            copyAsked ? again.asking === 'A5' : undefined
                        }
                        onClick={(event) =>
                            copyAsked
                                ? again.ask('A5', event.currentTarget)
                                : onPrint('A5')
                        }
                    >
                        {t('Print an A5 copy')}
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
                {again.asking !== null && (
                    <ReprintConfirm
                        counts={[
                            tc(
                                'This credit note has printed :count time.|This credit note has printed :count times.',
                                prints,
                            ),
                        ]}
                        busy={again.recording}
                        refusal={again.refusal}
                        onConfirm={() => void again.confirm()}
                        onNothingCameOut={
                            // Only a receipt can fail to come out unseen.
                            onPc && again.asking === 'receipt'
                                ? () => void again.confirm(true)
                                : undefined
                        }
                        onCancel={again.close}
                    />
                )}
            </div>
            <div className={cn(format !== 'receipt' && 'print:hidden')}>
                <CreditNoteReceipt
                    note={note}
                    levy={till.receipt.intra_state_levy}
                    counterName={till.name}
                    paper={till.paper}
                    formatDate={formatDate}
                    copy={copy}
                />
            </div>
            {format !== 'receipt' && (
                <CreditNotePage
                    note={note}
                    levy={till.receipt.intra_state_levy}
                    counterName={till.name}
                    size={format}
                    formatDate={formatDate}
                    className={cn(
                        'hidden print:block',
                        onPc && EDGE_PADDING[format],
                    )}
                    copy={copy}
                />
            )}
        </section>
    );
}
