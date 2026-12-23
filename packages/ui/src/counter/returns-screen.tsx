import {
    Fragment,
    useCallback,
    useEffect,
    useId,
    useRef,
    useState,
} from 'react';
import type { FormEvent, ReactNode, RefObject } from 'react';
import { cn } from '../cn';
import { formatRupees, rupeesToPaise, signedRupees } from '../money';
import { formatQuantity } from '../quantity';
import { useUiText } from '../text';
import { uuid7 } from '../uuid';
import { CreditNotePage, CreditNoteReceipt } from './credit-note';
import { PAGE_STYLES } from './invoice-page';
import type { PageSize } from './invoice-page';
import { counterAction } from './keys';
import { taxText } from './receipt-preview';
import { quantityRefusal, returnErrors, returnLines } from './returns';
import type { ReturnKeeper } from './returns';
import type {
    CreditNote,
    RefundInput,
    ReturnBill,
    ReturnBillLookup,
    ReturnPreviewAnswer,
    ReturnPreviewRequest,
    ReturnSaveAnswer,
    ReturnSaveRequest,
    SavedCreditNote,
    Till,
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

/** The modes a refund may go by, in the order the panel offers them. */
const REFUND_MODES = ['cash', 'upi', 'card', 'credit'] as const;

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
 */
export function ReturnScreen({
    till,
    returns,
    findBill,
    preview,
    save,
    keeper,
    print = browserPrint,
    formatDate,
    onClose,
}: {
    till: Till;
    returns: TillReturns;
    findBill: (number: string) => Promise<ReturnBillLookup>;
    preview: (request: ReturnPreviewRequest) => Promise<ReturnPreviewAnswer>;
    save: (request: ReturnSaveRequest) => Promise<ReturnSaveAnswer>;
    keeper?: ReturnKeeper;
    print?: () => void;
    formatDate: (date: string) => string;
    /** Back to billing. */
    onClose: () => void;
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
    } | null>(null);
    const [message, setMessage] = useState<string | null>(null);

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
        if (keeper === undefined || saved !== null) {
            return;
        }

        if (bill === null) {
            return;
        }

        keeper.keep({ id: noteId, number: bill.number, quantities });
    }, [keeper, noteId, bill, quantities, saved]);

    // A saved note's receipt prints once it is on screen; an A4 or A5
    // copy when asked for.
    useEffect(() => {
        if (printJob !== null) {
            print();
        }
    }, [printJob, print]);

    const printAs = (format: 'receipt' | PageSize) =>
        setPrintJob((now) => ({ format, count: (now?.count ?? 0) + 1 }));

    const focusNumber = useCallback(() => {
        setRefunding(false);
        numberRef.current?.focus();
    }, []);

    const openRefund = useCallback(() => {
        if (bill === null) {
            setMessage(t('Find the bill first.'));
        } else if (asked.length === 0) {
            setMessage(t('Enter how many come back of at least one line.'));
        } else if (refused) {
            setMessage(
                t('Correct the return first: see what needs attention.'),
            );
        } else {
            setMessage(null);
            setRefunding(true);
        }
    }, [asked.length, bill, refused, t]);

    // The keys on this screen: F2 or Shift+F12 to the bill's number, F9 to
    // refund, Esc to close a panel.
    useEffect(() => {
        const onKey = (event: KeyboardEvent) => {
            const action = counterAction(event);

            if (saved !== null) {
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
    }, [focusNumber, openRefund, refunding, saved]);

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
        setNoteId(uuid7());
        window.setTimeout(() => numberRef.current?.focus(), 0);
    };

    const saveReturn = async (refunds: RefundInput[]) => {
        if (bill === null) {
            return;
        }

        setSaving(true);
        setRefusal(null);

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
                printAs('receipt');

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

    if (saved !== null) {
        return (
            <SavedNote
                note={saved}
                till={till}
                format={printJob?.format ?? 'receipt'}
                onPrint={printAs}
                onNewReturn={startOver}
                onClose={() => {
                    startOver();
                    onClose();
                }}
                formatDate={formatDate}
            />
        );
    }

    const totals = note?.totals ?? null;
    const stale = updating || unreachable;

    return (
        <div className="grid min-h-0 flex-1 gap-4 lg:grid-cols-[1fr_22rem]">
            <div className="flex min-h-0 flex-col gap-3">
                <div className="flex flex-wrap items-center justify-between gap-2">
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
                <form onSubmit={find} className="flex flex-col gap-1">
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
                            className={cn(field, 'h-12 text-lg')}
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
                            className={cn(primary, 'h-12')}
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

                <p role="status" className="min-h-5 text-sm">
                    {message}
                </p>

                {bill === null ? (
                    <p className="min-h-40 rounded-md border border-border p-4 text-sm text-muted-foreground">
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

            <aside className="flex min-h-0 flex-col gap-3">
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
                    <p className="mt-2 text-sm">
                        {t('Your return limit: ₹:limit', {
                            limit: formatRupees(returns.max_return_paise),
                        })}
                    </p>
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
            className="flex flex-col gap-2"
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
            <table className="w-full border-collapse text-sm">
                <caption className="sr-only">{t('Lines of the bill')}</caption>
                <thead>
                    <tr className="border-b border-border text-left">
                        <th scope="col" className="py-1 pr-2 font-medium">
                            {t('Item')}
                        </th>
                        <th
                            scope="col"
                            className="px-2 py-1 text-right font-medium"
                        >
                            {t('Sold')}
                        </th>
                        <th
                            scope="col"
                            className="px-2 py-1 text-right font-medium"
                        >
                            {t('Returned')}
                        </th>
                        <th
                            scope="col"
                            className="px-2 py-1 text-right font-medium"
                        >
                            {t('Left')}
                        </th>
                        <th scope="col" className="py-1 pl-2 font-medium">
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
                                <td className="py-2 pr-2">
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
                                <td className="px-2 py-2 text-right tabular-nums">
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
                                                className={cn(field, 'w-28')}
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
 * The refund by mode (W2b-1): all of it one way, or split. Each mode shows
 * what the bill may still refund in it; above that is refused unless the
 * user may approve beyond. Credit only goes back to the bill's customer.
 * UPI and card refunds need the cashier's tick that they were made.
 */
function RefundPanel({
    bill,
    till,
    returns,
    totalPaise,
    saving,
    refusal,
    onSave,
    onCancel,
}: {
    bill: ReturnBill;
    till: Till;
    returns: TillReturns;
    totalPaise: number | null;
    saving: boolean;
    refusal: string | null;
    onSave: (refunds: RefundInput[]) => void;
    onCancel: () => void;
}) {
    const { t } = useUiText();
    const id = useId();
    const modeNames: Record<string, string> = {
        cash: t('Cash'),
        upi: t('UPI'),
        card: t('Card'),
        credit: t('the customer’s account'),
    };
    const modeLabels: Record<string, string> = {
        ...modeNames,
        credit: t('To the customer’s account'),
    };
    const modes = REFUND_MODES.filter((mode) =>
        mode === 'credit'
            ? bill.customer !== null
            : mode === 'cash' ||
              (bill.refundable[mode] ?? 0) > 0 ||
              till.payment_modes.includes(mode),
    );
    const capOf = (mode: string) => bill.refundable[mode] ?? 0;
    const firstFitting =
        modes.find(
            (mode) => totalPaise !== null && capOf(mode) >= totalPaise,
        ) ??
        modes.find((mode) => capOf(mode) > 0) ??
        'cash';
    const [mode, setMode] = useState<string>(firstFitting);
    const [split, setSplit] = useState(false);
    const [amounts, setAmounts] = useState<Record<string, string>>({});
    const [ticks, setTicks] = useState<Record<string, boolean>>({});
    const [errors, setErrors] = useState<Record<string, string>>({});

    const shares: { mode: string; paise: number | null }[] = split
        ? modes.map((one) => ({
              mode: one,
              paise:
                  (amounts[one] ?? '').trim() === ''
                      ? 0
                      : rupeesToPaise(amounts[one] ?? ''),
          }))
        : [{ mode, paise: totalPaise }];
    const shareOf = (one: string) =>
        shares.find((share) => share.mode === one)?.paise ?? 0;
    const splitSum = shares.reduce((sum, share) => sum + (share.paise ?? 0), 0);

    const submit = (event: FormEvent) => {
        event.preventDefault();
        const found: Record<string, string> = {};

        if (totalPaise === null) {
            setErrors({ form: t('Wait for the refund to update.') });

            return;
        }

        for (const share of shares) {
            if (share.paise === null) {
                found[share.mode] = t(
                    'Enter amounts in rupees and paise, such as 49.50.',
                );
            } else if (
                share.paise > 0 &&
                !returns.may_exceed_mode_caps &&
                share.paise > capOf(share.mode)
            ) {
                found[share.mode] = t(
                    'This bill can be refunded ₹:left at most by :mode. Refund the rest another way, or ask someone who approves returns.',
                    {
                        left: formatRupees(capOf(share.mode)),
                        mode: modeNames[share.mode] ?? share.mode,
                    },
                );
            }
        }

        if (
            split &&
            Object.keys(found).length === 0 &&
            splitSum !== totalPaise
        ) {
            found.form = t(
                'The refunds come to ₹:paid, but the credit note is ₹:total. They must match exactly.',
                {
                    paid: formatRupees(splitSum),
                    total: formatRupees(totalPaise),
                },
            );
        }

        if (shareOf('upi') > 0 && ticks.upi !== true) {
            found['upi-tick'] = t('Tick that the UPI refund has been sent.');
        }

        if (shareOf('card') > 0 && ticks.card !== true) {
            found['card-tick'] = t(
                'Tick that the refund was made on the card machine.',
            );
        }

        setErrors(found);

        if (Object.keys(found).length > 0) {
            return;
        }

        onSave(
            shares
                .filter((share) => (share.paise ?? 0) > 0)
                .map((share) => ({
                    mode: share.mode,
                    amount_paise: share.paise ?? 0,
                })),
        );
    };

    const capText = (one: string) =>
        returns.may_exceed_mode_caps
            ? t(':mode: up to ₹:cap from this bill (you may refund more)', {
                  mode: modeLabels[one] ?? one,
                  cap: formatRupees(capOf(one)),
              })
            : t(':mode: up to ₹:cap', {
                  mode: modeLabels[one] ?? one,
                  cap: formatRupees(capOf(one)),
              });
    const formError = errors.form ?? refusal;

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
                <p className="text-sm">
                    {t('Your return limit: ₹:limit', {
                        limit: formatRupees(returns.max_return_paise),
                    })}
                </p>
                {!split && (
                    <fieldset className="flex flex-col gap-1">
                        <legend className="text-sm">{t('Refund by')}</legend>
                        {modes.map((one) => (
                            <Fragment key={one}>
                                <label className="flex items-center gap-2 text-sm">
                                    <input
                                        type="radio"
                                        name={`${id}-mode`}
                                        autoFocus={one === mode}
                                        checked={one === mode}
                                        aria-describedby={
                                            errors[one] !== undefined
                                                ? `${id}-${one}-error`
                                                : undefined
                                        }
                                        onChange={() => setMode(one)}
                                    />
                                    {capText(one)}
                                </label>
                                <FieldError
                                    id={`${id}-${one}-error`}
                                    text={errors[one] ?? null}
                                />
                            </Fragment>
                        ))}
                    </fieldset>
                )}
                {modes.length > 1 && (
                    <label className="flex items-center gap-2 text-sm">
                        <input
                            type="checkbox"
                            checked={split}
                            onChange={(event) => setSplit(event.target.checked)}
                        />
                        {t('Split between refund modes')}
                    </label>
                )}
                {split &&
                    modes.map((one) => (
                        <Fragment key={one}>
                            <label
                                htmlFor={`${id}-amount-${one}`}
                                className="text-sm"
                            >
                                {capText(one)}
                            </label>
                            <input
                                id={`${id}-amount-${one}`}
                                inputMode="decimal"
                                autoComplete="off"
                                className={field}
                                value={amounts[one] ?? ''}
                                aria-invalid={errors[one] !== undefined}
                                aria-describedby={
                                    errors[one] !== undefined
                                        ? `${id}-${one}-error`
                                        : undefined
                                }
                                onChange={(event) =>
                                    setAmounts((now) => ({
                                        ...now,
                                        [one]: event.target.value,
                                    }))
                                }
                            />
                            <FieldError
                                id={`${id}-${one}-error`}
                                text={errors[one] ?? null}
                            />
                        </Fragment>
                    ))}
                {split && totalPaise !== null && splitSum !== totalPaise && (
                    <p className="text-sm">
                        {splitSum < totalPaise
                            ? t('Left to refund: ₹:left', {
                                  left: formatRupees(totalPaise - splitSum),
                              })
                            : t('₹:over more than the refund', {
                                  over: formatRupees(splitSum - totalPaise),
                              })}
                    </p>
                )}
                {shareOf('credit') > 0 && bill.customer !== null && (
                    <p className="text-sm font-medium">
                        {t('₹:amount comes off :name’s balance.', {
                            amount: formatRupees(shareOf('credit')),
                            name: bill.customer.name,
                        })}
                    </p>
                )}
                {shareOf('upi') > 0 && (
                    <>
                        <label className="flex items-center gap-2 text-sm">
                            <input
                                type="checkbox"
                                checked={ticks.upi === true}
                                aria-invalid={errors['upi-tick'] !== undefined}
                                aria-describedby={
                                    errors['upi-tick'] !== undefined
                                        ? `${id}-upi-tick-error`
                                        : undefined
                                }
                                onChange={(event) =>
                                    setTicks((now) => ({
                                        ...now,
                                        upi: event.target.checked,
                                    }))
                                }
                            />
                            {t('I have sent ₹:amount back by UPI.', {
                                amount: formatRupees(shareOf('upi')),
                            })}
                        </label>
                        <FieldError
                            id={`${id}-upi-tick-error`}
                            text={errors['upi-tick'] ?? null}
                        />
                    </>
                )}
                {shareOf('card') > 0 && (
                    <>
                        <label className="flex items-center gap-2 text-sm">
                            <input
                                type="checkbox"
                                checked={ticks.card === true}
                                aria-invalid={errors['card-tick'] !== undefined}
                                aria-describedby={
                                    errors['card-tick'] !== undefined
                                        ? `${id}-card-tick-error`
                                        : undefined
                                }
                                onChange={(event) =>
                                    setTicks((now) => ({
                                        ...now,
                                        card: event.target.checked,
                                    }))
                                }
                            />
                            {t('Refunded on the card machine.')}
                        </label>
                        <FieldError
                            id={`${id}-card-tick-error`}
                            text={errors['card-tick'] ?? null}
                        />
                    </>
                )}
                <FieldError id={`${id}-error`} text={formError} />
                {saving && (
                    <p role="status" className="text-sm">
                        {t('Saving…')}
                    </p>
                )}
                <div className="flex gap-2">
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

/**
 * A saved credit note: its receipt on screen and on the roll, and an A4 or
 * A5 copy when asked for. Only what prints is shown to the printer.
 */
function SavedNote({
    note,
    till,
    format,
    onPrint,
    onNewReturn,
    onClose,
    formatDate,
}: {
    note: SavedCreditNote;
    till: Till;
    format: 'receipt' | PageSize;
    onPrint: (format: 'receipt' | PageSize) => void;
    onNewReturn: () => void;
    onClose: () => void;
    formatDate: (date: string) => string;
}) {
    const { t } = useUiText();
    const id = useId();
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
                </div>
                <div className="flex flex-wrap gap-2">
                    <button
                        type="button"
                        className={button}
                        onClick={() => onPrint('receipt')}
                    >
                        {t('Print again')}
                    </button>
                    <button
                        type="button"
                        autoFocus={registered}
                        className={registered ? primary : button}
                        onClick={() => onPrint('A4')}
                    >
                        {t('Print an A4 copy')}
                    </button>
                    <button
                        type="button"
                        className={button}
                        onClick={() => onPrint('A5')}
                    >
                        {t('Print an A5 copy')}
                    </button>
                    <button
                        type="button"
                        autoFocus={!registered}
                        className={registered ? button : primary}
                        onClick={onNewReturn}
                    >
                        {t('New return')}
                    </button>
                    <button type="button" className={button} onClick={onClose}>
                        {t('Back to billing')}
                    </button>
                </div>
            </div>
            <div className={cn(format !== 'receipt' && 'print:hidden')}>
                <CreditNoteReceipt
                    note={note}
                    levy={till.receipt.intra_state_levy}
                    counterName={till.name}
                    paper={till.paper}
                    formatDate={formatDate}
                />
            </div>
            {format !== 'receipt' && (
                <CreditNotePage
                    note={note}
                    levy={till.receipt.intra_state_levy}
                    counterName={till.name}
                    size={format}
                    formatDate={formatDate}
                    className="hidden print:block"
                />
            )}
        </section>
    );
}
