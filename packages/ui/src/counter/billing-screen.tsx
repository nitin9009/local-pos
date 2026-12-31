import {
    Fragment,
    useCallback,
    useEffect,
    useEffectEvent,
    useId,
    useRef,
    useState,
} from 'react';
import type {
    ButtonHTMLAttributes,
    FormEvent,
    KeyboardEvent as ReactKeyboardEvent,
    ReactNode,
} from 'react';
import { cn } from '../cn';
import { isNoLimit } from '../limits';
import { formatRupees, rupeesToPaise, signedRupees } from '../money';
import { formatQuantity, signedThousandths } from '../quantity';
import { useUiText } from '../text';
import { uuid7 } from '../uuid';
import {
    addToBill,
    discountText,
    lineUnit,
    parseDiscount,
    percentText,
    previewRequest,
    saveRequest,
    sortErrors,
} from './bill';
import type { BillKeeper, BillLine } from './bill';
import { CASH_RECEIPT_LIMIT_PAISE } from './cash-limits';
import { originalFor } from './copy-mark';
import type { CopyMark } from './copy-mark';
import { ChangesPanel, figureChanges, figuresOf, RecallPanel } from './held';
import type {
    BillHolds,
    FigureChange,
    HeldBy,
    HeldFigures,
    HeldSummary,
} from './held';
import {
    EDGE_PADDING,
    EDGE_PAGE_STYLES,
    InvoicePage,
    PAGE_STYLES,
} from './invoice-page';
import { button, field, PanelFrame, primary } from './panel-frame';
import type { PageSize } from './invoice-page';
import { COUNTER_KEYS, counterAction, splitQuantity } from './keys';
import { useShiftActions } from './shifts';
import type { CounterAction } from './keys';
import { ReceiptPreview, taxText, valueRows } from './receipt-preview';
import { ReturnLimit, useRefundModes } from './refund-modes';
import type { RefundSource } from './refund-modes';
import {
    mayPrintNow,
    keptToken,
    ReprintConfirm,
    reprintMark,
    ReprintRefusal,
    quietly,
    useReprintAsk,
} from './reprint';
import type { BillPrinted, ReceiptPrinter, RecordReprint } from './reprint';
import type {
    BillDiscount,
    BillingTill,
    BuyerInput,
    CounterCustomer,
    CreditStanding,
    CounterLookup,
    CustomerLookup,
    CounterMatch,
    NewCustomer,
    NewCustomerAnswer,
    PreviewAnswer,
    PreviewBill,
    PreviewLine,
    PaymentInput,
    PreviewRequest,
    RefundInput,
    SaveAnswer,
    SaveRequest,
    SavedInvoice,
    TillReturns,
} from './types';

/** Where a bill is supplied, and whether that is another state (IGST). */
type PlaceOfSupply = { code: string; name: string; interState: boolean };

type Panel =
    | 'quantity'
    | 'pack'
    | 'lineDiscount'
    | 'billDiscount'
    | 'remove'
    | 'clear'
    | 'payment'
    | 'customer'
    | 'receipt'
    | 'recall'
    | 'changes';

/** The browser's print dialog, or a silent print with Chrome's --kiosk-printing. */
const browserPrint = () => window.print();

/** The counter app's receipt as it prints (A5-2). */
type PrintState =
    | { kind: 'printing' }
    | {
          kind: 'failed';
          /** Why, already translated. */
          reason: string;
          /** A cash bill: the drawer didn't open either. */
          drawer: boolean;
      }
    | null;

/**
 * The billing screen as the new side of an exchange (W2b-2, ADR 0041): the
 * returned bill's customer comes along and can't be changed, and F9 settles
 * the difference between the return and the new bill.
 */
export type ExchangeMode = {
    /** The number of the bill the goods come back from. */
    billNumber: string;
    /** That bill's customer, or null for a walk-in: fixed for the new bill. */
    customer: CounterCustomer | null;
    /** The credit note's total, as last worked out. */
    returnPaise: number;
    /** Where a refund of the difference may go. */
    refundSource: RefundSource;
    returns: TillReturns;
    /** Back to the return, keeping the new bill's lines. */
    onBack: () => void;
    /**
     * Saves the credit note and the new bill together. Null: the return
     * screen took over (saved, or the return itself was refused); else the
     * new bill's refusals by field. Throws when the server can't be reached.
     */
    save: (
        request: SaveRequest,
        refunds: RefundInput[],
    ) => Promise<Record<string, string> | null>;
};

/** A payment panel's source for an exchange's refund it never makes. */
const NO_REFUNDS: RefundSource = {
    customerName: null,
    refundable: {},
    paymentModes: [],
    mayExceed: false,
};

/**
 * The counter's billing screen (ADR 0035 §2), shared by the web counter
 * and the counter app: scan or search, quantity, packs, discounts within
 * the biller's limit, payment and the receipt preview, all from the
 * keyboard and a scanner (COUNTER_KEYS).
 *
 * A scanned line shows at once; its figures and the totals come from
 * `preview`, which says "Updating…" until the answer for the latest
 * change arrives. Every request carries a sequence number, and an answer
 * for an older one is ignored.
 *
 * F9 takes the payment and saves the bill (W2a); without `save` (the
 * counter app until saving comes, A4-1b) it says so and F9 isn't listed.
 * `save` answers with the
 * invoice and its number, or the reasons it was refused, and throws when
 * the server can't be reached; then nothing is printed and the bill stays.
 * A saved bill's receipt prints at once while the window is in front and
 * has the keyboard (`mayPrintNow`); otherwise it waits for "Print the
 * bill". Focus goes to "New bill". "Print again" asks first, showing
 * how many times the bill has printed, and records the reprint through
 * `recordReprint` before it prints marked "DUPLICATE / REPRINT" with the
 * server's time (A1b-1, ADR 0047 §5); without `recordReprint` it isn't
 * offered. The open bill is kept by `keeper`
 * and comes back after a reload; its UUID goes with it, so saving it again
 * returns the same invoice.
 *
 * W2a-2: a customer is chosen by phone or GSTIN (`findCustomers`): their
 * prices, their place of supply and credit come with them, and a bill to a
 * registered buyer prints their GSTIN and offers an A4 copy to sign. A
 * bill of ₹50,000 or more to a buyer without a GSTIN asks for the buyer's
 * details (Rule 46(f)) before it is saved. Neither the customer nor those
 * details are kept with the open bill.
 *
 * With `exchange` (W2b-2) it bills the new side of an exchange: see
 * `ExchangeMode`.
 *
 * The counter app (A5-1) saves bills on the PC before it prints them:
 * `printing` false says "Save", prints nothing and says printing comes
 * with the next update. A customer with a GSTIN
 * and no address on file (`has_address` false) has one typed (Rule 46).
 * Without `upiQr` it makes no QR and names the UPI ID and amount. With
 * `creditOf` (the counter app, A8-2) the payment panel asks what the
 * customer may have on credit: credit is offered only within it, with
 * what is left shown, and refused above it; without it (the web counter)
 * the server's save decides.
 *
 * With `receiptPrinter` (the counter app, A5-2) the receipt prints on the
 * PC's receipt printer, never through the browser: the Save click starts
 * the print, the bill is saved, then it prints while the screen says
 * "Printing…". A print that fails says why (and that the drawer didn't
 * open, for cash) and leaves "Print the bill". "Print again" and the A4
 * and A5 copies after the first print ask first, and the question lets
 * the cashier say nothing came out.
 */
export function BillingScreen({
    till,
    lookup,
    preview,
    save,
    upiQr,
    findCustomers,
    addCustomer,
    keeper,
    print = browserPrint,
    recordReprint,
    formatDate,
    onTakeReturn,
    onCleared,
    active = true,
    exchange,
    holds,
    printing = true,
    creditOf,
    receiptPrinter,
    onSavedChange,
    asideFooter,
}: {
    till: BillingTill;
    lookup: (text: string) => Promise<CounterLookup>;
    preview: (request: PreviewRequest) => Promise<PreviewAnswer>;
    /**
     * Saves the bill. Without it (the counter app's first sale screen,
     * A4-1b) the screen works bills out but takes no payment: F9 says so.
     */
    save?: (request: SaveRequest) => Promise<SaveAnswer>;
    /**
     * The QR for a UPI payment of the amount; null with no UPI ID set.
     * Without it (the counter app, A5-1) no QR is offered: the panel says
     * where the customer pays, and how much.
     */
    upiQr?: (amountPaise: number) => Promise<string | null>;
    /** Customers by phone or GSTIN, exactly. */
    findCustomers: (text: string) => Promise<CustomerLookup>;
    /**
     * Adds a customer the search found no one by (the counter app, A8-1).
     * Without it, customers are added in the back office.
     */
    addCustomer?: (customer: NewCustomer) => Promise<NewCustomerAnswer>;
    keeper?: BillKeeper;
    print?: () => void;
    /** Records a reprint before it prints; without it, "Print again" isn't offered. */
    recordReprint?: RecordReprint;
    formatDate: (date: string) => string;
    /** Opens the return screen (W2b-1); without it, no return is offered. */
    onTakeReturn?: () => void;
    /**
     * A bill with lines cleared unsaved (ADR 0042): its UUID, line count
     * and total, never its lines or customer, for the shift's report.
     */
    onCleared?: (cleared: {
        id: string;
        line_count: number;
        total_paise: number;
    }) => void;
    /** False while the return screen is open: this screen keeps its bill but takes no keys. */
    active?: boolean;
    exchange?: ExchangeMode;
    /**
     * Holding and recalling bills, in the counter app only (A4-2). Without
     * it Shift+F2 and Shift+F9 only say they come with the counter app.
     */
    holds?: BillHolds;
    /** False while saved bills don't print yet (the counter app, A5-1). */
    printing?: boolean;
    /**
     * What the customer may have on credit (the counter app, A8-2), asked
     * as the payment panel opens; null for a customer not found.
     */
    creditOf?: (partyId: string) => Promise<CreditStanding | null>;
    /** The counter app's receipt printer (A5-2); without it, the browser prints. */
    receiptPrinter?: ReceiptPrinter;
    /** The saved bill on screen, by its ID, or null once "New bill" closes it. */
    onSavedChange?: (id: string | null) => void;
    /** Shown at the foot of the bill's column, such as the last bill (A5-2). */
    asideFooter?: ReactNode;
}) {
    const { t, tc } = useUiText();
    const ids = useId();
    const scanRef = useRef<HTMLInputElement>(null);
    const listRef = useRef<HTMLUListElement>(null);
    const seq = useRef(0);
    // The bill left open before a reload, if any: read once.
    const [kept] = useState(() => keeper?.load() ?? null);
    const nextKey = useRef(
        Math.max(0, ...(kept?.lines ?? []).map((line) => line.key)) + 1,
    );

    const [billId, setBillId] = useState(() => kept?.id ?? uuid7());
    const [lines, setLines] = useState<BillLine[]>(kept?.lines ?? []);
    const [selected, setSelected] = useState(-1);
    const [billDiscount, setBillDiscount] = useState<BillDiscount | null>(
        kept?.billDiscount ?? null,
    );
    const [saving, setSaving] = useState(false);
    const [saved, setSaved] = useState<SavedInvoice | null>(null);
    // What prints, and a count so asking again prints again. A reprint's
    // receipt carries its marking.
    const [printJob, setPrintJob] = useState<{
        format: 'receipt' | PageSize;
        count: number;
        copy?: CopyMark;
    } | null>(null);
    // How many times the saved bill has printed: the original, then reprints.
    const [prints, setPrints] = useState(0);
    // The counter app's receipt: printing, or why it didn't print (A5-2).
    const [printState, setPrintState] = useState<PrintState>(null);
    // The bill on screen, for a print that finishes after "New bill".
    const shownBill = useRef<string | null>(null);
    // The reprint's token, started as its question opens.
    const reprintToken = useRef<Promise<string> | null>(null);

    useEffect(() => {
        onSavedChange?.(saved?.id ?? null);
    }, [saved, onSavedChange]);
    const [paymentRefusal, setPaymentRefusal] = useState<string | null>(null);
    // The buyer's details the save refused, by field (Rule 46(f)).
    const [buyerErrors, setBuyerErrors] = useState<Record<string, string>>({});
    // Never kept with the open bill: chosen again after a reload. An
    // exchange's is the returned bill's, fetched again after a reload.
    // The counter app keeps it, by ID, in its encrypted database (A4-2).
    const [customer, setCustomer] = useState<CounterCustomer | null>(
        () =>
            exchange?.customer ??
            (keeper?.keepsCustomer === true ? (kept?.customer ?? null) : null),
    );
    // Who held and recalled this bill, once recalled (A4-2).
    const [heldInfo, setHeldInfo] = useState<{
        held: HeldBy | null;
        recalled: HeldBy | null;
    } | null>(() =>
        kept?.held !== undefined && kept.held !== null
            ? { held: kept.held, recalled: kept.recalled ?? null }
            : null,
    );
    const [heldList, setHeldList] = useState<HeldSummary[]>([]);
    const [changes, setChanges] = useState<FigureChange[]>([]);
    // A recalled bill's figures when held, compared with today's once they
    // are worked out.
    const recallCheck = useRef<HeldFigures | null>(null);
    // The buyer's state typed for Rule 46(f), '' until chosen: the place of
    // supply for a buyer not registered (IGST Act s.10(1)(ca)), so the
    // preview asks with it. Never kept with the open bill.
    const [buyerState, setBuyerState] = useState('');
    const [scanText, setScanText] = useState('');
    const [matches, setMatches] = useState<CounterMatch[] | null>(null);
    const [activeMatch, setActiveMatch] = useState(0);
    const [matchQuantity, setMatchQuantity] = useState<string | null>(null);
    const [searching, setSearching] = useState(false);
    const [message, setMessage] = useState<string | null>(null);
    const [panel, setPanel] = useState<Panel | null>(null);
    const [bill, setBill] = useState<PreviewBill | null>(null);
    // The last figures the server worked out, by line: shown dimmed while
    // a change is worked out or refused, rather than nothing.
    const [good, setGood] = useState<{
        byKey: Map<number, PreviewLine>;
        totals: PreviewBill['totals'];
    } | null>(null);
    const [errors, setErrors] = useState<Record<string, string> | null>(null);
    const [updating, setUpdating] = useState(false);
    const [unreachable, setUnreachable] = useState(false);
    // A line or the bill is refused: nothing updates until it is fixed.
    const refused = errors !== null;
    // What the customer may have on credit, where the screen asks (the
    // counter app, A8-2): undefined until the payment panel has it.
    const [credit, setCredit] = useState<CreditStanding | null | undefined>(
        undefined,
    );
    const creditAsked =
        creditOf !== undefined &&
        customer !== null &&
        panel === 'payment' &&
        till.payment_modes.includes('credit');
    useEffect(() => {
        if (!creditAsked || creditOf === undefined || customer === null) {
            setCredit(undefined);

            return;
        }

        let current = true;
        creditOf(customer.id).then(
            (standing) => {
                if (current) {
                    setCredit(standing);
                }
            },
            () => {
                if (current) {
                    setCredit(null);
                }
            },
        );

        return () => {
            current = false;
        };
    }, [creditAsked, creditOf, customer]);
    // Credit needs the bill's customer, and where the screen asks, a
    // standing that allows it.
    const creditAllowed =
        customer !== null &&
        (creditOf === undefined ||
            credit?.kind === 'open' ||
            credit?.kind === 'limited');
    const payModes = till.payment_modes.filter(
        (one) => one !== 'credit' || creditAllowed,
    );
    const modes = payModes.length > 0 ? payModes : ['cash'];
    // Why a chosen customer isn't offered credit: Settings, or their standing.
    const creditNote =
        customer === null
            ? null
            : !till.payment_modes.includes('credit')
              ? t('Credit isn’t turned on for this counter.')
              : credit?.kind === 'needs_limit'
                ? t(
                      'Credit needs a credit limit set in the back office. Take cash, UPI or card.',
                  )
                : credit?.kind === 'unknown' || credit === null
                  ? t(
                        'This customer’s credit hasn’t reached this PC yet. Connect to the internet and wait for the items to update, or take cash, UPI or card.',
                    )
                  : null;

    const besideActions = useShiftActions();
    // Not on an exchange's new bill: the shift closes from the sale screen.
    const shiftActions = exchange === undefined ? besideActions : null;
    // Returns are offered where this user may take them (W2b-1).
    const takesReturns =
        till.returns !== null &&
        onTakeReturn !== undefined &&
        exchange === undefined;
    // An exchange's customer stays with the bill.
    const clearable =
        lines.length > 0 || (exchange === undefined && customer !== null);

    const modeLabels: Record<string, string> = {
        cash: t('Cash'),
        upi: t('UPI'),
        card: t('Card'),
        credit: t('Credit (pay later)'),
    };

    const focusScan = useCallback(() => {
        setPanel(null);
        setMatches(null);
        scanRef.current?.focus();
    }, []);

    // The latest change asks for the bill's figures; an older answer that
    // arrives late is dropped.
    useEffect(() => {
        seq.current += 1;
        const mine = seq.current;

        if (lines.length === 0) {
            setBill(null);
            setGood(null);
            setErrors(null);
            setUpdating(false);
            setUnreachable(false);

            return;
        }

        setUpdating(true);
        const keys = lines.map((line) => line.key);
        preview(
            previewRequest(
                lines,
                billDiscount,
                mine,
                customer?.id ?? null,
                buyerState,
            ),
        ).then(
            (answer) => {
                if (answer.seq !== seq.current) {
                    return;
                }

                setBill(answer.bill);

                if (answer.bill !== null) {
                    const worked = answer.bill;
                    setGood({
                        byKey: new Map(
                            keys.flatMap((key, index) => {
                                const figures = worked.lines[index];

                                return figures === undefined
                                    ? []
                                    : [[key, figures] as const];
                            }),
                        ),
                        totals: worked.totals,
                    });
                }
                setErrors(answer.errors);
                setUpdating(false);
                setUnreachable(false);

                const held = recallCheck.current;
                if (held !== null) {
                    recallCheck.current = null;
                    const changed =
                        answer.bill === null
                            ? []
                            : figureChanges(held, answer.bill);

                    if (changed.length > 0) {
                        setChanges(changed);
                        setMatches(null);
                        setPanel('changes');
                    }
                }
            },
            () => {
                if (mine !== seq.current) {
                    return;
                }

                setUpdating(false);
                setUnreachable(true);
            },
        );
    }, [lines, billDiscount, customer, buyerState, preview]);

    // The open bill is kept as it changes, so a reload finds it again.
    useEffect(() => {
        if (keeper === undefined) {
            return;
        }

        if (lines.length === 0) {
            keeper.clear();
        } else if (keeper.keepsCustomer === true) {
            keeper.keep(
                { id: billId, lines, billDiscount, customer },
                figuresOf(bill, lines),
            );
        } else {
            keeper.keep({ id: billId, lines, billDiscount });
        }
    }, [keeper, billId, lines, billDiscount, customer, bill]);

    // A saved bill's receipt prints once it is on screen; an A4 or A5
    // copy when asked for. The page's size goes with what prints.
    useEffect(() => {
        if (printJob !== null) {
            print();
        }
    }, [printJob, print]);

    const printAs = (format: 'receipt' | PageSize, copy?: CopyMark) =>
        setPrintJob((now) => ({
            format,
            count: (now?.count ?? 0) + 1,
            copy,
        }));

    // The counter app's print of `invoice` with `token`: counted only once
    // the printer has it (A5-2). A page copy opens its dialog once recorded.
    const printOnPc = async (
        token: Promise<string>,
        invoice: SavedInvoice,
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
                billId: invoice.id,
                format,
                nothingCameOut: false,
            });
            setPrints(printed.prints);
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
                invoice.payments.some(
                    (payment) =>
                        payment.mode === 'cash' && payment.amount_paise > 0,
                );

            if (shownBill.current === invoice.id) {
                setPrintState({ kind: 'failed', reason, drawer });
            } else {
                // The cashier moved on: the next bill's screen says so.
                setMessage(
                    t(
                        'Bill :number didn’t print. Print it from “Last bill on this PC”.',
                        { number: invoice.number },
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
            setPrints(printed.prints);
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

    // The first print of the saved bill: the original.
    const printOriginal = (format: 'receipt' | PageSize) => {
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
            setPrints((now) => Math.max(now, 1));
        }

        printAs(format);
    };

    // Recorded first; throws, printing nothing, when it can't be.
    const reprint = async () => {
        if (saved === null || recordReprint === undefined) {
            return;
        }

        const recorded = await recordReprint({
            document: 'invoice',
            id: saved.id,
        });
        setPrints(recorded.prints);
        printAs('receipt', reprintMark(recorded));
    };

    // The save's refusals: the bill's where the preview's show, the
    // payment's and the buyer's in the panel.
    const refuse = (refusals: Record<string, string>) => {
        const {
            payments: paymentReason,
            refunds: refundReason,
            ...others
        } = refusals;
        const typed = Object.fromEntries(
            Object.entries(others).filter(([key]) => key.startsWith('buyer.')),
        );
        const rest = Object.fromEntries(
            Object.entries(others).filter(([key]) => !key.startsWith('buyer.')),
        );

        if (Object.keys(rest).length > 0) {
            // What the bill itself needs shows where the preview's does.
            setErrors(rest);
            setPanel(null);
            setMessage(
                exchange === undefined
                    ? t('The bill wasn’t saved: see what needs attention.')
                    : t('The exchange wasn’t saved: see what needs attention.'),
            );
        } else {
            // The payment and the buyer's details stay in the panel.
            setBuyerErrors(typed);
            setPaymentRefusal(paymentReason ?? refundReason ?? null);
        }
    };

    const saveBill = async (
        payments: PaymentInput[],
        buyer: BuyerInput | null,
        refunds: RefundInput[],
    ) => {
        setSaving(true);
        setPaymentRefusal(null);
        setBuyerErrors({});

        try {
            const request = saveRequest(
                billId,
                lines,
                billDiscount,
                payments,
                customer?.id ?? null,
                buyer,
            );

            if (exchange !== undefined) {
                const refusals = await exchange.save(request, refunds);

                if (refusals !== null) {
                    refuse(refusals);
                }

                return;
            }

            if (save === undefined) {
                return;
            }

            // The counter app's print starts with the Save click, while the
            // window is in front with the keyboard; it prints once saved.
            const token =
                receiptPrinter === undefined
                    ? null
                    : quietly(receiptPrinter.begin('print', billId));
            const answer = await save(request);

            if (answer.invoice !== null) {
                keeper?.clear();
                setSaved(answer.invoice);
                shownBill.current = answer.invoice.id;
                reprintToken.current = null;
                if (token !== null) {
                    setPrints(0);
                    void printOnPc(token, answer.invoice, 'receipt');
                } else if (printing && mayPrintNow()) {
                    // Only into a window in front; else it waits for "Print the bill".
                    setPrints(1);
                    printAs('receipt');
                } else {
                    setPrints(0);
                }
                setLines([]);
                setSelected(-1);
                setBillDiscount(null);
                setCustomer(null);
                setBuyerState('');
                setHeldInfo(null);
                setBillId(uuid7());
                setMessage(null);
                setPanel('receipt');

                return;
            }

            refuse(answer.errors);
        } catch {
            setPaymentRefusal(
                exchange === undefined
                    ? t(
                          'The bill wasn’t saved: the server could not be reached, and nothing was printed. Check the internet connection and save again.',
                      )
                    : t(
                          'The exchange wasn’t saved: the server could not be reached, and nothing was printed. Check the internet connection and save again.',
                      ),
            );
        } finally {
            setSaving(false);
        }
    };

    const add = useCallback(
        (match: CounterMatch, quantity: string | null) => {
            const key = nextKey.current;
            nextKey.current += 1;
            const next = addToBill(
                lines,
                match,
                quantity ?? '1',
                match.pack_id,
                key,
            );
            setLines(next.lines);
            setSelected(next.selected);
            setMessage(null);
            setScanText('');
            setMatches(null);
            setMatchQuantity(null);
        },
        [lines],
    );

    const find = async (event: FormEvent) => {
        event.preventDefault();

        if (matches !== null && matches.length > 0) {
            const picked = matches[activeMatch];

            if (picked !== undefined) {
                add(picked, matchQuantity);
            }

            return;
        }

        const { quantity, text } = splitQuantity(scanText);

        if (text === '') {
            return;
        }

        setSearching(true);

        try {
            const found = await lookup(text);

            if (
                found.exact &&
                found.matches.length === 1 &&
                found.matches[0] !== undefined
            ) {
                add(found.matches[0], quantity);
            } else if (found.matches.length === 0) {
                setMessage(t('Nothing found for “:text”.', { text }));
            } else {
                setMatches(found.matches);
                setActiveMatch(0);
                setMatchQuantity(quantity);
                setMessage(
                    tc(
                        ':count match. Choose with ↑ and ↓, then Enter.|:count matches. Choose with ↑ and ↓, then Enter.',
                        found.matches.length,
                    ),
                );
            }
        } catch {
            setMessage(
                t(
                    'The server could not be reached. Check the internet connection and scan again.',
                ),
            );
        } finally {
            setSearching(false);
        }
    };

    const current = selected >= 0 ? lines[selected] : undefined;

    // An open bill emptied, unsaved: its lines, customer and payment go, and
    // the next one starts with a new UUID.
    const clearBill = () => {
        if (lines.length > 0 && exchange === undefined) {
            onCleared?.({
                id: billId,
                line_count: lines.length,
                total_paise: (bill ?? good)?.totals.total_paise ?? 0,
            });
        }

        startNewBill();
        setMessage(t('The bill was cleared.'));
    };

    // An empty bill with a new UUID: after clearing or holding.
    const startNewBill = () => {
        keeper?.clear();
        setLines([]);
        setSelected(-1);
        setBillDiscount(null);
        setCustomer(exchange?.customer ?? null);
        setBuyerState('');
        setPaymentRefusal(null);
        setBuyerErrors({});
        setHeldInfo(null);
        recallCheck.current = null;
        setBillId(uuid7());
        focusScan();
    };

    // Shift+F2 (A4-2): the bill goes to the held list.
    const holdBill = async () => {
        if (holds === undefined) {
            return;
        }

        if (lines.length === 0) {
            setMessage(t('Add an item first.'));

            return;
        }

        try {
            const refused = await holds.hold(
                { id: billId, lines, billDiscount, customer },
                figuresOf(bill, lines),
            );

            if (refused !== null) {
                setMessage(refused);

                return;
            }

            startNewBill();
            setMessage(t('The bill is held. Shift+F9 brings it back.'));
        } catch {
            setMessage(
                t(
                    'The bill couldn’t be held. Try again; if it keeps happening, restart the app.',
                ),
            );
        }
    };

    // Shift+F9 (A4-2): the held bills, into an empty bill only.
    const openRecall = async () => {
        if (holds === undefined) {
            return;
        }

        if (lines.length > 0) {
            setMessage(
                t('Hold or clear this bill first, then recall another.'),
            );

            return;
        }

        try {
            const held = await holds.list();

            if (held.length === 0) {
                setMessage(t('No bills are held.'));

                return;
            }

            setHeldList(held);
            setMatches(null);
            setPanel('recall');
        } catch {
            setMessage(
                t(
                    'The held bills couldn’t be read. Try again; if it keeps happening, restart the app.',
                ),
            );
        }
    };

    const recallBill = async (id: string) => {
        if (holds === undefined) {
            return;
        }

        try {
            const answer = await holds.recall(id);

            if (answer.bill === null) {
                setMessage(answer.error);
                focusScan();

                return;
            }

            const back = answer.bill;
            const keyed = back.lines.map((line) => ({
                ...line,
                key: nextKey.current++,
            }));
            recallCheck.current = back.figures;
            setBillId(back.id);
            setLines(keyed);
            setSelected(keyed.length - 1);
            setBillDiscount(back.billDiscount);
            setCustomer(back.customer);
            setBuyerState('');
            setHeldInfo({ held: back.held, recalled: back.recalled });
            focusScan();
            setMessage(
                t(
                    'The bill is back. Its prices, tax and discounts are worked out again for today.',
                ),
            );
        } catch {
            setMessage(
                t(
                    'The bill couldn’t be recalled. Try again; if it keeps happening, restart the app.',
                ),
            );
        }
    };

    const discardHeld = async (id: string) => {
        if (holds === undefined) {
            return;
        }

        try {
            const refused = await holds.discard(id);
            const held = await holds.list();
            setHeldList(held);

            if (held.length === 0) {
                focusScan();
            }

            setMessage(refused ?? t('The held bill was discarded.'));
        } catch {
            setMessage(
                t(
                    'The held bill couldn’t be discarded. Try again; if it keeps happening, restart the app.',
                ),
            );
        }
    };

    const openForLine = useCallback(
        (wanted: Panel) => {
            if (current === undefined) {
                setMessage(
                    t('Choose a line first: ↑ and ↓ move between lines.'),
                );

                return;
            }

            setMatches(null);
            setPanel(wanted);
        },
        [current, t],
    );

    // A line's button with no line chosen acts on the last line, as Tab
    // into the list does.
    const onLineButton = (wanted: Panel) => {
        if (current === undefined && lines.length > 0) {
            setSelected(lines.length - 1);
            setMatches(null);
            setPanel(wanted);

            return;
        }

        openForLine(wanted);
    };

    // What a key, or the button that shows it, asks for: every key has its
    // button on screen, so nobody needs to know the keys (ADR 0047 §17).
    const perform = (action: CounterAction) => {
        switch (action) {
            case 'takeReturn':
                if (takesReturns) {
                    onTakeReturn?.();
                }
                break;
            case 'removeLine':
                onLineButton('remove');
                break;
            case 'clearBill':
                if (clearable) {
                    setMatches(null);
                    setPanel('clear');
                }
                break;
            case 'scan':
            case 'close':
                focusScan();
                break;
            case 'quantity':
                openForLine('quantity');
                break;
            case 'pack':
                openForLine('pack');
                break;
            case 'lineDiscount':
                openForLine('lineDiscount');
                break;
            case 'billDiscount':
                setMatches(null);
                setPanel('billDiscount');
                break;
            case 'payment':
                if (save === undefined && exchange === undefined) {
                    setMessage(
                        t(
                            'Taking payment and saving bills come in the next update of the counter app. This screen works out the bill only.',
                        ),
                    );
                } else if (lines.length === 0) {
                    setMessage(t('Add an item first.'));
                } else if (refused) {
                    // Nothing is paid for while a line or the bill is
                    // refused; W2's save refuses it on the server too.
                    setMessage(
                        t('Correct the bill first: see what needs attention.'),
                    );
                } else {
                    setMatches(null);
                    setPanel('payment');
                }
                break;
            case 'hold':
                if (holds !== undefined) {
                    void holdBill();
                    break;
                }
                setMessage(
                    save === undefined
                        ? t(
                              'Holding and recalling bills come in a later update of the counter app.',
                          )
                        : t(
                              'Holding and recalling bills come with the counter app.',
                          ),
                );
                break;
            case 'recall':
                if (holds !== undefined) {
                    void openRecall();
                    break;
                }
                setMessage(
                    save === undefined
                        ? t(
                              'Holding and recalling bills come in a later update of the counter app.',
                          )
                        : t(
                              'Holding and recalling bills come with the counter app.',
                          ),
                );
                break;
        }
    };
    // A key reads the bill as it is when it is pressed.
    const onAction = useEffectEvent(perform);

    // The key map, wherever focus is on the screen.
    useEffect(() => {
        const onKey = (event: KeyboardEvent) => {
            const action = counterAction(event);

            if (!active) {
                return;
            }

            if (action === 'takeReturn') {
                if (takesReturns) {
                    event.preventDefault();
                    onAction(action);
                }

                return;
            }

            if (
                action === null ||
                action === 'removeLine' ||
                action === 'clearBill'
            ) {
                // Delete and Shift+Delete act only in the list of lines and
                // (Shift+Delete) an empty scan box: their own handlers.
                return;
            }

            event.preventDefault();
            onAction(action);
        };

        window.addEventListener('keydown', onKey);

        return () => window.removeEventListener('keydown', onKey);
    }, [active, takesReturns]);

    // Back from the return screen: the scan box again.
    useEffect(() => {
        if (active) {
            scanRef.current?.focus();
        }
    }, [active]);

    const moveSelection = (by: number) => {
        if (lines.length === 0) {
            return;
        }

        setSelected((now) =>
            Math.min(lines.length - 1, Math.max(0, (now < 0 ? 0 : now) + by)),
        );
    };

    const onScanKey = (event: ReactKeyboardEvent<HTMLInputElement>) => {
        // Right after a scan the box is empty and has the keyboard: Shift+
        // Delete asks to clear the bill there too. With text in the box it
        // stays cut, as Windows has it.
        if (
            counterAction(event.nativeEvent) === 'clearBill' &&
            event.currentTarget.value === ''
        ) {
            event.preventDefault();
            perform('clearBill');

            return;
        }

        if (event.key !== 'ArrowDown' && event.key !== 'ArrowUp') {
            return;
        }

        event.preventDefault();
        const by = event.key === 'ArrowDown' ? 1 : -1;

        if (matches !== null && matches.length > 0) {
            setActiveMatch((now) =>
                Math.min(matches.length - 1, Math.max(0, now + by)),
            );
        } else {
            moveSelection(by);
        }
    };

    const onListKey = (event: ReactKeyboardEvent<HTMLUListElement>) => {
        if (event.key === 'ArrowDown' || event.key === 'ArrowUp') {
            event.preventDefault();
            moveSelection(event.key === 'ArrowDown' ? 1 : -1);
        } else if (counterAction(event.nativeEvent) === 'clearBill') {
            event.preventDefault();
            setMatches(null);
            setPanel('clear');
        } else if (
            counterAction(event.nativeEvent) === 'removeLine' &&
            current !== undefined
        ) {
            event.preventDefault();
            setPanel('remove');
        }
    };

    const change = (update: (line: BillLine) => BillLine) => {
        setLines((now) =>
            now.map((line, index) =>
                index === selected ? update(line) : line,
            ),
        );
        focusScan();
    };

    const sorted = sortErrors(errors);
    const listId = `${ids}-matches`;
    // Figures shown are the last good ones; dimmed until they are current.
    const totals = good?.totals ?? null;
    const stale = updating || refused || unreachable;

    // The customer: their own card, or inside an exchange's, where they
    // can't be changed (A7-2b).
    const CustomerHeading = exchange === undefined ? 'h2' : 'h3';
    const customerCard = (
        <section
            aria-labelledby={`${ids}-customer`}
            className={cn(
                'flex flex-wrap items-center justify-between gap-2',
                exchange === undefined && 'rounded-md border border-border p-3',
            )}
        >
            <div className="text-sm">
                <CustomerHeading id={`${ids}-customer`} className="font-medium">
                    {t('Customer')}
                </CustomerHeading>
                {customer === null ? (
                    <>
                        <p className="text-muted-foreground">
                            {t('Walk-in customer')}
                        </p>
                        {exchange !== undefined && (
                            <p>
                                {t(
                                    'To bill a GST-registered buyer, take a return, then a new sale.',
                                )}
                            </p>
                        )}
                    </>
                ) : (
                    <>
                        <p>{customer.name}</p>
                        <p className="text-muted-foreground">
                            {customer.gstin !== null
                                ? t('GSTIN: :gstin', {
                                      gstin: customer.gstin,
                                  })
                                : t('Not registered for GST')}
                        </p>
                        {customer.phone !== null && (
                            // The phone as the picker shows it (masked where
                            // the role can't manage customers), so the
                            // cashier can see they chose the right person.
                            <p className="text-muted-foreground">
                                {t('Phone: :phone', { phone: customer.phone })}
                            </p>
                        )}
                    </>
                )}
            </div>
            {exchange === undefined && (
                <div className="flex gap-2">
                    <button
                        type="button"
                        className={cn(button, 'h-11')}
                        onClick={() => {
                            setMatches(null);
                            setPanel('customer');
                        }}
                    >
                        {customer === null
                            ? t('Choose a customer')
                            : t('Change')}
                    </button>
                    {customer !== null && (
                        <button
                            type="button"
                            className={cn(button, 'h-11')}
                            aria-label={t('Remove the customer')}
                            onClick={() => {
                                setCustomer(null);
                                setBuyerState('');
                                focusScan();
                            }}
                        >
                            {t('Remove')}
                        </button>
                    )}
                </div>
            )}
        </section>
    );

    return (
        <div className="grid gap-4 max-md:pb-24 md:min-h-0 md:flex-1 md:grid-cols-[minmax(0,1fr)_20rem] md:grid-rows-[minmax(0,1fr)_auto] lg:grid-cols-[minmax(0,1fr)_24rem] print:block print:pb-0">
            <div className="flex flex-col gap-3 md:min-h-0 print:block">
                <form
                    onSubmit={find}
                    className="flex flex-col gap-1 print:hidden"
                >
                    <label
                        htmlFor={`${ids}-scan`}
                        className="text-sm font-medium"
                    >
                        {t('Scan a barcode, or type a name or SKU')}
                    </label>
                    <input
                        ref={scanRef}
                        id={`${ids}-scan`}
                        role="combobox"
                        aria-expanded={matches !== null && matches.length > 0}
                        aria-controls={listId}
                        aria-activedescendant={
                            matches !== null && matches.length > 0
                                ? `${listId}-${activeMatch}`
                                : undefined
                        }
                        aria-describedby={`${ids}-scan-hint`}
                        autoComplete="off"
                        autoFocus
                        className={cn(field, 'h-12 text-lg')}
                        value={scanText}
                        onChange={(event) => {
                            setScanText(event.target.value);
                            setMatches(null);
                        }}
                        onKeyDown={onScanKey}
                    />
                    <p
                        id={`${ids}-scan-hint`}
                        className="text-xs text-muted-foreground"
                    >
                        {t('Type 3* before a scan to add 3.')}
                        {searching && ` ${t('Searching…')}`}
                    </p>
                    <ul
                        id={listId}
                        role="listbox"
                        aria-label={t('Matches')}
                        className={cn(
                            'rounded-md border border-border',
                            (matches === null || matches.length === 0) &&
                                'hidden',
                        )}
                    >
                        {(matches ?? []).map((match, index) => (
                            <li
                                key={match.variant_id + (match.pack_id ?? '')}
                                id={`${listId}-${index}`}
                                role="option"
                                aria-selected={index === activeMatch}
                                className={cn(
                                    'px-3 py-2 text-sm',
                                    index === activeMatch &&
                                        'bg-accent font-medium',
                                )}
                                onMouseDown={(event) => {
                                    event.preventDefault();
                                    add(match, matchQuantity);
                                }}
                            >
                                {match.name}
                                {match.sku !== null && (
                                    <span className="ml-2 text-muted-foreground">
                                        {match.sku}
                                    </span>
                                )}
                            </li>
                        ))}
                    </ul>
                </form>

                <p role="status" className="min-h-5 text-sm print:hidden">
                    {message}
                </p>

                {holds !== undefined && heldInfo !== null && (
                    <p className="text-xs text-muted-foreground print:hidden">
                        {heldInfo.held !== null &&
                            t('Held by :name, :when', {
                                name: heldInfo.held.name,
                                when: holds.formatTime(heldInfo.held.at),
                            })}
                        {heldInfo.recalled !== null && (
                            <>
                                {' · '}
                                {t('Recalled by :name, :when', {
                                    name: heldInfo.recalled.name,
                                    when: holds.formatTime(
                                        heldInfo.recalled.at,
                                    ),
                                })}
                            </>
                        )}
                    </p>
                )}

                {lines.length === 0 && panel !== 'receipt' && (
                    <div className="flex min-h-40 flex-1 flex-col items-center justify-center gap-2 rounded-md border border-border p-6 text-center print:hidden">
                        <p className="text-lg font-medium">
                            {t('No items yet. Scan the first one.')}
                        </p>
                        <p className="text-sm text-muted-foreground">
                            {t(
                                'Or type its name or SKU in the box above, then choose it from the list.',
                            )}
                        </p>
                    </div>
                )}
                <ul
                    ref={listRef}
                    role="listbox"
                    hidden={lines.length === 0}
                    tabIndex={0}
                    aria-label={t('Lines of the bill')}
                    aria-activedescendant={
                        current !== undefined
                            ? `${ids}-line-${current.key}`
                            : undefined
                    }
                    onKeyDown={onListKey}
                    // Coming in by Tab with no line chosen (as after a reload)
                    // chooses the last, so Delete, F4 and F8 act at once.
                    onFocus={() => {
                        if (selected < 0 && lines.length > 0) {
                            setSelected(lines.length - 1);
                        }
                    }}
                    className="min-h-40 flex-[0_1_auto] overflow-auto rounded-md border border-border outline-none focus-visible:ring-2 focus-visible:ring-ring print:hidden"
                >
                    {lines.map((line, index) => {
                        const unit = lineUnit(line);
                        const figures = good?.byKey.get(line.key);
                        const lineErrors = sorted.byLine.get(index) ?? [];

                        return (
                            <li
                                key={line.key}
                                id={`${ids}-line-${line.key}`}
                                role="option"
                                aria-selected={index === selected}
                                aria-describedby={
                                    lineErrors.length > 0
                                        ? `${ids}-line-${line.key}-error`
                                        : undefined
                                }
                                onClick={() => setSelected(index)}
                                className={cn(
                                    'grid grid-cols-[1fr_auto] gap-x-3 border-b border-border px-3 py-2.5 text-base last:border-b-0',
                                    index === selected && 'bg-accent',
                                )}
                            >
                                <span className="font-medium">
                                    {line.match.name}
                                </span>
                                <span
                                    className={cn(
                                        'text-right font-medium tabular-nums',
                                        stale && 'opacity-60',
                                    )}
                                >
                                    {figures !== undefined
                                        ? `₹${formatRupees(figures.total_paise)}`
                                        : // A line never worked out (refused, or
                                          // the server unreachable) shows its
                                          // reason, not "updating…".
                                          updating && t('updating…')}
                                </span>
                                <span className="text-sm text-muted-foreground">
                                    {formatQuantity(
                                        line.quantity,
                                        unit.unit,
                                        unit.perUnit,
                                    )}
                                    {figures !== undefined &&
                                        ` × ₹${formatRupees(figures.price_paise)}`}
                                    {line.discount !== null &&
                                        ` · ${t('discount :amount', { amount: discountText(line.discount) })}`}
                                </span>
                                <span className="text-right text-sm text-muted-foreground tabular-nums">
                                    {figures !== undefined &&
                                        (updating
                                            ? t('updating…')
                                            : taxText(figures, t))}
                                </span>
                                {lineErrors.length > 0 && (
                                    <span
                                        id={`${ids}-line-${line.key}-error`}
                                        className="col-span-2 text-sm text-destructive"
                                    >
                                        {lineErrors.join(' ')}
                                    </span>
                                )}
                            </li>
                        );
                    })}
                </ul>
                {panel === 'receipt' && saved !== null && (
                    <div className="min-h-0 flex-1 overflow-auto print:overflow-visible">
                        <SavedBill
                            saved={saved}
                            till={till}
                            modeLabels={modeLabels}
                            format={printJob?.format ?? 'receipt'}
                            copy={printJob?.copy}
                            prints={prints}
                            printing={printing}
                            printState={printState}
                            onPc={receiptPrinter !== undefined}
                            onPrint={printOriginal}
                            onReprint={
                                receiptPrinter !== undefined
                                    ? reprintOnPc
                                    : recordReprint === undefined
                                      ? undefined
                                      : reprint
                            }
                            onAsk={
                                receiptPrinter === undefined
                                    ? undefined
                                    : () => {
                                          reprintToken.current = quietly(
                                              receiptPrinter.begin(
                                                  'reprint',
                                                  saved.id,
                                              ),
                                          );
                                      }
                            }
                            onNewBill={() => {
                                setSaved(null);
                                setPrintJob(null);
                                setPrints(0);
                                setPrintState(null);
                                shownBill.current = null;
                                reprintToken.current = null;
                                focusScan();
                            }}
                            formatDate={formatDate}
                        />
                    </div>
                )}

                {panel !== 'receipt' && (
                    <div className="flex flex-wrap items-center gap-2 print:hidden">
                        {lines.length === 0 && (
                            <p className="basis-full text-sm text-muted-foreground">
                                {t('Add an item to use these.')}
                            </p>
                        )}
                        {(['quantity', 'pack', 'lineDiscount'] as const).map(
                            (action) => (
                                <KeyButton
                                    key={action}
                                    action={action}
                                    className="flex-auto"
                                    disabled={lines.length === 0}
                                    onClick={() => onLineButton(action)}
                                />
                            ),
                        )}
                        <KeyButton
                            action="removeLine"
                            className="flex-auto text-destructive"
                            disabled={lines.length === 0}
                            onClick={() => onLineButton('remove')}
                        />
                    </div>
                )}
            </div>

            {/* Its parts keep their height and the column scrolls as a whole:
                shrunk, a button was squashed on a short screen (#208). */}
            <aside className="flex flex-col gap-3 md:min-h-0 md:overflow-y-auto md:p-0.5 print:hidden [&>*]:shrink-0">
                {/* One card for the exchange and its customer, who can't be
                    changed: room for "Settle the exchange" on a short
                    screen (A7-2b's layout check at 1024 × 600). */}
                {exchange !== undefined && (
                    <section
                        aria-labelledby={`${ids}-exchange`}
                        className="space-y-2 rounded-md border border-border p-3"
                    >
                        <div className="flex items-start justify-between gap-2">
                            <div className="min-w-0 text-sm">
                                <h2
                                    id={`${ids}-exchange`}
                                    className="font-medium"
                                >
                                    {t('Exchange')}
                                </h2>
                                <p>
                                    {t('Return from bill :number: ₹:amount', {
                                        number: exchange.billNumber,
                                        amount: formatRupees(
                                            exchange.returnPaise,
                                        ),
                                    })}
                                </p>
                            </div>
                            <button
                                type="button"
                                className={cn(button, 'shrink-0')}
                                onClick={exchange.onBack}
                            >
                                {t('Back to the return')}
                            </button>
                        </div>
                        {customerCard}
                    </section>
                )}
                {panel !== 'payment' &&
                    (shiftActions === null ? (
                        takesReturns && (
                            <KeyButton
                                action="takeReturn"
                                onClick={() => perform('takeReturn')}
                            />
                        )
                    ) : (
                        // The shift's own actions beside it (the counter app, A8-3a).
                        <div className="flex gap-2 *:flex-1">
                            {takesReturns && (
                                <KeyButton
                                    action="takeReturn"
                                    onClick={() => perform('takeReturn')}
                                />
                            )}
                            {shiftActions}
                        </div>
                    ))}
                {exchange === undefined && customerCard}
                <section
                    aria-labelledby={`${ids}-totals`}
                    hidden={panel === 'payment'}
                    className="rounded-md border border-border bg-muted/40 p-4"
                >
                    <h2
                        id={`${ids}-totals`}
                        className="text-sm font-medium text-muted-foreground"
                    >
                        {t('Bill total')}
                    </h2>
                    <p
                        className={cn(
                            'text-5xl leading-tight font-bold tracking-tight tabular-nums',
                            stale && totals !== null && 'opacity-60',
                        )}
                    >
                        {totals !== null
                            ? `₹${formatRupees(totals.total_paise)}`
                            : lines.length === 0
                              ? '₹0'
                              : t('Updating…')}
                    </p>
                    {stale && totals !== null && (
                        <p className="text-sm text-muted-foreground">
                            {refused && !updating
                                ? t('Last good total: fix the line to update')
                                : t('updating…')}
                        </p>
                    )}
                    {totals !== null && (
                        <dl
                            className={cn(
                                'mt-2 grid grid-cols-[1fr_auto] gap-x-2 text-sm tabular-nums',
                                stale && 'opacity-60',
                            )}
                        >
                            <dt>{t('Items')}</dt>
                            <dd>{lines.length}</dd>
                            {totals.discount_paise > 0 && (
                                <>
                                    <dt>{t('Discount')}</dt>
                                    <dd>
                                        −₹{formatRupees(totals.discount_paise)}
                                    </dd>
                                </>
                            )}
                            {valueRows(totals, t).map(([label, paise]) => (
                                <Fragment key={label}>
                                    <dt>{label}</dt>
                                    <dd>₹{formatRupees(paise)}</dd>
                                </Fragment>
                            ))}
                            {totals.taxable_paise > 0 && (
                                <>
                                    <dt>{t('GST')}</dt>
                                    <dd>
                                        ₹
                                        {formatRupees(
                                            totals.cgst_paise +
                                                totals.sgst_paise +
                                                totals.igst_paise +
                                                totals.cess_paise,
                                        )}
                                    </dd>
                                </>
                            )}
                            {totals.round_off_paise !== 0 && (
                                <>
                                    <dt>{t('Round off')}</dt>
                                    <dd>
                                        {signedRupees(totals.round_off_paise)}
                                    </dd>
                                </>
                            )}
                        </dl>
                    )}
                    {billDiscount !== null && (
                        <p className="mt-1 text-sm">
                            {t('Bill discount: :amount', {
                                amount: discountText(billDiscount),
                            })}
                        </p>
                    )}
                    {unreachable && (
                        <p className="mt-2 text-sm text-destructive">
                            {t(
                                'The server could not be reached, so the totals are not up to date. They update with your next change.',
                            )}
                        </p>
                    )}
                    {!updating && sorted.bill.length > 0 && (
                        <ul className="mt-2 list-disc pl-5 text-sm text-destructive">
                            {sorted.bill.map((reason) => (
                                <li key={reason}>{reason}</li>
                            ))}
                        </ul>
                    )}
                    {!updating && sorted.byLine.size > 0 && (
                        <p className="mt-2 text-sm text-destructive">
                            {tc(
                                ':count line needs attention: see it in the list.|:count lines need attention: see them in the list.',
                                sorted.byLine.size,
                            )}
                        </p>
                    )}
                    {panel !== 'payment' && (
                        <div className="mt-3 flex flex-col gap-2">
                            <KeyButton
                                action="billDiscount"
                                className="self-start"
                                disabled={lines.length === 0}
                                onClick={() => perform('billDiscount')}
                            />
                            {(save !== undefined || exchange !== undefined) && (
                                <div className="flex flex-col gap-2 max-md:fixed max-md:inset-x-0 max-md:bottom-0 max-md:z-20 max-md:border-t max-md:border-border max-md:bg-background max-md:px-4 max-md:py-3">
                                    <KeyButton
                                        action="payment"
                                        label={
                                            exchange === undefined
                                                ? t('Take payment')
                                                : t('Settle the exchange')
                                        }
                                        primary
                                        disabled={lines.length === 0}
                                        aria-describedby={
                                            lines.length === 0
                                                ? `${ids}-pay-why`
                                                : undefined
                                        }
                                        onClick={() => perform('payment')}
                                    />
                                    {lines.length === 0 && (
                                        <p
                                            id={`${ids}-pay-why`}
                                            className="text-sm text-muted-foreground"
                                        >
                                            {t('Add an item first.')}
                                        </p>
                                    )}
                                </div>
                            )}
                        </div>
                    )}
                </section>
                {panel !== 'payment' && (holds !== undefined || clearable) && (
                    <div className="flex flex-wrap gap-2">
                        {holds !== undefined && (
                            <>
                                <KeyButton
                                    action="hold"
                                    className="flex-1"
                                    disabled={lines.length === 0}
                                    onClick={() => perform('hold')}
                                />
                                <KeyButton
                                    action="recall"
                                    className="flex-1"
                                    onClick={() => perform('recall')}
                                />
                            </>
                        )}
                        {clearable && (
                            <KeyButton
                                action="clearBill"
                                className="flex-1"
                                onClick={() => perform('clearBill')}
                            />
                        )}
                    </div>
                )}

                {panel === 'recall' && holds !== undefined && (
                    <RecallPanel
                        held={heldList}
                        limit={holds.limit}
                        formatTime={holds.formatTime}
                        onRecall={(id) => void recallBill(id)}
                        onDiscard={(id) => void discardHeld(id)}
                        onClose={focusScan}
                    />
                )}
                {panel === 'changes' && (
                    <ChangesPanel changes={changes} onDone={focusScan} />
                )}
                {panel === 'clear' && clearable && (
                    <PanelFrame title={t('Clear this bill?')}>
                        <p className="mb-2 text-sm">
                            {exchange === undefined
                                ? t(
                                      'Its items, customer and payment go. Nothing is saved or printed.',
                                  )
                                : t(
                                      'Its items and payment go; the return stays. Nothing is saved or printed.',
                                  )}
                        </p>
                        <div className="flex gap-2">
                            <button
                                type="button"
                                autoFocus
                                className={primary}
                                onClick={clearBill}
                            >
                                {t('Yes, clear the bill')}
                            </button>
                            <button
                                type="button"
                                className={button}
                                onClick={focusScan}
                            >
                                {t('Keep it')}
                            </button>
                        </div>
                    </PanelFrame>
                )}
                {panel === 'quantity' && current !== undefined && (
                    <QuantityPanel
                        line={current}
                        onDone={(quantity) =>
                            change((line) => ({ ...line, quantity }))
                        }
                        onCancel={focusScan}
                    />
                )}
                {panel === 'pack' && current !== undefined && (
                    <PackPanel
                        line={current}
                        onDone={(packId) =>
                            change((line) => ({ ...line, packId }))
                        }
                        onCancel={focusScan}
                    />
                )}
                {panel === 'lineDiscount' && current !== undefined && (
                    <DiscountPanel
                        title={t('Discount on :name', {
                            name: current.match.name,
                        })}
                        value={current.discount}
                        limit={till.max_discount_basis_points}
                        onDone={(discount) =>
                            change((line) => ({ ...line, discount }))
                        }
                        onCancel={focusScan}
                    />
                )}
                {panel === 'billDiscount' && (
                    <DiscountPanel
                        title={t('Discount on the bill')}
                        value={billDiscount}
                        limit={till.max_discount_basis_points}
                        onDone={(discount) => {
                            setBillDiscount(discount);
                            focusScan();
                        }}
                        onCancel={focusScan}
                    />
                )}
                {panel === 'remove' && current !== undefined && (
                    <PanelFrame
                        title={t('Remove :name from the bill?', {
                            name: current.match.name,
                        })}
                    >
                        <div className="flex gap-2">
                            <button
                                type="button"
                                autoFocus
                                className={primary}
                                onClick={() => {
                                    setLines((now) =>
                                        now.filter(
                                            (_, index) => index !== selected,
                                        ),
                                    );
                                    setSelected((now) =>
                                        Math.min(now, lines.length - 2),
                                    );
                                    focusScan();
                                }}
                            >
                                {t('Remove')}
                            </button>
                            <button
                                type="button"
                                className={button}
                                onClick={focusScan}
                            >
                                {t('Keep it')}
                            </button>
                        </div>
                    </PanelFrame>
                )}
                {panel === 'customer' && (
                    <CustomerPanel
                        findCustomers={findCustomers}
                        addCustomer={addCustomer}
                        onChoose={(chosen) => {
                            setCustomer(chosen);
                            setBuyerState('');
                            focusScan();
                        }}
                        onCancel={focusScan}
                    />
                )}
                {panel === 'payment' && (
                    <PaymentPanel
                        totalPaise={
                            updating ? null : (bill?.totals.total_paise ?? null)
                        }
                        // From the last good total, so the fields stay while
                        // a change of state is worked out.
                        buyerNeeded={
                            good !== null &&
                            good.totals.total_paise >=
                                till.buyer_details_from_paise &&
                            (customer === null || customer.gstin === null)
                        }
                        addressNeeded={
                            customer?.gstin != null &&
                            customer.has_address === false
                        }
                        printing={printing}
                        customer={customer}
                        states={till.states}
                        placeOfSupply={
                            updating || bill === null
                                ? null
                                : {
                                      ...bill.place_of_supply,
                                      interState: bill.inter_state,
                                  }
                        }
                        levy={till.receipt.intra_state_levy}
                        buyerState={buyerState}
                        onBuyerState={setBuyerState}
                        creditNote={creditNote}
                        credit={credit?.kind === 'limited' ? credit : null}
                        buyerErrors={buyerErrors}
                        refused={refused}
                        modes={modes}
                        modeLabels={modeLabels}
                        upiId={till.upi_id}
                        upiQr={upiQr}
                        saving={saving}
                        refusal={paymentRefusal}
                        onChanged={() => setPaymentRefusal(null)}
                        exchange={exchange}
                        onSave={(payments, buyer, refunds) =>
                            void saveBill(payments, buyer, refunds)
                        }
                        onCancel={() => {
                            setPaymentRefusal(null);
                            setBuyerErrors({});
                            setBuyerState('');
                            focusScan();
                        }}
                    />
                )}
                {asideFooter !== undefined && (
                    <div className="mt-auto border-t border-border pt-3">
                        {asideFooter}
                    </div>
                )}
            </aside>

            <KeyHelp
                className="hidden md:col-span-2 md:block print:hidden"
                only={['scan', 'close']}
                shown={holds === undefined ? [] : ['hold', 'recall']}
                hidden={[
                    ...(takesReturns ? [] : (['takeReturn'] as const)),
                    ...(save === undefined && exchange === undefined
                        ? (['payment'] as const)
                        : []),
                ]}
            />
        </div>
    );
}

/**
 * A saved bill: its receipt on screen and on the roll, and an A4 or A5
 * copy when asked for (ADR 0035 §12). Only what prints is shown to the
 * printer, with its own page size. A bill to a registered buyer offers an
 * A4 copy to sign (ADR 0035 §11). Focus starts on "New bill" (A1b-1).
 *
 * Not yet printed (the window wasn't in front), "Print the bill" prints
 * the original. After that, "Print again" asks first and prints a copy
 * once `onReprint` has recorded it.
 *
 * On the PC (`onPc`, A5-2) it says "Printing…" while the receipt prints,
 * or why it didn't; once printed, the A4 and A5 copies ask first like
 * "Print again", and the question offers "Nothing came out".
 */
function SavedBill({
    saved,
    till,
    modeLabels,
    format,
    copy,
    prints,
    printing,
    printState = null,
    onPc = false,
    onPrint,
    onReprint,
    onAsk,
    onNewBill,
    formatDate,
}: {
    saved: SavedInvoice;
    till: BillingTill;
    modeLabels: Record<string, string>;
    format: 'receipt' | PageSize;
    /** The receipt's marking when it was last printed as a reprint. */
    copy: CopyMark | undefined;
    prints: number;
    /** False: saved on the PC, nothing to print yet (A5-1). */
    printing: boolean;
    /** The counter app's receipt: printing, or why it didn't print. */
    printState?: PrintState;
    /** Printed on the PC (the counter app, A5-2). */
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
    onNewBill: () => void;
    formatDate: (date: string) => string;
}) {
    const { t, tc } = useUiText();
    const id = useId();
    const again = useReprintAsk<'receipt' | PageSize>(onReprint, onAsk);
    // On the PC, a copy after the first print is a reprint: asked first.
    const copyAsked = onPc && prints > 0 && onReprint !== undefined;
    const original = originalFor(saved.bill.document_kind);
    const registered = (saved.bill.buyer?.gstin ?? null) !== null;
    const payments = saved.payments.map((payment) => ({
        modeLabel: modeLabels[payment.mode] ?? payment.mode,
        amountPaise: payment.amount_paise,
        tenderedPaise: payment.tendered_paise,
    }));

    return (
        <section
            aria-labelledby={id}
            className="rounded-md border border-border p-3 print:border-0 print:p-0"
        >
            {/* Receipts print on the roll with no page margin; the driver's
                paper is the roll's width (runbook). A copy has its page. */}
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
                        {t('Saved: :number', { number: saved.number })}
                    </h2>
                    {!printing && (
                        <p className="text-sm">
                            {t(
                                'Saved on this PC. Printing comes with the next update of the counter app.',
                            )}
                        </p>
                    )}
                    {printing && registered && (
                        <p className="text-sm">
                            {t(
                                'A bill to a GST-registered buyer: print an A4 copy for them to sign.',
                            )}
                        </p>
                    )}
                    {printing && prints === 0 && !onPc && (
                        <p className="text-sm">
                            {t(
                                'Not printed: the counter wasn’t the window in front when the bill was saved.',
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
                    {!printing ? null : prints === 0 ? (
                        <button
                            type="button"
                            className={button}
                            disabled={printState?.kind === 'printing'}
                            onClick={() => onPrint('receipt')}
                        >
                            {t('Print the bill')}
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
                    {printing && (
                        <>
                            <button
                                type="button"
                                className={registered ? primary : button}
                                aria-expanded={
                                    copyAsked
                                        ? again.asking === 'A4'
                                        : undefined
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
                                    copyAsked
                                        ? again.asking === 'A5'
                                        : undefined
                                }
                                onClick={(event) =>
                                    copyAsked
                                        ? again.ask('A5', event.currentTarget)
                                        : onPrint('A5')
                                }
                            >
                                {t('Print an A5 copy')}
                            </button>
                        </>
                    )}
                    <button
                        type="button"
                        autoFocus
                        className={printing && registered ? button : primary}
                        onClick={onNewBill}
                    >
                        {t('New bill')}
                    </button>
                </div>
                {again.asking !== null && (
                    <ReprintConfirm
                        counts={[
                            tc(
                                'This bill has printed :count time.|This bill has printed :count times.',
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
                <ReceiptPreview
                    header={till.receipt}
                    bill={saved.bill}
                    counterName={till.name}
                    paper={till.paper}
                    number={saved.number}
                    payments={payments}
                    formatDate={formatDate}
                    copy={copy ?? original}
                />
            </div>
            {format !== 'receipt' && (
                <InvoicePage
                    header={till.receipt}
                    bill={saved.bill}
                    number={saved.number}
                    counterName={till.name}
                    payments={payments}
                    size={format}
                    formatDate={formatDate}
                    className={cn(
                        'hidden print:block',
                        onPc && EDGE_PADDING[format],
                    )}
                    copy={copy ?? original}
                />
            )}
        </section>
    );
}

function FieldError({
    id,
    text,
    live = false,
}: {
    id: string;
    text: string | null;
    /** Announced the moment it appears, not only after a save (the cash limit). */
    live?: boolean;
}) {
    return text === null ? null : (
        <p
            id={id}
            role={live ? 'alert' : undefined}
            className="text-sm text-destructive"
        >
            {text}
        </p>
    );
}

function PanelButtons({
    label,
    disabled = false,
    autoFocus = false,
    onCancel,
}: {
    label: string;
    disabled?: boolean;
    autoFocus?: boolean;
    onCancel: () => void;
}) {
    const { t } = useUiText();

    return (
        <div className="sticky bottom-0 z-10 flex gap-2 bg-background py-2">
            <button
                type="submit"
                className={primary}
                disabled={disabled}
                autoFocus={autoFocus}
            >
                {label}
            </button>
            <button type="button" className={button} onClick={onCancel}>
                {t('Cancel')}
            </button>
        </div>
    );
}

function QuantityPanel({
    line,
    onDone,
    onCancel,
}: {
    line: BillLine;
    onDone: (quantity: string) => void;
    onCancel: () => void;
}) {
    const { t } = useUiText();
    const id = useId();
    const [text, setText] = useState(line.quantity);
    const [error, setError] = useState<string | null>(null);
    const unit = lineUnit(line);

    return (
        <PanelFrame title={t('Quantity of :name', { name: line.match.name })}>
            <form
                className="flex flex-col gap-2"
                onSubmit={(event) => {
                    event.preventDefault();
                    const milli = signedThousandths(text);

                    if (milli === null || milli <= 0) {
                        setError(t('Enter a quantity above 0.'));

                        return;
                    }

                    onDone(text.trim());
                }}
            >
                <label htmlFor={id} className="text-sm">
                    {t('Quantity in :unit', { unit: unit.unit })}
                </label>
                <input
                    id={id}
                    autoFocus
                    inputMode="decimal"
                    autoComplete="off"
                    className={field}
                    value={text}
                    aria-invalid={error !== null}
                    aria-describedby={
                        error !== null ? `${id}-error` : undefined
                    }
                    onChange={(event) => setText(event.target.value)}
                    onFocus={(event) => event.target.select()}
                />
                <FieldError id={`${id}-error`} text={error} />
                <PanelButtons label={t('Change')} onCancel={onCancel} />
            </form>
        </PanelFrame>
    );
}

function PackPanel({
    line,
    onDone,
    onCancel,
}: {
    line: BillLine;
    onDone: (packId: string | null) => void;
    onCancel: () => void;
}) {
    const { t } = useUiText();
    const name = useId();
    const [chosen, setChosen] = useState<string | null>(line.packId);
    const options = [
        { id: null, label: line.match.unit },
        ...line.match.packs.map((pack) => ({
            id: pack.id,
            label: t(':unit of :factor :base', {
                unit: pack.unit,
                factor: pack.factor,
                base: line.match.unit,
            }),
        })),
    ];

    return (
        <PanelFrame title={t('Sell :name by', { name: line.match.name })}>
            <form
                className="flex flex-col gap-2"
                onSubmit={(event) => {
                    event.preventDefault();
                    onDone(chosen);
                }}
            >
                <fieldset className="flex flex-col gap-1">
                    <legend className="sr-only">{t('Unit or pack')}</legend>
                    {options.map((option, index) => (
                        <label
                            key={option.id ?? 'unit'}
                            className="flex items-center gap-2 text-sm"
                        >
                            <input
                                type="radio"
                                name={name}
                                autoFocus={
                                    option.id === chosen ||
                                    (index === 0 && chosen === null)
                                }
                                checked={option.id === chosen}
                                onChange={() => setChosen(option.id)}
                            />
                            {option.label}
                        </label>
                    ))}
                </fieldset>
                {line.match.packs.length === 0 && (
                    <p className="text-sm text-muted-foreground">
                        {t('This item is sold only by its own unit.')}
                    </p>
                )}
                <PanelButtons label={t('Change')} onCancel={onCancel} />
            </form>
        </PanelFrame>
    );
}

function DiscountPanel({
    title,
    value,
    limit,
    onDone,
    onCancel,
}: {
    title: string;
    value: BillDiscount | null;
    limit: number;
    onDone: (discount: BillDiscount | null) => void;
    onCancel: () => void;
}) {
    const { t } = useUiText();
    const id = useId();
    const [text, setText] = useState(discountText(value));
    const [error, setError] = useState<string | null>(null);

    return (
        <PanelFrame title={title}>
            <form
                className="flex flex-col gap-2"
                onSubmit={(event) => {
                    event.preventDefault();
                    const discount = parseDiscount(text);

                    if (discount === undefined) {
                        setError(
                            t(
                                'Type a percentage such as 10%, or an amount in rupees such as 50.',
                            ),
                        );

                        return;
                    }

                    onDone(discount);
                }}
            >
                <label htmlFor={id} className="text-sm">
                    {t('Discount')}
                </label>
                <input
                    id={id}
                    autoFocus
                    autoComplete="off"
                    className={field}
                    value={text}
                    aria-invalid={error !== null}
                    aria-describedby={`${id}-hint${error !== null ? ` ${id}-error` : ''}`}
                    onChange={(event) => setText(event.target.value)}
                    onFocus={(event) => event.target.select()}
                />
                <p id={`${id}-hint`} className="text-xs text-muted-foreground">
                    {isNoLimit('max_discount_basis_points', limit)
                        ? t(
                              '10% for a percentage, or 50 for ₹50. Empty for none. You have no limit.',
                          )
                        : t(
                              '10% for a percentage, or 50 for ₹50. Empty for none. Your limit is :limit%.',
                              {
                                  limit: percentText(limit),
                              },
                          )}
                </p>
                <FieldError id={`${id}-error`} text={error} />
                <PanelButtons label={t('Apply')} onCancel={onCancel} />
            </form>
        </PanelFrame>
    );
}

/**
 * The customer picker (W2a-2): a phone number or a GSTIN finds active
 * customers exactly. At the web counter customers are added in the back
 * office; in the counter app (A8-1, `addCustomer`) one the search found
 * no one by is added here, with a name.
 */
function CustomerPanel({
    findCustomers,
    addCustomer,
    onChoose,
    onCancel,
}: {
    findCustomers: (text: string) => Promise<CustomerLookup>;
    addCustomer?: (customer: NewCustomer) => Promise<NewCustomerAnswer>;
    onChoose: (customer: CounterCustomer) => void;
    onCancel: () => void;
}) {
    const { t, tc } = useUiText();
    const id = useId();
    const [text, setText] = useState('');
    const [found, setFound] = useState<CounterCustomer[] | null>(null);
    const [error, setError] = useState<string | null>(null);
    const [searching, setSearching] = useState(false);
    // What the last search was for, and whether it is being added.
    const [searched, setSearched] = useState('');
    const [adding, setAdding] = useState(false);

    if (adding && addCustomer !== undefined) {
        return (
            <AddCustomerForm
                text={searched}
                addCustomer={addCustomer}
                onAdded={onChoose}
                onBack={() => setAdding(false)}
            />
        );
    }

    const search = async (event: FormEvent) => {
        event.preventDefault();

        if (text.trim() === '') {
            setError(
                t('Type a 10-digit phone number or a 15-character GSTIN.'),
            );

            return;
        }

        setSearching(true);
        setError(null);

        try {
            const answer = await findCustomers(text.trim());
            setError(answer.error);
            setFound(answer.error === null ? answer.customers : null);
            setSearched(text.trim());
        } catch {
            setError(
                t(
                    'The server could not be reached. Check the internet connection and try again.',
                ),
            );
        } finally {
            setSearching(false);
        }
    };

    return (
        <PanelFrame title={t('Choose a customer')}>
            <form className="flex flex-col gap-2" onSubmit={search}>
                <label htmlFor={id} className="text-sm">
                    {t('Phone number or GSTIN')}
                </label>
                <input
                    id={id}
                    autoFocus
                    autoComplete="off"
                    className={field}
                    value={text}
                    aria-invalid={error !== null}
                    aria-describedby={
                        error !== null ? `${id}-error` : undefined
                    }
                    onChange={(event) => setText(event.target.value)}
                />
                <FieldError id={`${id}-error`} text={error} />
                {searching && (
                    <p role="status" className="text-sm">
                        {t('Searching…')}
                    </p>
                )}
                <PanelButtons
                    label={t('Find')}
                    disabled={searching}
                    onCancel={onCancel}
                />
            </form>
            {found !== null && (
                <div className="mt-2 flex flex-col gap-1">
                    <p role="status" className="text-sm">
                        {found.length === 0
                            ? addCustomer !== undefined
                                ? t(
                                      'No customer has this phone number or GSTIN.',
                                  )
                                : t(
                                      'No customer has this phone number or GSTIN. Customers are added in the back office.',
                                  )
                            : tc(
                                  ':count customer found.|:count customers found.',
                                  found.length,
                              )}
                    </p>
                    {found.map((one) => (
                        <button
                            key={one.id}
                            type="button"
                            className={cn(
                                button,
                                'h-auto flex-col items-start py-2',
                            )}
                            onClick={() => onChoose(one)}
                        >
                            <span>{one.name}</span>
                            <span className="text-xs text-muted-foreground">
                                {[
                                    one.gstin !== null
                                        ? t('GSTIN: :gstin', {
                                              gstin: one.gstin,
                                          })
                                        : null,
                                    one.phone,
                                    one.state.name,
                                ]
                                    .filter((part) => part !== null)
                                    .join(' · ')}
                            </span>
                        </button>
                    ))}
                    {found.length === 0 && addCustomer !== undefined && (
                        <button
                            type="button"
                            className={button}
                            autoFocus
                            onClick={() => setAdding(true)}
                        >
                            {t('Add a new customer')}
                        </button>
                    )}
                </div>
            )}
        </PanelFrame>
    );
}

/**
 * Adds the customer the search found no one by (A8-1): the phone or GSTIN
 * searched for, and a name. Saved on this PC and sent with the next push;
 * no credit until the back office sets a limit. The UUID is made once, so
 * trying again never adds them twice.
 */
function AddCustomerForm({
    text,
    addCustomer,
    onAdded,
    onBack,
}: {
    text: string;
    addCustomer: (customer: NewCustomer) => Promise<NewCustomerAnswer>;
    onAdded: (customer: CounterCustomer) => void;
    onBack: () => void;
}) {
    const { t } = useUiText();
    const id = useId();
    const [customerId] = useState(() => uuid7());
    const [name, setName] = useState('');
    const [errors, setErrors] = useState<NewCustomerAnswer['errors']>({});
    const [saving, setSaving] = useState(false);
    const nameRef = useRef<HTMLInputElement>(null);
    const gstin = /^[0-9]{2}[0-9A-Za-z]{13}$/.test(text.replace(/\s+/g, ''));

    const submit = async (event: FormEvent) => {
        event.preventDefault();

        if (name.trim() === '') {
            setErrors({ name: t('Type the customer’s name.') });
            nameRef.current?.focus();

            return;
        }

        setSaving(true);
        setErrors({});

        try {
            const answer = await addCustomer({
                id: customerId,
                name: name.trim(),
                text,
            });

            if (answer.customer !== null) {
                onAdded(answer.customer);

                return;
            }

            setErrors(answer.errors);

            if (answer.errors.name !== undefined) {
                nameRef.current?.focus();
            }
        } finally {
            setSaving(false);
        }
    };

    return (
        <PanelFrame title={t('Add a new customer')}>
            <form className="flex flex-col gap-2" onSubmit={submit}>
                <p className="text-sm">
                    {gstin
                        ? t('GSTIN: :gstin', {
                              gstin: text.replace(/\s+/g, '').toUpperCase(),
                          })
                        : t('Phone: :phone', { phone: text })}
                </p>
                <label htmlFor={id} className="text-sm">
                    {t('Customer’s name')}
                </label>
                <input
                    id={id}
                    ref={nameRef}
                    autoFocus
                    autoComplete="off"
                    maxLength={120}
                    className={field}
                    value={name}
                    aria-invalid={errors.name !== undefined}
                    aria-describedby={
                        errors.name !== undefined ? `${id}-error` : undefined
                    }
                    onChange={(event) => setName(event.target.value)}
                />
                <FieldError id={`${id}-error`} text={errors.name ?? null} />
                <p className="text-sm text-muted-foreground">
                    {t(
                        'Saved on this PC and sent to the back office once the PC is online. Credit needs a credit limit set in the back office.',
                    )}
                </p>
                <FieldError
                    id={`${id}-customer`}
                    text={errors.customer ?? null}
                    live
                />
                {saving && (
                    <p role="status" className="text-sm">
                        {t('Adding…')}
                    </p>
                )}
                <PanelButtons
                    label={t('Add and choose')}
                    disabled={saving}
                    onCancel={onBack}
                />
            </form>
        </PanelFrame>
    );
}

/**
 * Rule 46(f)'s buyer details (ADR 0035 §13): typed on a bill of ₹50,000 or
 * more to a buyer without a GSTIN, and kept on the invoice only. With a
 * customer chosen, the name is theirs, and an address typed here replaces
 * theirs on this bill. The state starts blank, never the shop's: it is the
 * place of supply (IGST Act s.10(1)(ca), ADR 0035 §15), shown as it changes.
 */
function BuyerFields({
    registered,
    customer,
    states,
    placeOfSupply,
    levy,
    buyer,
    buyerState,
    onBuyerState,
    errors,
    onChange,
}: {
    customer: CounterCustomer | null;
    states: { code: string; name: string }[];
    /** Null while the bill is worked out again. */
    placeOfSupply: PlaceOfSupply | null;
    levy: string;
    buyer: Omit<BuyerInput, 'state_code'>;
    buyerState: string;
    onBuyerState: (code: string) => void;
    errors: Record<string, string>;
    onChange: (buyer: Omit<BuyerInput, 'state_code'>) => void;
    /**
     * A customer with a GSTIN and no address on file: the address is typed
     * (Rule 46); their state comes from the GSTIN, so none is chosen.
     */
    registered: boolean;
}) {
    const { t } = useUiText();
    const id = useId();
    const described = (key: string) =>
        errors[`buyer.${key}`] !== undefined ? `${id}-${key}-error` : undefined;

    return (
        <fieldset className="flex flex-col gap-1 rounded-md border border-border p-2">
            <legend className="px-1 text-sm font-medium">
                {t('Buyer’s details')}
            </legend>
            <p className="text-xs text-muted-foreground">
                {registered
                    ? t(
                          'This customer has a GSTIN but no address in Customers, and a tax invoice to them prints it (CGST Rule 46). Type it here: it goes on this bill only.',
                      )
                    : t(
                          'A bill of ₹50,000 or more to a buyer without a GSTIN names the buyer (CGST Rule 46(f)). These go on this bill only.',
                      )}
            </p>
            {customer === null ? (
                <>
                    <label htmlFor={`${id}-name`} className="text-sm">
                        {t('Buyer’s name')}
                    </label>
                    <input
                        id={`${id}-name`}
                        name="buyer.name"
                        autoComplete="off"
                        className={field}
                        value={buyer.name}
                        aria-invalid={described('name') !== undefined}
                        aria-describedby={described('name')}
                        onChange={(event) =>
                            onChange({ ...buyer, name: event.target.value })
                        }
                    />
                    <FieldError
                        id={`${id}-name-error`}
                        text={errors['buyer.name'] ?? null}
                    />
                </>
            ) : (
                <p className="text-sm">
                    {t('Buyer: :name', { name: customer.name })}
                </p>
            )}
            <label htmlFor={`${id}-address`} className="text-sm">
                {customer === null || registered
                    ? t('Buyer’s address')
                    : t('Buyer’s address, if not the one in Customers')}
            </label>
            <textarea
                id={`${id}-address`}
                name="buyer.address"
                rows={2}
                className={cn(field, 'h-auto py-2')}
                value={buyer.address}
                aria-invalid={described('address') !== undefined}
                aria-describedby={described('address')}
                onChange={(event) =>
                    onChange({ ...buyer, address: event.target.value })
                }
            />
            <FieldError
                id={`${id}-address-error`}
                text={errors['buyer.address'] ?? null}
            />
            <label htmlFor={`${id}-delivery`} className="text-sm">
                {t('Delivery address')}
            </label>
            <textarea
                id={`${id}-delivery`}
                name="buyer.delivery_address"
                rows={2}
                className={cn(field, 'h-auto py-2')}
                value={buyer.delivery_address}
                aria-invalid={described('delivery_address') !== undefined}
                aria-describedby={described('delivery_address')}
                onChange={(event) =>
                    onChange({
                        ...buyer,
                        delivery_address: event.target.value,
                    })
                }
            />
            <FieldError
                id={`${id}-delivery_address-error`}
                text={errors['buyer.delivery_address'] ?? null}
            />
            {!registered && (
                <>
                    <label htmlFor={`${id}-state`} className="text-sm">
                        {t('Buyer’s state')}
                    </label>
                    <select
                        id={`${id}-state`}
                        name="buyer.state_code"
                        className={field}
                        value={buyerState}
                        aria-invalid={described('state_code') !== undefined}
                        aria-describedby={[
                            described('state_code'),
                            `${id}-place`,
                        ]
                            .filter((one) => one !== undefined)
                            .join(' ')}
                        onChange={(event) => onBuyerState(event.target.value)}
                    >
                        <option value="">
                            {customer === null
                                ? t('Choose the buyer’s state')
                                : t('The customer’s state: :name (:code)', {
                                      name: customer.state.name,
                                      code: customer.state.code,
                                  })}
                        </option>
                        {states.map((state) => (
                            <option key={state.code} value={state.code}>
                                {t(':name (:code)', {
                                    name: state.name,
                                    code: state.code,
                                })}
                            </option>
                        ))}
                    </select>
                    <FieldError
                        id={`${id}-state_code-error`}
                        text={errors['buyer.state_code'] ?? null}
                    />
                    <p
                        id={`${id}-place`}
                        role="status"
                        className="text-xs text-muted-foreground"
                    >
                        {customer === null && buyerState === ''
                            ? t(
                                  'The place of supply is the buyer’s state, once chosen.',
                              )
                            : placeOfSupply === null
                              ? t('Place of supply: updating…')
                              : placeOfSupply.interState
                                ? t(
                                      'Place of supply: :name (:code), another state, so IGST.',
                                      {
                                          name: placeOfSupply.name,
                                          code: placeOfSupply.code,
                                      },
                                  )
                                : t(
                                      'Place of supply: :name (:code), this shop’s state, so CGST and :levy.',
                                      {
                                          name: placeOfSupply.name,
                                          code: placeOfSupply.code,
                                          levy,
                                      },
                                  )}
                    </p>
                </>
            )}
        </fieldset>
    );
}

/**
 * F9's panel: the payment by mode, or for an exchange (W2b-2) the balance
 * between the return and the new bill: paid by mode like a bill, refunded
 * by mode like a return (`useRefundModes`), or nothing either way.
 */
function PaymentPanel({
    totalPaise: billPaise,
    buyerNeeded,
    addressNeeded,
    printing,
    customer,
    states,
    placeOfSupply,
    levy,
    buyerState,
    onBuyerState,
    creditNote,
    credit,
    buyerErrors,
    refused,
    modes,
    modeLabels,
    upiId,
    upiQr,
    saving,
    refusal,
    exchange,
    onSave,
    onCancel,
    onChanged,
}: {
    totalPaise: number | null;
    /** Rule 46(f): the buyer's details are asked for before saving. */
    buyerNeeded: boolean;
    /** Rule 46: a registered buyer's address, with none on file. */
    addressNeeded: boolean;
    /** False: the button says "Save", as nothing prints yet. */
    printing: boolean;
    customer: CounterCustomer | null;
    states: { code: string; name: string }[];
    /** Null while the bill is worked out again. */
    placeOfSupply: PlaceOfSupply | null;
    /** SGST or UTGST, for the shop's own state. */
    levy: string;
    /** The buyer's state, '' until chosen: the preview asks with it. */
    buyerState: string;
    onBuyerState: (code: string) => void;
    /** Why the chosen customer isn't offered credit, if they aren't. */
    creditNote: string | null;
    /** Their limit and what is left of it, where the screen knows (A8-2). */
    credit: Extract<CreditStanding, { kind: 'limited' }> | null;
    buyerErrors: Record<string, string>;
    refused: boolean;
    modes: string[];
    modeLabels: Record<string, string>;
    upiId: string;
    /** Without it, no QR: the UPI ID and amount are named. */
    upiQr: ((amountPaise: number) => Promise<string | null>) | undefined;
    saving: boolean;
    /** Why the save was refused or failed, for the cashier. */
    refusal: string | null;
    /** The mode or amounts changed: a refusal of the old ones no longer holds. */
    onChanged?: () => void;
    exchange?: Pick<ExchangeMode, 'returnPaise' | 'refundSource' | 'returns'>;
    onSave: (
        payments: PaymentInput[],
        buyer: BuyerInput | null,
        refunds: RefundInput[],
    ) => void;
    onCancel: () => void;
}) {
    const { t } = useUiText();
    const id = useId();
    // An exchange settles the difference: the customer pays what the new
    // bill is above the return, or is refunded what it is below.
    const balance =
        billPaise === null ? null : billPaise - (exchange?.returnPaise ?? 0);
    const totalPaise = balance === null ? null : Math.max(balance, 0);
    const refund = useRefundModes(
        exchange?.refundSource ?? NO_REFUNDS,
        balance === null ? null : Math.max(-balance, 0),
        true,
    );
    const paying = exchange === undefined || (balance !== null && balance > 0);
    const refunding = exchange !== undefined && balance !== null && balance < 0;
    const even = exchange !== undefined && balance === 0;
    // At ₹2,00,000 or more nothing is chosen until the cashier picks a
    // mode: Cash can't take it all (s.269ST; #135's staging fix).
    const [chosen, setMode] = useState<string | null>(null);
    const large = totalPaise !== null && totalPaise >= CASH_RECEIPT_LIMIT_PAISE;
    const mode =
        chosen ?? (large && modes[0] === 'cash' ? null : (modes[0] ?? 'cash'));
    const [buyer, setBuyer] = useState<Omit<BuyerInput, 'state_code'>>({
        name: '',
        address: '',
        delivery_address: '',
    });
    const [split, setSplit] = useState(false);
    const [amounts, setAmounts] = useState<Record<string, string>>({});
    const [received, setReceived] = useState('');
    const [upiReceived, setUpiReceived] = useState(false);
    const [qr, setQr] = useState<{ paise: number; src: string | null } | null>(
        null,
    );
    const [error, setError] = useState<string | null>(null);
    // A refusal of the old mode or amounts, here or from the save, no
    // longer holds once they change.
    const changed = () => {
        setError(null);
        onChanged?.();
    };
    const receivedPaise =
        received.trim() === '' ? null : rupeesToPaise(received);

    // What each mode pays: all of it in one mode, or as typed when split.
    const shares: { mode: string; paise: number | null }[] = split
        ? modes.map((one) => ({
              mode: one,
              paise:
                  (amounts[one] ?? '').trim() === ''
                      ? 0
                      : rupeesToPaise(amounts[one] ?? ''),
          }))
        : mode === null
          ? []
          : [{ mode, paise: totalPaise }];
    const upiPaise =
        shares.find((share) => share.mode === 'upi')?.paise ?? null;
    const splitSum = shares.reduce((sum, share) => sum + (share.paise ?? 0), 0);
    // Income-tax Act 1961 s.269ST: never ₹2,00,000 or more in cash from one
    // person (ADR 0042, S5-2). The server refuses it too.
    const cashPaise = shares.reduce(
        (sum, share) =>
            share.mode === 'cash' ? sum + (share.paise ?? 0) : sum,
        0,
    );
    const cashLimit =
        paying && cashPaise >= CASH_RECEIPT_LIMIT_PAISE
            ? t(
                  'Cash of ₹2,00,000 or more can’t be taken from one person. Take the rest by UPI or card.',
              )
            : null;

    // The QR for the UPI amount, asked for again when the amount changes.
    useEffect(() => {
        if (
            upiQr === undefined ||
            upiPaise === null ||
            upiPaise <= 0 ||
            upiId === ''
        ) {
            return;
        }

        let current = true;
        upiQr(upiPaise).then(
            (src) => {
                if (current) {
                    setQr({ paise: upiPaise, src });
                }
            },
            () => {
                if (current) {
                    setQr({ paise: upiPaise, src: null });
                }
            },
        );

        return () => {
            current = false;
        };
    }, [upiPaise, upiId, upiQr]);

    const submit = (event: FormEvent) => {
        event.preventDefault();

        if (totalPaise === null || refused) {
            setError(
                refused
                    ? t('Correct the bill first: see what needs attention.')
                    : t('Wait for the total to update.'),
            );

            return;
        }

        const buyerInput =
            buyerNeeded || addressNeeded
                ? { ...buyer, state_code: buyerState }
                : null;

        if (!paying) {
            const refunds = refunding ? refund.collect() : [];
            setError(null);

            if (refunds !== null) {
                onSave([], buyerInput, refunds);
            }

            return;
        }

        if (!split && mode === null) {
            setError(t('Choose how the customer pays.'));

            return;
        }

        if (shares.some((share) => share.paise === null)) {
            setError(t('Enter amounts in rupees and paise, such as 49.50.'));

            return;
        }

        if (split && splitSum !== totalPaise) {
            const figures = {
                paid: formatRupees(splitSum),
                total: formatRupees(totalPaise),
            };
            setError(
                exchange === undefined
                    ? t(
                          'The payments come to ₹:paid, but the bill is ₹:total. They must match exactly.',
                          figures,
                      )
                    : t(
                          'The payments come to ₹:paid, but the customer pays ₹:total. They must match exactly.',
                          figures,
                      ),
            );

            return;
        }

        const cash = !split && mode === 'cash';

        if (
            cash &&
            received.trim() !== '' &&
            (receivedPaise === null || receivedPaise < totalPaise)
        ) {
            setError(
                exchange === undefined
                    ? t('Enter at least the bill total, ₹:total.', {
                          total: formatRupees(totalPaise),
                      })
                    : t('Enter at least what the customer pays, ₹:total.', {
                          total: formatRupees(totalPaise),
                      }),
            );

            return;
        }

        // Credit within what is left (A8-2), in the server's own words.
        const creditPaise = shares.reduce(
            (sum, share) =>
                share.mode === 'credit' ? sum + (share.paise ?? 0) : sum,
            0,
        );

        if (credit !== null && creditPaise > credit.left_paise) {
            const name = customer?.name ?? '';
            const limit = formatRupees(credit.limit_paise);
            setError(
                credit.left_paise <= 0
                    ? t(
                          ':name has no credit left (limit ₹:limit). Take the payment by another mode.',
                          { name, limit },
                      )
                    : t(
                          'This bill takes :name over their credit limit of ₹:limit: ₹:available is left. Take the rest by another mode.',
                          {
                              name,
                              limit,
                              available: formatRupees(credit.left_paise),
                          },
                      ),
            );

            return;
        }

        // Shown already, and gone once the cash is under the limit.
        if (cashLimit !== null) {
            setError(null);

            return;
        }

        if (upiPaise !== null && upiPaise > 0 && !upiReceived) {
            setError(t('Tick that the UPI payment has arrived.'));

            return;
        }

        setError(null);
        onSave(
            shares
                .filter((share) => (share.paise ?? 0) > 0)
                .map((share) => ({
                    mode: share.mode,
                    amount_paise: share.paise ?? 0,
                    tendered_paise: cash ? receivedPaise : null,
                })),
            buyerInput,
            [],
        );
    };

    const shown =
        error ?? cashLimit ?? (refunding ? refund.formError : null) ?? refusal;

    return (
        <PanelFrame
            title={
                exchange === undefined ? t('Payment') : t('Settle the exchange')
            }
        >
            <form className="flex flex-col gap-2" onSubmit={submit} noValidate>
                {exchange === undefined ? (
                    <p className="text-sm">
                        {totalPaise === null
                            ? t('Total: updating…')
                            : t('Total: ₹:total', {
                                  total: formatRupees(totalPaise),
                              })}
                    </p>
                ) : (
                    <>
                        <p className="text-sm">
                            {billPaise === null
                                ? t('Return ₹:return, new bill updating…', {
                                      return: formatRupees(
                                          exchange.returnPaise,
                                      ),
                                  })
                                : t('Return ₹:return, new bill ₹:bill', {
                                      return: formatRupees(
                                          exchange.returnPaise,
                                      ),
                                      bill: formatRupees(billPaise),
                                  })}
                        </p>
                        {balance !== null && (
                            <p className="text-lg font-semibold">
                                {balance > 0
                                    ? t('Customer pays ₹:amount', {
                                          amount: formatRupees(balance),
                                      })
                                    : balance < 0
                                      ? t('We refund ₹:amount', {
                                            amount: formatRupees(-balance),
                                        })
                                      : t('Nothing to pay or refund')}
                            </p>
                        )}
                        <ReturnLimit returns={exchange.returns} />
                    </>
                )}
                {paying && (
                    <>
                        {!split && (
                            <fieldset className="flex flex-col gap-1">
                                <legend className="text-sm">
                                    {t('Paid by')}
                                </legend>
                                {modes.map((one, index) => (
                                    <label
                                        key={one}
                                        className="flex items-center gap-2 text-sm"
                                    >
                                        <input
                                            type="radio"
                                            name={`${id}-mode`}
                                            autoFocus={
                                                mode === null
                                                    ? index === 0
                                                    : one === mode
                                            }
                                            checked={one === mode}
                                            onChange={() => {
                                                setMode(one);
                                                changed();
                                            }}
                                        />
                                        {modeLabels[one] ?? one}
                                    </label>
                                ))}
                            </fieldset>
                        )}
                        {creditNote !== null && (
                            <p className="text-sm text-muted-foreground">
                                {creditNote}
                            </p>
                        )}
                        {credit !== null && modes.includes('credit') && (
                            <p className="text-sm">
                                {t(
                                    'Credit left: ₹:left of ₹:limit (as of :when).',
                                    {
                                        left: formatRupees(credit.left_paise),
                                        limit: formatRupees(credit.limit_paise),
                                        when: credit.as_of_shown,
                                    },
                                )}
                            </p>
                        )}
                        {modes.length > 1 && (
                            <label className="flex items-center gap-2 text-sm">
                                <input
                                    type="checkbox"
                                    checked={split}
                                    onChange={(event) => {
                                        setSplit(event.target.checked);
                                        changed();
                                    }}
                                />
                                {t('Split between payment modes')}
                            </label>
                        )}
                        {split &&
                            modes.map((one) => (
                                <Fragment key={one}>
                                    <label
                                        htmlFor={`${id}-amount-${one}`}
                                        className="text-sm"
                                    >
                                        {t(':mode (₹)', {
                                            mode: modeLabels[one] ?? one,
                                        })}
                                    </label>
                                    <input
                                        id={`${id}-amount-${one}`}
                                        inputMode="decimal"
                                        autoComplete="off"
                                        className={field}
                                        value={amounts[one] ?? ''}
                                        onChange={(event) => {
                                            setAmounts((now) => ({
                                                ...now,
                                                [one]: event.target.value,
                                            }));
                                            changed();
                                        }}
                                    />
                                </Fragment>
                            ))}
                        {split &&
                            totalPaise !== null &&
                            splitSum !== totalPaise && (
                                <p className="text-sm">
                                    {splitSum < totalPaise
                                        ? t('Left to pay: ₹:left', {
                                              left: formatRupees(
                                                  totalPaise - splitSum,
                                              ),
                                          })
                                        : t('₹:over more than the bill', {
                                              over: formatRupees(
                                                  splitSum - totalPaise,
                                              ),
                                          })}
                                </p>
                            )}
                        {!split && mode === 'cash' && (
                            <>
                                <label
                                    htmlFor={`${id}-received`}
                                    className="text-sm"
                                >
                                    {t('Cash received (₹), if not exact')}
                                </label>
                                <input
                                    id={`${id}-received`}
                                    inputMode="decimal"
                                    autoComplete="off"
                                    className={field}
                                    value={received}
                                    aria-invalid={shown !== null}
                                    aria-describedby={
                                        shown !== null
                                            ? `${id}-error`
                                            : undefined
                                    }
                                    onChange={(event) => {
                                        setReceived(event.target.value);
                                        changed();
                                    }}
                                />
                                {totalPaise !== null &&
                                    receivedPaise !== null &&
                                    receivedPaise >= totalPaise && (
                                        <p className="text-sm font-medium">
                                            {t('Change to give: ₹:change', {
                                                change: formatRupees(
                                                    receivedPaise - totalPaise,
                                                ),
                                            })}
                                        </p>
                                    )}
                            </>
                        )}
                        {upiPaise !== null && upiPaise > 0 && (
                            <div className="flex flex-col gap-2 rounded-md border border-border p-2">
                                {upiId === '' ? (
                                    <p className="text-sm">
                                        {t(
                                            'No UPI ID is set for this counter, so there is no QR code. An Admin adds it in Settings.',
                                        )}
                                    </p>
                                ) : upiQr === undefined ? (
                                    <p className="text-sm">
                                        {t(
                                            'The customer can pay ₹:amount to :upi.',
                                            {
                                                amount: formatRupees(upiPaise),
                                                upi: upiId,
                                            },
                                        )}
                                    </p>
                                ) : qr?.paise === upiPaise &&
                                  qr.src !== null ? (
                                    <>
                                        <img
                                            src={qr.src}
                                            width={200}
                                            height={200}
                                            className="self-center bg-white"
                                            alt={t(
                                                'UPI QR code to pay ₹:amount',
                                                {
                                                    amount: formatRupees(
                                                        upiPaise,
                                                    ),
                                                },
                                            )}
                                        />
                                        <p className="text-center text-sm">
                                            {t('Pay ₹:amount to :upi', {
                                                amount: formatRupees(upiPaise),
                                                upi: upiId,
                                            })}
                                        </p>
                                    </>
                                ) : (
                                    <p className="text-sm">
                                        {qr?.paise === upiPaise
                                            ? t(
                                                  'The QR code could not be made. The customer can pay to :upi.',
                                                  { upi: upiId },
                                              )
                                            : t('Making the QR code…')}
                                    </p>
                                )}
                                <label className="flex items-center gap-2 text-sm">
                                    <input
                                        type="checkbox"
                                        checked={upiReceived}
                                        aria-describedby={`${id}-upi-hint`}
                                        onChange={(event) =>
                                            setUpiReceived(event.target.checked)
                                        }
                                    />
                                    {t('UPI payment received')}
                                </label>
                                <p
                                    id={`${id}-upi-hint`}
                                    className="text-sm font-medium"
                                >
                                    {t(
                                        'Check the money has arrived in your UPI app. Never accept a screenshot.',
                                    )}
                                </p>
                            </div>
                        )}
                    </>
                )}
                {refunding && refund.fields}
                {(buyerNeeded || addressNeeded) && (
                    <BuyerFields
                        registered={addressNeeded}
                        customer={customer}
                        states={states}
                        placeOfSupply={placeOfSupply}
                        levy={levy}
                        buyerState={buyerState}
                        onBuyerState={onBuyerState}
                        buyer={buyer}
                        errors={buyerErrors}
                        onChange={setBuyer}
                    />
                )}
                <FieldError
                    id={`${id}-error`}
                    text={shown}
                    live={shown !== null && shown === cashLimit}
                />
                {saving && (
                    <p role="status" className="text-sm">
                        {t('Saving…')}
                    </p>
                )}
                <PanelButtons
                    label={printing ? t('Save and print') : t('Save')}
                    disabled={saving}
                    autoFocus={even && !buyerNeeded && !addressNeeded}
                    onCancel={onCancel}
                />
            </form>
        </PanelFrame>
    );
}

/** A key as it shows on a button or in the key strip. */
export function Kbd({
    children,
    onPrimary = false,
}: {
    children: ReactNode;
    onPrimary?: boolean;
}) {
    return (
        <kbd
            className={cn(
                'rounded border px-1.5 py-px font-sans text-xs font-semibold whitespace-nowrap',
                onPrimary
                    ? 'border-primary-foreground/50 text-primary-foreground'
                    : 'border-border bg-muted text-foreground',
            )}
        >
            {children}
        </kbd>
    );
}

/**
 * A key's action as a button, its key shown on it (ADR 0047 §17): a cashier
 * who doesn't know the keys clicks or taps, and learns the key by seeing it.
 * The key is shown, not read out: `aria-keyshortcuts` names it.
 */
export function KeyButton({
    action,
    label,
    primary: filled = false,
    className,
    ...rest
}: {
    action: CounterAction;
    /** Instead of the key map's own label. */
    label?: string;
    /** The screen's one main action. */
    primary?: boolean;
} & Omit<ButtonHTMLAttributes<HTMLButtonElement>, 'type'>) {
    const { t } = useUiText();
    const key = COUNTER_KEYS.find((one) => one.action === action);

    return (
        <button
            type="button"
            aria-keyshortcuts={key?.shown}
            className={cn(
                filled
                    ? cn(primary, 'h-14 w-full text-lg font-semibold')
                    : cn(button, 'h-11 whitespace-nowrap'),
                'gap-2 disabled:cursor-not-allowed',
                className,
            )}
            {...rest}
        >
            {label ?? (key !== undefined ? t(key.label) : action)}
            {key !== undefined && (
                <span aria-hidden="true">
                    <Kbd onPrimary={filled}>{key.shown}</Kbd>
                </span>
            )}
        </button>
    );
}

/** The key map on screen, so nobody has to remember it. */
export function KeyHelp({
    className,
    hidden = [],
    shown = [],
    only,
}: {
    className?: string;
    /** Keys this user has no use for here, such as a return without returns. */
    hidden?: CounterAction[];
    /** Reserved keys this screen does use: hold and recall in the counter app (A4-2). */
    shown?: CounterAction[];
    /** Only these: the sale screen lists only keys with no button (ADR 0047 §17). */
    only?: CounterAction[];
}) {
    const { t } = useUiText();

    return (
        <section
            aria-label={t('Keys')}
            className={cn('border-t border-border pt-2', className)}
        >
            <ul className="flex flex-wrap gap-x-4 gap-y-1 text-xs text-foreground">
                {COUNTER_KEYS.filter(
                    (key) =>
                        (key.reserved !== true || shown.includes(key.action)) &&
                        !hidden.includes(key.action) &&
                        (only === undefined || only.includes(key.action)),
                ).map((key) => (
                    // A flex item, so the key's box counts in the line's height:
                    // inline, its border ran 2 px out and the page scrolled.
                    <li key={key.action} className="flex items-center gap-1.5">
                        <Kbd>{key.shown}</Kbd>{' '}
                        <span>
                            {t(key.label)}
                            {key.where !== undefined && ` (${t(key.where)})`}
                        </span>
                    </li>
                ))}
                <li className="flex items-center gap-1.5">
                    <Kbd>Tab</Kbd> <span>{t('To the lines')}</span>
                </li>
            </ul>
        </section>
    );
}
