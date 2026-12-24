import { Head, Link, router } from '@inertiajs/react';
import {
    Approvals,
    CASH_EXPENSE_WARNING_PAISE,
    LOAN_CASH_LIMIT_PAISE,
    EmptyState,
    moveReasonLabel,
    PayForm,
    ShiftReportView,
    UiTextProvider,
} from '@local-pos/ui';
import type {
    AwaitingClose,
    OpenShift,
    ShiftAnswer,
    ShiftReportData,
} from '@local-pos/ui';
import { uuid7 } from '@local-pos/ui';
import { Clock } from 'lucide-react';
import { useMemo, useRef, useState } from 'react';
import BranchPicker from '@/components/branch-picker';
import Heading from '@/components/heading';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { formatCalendarDate, formatDateTime, formatTime } from '@/lib/dates';
import { useTrans } from '@/lib/i18n';
import { jsonCall } from '@/lib/json';
import { formatRupees } from '@/lib/money';
import {
    approve as approveRoute,
    index,
    pay as payRoute,
    report as reportRoute,
    undo as undoRoute,
} from '@/routes/shifts';
import { index as billsIndex } from '@/routes/bills';

type ShiftOnPage = OpenShift & {
    counter: string;
    /** The moves that post which the user may record at this counter. */
    pay: string[];
};

type ClosedRow = {
    shift_id: string;
    counter: string;
    business_date: string;
    opened_at: string;
    opened_by: string;
    closed_at: string;
    closed_by: string;
    difference_paise: number;
    /** settling: a counter app's close waiting for its bills and notes (S7b-3a). */
    status: 'final' | 'waiting' | 'approved' | 'settling';
    self_approved: boolean;
    voucher: string | null;
    device: boolean;
    waiting_bills: number;
    /** The server's expected figures differ from the counter's. */
    expected_differs: boolean;
};

type BranchShifts = {
    id: string;
    name: string;
    may_approve: boolean;
    /** Whether each shift links to its bills (S8). */
    may_view_bills: boolean;
    today: string;
    open: ShiftOnPage[];
    awaiting: AwaitingClose[];
    closed: ClosedRow[];
    next: string | null;
    pay_accounts: { id: string; name: string }[];
    /** A company's owners are directors: their cash is a director's loan (S7b-3b). */
    by_directors: boolean;
    /** ADR 0044 D3, D4, D6: the directors a director's cash names, what each is owed today, and the shared account's leftover. */
    directors: { id: string; name: string }[];
    loan_balances_paise: Record<string, number>;
    shared_loan_paise: number;
    may_add_directors: boolean;
    directors_url: string;
};

type DirectorOptions = Pick<
    BranchShifts,
    | 'directors'
    | 'loan_balances_paise'
    | 'shared_loan_paise'
    | 'may_add_directors'
    | 'directors_url'
>;

type Props = {
    branches: { id: string; name: string }[];
    branch: BranchShifts | null;
};

/** While a report shows, only it prints. */
const PRINT_ONLY_REPORT =
    '@media print { body * { visibility: hidden; } [data-print-area], [data-print-area] * { visibility: visible; } [data-print-area] { position: absolute; inset: 0 auto auto 0; width: 100%; } }';

/**
 * Shifts, per branch (ADR 0042 amendment, S5-2): open shifts, closes
 * waiting for approval and closed shifts. Those who approve shift closes
 * at the branch see every shift; anyone else sees their own. From here:
 * the X and Z reports, pay-outs and pay-ins, undoing one, and approving a
 * close as counted or with your own recount. Every action is checked
 * again on the server at the shift's counter.
 */
export default function ShiftsPage({ branches, branch }: Props) {
    const { t, tc, locale } = useTrans();
    const text = useMemo(() => ({ t, tc }), [t, tc]);
    const [report, setReport] = useState<ShiftReportData | null>(null);
    const [message, setMessage] = useState<string | null>(null);
    const formatDate = (date: string) => formatCalendarDate(date, locale);
    const formatWhen = (iso: string) => formatDateTime(iso, locale);

    const reload = () => router.reload({ only: ['branch'] });

    const send = async (
        url: string,
        body: Record<string, unknown>,
    ): Promise<ShiftAnswer> => {
        const answer = await jsonCall<{
            errors?: Record<string, string | string[]> | null;
        }>(url, { method: 'POST', body, accept: [422] });
        const errors = answer.data.errors ?? null;

        if (errors === null) {
            reload();

            return { shift: null, errors: null };
        }

        return {
            shift: null,
            errors: Object.fromEntries(
                Object.entries(errors).map(([key, reason]) => [
                    key,
                    Array.isArray(reason) ? (reason[0] ?? '') : reason,
                ]),
            ),
        };
    };

    // Reasons the forms don't show by a field: shown at the top.
    const apply = (answer: ShiftAnswer) => {
        const general = ['id', 'shift_id', 'corrects_id', 'recount_id']
            .map((key) => answer.errors?.[key])
            .find((reason) => reason !== undefined);
        setMessage(general ?? null);

        return answer.errors;
    };

    const showReport = (shiftId: string) => {
        setMessage(null);
        jsonCall<{ report: ShiftReportData }>(reportRoute.url(shiftId))
            .then((answer) => setReport(answer.data.report))
            .catch(() =>
                setMessage(t('The report couldn’t be loaded. Try again.')),
            );
    };

    return (
        <UiTextProvider text={text}>
            <Head title={t('Shifts')} />
            {report !== null ? (
                <div
                    className="flex flex-1 flex-col p-4 md:p-6"
                    data-print-area
                >
                    <style>{PRINT_ONLY_REPORT}</style>
                    <ShiftReportView
                        report={report}
                        formatDate={formatDate}
                        formatDateTime={formatWhen}
                        onBack={() => setReport(null)}
                    />
                </div>
            ) : (
                <div className="flex flex-1 flex-col gap-6 p-4 md:p-6">
                    <Heading
                        title={t('Shifts')}
                        description={t(
                            'Open shifts, closes waiting for approval and closed shifts at each counter, with their X and Z reports.',
                        )}
                    />
                    <BranchPicker
                        branches={branches}
                        current={branch?.id ?? null}
                        href={(id) => index.url({ query: { branch: id } })}
                    />
                    <p role="status" className="text-sm empty:hidden">
                        {message}
                    </p>

                    {branch === null ? (
                        <EmptyState
                            icon={<Clock />}
                            title={t('No shifts to show')}
                            description={t(
                                'Shifts show here for the branches where you open or approve them.',
                            )}
                        />
                    ) : (
                        <>
                            <OpenShifts
                                branch={branch}
                                formatWhen={formatWhen}
                                formatClock={(iso) => formatTime(iso, locale)}
                                formatDate={formatDate}
                                send={send}
                                apply={apply}
                                onReport={showReport}
                            />
                            {branch.awaiting.length > 0 && (
                                <Approvals
                                    awaiting={branch.awaiting}
                                    approve={(shiftId, recount) =>
                                        send(
                                            approveRoute.url(shiftId),
                                            recount === null ? {} : { recount },
                                        )
                                    }
                                    formatDate={formatDate}
                                    formatDateTime={formatWhen}
                                    apply={apply}
                                    showCounter
                                />
                            )}
                            <ClosedShifts
                                branch={branch}
                                formatDate={formatDate}
                                formatWhen={formatWhen}
                                onReport={showReport}
                            />
                        </>
                    )}
                </div>
            )}
        </UiTextProvider>
    );
}

function OpenShifts({
    branch,
    formatWhen,
    formatClock,
    formatDate,
    send,
    apply,
    onReport,
}: {
    branch: BranchShifts;
    formatWhen: (iso: string) => string;
    formatClock: (iso: string) => string;
    formatDate: (date: string) => string;
    send: (url: string, body: Record<string, unknown>) => Promise<ShiftAnswer>;
    apply: (answer: ShiftAnswer) => Record<string, string> | null;
    onReport: (shiftId: string) => void;
}) {
    const { t } = useTrans();

    return (
        <section aria-labelledby="open-shifts" className="flex flex-col gap-3">
            <h2 id="open-shifts" className="text-lg font-semibold">
                {t('Open shifts')}
            </h2>
            {branch.open.length === 0 ? (
                <p className="text-sm text-muted-foreground">
                    {t('No shift is open at this branch.')}
                </p>
            ) : (
                <ul className="flex flex-col gap-3">
                    {branch.open.map((shift) => (
                        <OpenShiftCard
                            key={shift.id}
                            shift={shift}
                            today={branch.today}
                            accounts={branch.pay_accounts}
                            byDirectors={branch.by_directors}
                            directors={{
                                directors: branch.directors,
                                loan_balances_paise: branch.loan_balances_paise,
                                shared_loan_paise: branch.shared_loan_paise,
                                may_add_directors: branch.may_add_directors,
                                directors_url: branch.directors_url,
                            }}
                            formatWhen={formatWhen}
                            formatClock={formatClock}
                            formatDate={formatDate}
                            send={send}
                            apply={apply}
                            onReport={() => onReport(shift.id)}
                        />
                    ))}
                </ul>
            )}
        </section>
    );
}

function OpenShiftCard({
    shift,
    today,
    accounts,
    byDirectors,
    directors,
    formatWhen,
    formatClock,
    formatDate,
    send,
    apply,
    onReport,
}: {
    shift: ShiftOnPage;
    today: string;
    accounts: { id: string; name: string }[];
    byDirectors: boolean;
    directors: DirectorOptions;
    formatWhen: (iso: string) => string;
    formatClock: (iso: string) => string;
    formatDate: (date: string) => string;
    send: (url: string, body: Record<string, unknown>) => Promise<ShiftAnswer>;
    apply: (answer: ShiftAnswer) => Record<string, string> | null;
    onReport: () => void;
}) {
    const { t } = useTrans();
    const [paying, setPaying] = useState(false);
    const [confirming, setConfirming] = useState<string | null>(null);
    const [busy, setBusy] = useState(false);
    // One UUID per undo asked for: a retry records it once.
    const undoIds = useRef(new Map<string, string>());

    const undo = async (moveId: string) => {
        const id = undoIds.current.get(moveId) ?? uuid7();
        undoIds.current.set(moveId, id);
        setBusy(true);

        try {
            const answer = await send(
                undoRoute.url({ shift: shift.id, move: moveId }),
                { id },
            );

            if (apply(answer) === null) {
                setConfirming(null);
            }
        } finally {
            setBusy(false);
        }
    };

    return (
        <li className="flex flex-col gap-3 rounded-xl border p-4">
            <div className="flex flex-wrap items-center gap-x-4 gap-y-2">
                <div className="flex flex-col gap-1">
                    <h3 className="font-medium">{shift.counter}</h3>
                    <p className="text-sm">
                        {t('Shift of :date, opened :opened by :name', {
                            date: formatDate(shift.business_date),
                            opened:
                                shift.business_date === today
                                    ? formatClock(shift.opened_at)
                                    : formatWhen(shift.opened_at),
                            name: shift.opened_by,
                        })}
                    </p>
                    <p className="text-sm text-muted-foreground">
                        {t('Held by :name · float ₹:float', {
                            name: shift.holder,
                            float: formatRupees(shift.float_paise),
                        })}
                    </p>
                </div>
                <div className="ml-auto flex flex-wrap gap-2">
                    {shift.pay.length > 0 && (
                        <Button
                            variant="secondary"
                            aria-expanded={paying}
                            onClick={() => setPaying(!paying)}
                        >
                            {t('Pay out or in')}
                        </Button>
                    )}
                    {shift.may_report && (
                        <Button variant="secondary" onClick={onReport}>
                            {t('X report')}
                        </Button>
                    )}
                </div>
            </div>
            {paying && (
                <PayForm
                    options={{
                        reasons: shift.pay,
                        accounts,
                        warn_above_paise: CASH_EXPENSE_WARNING_PAISE,
                        by_directors: byDirectors,
                        loan_warn_from_paise: LOAN_CASH_LIMIT_PAISE,
                        ...directors,
                        today,
                    }}
                    send={(request) => send(payRoute.url(shift.id), request)}
                    apply={apply}
                    onDone={() => setPaying(false)}
                />
            )}
            {shift.moves.length > 0 && (
                <ul
                    aria-label={t('Cash moves in this shift')}
                    className="flex flex-col gap-1 text-sm"
                >
                    {shift.moves.map((move) => (
                        <li
                            key={move.id}
                            className="flex flex-wrap items-center gap-2"
                        >
                            <span>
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
                                    when: formatWhen(move.moved_at),
                                })}
                                {move.note !== null && ` · ${move.note}`}
                                {move.voucher !== null && ` · ${move.voucher}`}
                            </span>
                            {move.correctable &&
                                (confirming === move.id ? (
                                    <span className="flex flex-wrap items-center gap-2">
                                        <span>
                                            {t(
                                                'Reverse its voucher and record the opposite move?',
                                            )}
                                        </span>
                                        <Button
                                            size="sm"
                                            variant="secondary"
                                            disabled={busy}
                                            onClick={() => void undo(move.id)}
                                        >
                                            {t('Yes, undo it')}
                                        </Button>
                                        <Button
                                            size="sm"
                                            variant="ghost"
                                            onClick={() => setConfirming(null)}
                                        >
                                            {t('No')}
                                        </Button>
                                    </span>
                                ) : (
                                    <Button
                                        size="sm"
                                        variant="secondary"
                                        onClick={() => setConfirming(move.id)}
                                    >
                                        {t('Undo')}
                                    </Button>
                                ))}
                        </li>
                    ))}
                </ul>
            )}
        </li>
    );
}

function ClosedShifts({
    branch,
    formatDate,
    formatWhen,
    onReport,
}: {
    branch: BranchShifts;
    formatDate: (date: string) => string;
    formatWhen: (iso: string) => string;
    onReport: (shiftId: string) => void;
}) {
    const { t, tc } = useTrans();
    const status = (row: ClosedRow): string => {
        if (row.status === 'settling') {
            return row.waiting_bills > 0
                ? tc(
                      'Waiting for :count bill|Waiting for :count bills',
                      row.waiting_bills,
                  )
                : t('Not settled yet');
        }

        if (row.status === 'waiting') {
            return t('Waiting for approval');
        }

        if (row.status === 'approved') {
            return row.self_approved
                ? t('Approved by the person who closed it')
                : t('Approved');
        }

        return t('Closed');
    };
    const difference = (paise: number): string => {
        if (paise === 0) {
            return t('Matches');
        }

        return paise < 0
            ? t('Short by ₹:amount', { amount: formatRupees(-paise) })
            : t('Over by ₹:amount', { amount: formatRupees(paise) });
    };

    return (
        <section
            aria-labelledby="closed-shifts"
            className="flex flex-col gap-3"
        >
            <h2 id="closed-shifts" className="text-lg font-semibold">
                {t('Closed shifts')}
            </h2>
            {branch.closed.length === 0 ? (
                <p className="text-sm text-muted-foreground">
                    {t('No shift has been closed at this branch yet.')}
                </p>
            ) : (
                <div className="overflow-x-auto rounded-xl border">
                    <table className="w-full text-left text-sm">
                        <caption className="sr-only">
                            {t('Closed shifts, newest first')}
                        </caption>
                        <thead className="bg-muted text-muted-foreground">
                            <tr>
                                <th
                                    scope="col"
                                    className="px-3 py-2 font-medium"
                                >
                                    {t('Counter')}
                                </th>
                                <th
                                    scope="col"
                                    className="px-3 py-2 font-medium"
                                >
                                    {t('Shift of')}
                                </th>
                                <th
                                    scope="col"
                                    className="px-3 py-2 font-medium"
                                >
                                    {t('Closed')}
                                </th>
                                <th
                                    scope="col"
                                    className="px-3 py-2 font-medium"
                                >
                                    {t('Cash')}
                                </th>
                                <th
                                    scope="col"
                                    className="px-3 py-2 font-medium"
                                >
                                    {t('Status')}
                                </th>
                                <th
                                    scope="col"
                                    className="px-3 py-2 font-medium"
                                >
                                    <span className="sr-only">
                                        {t('Report')}
                                    </span>
                                </th>
                            </tr>
                        </thead>
                        <tbody>
                            {branch.closed.map((row) => (
                                <tr key={row.shift_id} className="border-t">
                                    <td className="px-3 py-2 font-medium">
                                        {row.counter}
                                    </td>
                                    <td className="px-3 py-2">
                                        {formatDate(row.business_date)}
                                        <span className="block text-muted-foreground">
                                            {t('opened by :name', {
                                                name: row.opened_by,
                                            })}
                                        </span>
                                    </td>
                                    <td className="px-3 py-2">
                                        {formatWhen(row.closed_at)}
                                        <span className="block text-muted-foreground">
                                            {t('by :name', {
                                                name: row.closed_by,
                                            })}
                                        </span>
                                    </td>
                                    <td className="px-3 py-2">
                                        {difference(row.difference_paise)}
                                        {row.voucher !== null && (
                                            <span className="block text-muted-foreground">
                                                {row.voucher}
                                            </span>
                                        )}
                                    </td>
                                    <td className="px-3 py-2">
                                        <Badge
                                            variant={
                                                row.status === 'waiting' ||
                                                row.status === 'settling'
                                                    ? 'outline'
                                                    : 'secondary'
                                            }
                                        >
                                            {status(row)}
                                        </Badge>
                                        {row.expected_differs && (
                                            <span className="mt-1 block text-sm text-muted-foreground">
                                                {t(
                                                    'Expected figures differ from the counter’s',
                                                )}
                                            </span>
                                        )}
                                    </td>
                                    <td className="px-3 py-2 text-right whitespace-nowrap">
                                        {branch.may_view_bills && (
                                            <Link
                                                href={billsIndex.url({
                                                    query: {
                                                        branch: branch.id,
                                                        shift: row.shift_id,
                                                    },
                                                })}
                                                aria-label={t(
                                                    'Bills of :counter, :date',
                                                    {
                                                        counter: row.counter,
                                                        date: formatDate(
                                                            row.business_date,
                                                        ),
                                                    },
                                                )}
                                                className="mr-3 text-sm underline underline-offset-4"
                                            >
                                                {t('Bills')}
                                            </Link>
                                        )}
                                        <Button
                                            size="sm"
                                            variant="secondary"
                                            onClick={() =>
                                                onReport(row.shift_id)
                                            }
                                            aria-label={t(
                                                'Z report of :counter, :date',
                                                {
                                                    counter: row.counter,
                                                    date: formatDate(
                                                        row.business_date,
                                                    ),
                                                },
                                            )}
                                        >
                                            {t('Z report')}
                                        </Button>
                                    </td>
                                </tr>
                            ))}
                        </tbody>
                    </table>
                </div>
            )}
            {branch.next !== null && (
                <Link
                    href={index.url({
                        query: { branch: branch.id, before: branch.next },
                    })}
                    className="self-start text-sm font-medium underline underline-offset-4"
                >
                    {t('Older shifts')}
                </Link>
            )}
        </section>
    );
}
