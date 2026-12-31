import {
    createContext,
    useContext,
    useEffect,
    useId,
    useRef,
    useState,
} from 'react';
import type { FormEvent, ReactNode } from 'react';
import { cn } from '../cn';
import { formatRupees, rupeesToPaise } from '../money';
import { useUiText } from '../text';
import { uuid7 } from '../uuid';
import { moveReasonLabel, ShiftReportView } from './shift-report';
import {
    citeIncomeTax,
    indiaToday,
    LOAN_CASH_LIMIT_PAISE,
} from './cash-limits';
import type {
    AwaitingClose,
    ClosedShift,
    HeldWaiting,
    OpenShift,
    ShiftAnswer,
    ShiftCountRequest,
    ShiftCountResult,
    ShiftMove,
    ShiftPayOptions,
    ShiftPayRequest,
    ShiftReportData,
    ShiftTools,
    TillShift,
} from './types';

/** How often an open shift is fetched again: a move recorded on the Shifts page shows here. */
export const SHIFT_REFRESH_MS = 30_000;

/** How often the gate looks whether the open bill it waits for is done. */
export const OPEN_WORK_CHECK_MS = 500;

const field =
    'h-10 w-full rounded-md border border-input bg-background px-3 text-base outline-none focus-visible:ring-2 focus-visible:ring-ring';
const button =
    'inline-flex h-10 items-center justify-center rounded-md border border-border px-4 text-sm font-medium outline-none hover:bg-accent focus-visible:ring-2 focus-visible:ring-ring disabled:opacity-50';
const primary =
    'inline-flex h-10 items-center justify-center rounded-md bg-primary px-4 text-sm font-medium text-primary-foreground outline-none hover:bg-primary/90 focus-visible:ring-2 focus-visible:ring-ring disabled:opacity-50';

/** Notes counted one by one; coins as one amount (ADR 0042). */
export const SHIFT_NOTES = [500, 200, 100, 50, 20, 10] as const;

/** Fields the server names that aren't the form's own: shown as a message. */
const GENERAL = ['counter_id', 'id', 'shift_id', 'recount_id', 'corrects_id'];

type Errors = Record<string, string>;

function FieldError({ id, text }: { id: string; text: string | undefined }) {
    return text === undefined ? null : (
        <p id={id} className="text-sm text-destructive">
            {text}
        </p>
    );
}

/** The first general reason among the errors, if any. */
function generalReason(errors: Errors | null): string | null {
    if (errors === null) {
        return null;
    }

    for (const key of GENERAL) {
        if (errors[key] !== undefined) {
            return errors[key];
        }
    }

    return null;
}

/** A rupee amount typed: '' is null; anything not rupees is undefined. */
function typedPaise(text: string): number | null | undefined {
    if (text.trim() === '') {
        return null;
    }

    return rupeesToPaise(text) ?? undefined;
}

/**
 * The shift at a web counter (ADR 0042, S5-1), around the billing and
 * return screens (`children`). With shifts required, they show only in an
 * open shift the user holds: otherwise the user opens one, or takes over
 * the one open. The holder moves cash to and from the safe and closes the
 * shift with a count, blind by default. Those who approve shift closes see
 * the counter's closes waiting for them. S5-2: pay-outs and pay-ins that
 * post, the X report while open and the Z report once closed; an open
 * shift is fetched again every 30 seconds, so a move recorded on the
 * Shifts page shows here, naming who recorded it.
 */
/**
 * The shift's actions where the billing screen shows them, beside "Take a
 * return" (`ShiftGate`'s `actionsBeside`): the counter app's smallest
 * window has no height to spare for the shift bar (ADR 0047 §17, A8-3a).
 */
const ShiftActionsContext = createContext<ReactNode>(null);

/** The shift's actions to show beside the bill, if the gate put them there. */
export function useShiftActions(): ReactNode {
    return useContext(ShiftActionsContext);
}

export function ShiftGate({
    shift: initial,
    tools,
    formatDate,
    formatDateTime,
    formatTime,
    openWork,
    actionsBeside = false,
    children,
}: {
    shift: TillShift;
    tools: ShiftTools;
    formatDate: (date: string) => string;
    formatDateTime: (iso: string) => string;
    /** "4:29 pm" */
    formatTime: (iso: string) => string;
    /** Whether this tab has an open bill, return or exchange. */
    openWork: () => boolean;
    /**
     * "Close the shift" beside the bill's "Take a return" instead of the
     * bar above it (the counter app, which has no cash moves, pay-outs or
     * reports until A8-3b).
     */
    actionsBeside?: boolean;
    children: ReactNode;
}) {
    const { t } = useUiText();
    const ids = useId();
    const [shift, setShift] = useState(initial);
    const [closing, setClosing] = useState(false);
    const [closed, setClosed] = useState<ClosedShift | null>(null);
    const [message, setMessage] = useState<string | null>(null);
    const [report, setReport] = useState<ShiftReportData | null>(null);
    const hasOpen = shift.open !== null;
    const refresh = tools.refresh;
    // "Finish or clear the open bill first." goes once that is done: the
    // bill is the screen's, so the gate looks now and then (#223's staging).
    const openBillText = t('Finish or clear the open bill first.');
    const waitsForBill = message === openBillText;
    const openWorkNow = useRef(openWork);
    openWorkNow.current = openWork;

    useEffect(() => {
        if (!waitsForBill) {
            return;
        }

        const timer = window.setInterval(() => {
            if (!openWorkNow.current()) {
                setMessage((now) => (now === openBillText ? null : now));
            }
        }, OPEN_WORK_CHECK_MS);

        return () => window.clearInterval(timer);
    }, [waitsForBill, openBillText]);

    useEffect(() => {
        if (!hasOpen) {
            return;
        }

        const timer = window.setInterval(() => {
            refresh()
                .then((answer) => {
                    if (answer.shift !== null) {
                        setShift(answer.shift);
                    }
                })
                // A lost answer: the next one brings it.
                .catch(() => undefined);
        }, SHIFT_REFRESH_MS);

        return () => window.clearInterval(timer);
    }, [hasOpen, refresh]);

    const apply = (answer: ShiftAnswer): Errors | null => {
        if (answer.shift !== null) {
            setShift(answer.shift);
        }

        setMessage(generalReason(answer.errors));

        return answer.errors;
    };

    const showReport = (shiftId: string) => {
        setMessage(null);
        tools
            .report(shiftId)
            .then(setReport)
            .catch(() =>
                setMessage(t('The report couldn’t be loaded. Try again.')),
            );
    };

    const reportView = report !== null && (
        <ShiftReportView
            report={report}
            formatDate={formatDate}
            formatDateTime={formatDateTime}
            onBack={() => setReport(null)}
        />
    );

    if (reportView !== false && closed !== null) {
        return reportView;
    }

    if (closed !== null) {
        return (
            <ClosedView
                closed={closed}
                tools={tools}
                onReport={() => showReport(closed.shift_id)}
                onApproved={(answer) => {
                    apply(answer);

                    if (answer.errors === null) {
                        setClosed({ ...closed, needs_approval: false });
                        setMessage(t('The close was approved.'));
                    }
                }}
                message={message}
                onDone={() => {
                    setClosed(null);
                    setMessage(null);
                }}
            />
        );
    }

    if (closing && shift.open !== null) {
        return (
            <CloseShiftPanel
                open={shift.open}
                tools={tools}
                formatDateTime={formatDateTime}
                onBack={() => setClosing(false)}
                onClosed={(answer) => {
                    apply(answer);

                    if (answer.closed !== null) {
                        setClosing(false);
                        setClosed(answer.closed);
                    }

                    return answer.errors;
                }}
            />
        );
    }

    const open = shift.open;
    const mine = open?.held_by_me ?? false;
    const bills = !shift.required || mine;
    const askClose = () => {
        if (openWork()) {
            setMessage(openBillText);

            return;
        }

        setMessage(null);
        setClosing(true);
    };
    const beside = actionsBeside && open !== null && mine;
    const actions = beside ? (
        <>
            <button
                type="button"
                className={button}
                aria-describedby={`${ids}-shift`}
                onClick={askClose}
            >
                {t('Close the shift')}
            </button>
            <span id={`${ids}-shift`} className="sr-only">
                {shiftLine(open, shift.today, t, {
                    formatDate,
                    formatDateTime,
                    formatTime,
                })}
            </span>
        </>
    ) : null;

    return (
        <div className="flex min-h-0 flex-1 flex-col gap-3">
            <p role="status" className="text-sm empty:hidden">
                {message}
            </p>
            {reportView}
            {/* Kept while a report shows: the open bill is still there afterwards. */}
            <div
                className="flex min-h-0 flex-1 flex-col gap-3"
                hidden={reportView !== false}
            >
                {open !== null && mine && !beside && (
                    <ShiftBar
                        open={open}
                        today={shift.today}
                        pay={shift.pay}
                        cashMoves={shift.cash_moves !== false}
                        tools={tools}
                        formatDate={formatDate}
                        formatDateTime={formatDateTime}
                        formatTime={formatTime}
                        apply={apply}
                        onReport={() => showReport(open.id)}
                        onClose={askClose}
                    />
                )}
                {open !== null && !mine && (
                    <TakeOver
                        open={open}
                        mayOwn={shift.may_own}
                        required={shift.required}
                        tools={tools}
                        formatDateTime={formatDateTime}
                        apply={apply}
                        onReport={() => showReport(open.id)}
                    />
                )}
                {open === null &&
                    (shift.may_own ? (
                        <OpenShiftForm
                            required={shift.required}
                            tools={tools}
                            apply={apply}
                        />
                    ) : (
                        shift.required && (
                            <p className="rounded-md border border-border p-4 text-sm">
                                {t(
                                    'No shift is open at this counter. Ask someone who may open shifts to open one.',
                                )}
                            </p>
                        )
                    ))}
                {shift.awaiting.length > 0 && (
                    <Approvals
                        awaiting={shift.awaiting}
                        approve={tools.approve}
                        formatDate={formatDate}
                        formatDateTime={formatDateTime}
                        apply={apply}
                    />
                )}
                {bills && (
                    <ShiftActionsContext.Provider value={actions}>
                        {children}
                    </ShiftActionsContext.Provider>
                )}
            </div>
        </div>
    );
}

/** "Shift of 31 Dec 2026, opened 4:13 pm · float ₹500" */
function shiftLine(
    open: OpenShift,
    today: string,
    t: (text: string, replace?: Record<string, string>) => string,
    formats: {
        formatDate: (date: string) => string;
        formatDateTime: (iso: string) => string;
        formatTime: (iso: string) => string;
    },
): string {
    // The date once while it is today's; both once it runs past midnight.
    return t('Shift of :date, opened :opened · float ₹:float', {
        date: formats.formatDate(open.business_date),
        opened:
            open.business_date === today
                ? formats.formatTime(open.opened_at)
                : formats.formatDateTime(open.opened_at),
        float: formatRupees(open.float_paise),
    });
}

function OpenShiftForm({
    required,
    tools,
    apply,
}: {
    required: boolean;
    tools: ShiftTools;
    apply: (answer: ShiftAnswer) => Errors | null;
}) {
    const { t } = useUiText();
    const ids = useId();
    // Made once: a retry opens the same shift.
    const [id] = useState(() => uuid7());
    const [floatText, setFloatText] = useState('');
    const [error, setError] = useState<string | undefined>(undefined);
    const [busy, setBusy] = useState(false);

    const submit = async (event: FormEvent) => {
        event.preventDefault();
        const paise = typedPaise(floatText);

        if (paise === undefined || paise === null) {
            setError(t('Type the float as an amount, 0 or more.'));

            return;
        }

        setBusy(true);

        try {
            const errors = apply(await tools.open(id, paise));
            setError(errors?.float_paise);
        } finally {
            setBusy(false);
        }
    };

    return (
        <form
            onSubmit={(event) => void submit(event)}
            className="flex flex-col gap-2 rounded-md border border-border p-4"
            aria-labelledby={`${ids}-title`}
        >
            <h2 id={`${ids}-title`} className="text-base font-medium">
                {required
                    ? t('Open a shift to start billing')
                    : t('Open a shift')}
            </h2>
            <label htmlFor={`${ids}-float`} className="text-sm font-medium">
                {t('Float in the drawer (₹)')}
            </label>
            <div className="flex max-w-md gap-2">
                <input
                    id={`${ids}-float`}
                    inputMode="decimal"
                    autoComplete="off"
                    autoFocus={required}
                    className={field}
                    value={floatText}
                    aria-invalid={error !== undefined}
                    aria-describedby={cn(
                        `${ids}-float-hint`,
                        error !== undefined && `${ids}-float-error`,
                    )}
                    onChange={(event) => setFloatText(event.target.value)}
                />
                <button type="submit" className={primary} disabled={busy}>
                    {t('Open the shift')}
                </button>
            </div>
            <p
                id={`${ids}-float-hint`}
                className="text-xs text-muted-foreground"
            >
                {t('The cash you start with, counted. Type 0 for none.')}
            </p>
            <FieldError id={`${ids}-float-error`} text={error} />
        </form>
    );
}

function TakeOver({
    open,
    mayOwn,
    required,
    tools,
    formatDateTime,
    apply,
    onReport,
}: {
    open: OpenShift;
    mayOwn: boolean;
    required: boolean;
    tools: ShiftTools;
    formatDateTime: (iso: string) => string;
    apply: (answer: ShiftAnswer) => Errors | null;
    onReport: () => void;
}) {
    const { t } = useUiText();
    const ids = useId();
    const [countText, setCountText] = useState('');
    const [error, setError] = useState<string | undefined>(undefined);
    const [busy, setBusy] = useState(false);

    const submit = async (event: FormEvent) => {
        event.preventDefault();
        const paise = typedPaise(countText);

        if (paise === undefined) {
            setError(
                t('Type the cash counted as an amount, or leave it empty.'),
            );

            return;
        }

        setBusy(true);

        try {
            const errors = apply(await tools.takeOver(paise));
            setError(errors?.counted_paise);
        } finally {
            setBusy(false);
        }
    };

    const about = t(
        'A shift opened by :opener on :opened is open here, held by :holder.',
        {
            opener: open.opened_by,
            opened: formatDateTime(open.opened_at),
            holder: open.holder,
        },
    );

    const reportButton = open.may_report && (
        <button
            type="button"
            className={cn(button, 'self-start')}
            onClick={onReport}
        >
            {t('X report')}
        </button>
    );

    if (!mayOwn) {
        return (
            <div className="flex flex-col gap-2 rounded-md border border-border p-4">
                <p className="text-sm">
                    {about}{' '}
                    {required
                        ? t(
                              'You can’t take over shifts here, so you can’t bill here until it is closed.',
                          )
                        : t('You can’t take over shifts here.')}
                </p>
                {reportButton}
            </div>
        );
    }

    return (
        <form
            onSubmit={(event) => void submit(event)}
            className="flex flex-col gap-2 rounded-md border border-border p-4"
            aria-labelledby={`${ids}-title`}
        >
            <h2 id={`${ids}-title`} className="text-base font-medium">
                {t('Take over the shift')}
            </h2>
            <p className="text-sm">{about}</p>
            <label htmlFor={`${ids}-count`} className="text-sm font-medium">
                {t('Cash counted in the drawer (₹, optional)')}
            </label>
            <div className="flex max-w-md gap-2">
                <input
                    id={`${ids}-count`}
                    inputMode="decimal"
                    autoComplete="off"
                    autoFocus={required}
                    className={field}
                    value={countText}
                    aria-invalid={error !== undefined}
                    aria-describedby={cn(
                        `${ids}-count-hint`,
                        error !== undefined && `${ids}-count-error`,
                    )}
                    onChange={(event) => setCountText(event.target.value)}
                />
                <button type="submit" className={primary} disabled={busy}>
                    {t('Take over')}
                </button>
            </div>
            <p
                id={`${ids}-count-hint`}
                className="text-xs text-muted-foreground"
            >
                {t(
                    'Recorded with the shift, never posted. The shift stays open; bills from now on are yours.',
                )}
            </p>
            <FieldError id={`${ids}-count-error`} text={error} />
            {reportButton}
        </form>
    );
}

function ShiftBar({
    open,
    today,
    pay,
    cashMoves,
    tools,
    formatDate,
    formatDateTime,
    formatTime,
    apply,
    onClose,
    onReport,
}: {
    open: OpenShift;
    today: string;
    pay: ShiftPayOptions;
    /** Cash to and from the safe offered here. */
    cashMoves: boolean;
    tools: ShiftTools;
    formatDate: (date: string) => string;
    formatDateTime: (iso: string) => string;
    formatTime: (iso: string) => string;
    apply: (answer: ShiftAnswer) => Errors | null;
    onClose: () => void;
    onReport: () => void;
}) {
    const { t } = useUiText();
    const [moving, setMoving] = useState<
        'safe_drop' | 'safe_change' | 'pay' | null
    >(null);
    const toggle = (what: 'safe_drop' | 'safe_change' | 'pay') =>
        setMoving(moving === what ? null : what);

    return (
        <section
            aria-label={t('Shift')}
            className="flex flex-col gap-2 rounded-md border border-border p-3 print:hidden"
        >
            <div className="flex flex-wrap items-center gap-x-4 gap-y-2">
                <p className="text-sm">
                    {shiftLine(open, today, t, {
                        formatDate,
                        formatDateTime,
                        formatTime,
                    })}
                </p>
                {open.expected !== null && (
                    <p className="text-sm">
                        {t('Expected in the drawer: ₹:amount', {
                            amount: formatRupees(open.expected.cash_paise),
                        })}
                    </p>
                )}
                <div className="ml-auto flex flex-wrap gap-2">
                    {cashMoves && (
                        <>
                            <button
                                type="button"
                                className={button}
                                aria-expanded={moving === 'safe_drop'}
                                onClick={() => toggle('safe_drop')}
                            >
                                {t('Cash to the safe')}
                            </button>
                            <button
                                type="button"
                                className={button}
                                aria-expanded={moving === 'safe_change'}
                                onClick={() => toggle('safe_change')}
                            >
                                {t('Change from the safe')}
                            </button>
                        </>
                    )}
                    {pay.reasons.length > 0 && (
                        <button
                            type="button"
                            className={button}
                            aria-expanded={moving === 'pay'}
                            onClick={() => toggle('pay')}
                        >
                            {t('Pay out or in')}
                        </button>
                    )}
                    {open.may_report && (
                        <button
                            type="button"
                            className={button}
                            onClick={onReport}
                        >
                            {t('X report')}
                        </button>
                    )}
                    <button type="button" className={primary} onClick={onClose}>
                        {t('Close the shift')}
                    </button>
                </div>
            </div>
            {(moving === 'safe_drop' || moving === 'safe_change') && (
                <CashMoveForm
                    key={moving}
                    reason={moving}
                    tools={tools}
                    apply={apply}
                    onDone={() => setMoving(null)}
                />
            )}
            {moving === 'pay' && (
                <PayForm
                    options={pay}
                    send={(request) => tools.pay(open.id, request)}
                    apply={apply}
                    onDone={() => setMoving(null)}
                />
            )}
            {open.moves.length > 0 && (
                <MoveList
                    shiftId={open.id}
                    moves={open.moves}
                    tools={tools}
                    formatDateTime={formatDateTime}
                    apply={apply}
                    byDirectors={pay.by_directors === true}
                />
            )}
        </section>
    );
}

/**
 * A pay-out or pay-in that posts (ADR 0042 amendment, S5-2): the owner's
 * drawings, the owner's cash in, or a petty expense to one of the
 * company's chosen accounts, with a note saying what it was for. A petty
 * expense above ₹10,000 asks for a second tick: income tax disallows a
 * business expense paid in cash above ₹10,000 to one person in a day.
 * Never refused for it. Used at the counter and on the
 * Shifts page.
 */
export function PayForm({
    options,
    send,
    apply,
    onDone,
}: {
    options: ShiftPayOptions;
    send: (request: ShiftPayRequest) => Promise<ShiftAnswer>;
    apply: (answer: ShiftAnswer) => Errors | null;
    onDone: () => void;
}) {
    const { t } = useUiText();
    const ids = useId();
    // Made once: a retry records the same move.
    const [id] = useState(() => uuid7());
    const [reason, setReason] = useState<string>(
        options.reasons.length === 1 ? (options.reasons[0] ?? '') : '',
    );
    const [accountId, setAccountId] = useState<string>(
        options.accounts.length === 1 ? (options.accounts[0]?.id ?? '') : '',
    );
    const directors = options.directors ?? [];
    const [directorId, setDirectorId] = useState<string>(
        directors.length === 1 ? (directors[0]?.id ?? '') : '',
    );
    const [amountText, setAmountText] = useState('');
    const [note, setNote] = useState('');
    const [acknowledged, setAcknowledged] = useState(false);
    const [errors, setErrors] = useState<Errors>({});
    const [busy, setBusy] = useState(false);
    const typed = typedPaise(amountText);
    const petty = reason === 'petty_expense';
    const byDirectors = options.by_directors === true;
    const warnExpense =
        petty && typeof typed === 'number' && typed > options.warn_above_paise;
    // A director's cash is that director's loan (ADR 0044 D3, D4): taken
    // in cash with what is already owed, repaid in cash while ₹20,000 or
    // more is owed, and their account left in debit, on their balance
    // today. Warned, never refused; while the shared account isn't split,
    // each warning says the check may be too low (D6). The server says
    // the same; its answer is shown if this page's balances were out of
    // date. The sections cited follow today's date (D1).
    const day = options.today ?? indiaToday();
    const loanLimit = options.loan_warn_from_paise ?? LOAN_CASH_LIMIT_PAISE;
    const amount = typeof typed === 'number' ? typed : 0;
    const owner =
        byDirectors &&
        (reason === 'owner_drawings' || reason === 'owner_capital');
    const director = owner
        ? directors.find((each) => each.id === directorId)
        : undefined;
    const owed =
        director === undefined
            ? 0
            : (options.loan_balances_paise?.[director.id] ?? 0);
    const takenTotal = Math.max(owed, 0) + amount;
    const debit =
        director !== undefined && reason === 'owner_drawings'
            ? amount - owed
            : 0;
    const sharedNote =
        (options.shared_loan_paise ?? 0) !== 0
            ? t(
                  'The shared Directors’ loan account still holds ₹:amount not yet split by director, so this check may be too low.',
                  {
                      amount: `${formatRupees(Math.abs(options.shared_loan_paise ?? 0))} ${(options.shared_loan_paise ?? 0) < 0 ? t('Dr') : t('Cr')}`,
                  },
              )
            : null;
    const warnings = [
        warnExpense &&
            t(
                'Cash payments above ₹10,000 to one person in a day aren’t allowed as a business expense under :act.',
                { act: citeIncomeTax('cash_expense', day, t) },
            ),
        director !== undefined &&
            reason === 'owner_capital' &&
            takenTotal >= loanLimit &&
            (owed > 0
                ? t(
                      'With the ₹:owed the company already owes :director, this comes to ₹:total. A loan of ₹20,000 or more, counting what is already owed, isn’t to be taken in cash under :act: take it by bank transfer or cheque.',
                      {
                          owed: formatRupees(owed),
                          director: director.name,
                          total: formatRupees(takenTotal),
                          act: citeIncomeTax('loan_taken_in_cash', day, t),
                      },
                  )
                : t(
                      'A loan of ₹20,000 or more isn’t to be taken in cash under :act: take it by bank transfer or cheque.',
                      { act: citeIncomeTax('loan_taken_in_cash', day, t) },
                  )),
        director !== undefined &&
            reason === 'owner_drawings' &&
            amount > 0 &&
            owed >= loanLimit &&
            t(
                'The company owes :director ₹:owed. Repaying loans or deposits of ₹20,000 or more in cash goes against :act, and the penalty under :penalty equals the amount repaid: repay it by bank transfer or cheque.',
                {
                    director: director.name,
                    owed: formatRupees(owed),
                    act: citeIncomeTax('loan_repaid_in_cash', day, t),
                    penalty: citeIncomeTax('penalty_loan_repaid', day, t),
                },
            ),
        director !== undefined &&
            debit > 0 &&
            t(
                'This leaves :director’s loan account in debit by ₹:amount: the company would be lending to a director. Section 185 of the Companies Act, 2013 restricts loans to directors, and income tax can treat them as a deemed dividend (:act).',
                {
                    director: director.name,
                    amount: formatRupees(debit),
                    act: citeIncomeTax('deemed_dividend', day, t),
                },
            ),
    ].filter((warning): warning is string => typeof warning === 'string');
    const loanWarned =
        director !== undefined &&
        warnings.length > (warnExpense ? 1 : 0) &&
        sharedNote !== null;
    const shown = loanWarned ? [...warnings, sharedNote] : warnings;
    const warn = warnings.length > 0 || errors.acknowledge !== undefined;
    const labels: Record<string, string> = {
        petty_expense: t('Petty expense'),
        owner_drawings: moveReasonLabel(
            'owner_drawings',
            'out',
            t,
            byDirectors,
        ),
        owner_capital: moveReasonLabel('owner_capital', 'in', t, byDirectors),
    };
    const hints: Record<string, string> = byDirectors
        ? {
              petty_expense: t(
                  'Out of the drawer, posted to the expense account.',
              ),
              owner_drawings: t(
                  'Out of the drawer, posted to the director’s own loan account.',
              ),
              owner_capital: t(
                  'Into the drawer, posted to the director’s own loan account.',
              ),
          }
        : {
              petty_expense: t(
                  'Out of the drawer, posted to the expense account.',
              ),
              owner_drawings: t(
                  'Out of the drawer, posted to Owner’s drawings.',
              ),
              owner_capital: t('Into the drawer, posted to Owner’s capital.'),
          };
    const order = [
        'reason',
        'account_id',
        'director_id',
        'amount_paise',
        'note',
        'acknowledge',
    ];

    const submit = async (event: FormEvent) => {
        event.preventDefault();
        const found: Errors = {};

        if (reason === '') {
            found.reason = t('Choose why the cash moves.');
        }

        if (petty && accountId === '') {
            found.account_id =
                options.accounts.length === 0
                    ? t(
                          'No petty expense accounts are chosen for this company. An Admin chooses them in Settings, under Shifts.',
                      )
                    : t('Choose one of the petty expense accounts.');
        }

        if (owner && directors.length === 0) {
            found.director_id = options.may_add_directors
                ? t(
                      'No director is recorded for this company yet. Add one on the Companies page, under this company’s directors.',
                  )
                : t(
                      'No director is recorded for this company yet. Ask an Admin to add one on the Companies page.',
                  );
        } else if (owner && director === undefined) {
            found.director_id = t('Choose the director whose loan this is.');
        }

        if (typed === undefined || typed === null || typed < 1) {
            found.amount_paise = t('Type an amount above nil.');
        }

        if (note.trim() === '') {
            found.note = t('Say what it was for.');
        }

        if (warnings.length > 0 && !acknowledged) {
            found.acknowledge = shown.join(' ');
        }

        if (Object.keys(found).length > 0) {
            setErrors(found);
            focusFirst(
                ids,
                order.filter((key) => found[key] !== undefined),
            );

            return;
        }

        setBusy(true);

        try {
            const refused = apply(
                await send({
                    id,
                    reason,
                    amount_paise: typed as number,
                    note: note.trim(),
                    account_id: petty ? accountId : null,
                    director_id: owner ? directorId : null,
                    acknowledge: acknowledged,
                }),
            );

            if (refused === null) {
                onDone();
            } else {
                setErrors(refused);
            }
        } finally {
            setBusy(false);
        }
    };

    const describedBy = (key: string, hint?: string) =>
        cn(hint, errors[key] !== undefined && `${ids}-${key}-error`) ||
        undefined;

    return (
        <form
            onSubmit={(event) => void submit(event)}
            className="flex flex-col gap-3 rounded-md border border-border p-3"
            aria-label={t('Pay out or in')}
            noValidate
        >
            <fieldset
                className="flex flex-col gap-1"
                aria-describedby={describedBy('reason')}
            >
                <legend className="text-sm font-medium">
                    {t('What is it?')}
                </legend>
                <div className="flex flex-wrap gap-x-4 gap-y-1">
                    {options.reasons.map((key, index) => (
                        <label
                            key={key}
                            className="flex items-center gap-2 text-sm"
                        >
                            <input
                                type="radio"
                                name={`${ids}-reason`}
                                id={index === 0 ? `${ids}-reason` : undefined}
                                value={key}
                                checked={reason === key}
                                onChange={() => {
                                    setReason(key);
                                    setAcknowledged(false);
                                }}
                            />
                            {labels[key] ?? key}
                        </label>
                    ))}
                </div>
                {reason !== '' && hints[reason] !== undefined && (
                    <p className="text-xs text-muted-foreground">
                        {hints[reason]}
                    </p>
                )}
                <FieldError id={`${ids}-reason-error`} text={errors.reason} />
            </fieldset>
            {petty && (
                <div className="flex max-w-md flex-col gap-1">
                    <label
                        htmlFor={`${ids}-account_id`}
                        className="text-sm font-medium"
                    >
                        {t('Expense account')}
                    </label>
                    {options.accounts.length === 0 ? (
                        <p className="text-sm">
                            {t(
                                'No petty expense accounts are chosen for this company. An Admin chooses them in Settings, under Shifts.',
                            )}
                        </p>
                    ) : (
                        <select
                            id={`${ids}-account_id`}
                            className={field}
                            value={accountId}
                            aria-invalid={errors.account_id !== undefined}
                            aria-describedby={describedBy('account_id')}
                            onChange={(event) =>
                                setAccountId(event.target.value)
                            }
                        >
                            <option value="">{t('Choose an account')}</option>
                            {options.accounts.map((account) => (
                                <option key={account.id} value={account.id}>
                                    {account.name}
                                </option>
                            ))}
                        </select>
                    )}
                    {options.accounts.length > 0 && (
                        <FieldError
                            id={`${ids}-account_id-error`}
                            text={errors.account_id}
                        />
                    )}
                </div>
            )}
            {owner && (
                <div className="flex max-w-md flex-col gap-1">
                    {directors.length === 0 ? (
                        <p className="text-sm font-medium">{t('Director')}</p>
                    ) : (
                        <label
                            htmlFor={`${ids}-director_id`}
                            className="text-sm font-medium"
                        >
                            {t('Director')}
                        </label>
                    )}
                    {directors.length === 0 ? (
                        <p
                            id={`${ids}-director_id-error`}
                            className="text-sm"
                            data-field="director_id"
                        >
                            {options.may_add_directors ? (
                                <>
                                    {t(
                                        'No director is recorded for this company yet.',
                                    )}{' '}
                                    <a
                                        href={options.directors_url}
                                        className="underline underline-offset-4"
                                    >
                                        {t('Add one on the Companies page')}
                                    </a>
                                </>
                            ) : (
                                t(
                                    'No director is recorded for this company yet. Ask an Admin to add one on the Companies page.',
                                )
                            )}
                        </p>
                    ) : (
                        <>
                            <select
                                id={`${ids}-director_id`}
                                className={field}
                                value={directorId}
                                aria-invalid={errors.director_id !== undefined}
                                aria-describedby={describedBy('director_id')}
                                onChange={(event) => {
                                    setDirectorId(event.target.value);
                                    setAcknowledged(false);
                                }}
                            >
                                <option value="">
                                    {t('Choose the director')}
                                </option>
                                {directors.map((each) => (
                                    <option key={each.id} value={each.id}>
                                        {each.name}
                                    </option>
                                ))}
                            </select>
                            <FieldError
                                id={`${ids}-director_id-error`}
                                text={errors.director_id}
                            />
                        </>
                    )}
                </div>
            )}
            <div className="flex flex-wrap items-start gap-3">
                <div className="flex flex-col gap-1">
                    <label
                        htmlFor={`${ids}-amount_paise`}
                        className="text-sm font-medium"
                    >
                        {t('Amount (₹)')}
                    </label>
                    <input
                        id={`${ids}-amount_paise`}
                        inputMode="decimal"
                        autoComplete="off"
                        className={cn(field, 'w-40')}
                        value={amountText}
                        aria-invalid={errors.amount_paise !== undefined}
                        aria-describedby={describedBy('amount_paise')}
                        onChange={(event) => {
                            setAmountText(event.target.value);
                            setAcknowledged(false);
                        }}
                    />
                    <FieldError
                        id={`${ids}-amount_paise-error`}
                        text={errors.amount_paise}
                    />
                </div>
                <div className="flex min-w-48 flex-1 flex-col gap-1">
                    <label
                        htmlFor={`${ids}-note`}
                        className="text-sm font-medium"
                    >
                        {t('What was it for?')}
                    </label>
                    <input
                        id={`${ids}-note`}
                        autoComplete="off"
                        maxLength={200}
                        required
                        className={field}
                        value={note}
                        aria-invalid={errors.note !== undefined}
                        aria-describedby={describedBy('note')}
                        onChange={(event) => setNote(event.target.value)}
                    />
                    <FieldError id={`${ids}-note-error`} text={errors.note} />
                </div>
            </div>
            {warn && (
                <div className="flex flex-col gap-1 rounded-md border border-border p-3">
                    <div
                        id={`${ids}-warning`}
                        className="flex flex-col gap-1 text-sm font-medium"
                    >
                        {shown.map((warning) => (
                            <p key={warning}>{warning}</p>
                        ))}
                    </div>
                    <label className="flex items-center gap-2 text-sm">
                        <input
                            id={`${ids}-acknowledge`}
                            type="checkbox"
                            checked={acknowledged}
                            aria-describedby={describedBy(
                                'acknowledge',
                                `${ids}-warning`,
                            )}
                            onChange={(event) =>
                                setAcknowledged(event.target.checked)
                            }
                        />
                        {t('I understand: record it anyway')}
                    </label>
                    <FieldError
                        id={`${ids}-acknowledge-error`}
                        text={errors.acknowledge}
                    />
                </div>
            )}
            <div className="flex flex-wrap gap-2">
                <button type="submit" className={primary} disabled={busy}>
                    {t('Record and post')}
                </button>
                <button type="button" className={button} onClick={onDone}>
                    {t('Cancel')}
                </button>
            </div>
        </form>
    );
}

function CashMoveForm({
    reason,
    tools,
    apply,
    onDone,
}: {
    reason: 'safe_drop' | 'safe_change';
    tools: ShiftTools;
    apply: (answer: ShiftAnswer) => Errors | null;
    onDone: () => void;
}) {
    const { t } = useUiText();
    const ids = useId();
    const [id] = useState(() => uuid7());
    const [amountText, setAmountText] = useState('');
    const [note, setNote] = useState('');
    const [errors, setErrors] = useState<Errors>({});
    const [busy, setBusy] = useState(false);

    const submit = async (event: FormEvent) => {
        event.preventDefault();
        const paise = typedPaise(amountText);

        if (paise === undefined || paise === null || paise < 1) {
            setErrors({ amount_paise: t('Type an amount above nil.') });

            return;
        }

        setBusy(true);

        try {
            const refused = apply(
                await tools.moveCash({
                    id,
                    reason,
                    amount_paise: paise,
                    note: note.trim() === '' ? null : note.trim(),
                }),
            );

            if (refused === null) {
                onDone();
            } else {
                setErrors(refused);
            }
        } finally {
            setBusy(false);
        }
    };

    return (
        <form
            onSubmit={(event) => void submit(event)}
            className="flex flex-wrap items-end gap-2"
            aria-label={
                reason === 'safe_drop'
                    ? t('Cash to the safe')
                    : t('Change from the safe')
            }
        >
            <div className="flex flex-col gap-1">
                <label
                    htmlFor={`${ids}-amount`}
                    className="text-sm font-medium"
                >
                    {t('Amount (₹)')}
                </label>
                <input
                    id={`${ids}-amount`}
                    inputMode="decimal"
                    autoComplete="off"
                    autoFocus
                    className={cn(field, 'w-40')}
                    value={amountText}
                    aria-invalid={errors.amount_paise !== undefined}
                    aria-describedby={
                        errors.amount_paise !== undefined
                            ? `${ids}-amount-error`
                            : undefined
                    }
                    onChange={(event) => setAmountText(event.target.value)}
                />
                <FieldError
                    id={`${ids}-amount-error`}
                    text={errors.amount_paise}
                />
            </div>
            <div className="flex min-w-48 flex-1 flex-col gap-1">
                <label htmlFor={`${ids}-note`} className="text-sm font-medium">
                    {t('Note (optional)')}
                </label>
                <input
                    id={`${ids}-note`}
                    autoComplete="off"
                    maxLength={200}
                    className={field}
                    value={note}
                    aria-invalid={errors.note !== undefined}
                    aria-describedby={
                        errors.note !== undefined
                            ? `${ids}-note-error`
                            : undefined
                    }
                    onChange={(event) => setNote(event.target.value)}
                />
                <FieldError id={`${ids}-note-error`} text={errors.note} />
            </div>
            <button type="submit" className={primary} disabled={busy}>
                {t('Record')}
            </button>
            <button type="button" className={button} onClick={onDone}>
                {t('Cancel')}
            </button>
        </form>
    );
}

/**
 * A shift's cash moves, with Undo where allowed. An undone move stays,
 * struck through and marked with its reversal, linked to its correction
 * and back. Shared by the counter's shift bar and the Shifts page.
 */
export function MoveList({
    shiftId,
    moves,
    tools,
    formatDateTime,
    apply,
    byDirectors = false,
}: {
    shiftId: string;
    moves: ShiftMove[];
    tools: Pick<ShiftTools, 'moveCash' | 'undo'>;
    formatDateTime: (iso: string) => string;
    apply: (answer: ShiftAnswer) => Errors | null;
    byDirectors?: boolean;
}) {
    const { t } = useUiText();
    // Anchors between an undone move and its correction.
    const listId = useId().replace(/:/g, '');
    const anchor = (id: string) => `${listId}-move-${id}`;
    const byId = new Map(moves.map((move) => [move.id, move]));
    // Each correction directly under the move it undoes, as the X and Z
    // reports list them; one whose move isn't listed stays where it was.
    const correctionOf = new Map(
        moves
            .filter((move) => (move.corrects_id ?? null) !== null)
            .map((move) => [move.corrects_id as string, move]),
    );
    const inOrder = moves.flatMap((move) => {
        if (
            (move.corrects_id ?? null) !== null &&
            byId.has(move.corrects_id as string)
        ) {
            return [];
        }

        const correction = correctionOf.get(move.id);

        return correction === undefined ? [move] : [move, correction];
    });
    const [confirming, setConfirming] = useState<string | null>(null);
    // One UUID per correction asked for: a retry records it once.
    const correctionIds = useRef(new Map<string, string>());
    const [busy, setBusy] = useState(false);
    // What undoing it warns about (a director's account left in debit), and its tick.
    const [warning, setWarning] = useState<{
        move: string;
        text: string;
    } | null>(null);
    const [acknowledged, setAcknowledged] = useState(false);

    const stopConfirming = () => {
        setConfirming(null);
        setWarning(null);
        setAcknowledged(false);
    };

    const correct = async (move: ShiftMove) => {
        const id = correctionIds.current.get(move.id) ?? uuid7();
        correctionIds.current.set(move.id, id);
        setBusy(true);

        try {
            // A move that posted is undone by reversing its voucher.
            const answer =
                move.voucher === null
                    ? await tools.moveCash({ id, corrects_id: move.id })
                    : await tools.undo(
                          shiftId,
                          move.id,
                          id,
                          warning?.move === move.id && acknowledged,
                      );
            const errors = apply(answer);

            if (errors === null) {
                stopConfirming();
            } else if (errors.acknowledge !== undefined) {
                setWarning({ move: move.id, text: errors.acknowledge });
            }
        } finally {
            setBusy(false);
        }
    };

    return (
        <ul
            aria-label={t('Cash moves in this shift')}
            className="flex flex-col gap-1"
        >
            {inOrder.map((move) => {
                const undone = move.undone_by ?? null;
                const original =
                    move.corrects_id === undefined || move.corrects_id === null
                        ? undefined
                        : byId.get(move.corrects_id);

                return (
                    <li
                        key={move.id}
                        id={anchor(move.id)}
                        className="flex flex-wrap items-center gap-2 text-sm"
                    >
                        <span
                            className={
                                undone === null
                                    ? undefined
                                    : 'text-muted-foreground line-through'
                            }
                        >
                            {t(':what ₹:amount, :when', {
                                what:
                                    moveReasonLabel(
                                        move.reason,
                                        move.direction,
                                        t,
                                        byDirectors,
                                    ) +
                                    (move.account === null
                                        ? ''
                                        : `: ${move.account}`),
                                amount: formatRupees(move.amount_paise),
                                when: formatDateTime(move.moved_at),
                            })}
                            {move.note !== null && ` · ${move.note}`}
                            {move.voucher !== null && ` · ${move.voucher}`}
                            {move.recorded_by !== null &&
                                ` · ${t('recorded by :name', { name: move.recorded_by })}`}
                        </span>
                        {undone !== null && (
                            // Not counted twice by eye: the move stands, undone by its correction.
                            <a
                                href={`#${anchor(undone.id)}`}
                                className="rounded-sm border border-border px-1.5 text-xs font-medium underline-offset-4 hover:underline"
                            >
                                {undone.voucher === null
                                    ? t('Undone')
                                    : t('Undone · :voucher', {
                                          voucher: undone.voucher,
                                      })}
                            </a>
                        )}
                        {original !== undefined && (
                            <a
                                href={`#${anchor(original.id)}`}
                                className="text-xs underline underline-offset-4"
                            >
                                {t('Undoes :what ₹:amount of :when', {
                                    what: moveReasonLabel(
                                        original.reason,
                                        original.direction,
                                        t,
                                        byDirectors,
                                    ),
                                    amount: formatRupees(original.amount_paise),
                                    when: formatDateTime(original.moved_at),
                                })}
                            </a>
                        )}
                        {move.correctable &&
                            (confirming === move.id ? (
                                <span className="flex flex-wrap items-center gap-2">
                                    <span>
                                        {move.voucher === null
                                            ? t(
                                                  'Record the opposite move to undo it?',
                                              )
                                            : t(
                                                  'Reverse its voucher and record the opposite move?',
                                              )}
                                    </span>
                                    {warning?.move === move.id && (
                                        <span className="flex basis-full flex-col gap-1 rounded-md border border-border p-3">
                                            <span
                                                id={`${anchor(move.id)}-warning`}
                                                role="status"
                                                className="font-medium"
                                            >
                                                {warning.text}
                                            </span>
                                            <label className="flex items-center gap-2">
                                                <input
                                                    type="checkbox"
                                                    checked={acknowledged}
                                                    aria-describedby={`${anchor(move.id)}-warning`}
                                                    onChange={(event) =>
                                                        setAcknowledged(
                                                            event.target
                                                                .checked,
                                                        )
                                                    }
                                                />
                                                {t(
                                                    'I understand: undo it anyway',
                                                )}
                                            </label>
                                        </span>
                                    )}
                                    <button
                                        type="button"
                                        className={button}
                                        disabled={
                                            busy ||
                                            (warning?.move === move.id &&
                                                !acknowledged)
                                        }
                                        onClick={() => void correct(move)}
                                    >
                                        {t('Yes, undo it')}
                                    </button>
                                    <button
                                        type="button"
                                        className={button}
                                        onClick={stopConfirming}
                                    >
                                        {t('No')}
                                    </button>
                                </span>
                            ) : (
                                <button
                                    type="button"
                                    className={button}
                                    onClick={() => {
                                        stopConfirming();
                                        setConfirming(move.id);
                                    }}
                                >
                                    {t('Undo')}
                                </button>
                            ))}
                    </li>
                );
            })}
        </ul>
    );
}

/**
 * A count: one amount, or notes by count and coins; and, if typed, what
 * the UPI app and the card machine say. `collect()` gives the request, or
 * null with the reasons shown under their fields.
 */
function useCountFields(label: string): {
    fields: ReactNode;
    collect: (id: string) => ShiftCountRequest | null;
    show: (errors: Errors) => void;
} {
    const { t } = useUiText();
    const ids = useId();
    const [byNotes, setByNotes] = useState(false);
    const [cashText, setCashText] = useState('');
    const [notes, setNotes] = useState<Record<string, string>>({});
    const [coinsText, setCoinsText] = useState('');
    const [upiText, setUpiText] = useState('');
    const [cardText, setCardText] = useState('');
    const [errors, setErrors] = useState<Errors>({});

    const counted = (): number | null => {
        let total = 0;

        for (const note of SHIFT_NOTES) {
            const text = (notes[String(note)] ?? '').trim();

            if (text === '') {
                continue;
            }

            if (!/^\d{1,6}$/.test(text)) {
                return null;
            }

            total += Number(text) * note * 100;
        }

        const coins = typedPaise(coinsText);

        return coins === undefined ? null : total + (coins ?? 0);
    };
    const total = byNotes ? counted() : null;

    const collect = (id: string): ShiftCountRequest | null => {
        const found: Errors = {};
        const request: ShiftCountRequest = { id };

        if (byNotes) {
            const byNote: Record<string, number> = {};

            for (const note of SHIFT_NOTES) {
                const text = (notes[String(note)] ?? '').trim();

                if (text !== '' && !/^\d{1,6}$/.test(text)) {
                    found[`notes.${note}`] = t(
                        'Type how many notes, 0 or more.',
                    );
                }

                byNote[String(note)] = text === '' ? 0 : Number(text);
            }

            const coins = typedPaise(coinsText);

            if (coins === undefined) {
                found.coins_paise = t(
                    'Type the coins as an amount, 0 or more.',
                );
            }

            request.notes = byNote;
            request.coins_paise = coins ?? 0;
        } else {
            const cash = typedPaise(cashText);

            if (cash === undefined || cash === null) {
                found.cash_paise = t(
                    'Type the cash counted as an amount, 0 or more.',
                );
            } else {
                request.cash_paise = cash;
            }
        }

        const upi = typedPaise(upiText);
        const card = typedPaise(cardText);

        if (upi === undefined) {
            found.upi_paise = t(
                'Type the machine’s total as an amount, 0 or more, or leave it empty.',
            );
        }

        if (card === undefined) {
            found.card_paise = t(
                'Type the machine’s total as an amount, 0 or more, or leave it empty.',
            );
        }

        request.upi_paise = upi ?? null;
        request.card_paise = card ?? null;
        setErrors(found);

        if (Object.keys(found).length > 0) {
            focusFirst(ids, Object.keys(found));

            return null;
        }

        return request;
    };

    const show = (refused: Errors) => {
        setErrors(refused);
        focusFirst(ids, Object.keys(refused));
    };

    const amountField = (
        key: string,
        labelText: string,
        value: string,
        onChange: (value: string) => void,
        hint?: string,
    ) => (
        <div className="flex flex-col gap-1">
            <label htmlFor={`${ids}-${key}`} className="text-sm font-medium">
                {labelText}
            </label>
            <input
                id={`${ids}-${key}`}
                inputMode="decimal"
                autoComplete="off"
                className={cn(field, 'w-48')}
                value={value}
                aria-invalid={errors[key] !== undefined}
                aria-describedby={cn(
                    hint !== undefined && `${ids}-${key}-hint`,
                    errors[key] !== undefined && `${ids}-${key}-error`,
                )}
                onChange={(event) => onChange(event.target.value)}
            />
            {hint !== undefined && (
                <p
                    id={`${ids}-${key}-hint`}
                    className="text-xs text-muted-foreground"
                >
                    {hint}
                </p>
            )}
            <FieldError id={`${ids}-${key}-error`} text={errors[key]} />
        </div>
    );

    const fields = (
        <fieldset className="flex flex-col gap-3">
            <legend className="text-sm font-medium">{label}</legend>
            <label className="flex items-center gap-2 text-sm">
                <input
                    type="checkbox"
                    checked={byNotes}
                    onChange={(event) => setByNotes(event.target.checked)}
                />
                {t('Count by notes and coins')}
            </label>
            {byNotes ? (
                <div className="flex flex-wrap gap-3">
                    {SHIFT_NOTES.map((note) => {
                        const key = `notes.${note}`;

                        return (
                            <div key={note} className="flex flex-col gap-1">
                                <label
                                    htmlFor={`${ids}-${key}`}
                                    className="text-sm font-medium"
                                >
                                    {t('₹:note notes', { note })}
                                </label>
                                <input
                                    id={`${ids}-${key}`}
                                    inputMode="numeric"
                                    autoComplete="off"
                                    className={cn(field, 'w-24')}
                                    value={notes[String(note)] ?? ''}
                                    aria-invalid={errors[key] !== undefined}
                                    aria-describedby={
                                        errors[key] !== undefined
                                            ? `${ids}-${key}-error`
                                            : undefined
                                    }
                                    onChange={(event) =>
                                        setNotes({
                                            ...notes,
                                            [String(note)]: event.target.value,
                                        })
                                    }
                                />
                                <FieldError
                                    id={`${ids}-${key}-error`}
                                    text={errors[key]}
                                />
                            </div>
                        );
                    })}
                    {amountField(
                        'coins_paise',
                        t('Coins (₹)'),
                        coinsText,
                        setCoinsText,
                    )}
                    <p className="basis-full text-sm" aria-live="polite">
                        {total === null
                            ? t('Check the counts above.')
                            : t('Cash counted: ₹:amount', {
                                  amount: formatRupees(total),
                              })}
                    </p>
                </div>
            ) : (
                amountField(
                    'cash_paise',
                    t('Cash counted (₹)'),
                    cashText,
                    setCashText,
                )
            )}
            <div className="flex flex-wrap gap-3">
                {amountField(
                    'upi_paise',
                    t('UPI app’s total (₹, optional)'),
                    upiText,
                    setUpiText,
                    t('What the UPI app shows for this shift.'),
                )}
                {amountField(
                    'card_paise',
                    t('Card machine’s total (₹, optional)'),
                    cardText,
                    setCardText,
                    t('What the card machine’s report shows.'),
                )}
            </div>
        </fieldset>
    );

    return { fields, collect, show };
}

function focusFirst(ids: string, keys: string[]) {
    for (const key of keys) {
        const element = document.getElementById(`${ids}-${key}`);

        if (element !== null) {
            element.focus();

            return;
        }
    }
}

function CloseShiftPanel({
    open,
    tools,
    formatDateTime,
    onBack,
    onClosed,
}: {
    open: OpenShift;
    tools: ShiftTools;
    formatDateTime: (iso: string) => string;
    onBack: () => void;
    onClosed: (
        answer: ShiftAnswer & { closed: ClosedShift | null },
    ) => Errors | null;
}) {
    const { t, tc } = useUiText();
    const ids = useId();
    const [id] = useState(() => uuid7());
    const count = useCountFields(t('What is in the drawer'));
    const [busy, setBusy] = useState(false);
    // The bills held here, listed so nobody forgets them (the counter app).
    const [held, setHeld] = useState<HeldWaiting[]>([]);
    const listHeld = tools.held;

    useEffect(() => {
        if (listHeld === undefined) {
            return;
        }

        let current = true;
        listHeld()
            .then((found) => current && setHeld(found))
            // Only a list: the close goes on without it.
            .catch(() => undefined);

        return () => {
            current = false;
        };
    }, [listHeld]);

    const submit = async (event: FormEvent) => {
        event.preventDefault();
        const request = count.collect(id);

        if (request === null) {
            return;
        }

        setBusy(true);

        try {
            const refused = onClosed(await tools.close(request));

            if (refused !== null) {
                count.show(refused);
            }
        } finally {
            setBusy(false);
        }
    };

    return (
        <form
            onSubmit={(event) => void submit(event)}
            className="mx-auto flex w-full max-w-3xl flex-col gap-4"
            aria-labelledby={`${ids}-title`}
        >
            <h2 id={`${ids}-title`} className="text-lg font-semibold">
                {t('Close the shift')}
            </h2>
            {open.expected === null ? (
                <p className="text-sm">
                    {t(
                        'Count the cash in the drawer, then save. What was expected shows once your count is saved.',
                    )}
                </p>
            ) : (
                <p className="text-sm">
                    {t('Expected in the drawer: ₹:amount', {
                        amount: formatRupees(open.expected.cash_paise),
                    })}
                </p>
            )}
            {held.length > 0 && (
                <section
                    aria-labelledby={`${ids}-held`}
                    className="flex flex-col gap-1 rounded-md border border-border p-3"
                >
                    <h3 id={`${ids}-held`} className="text-sm font-medium">
                        {tc(
                            ':count held bill is still waiting|:count held bills are still waiting',
                            held.length,
                        )}
                    </h3>
                    <p className="text-sm text-muted-foreground">
                        {t(
                            'They stay held after the close. A held bill belongs to the shift it is saved in.',
                        )}
                    </p>
                    <ul className="text-sm">
                        {held.map((bill, index) => (
                            <li key={index}>
                                {t(':name held it :when', {
                                    name: bill.held_by,
                                    when: formatDateTime(bill.held_at),
                                })}
                                {' · '}
                                {tc(
                                    ':count line|:count lines',
                                    bill.line_count,
                                )}
                                {bill.total_paise !== null &&
                                    ` · ₹${formatRupees(bill.total_paise)}`}
                            </li>
                        ))}
                    </ul>
                </section>
            )}
            {count.fields}
            <div className="flex flex-wrap gap-2">
                <button type="submit" className={primary} disabled={busy}>
                    {t('Save the count and close')}
                </button>
                <button type="button" className={button} onClick={onBack}>
                    {t('Back to billing')}
                </button>
            </div>
        </form>
    );
}

/** "Cash short by ₹10", "Cash over by ₹10" or "The cash matches." */
function differenceText(
    paise: number,
    t: (text: string, replace?: Record<string, string | number>) => string,
): string {
    if (paise === 0) {
        return t('The cash matches what was expected.');
    }

    return paise < 0
        ? t('Cash short by ₹:amount', { amount: formatRupees(-paise) })
        : t('Cash over by ₹:amount', { amount: formatRupees(paise) });
}

/** Counted against expected, by mode. */
function CountTable({ count }: { count: ShiftCountResult }) {
    const { t } = useUiText();
    const counted = (paise: number | null) =>
        paise === null ? t('Not typed') : `₹${formatRupees(paise)}`;

    return (
        <table className="w-full max-w-xl text-sm">
            <thead>
                <tr className="border-b border-border text-left">
                    <th scope="col" className="py-1">
                        {t('Mode')}
                    </th>
                    <th scope="col" className="py-1 text-right">
                        {t('Counted')}
                    </th>
                    <th scope="col" className="py-1 text-right">
                        {t('Expected')}
                    </th>
                </tr>
            </thead>
            <tbody>
                <tr>
                    <th scope="row" className="py-1 text-left font-normal">
                        {t('Cash')}
                    </th>
                    <td className="py-1 text-right">
                        {counted(count.cash_paise)}
                    </td>
                    <td className="py-1 text-right">
                        ₹{formatRupees(count.expected.cash_paise)}
                    </td>
                </tr>
                <tr>
                    <th scope="row" className="py-1 text-left font-normal">
                        {t('UPI')}
                    </th>
                    <td className="py-1 text-right">
                        {counted(count.upi_paise)}
                    </td>
                    <td className="py-1 text-right">
                        ₹{formatRupees(count.expected.upi_paise)}
                    </td>
                </tr>
                <tr>
                    <th scope="row" className="py-1 text-left font-normal">
                        {t('Card')}
                    </th>
                    <td className="py-1 text-right">
                        {counted(count.card_paise)}
                    </td>
                    <td className="py-1 text-right">
                        ₹{formatRupees(count.expected.card_paise)}
                    </td>
                </tr>
                <tr>
                    <th scope="row" className="py-1 text-left font-normal">
                        {t('Credit (pay later)')}
                    </th>
                    <td className="py-1 text-right">{t('Not counted')}</td>
                    <td className="py-1 text-right">
                        ₹{formatRupees(count.expected.credit_paise)}
                    </td>
                </tr>
            </tbody>
        </table>
    );
}

function ClosedView({
    closed,
    tools,
    message,
    onApproved,
    onReport,
    onDone,
}: {
    closed: ClosedShift;
    tools: ShiftTools;
    message: string | null;
    onApproved: (answer: ShiftAnswer) => void;
    onReport: () => void;
    onDone: () => void;
}) {
    const { t } = useUiText();
    const [busy, setBusy] = useState(false);

    return (
        <section
            aria-label={t('Shift closed')}
            className="mx-auto flex w-full max-w-3xl flex-col gap-3"
        >
            <h2 className="text-lg font-semibold">{t('Shift closed')}</h2>
            <p role="status" className="text-base font-medium">
                {differenceText(closed.difference_paise, t)}
            </p>
            <CountTable count={closed} />
            {closed.settles_on_server === true ? (
                <p className="text-sm">
                    {closed.needs_approval
                        ? t(
                              'The difference is more than this counter allows. Once the server has every bill of the shift, someone who approves shift closes approves it in the back office, under Shifts. Nothing is posted until then.',
                          )
                        : t(
                              'The server posts any difference once it has every bill of the shift.',
                          )}
                </p>
            ) : closed.needs_approval ? (
                <p className="text-sm">
                    {t(
                        'The difference is more than this counter allows, so the close waits for someone who approves shift closes. Nothing is posted until then.',
                    )}
                </p>
            ) : (
                closed.voucher_number !== null && (
                    <p className="text-sm">
                        {t('The difference is posted as :number.', {
                            number: closed.voucher_number,
                        })}
                    </p>
                )
            )}
            {closed.needs_approval &&
                closed.may_approve_self &&
                closed.settles_on_server !== true && (
                    <div className="flex flex-col gap-2 rounded-md border border-border p-3">
                        <p className="text-sm">
                            {t(
                                'Nobody else approves shift closes at this branch, so you may approve your own. It is recorded as approved by the person who closed it.',
                            )}
                        </p>
                        <button
                            type="button"
                            className={cn(primary, 'self-start')}
                            disabled={busy}
                            onClick={() => {
                                setBusy(true);
                                void tools
                                    .approve(closed.shift_id, null)
                                    .then(onApproved)
                                    .finally(() => setBusy(false));
                            }}
                        >
                            {t('Approve it yourself')}
                        </button>
                    </div>
                )}
            <p className="text-sm empty:hidden">{message}</p>
            <div className="flex flex-wrap gap-2">
                {closed.settles_on_server !== true && (
                    <button type="button" className={button} onClick={onReport}>
                        {t('Print the Z report')}
                    </button>
                )}
                <button
                    type="button"
                    className={button}
                    onClick={onDone}
                    autoFocus
                >
                    {t('Done')}
                </button>
            </div>
        </section>
    );
}

/**
 * Closes waiting for approval: at the counter (its own), or on the Shifts
 * page (the branch's, each naming its counter).
 */
export function Approvals({
    awaiting,
    approve,
    formatDate,
    formatDateTime,
    apply,
    showCounter = false,
}: {
    awaiting: AwaitingClose[];
    approve: ShiftTools['approve'];
    formatDate: (date: string) => string;
    formatDateTime: (iso: string) => string;
    apply: (answer: ShiftAnswer) => Errors | null;
    showCounter?: boolean;
}) {
    const { t } = useUiText();

    return (
        <section
            aria-label={t('Closes waiting for approval')}
            className="flex flex-col gap-3 rounded-md border border-border p-3 print:hidden"
        >
            <h2 className="text-base font-medium">
                {t('Closes waiting for approval')}
            </h2>
            {awaiting.map((close) => (
                <ApprovalItem
                    key={close.shift_id}
                    close={close}
                    approve={approve}
                    formatDate={formatDate}
                    formatDateTime={formatDateTime}
                    apply={apply}
                    showCounter={showCounter}
                />
            ))}
        </section>
    );
}

function ApprovalItem({
    close,
    approve: send,
    formatDate,
    formatDateTime,
    apply,
    showCounter,
}: {
    close: AwaitingClose;
    approve: ShiftTools['approve'];
    formatDate: (date: string) => string;
    formatDateTime: (iso: string) => string;
    apply: (answer: ShiftAnswer) => Errors | null;
    showCounter: boolean;
}) {
    const { t, tc } = useUiText();
    const [recounting, setRecounting] = useState(false);
    const [id] = useState(() => uuid7());
    const recount = useCountFields(t('Counted again'));
    const [busy, setBusy] = useState(false);

    const approve = async (event: FormEvent) => {
        event.preventDefault();
        let request: ShiftCountRequest | null = null;

        if (recounting) {
            request = recount.collect(id);

            if (request === null) {
                return;
            }
        }

        setBusy(true);

        try {
            const refused = apply(await send(close.shift_id, request));

            if (refused !== null && recounting) {
                recount.show(
                    Object.fromEntries(
                        Object.entries(refused).map(([key, reason]) => [
                            key.replace(/^recount\./, ''),
                            reason,
                        ]),
                    ),
                );
            }
        } finally {
            setBusy(false);
        }
    };

    return (
        <form
            onSubmit={(event) => void approve(event)}
            className="flex flex-col gap-2 border-t border-border pt-3 first-of-type:border-t-0 first-of-type:pt-0"
            aria-label={t('Shift of :date, closed by :name', {
                date: formatDate(close.business_date),
                name: close.closed_by,
            })}
        >
            <p className="text-sm">
                {showCounter && `${close.counter}: `}
                {t('Shift of :date, closed :closed by :name.', {
                    date: formatDate(close.business_date),
                    closed: formatDateTime(close.closed_at),
                    name: close.closed_by,
                })}{' '}
                <strong>{differenceText(close.difference_paise, t)}</strong>
            </p>
            <CountTable count={close} />
            {close.may_approve ? (
                <>
                    <label className="flex items-center gap-2 text-sm">
                        <input
                            type="checkbox"
                            checked={recounting}
                            onChange={(event) =>
                                setRecounting(event.target.checked)
                            }
                        />
                        {t('I counted the cash again')}
                    </label>
                    {recounting && recount.fields}
                    {close.closed_by_me && (
                        <p className="text-sm">
                            {t(
                                'Nobody else approves shift closes at this branch, so you may approve your own. It is recorded as approved by the person who closed it.',
                            )}
                        </p>
                    )}
                    <button
                        type="submit"
                        className={cn(primary, 'self-start')}
                        disabled={busy}
                    >
                        {t('Approve the close')}
                    </button>
                </>
            ) : (close.waiting_bills ?? 0) > 0 ? (
                <p className="text-sm">
                    {tc(
                        'Waiting for :count bill or note from the counter. Approve it once it has posted or been decided.|Waiting for :count bills or notes from the counter. Approve it once they have posted or been decided.',
                        close.waiting_bills ?? 0,
                    )}
                </p>
            ) : close.closed_by_me ? (
                <p className="text-sm">
                    {t(
                        'Someone else who approves shift closes at this branch must approve your own close.',
                    )}
                </p>
            ) : (
                <p className="text-sm">
                    {t(
                        'Its figures haven’t settled yet. Check that the financial year of its close day is open.',
                    )}
                </p>
            )}
        </form>
    );
}
