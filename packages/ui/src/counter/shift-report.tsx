import { useId, useState } from 'react';
import type { ReactNode } from 'react';
import { cn } from '../cn';
import { formatRupees } from '../money';
import { useUiText } from '../text';
import type { TextReplacements } from '../text';
import { indiaDay } from './cash-limits';
import { voucherFlagLabel } from './voucher-flags';
import type { ShiftReportData } from './types';

const button =
    'inline-flex h-10 items-center justify-center rounded-md border border-border px-4 text-sm font-medium outline-none hover:bg-accent focus-visible:ring-2 focus-visible:ring-ring disabled:opacity-50';
const primary =
    'inline-flex h-10 items-center justify-center rounded-md bg-primary px-4 text-sm font-medium text-primary-foreground outline-none hover:bg-primary/90 focus-visible:ring-2 focus-visible:ring-ring disabled:opacity-50';

type Translate = (text: string, replacements?: TextReplacements) => string;

const browserPrint = () => window.print();

/** A cash move's reason as people say it. */
export function moveReasonLabel(
    reason: string,
    direction: 'in' | 'out',
    t: Translate,
    byDirectors = false,
): string {
    if (byDirectors && reason === 'owner_drawings') {
        return t('Director’s loan: cash out');
    }
    if (byDirectors && reason === 'owner_capital') {
        return t('Director’s loan: cash in');
    }
    switch (reason) {
        case 'safe_drop':
            return t('Cash to the safe');
        case 'safe_change':
            return t('Change from the safe');
        case 'owner_drawings':
            return t('Owner’s drawings');
        case 'owner_capital':
            return t('Owner’s cash in');
        case 'petty_expense':
            return t('Petty expense');
        default:
            return direction === 'in'
                ? t('Correction, back into the drawer')
                : t('Correction, out of the drawer');
    }
}

/** A payment mode's name. */
function modeLabel(mode: string, t: Translate): string {
    switch (mode) {
        case 'cash':
            return t('Cash');
        case 'upi':
            return t('UPI');
        case 'card':
            return t('Card');
        default:
            return t('Credit (pay later)');
    }
}

/** A voucher kind posted after a close. */
function kindLabel(kind: string, t: Translate): string {
    switch (kind) {
        case 'sale':
            return t('Sale');
        case 'sale_return':
            return t('Sales return');
        case 'cash_payment':
            return t('Cash paid out');
        case 'cash_receipt':
            return t('Cash paid in');
        case 'shift_difference':
            return t('Cash short or over');
        default:
            return t('Reversal');
    }
}

function rupees(paise: number): string {
    return paise < 0 ? `−₹${formatRupees(-paise)}` : `₹${formatRupees(paise)}`;
}

/**
 * A shift's X report (open) or Z report (closed), ADR 0042 amendment
 * (S5-2): at the counter's roll width (58 or 80 mm), or on A4. The
 * figures come from ShiftReport; nothing here works anything out beyond
 * a net and a sign.
 */
export function ShiftReportView({
    report,
    formatDate,
    formatDateTime,
    onBack,
    print = browserPrint,
}: {
    report: ShiftReportData;
    formatDate: (date: string) => string;
    formatDateTime: (iso: string) => string;
    onBack: () => void;
    print?: () => void;
}) {
    const { t } = useUiText();
    const id = useId();
    const roll = report.paper === '58mm' || report.paper === '80mm';
    const [format, setFormat] = useState<'roll' | 'A4'>(roll ? 'roll' : 'A4');
    const title = report.final ? t('Z report') : t('X report');

    const printAs = (chosen: 'roll' | 'A4') => {
        setFormat(chosen);
        // After the page takes the chosen layout.
        window.setTimeout(print, 0);
    };

    return (
        <section
            aria-labelledby={id}
            className="mx-auto flex w-full max-w-4xl flex-col gap-3 print:max-w-none"
        >
            <style>
                {format === 'roll'
                    ? '@page { margin: 0; }'
                    : '@page { size: A4; margin: 12mm; }'}
            </style>
            <div className="flex flex-wrap items-center gap-2 print:hidden">
                <h2 id={id} className="mr-auto text-lg font-semibold">
                    {title}
                </h2>
                {roll && (
                    <button
                        type="button"
                        className={primary}
                        onClick={() => printAs('roll')}
                        autoFocus
                    >
                        {t('Print')}
                    </button>
                )}
                <button
                    type="button"
                    className={roll ? button : primary}
                    onClick={() => printAs('A4')}
                    autoFocus={!roll}
                >
                    {t('Print on A4')}
                </button>
                <button type="button" className={button} onClick={onBack}>
                    {t('Back')}
                </button>
            </div>
            <ShiftReportBody
                report={report}
                title={title}
                width={
                    format === 'A4'
                        ? 'a4'
                        : report.paper === '58mm'
                          ? '58mm'
                          : '80mm'
                }
                formatDate={formatDate}
                formatDateTime={formatDateTime}
            />
        </section>
    );
}

function Section({ title, children }: { title: string; children: ReactNode }) {
    const id = useId();

    return (
        <section aria-labelledby={id} className="space-y-1 pt-2">
            <h3
                id={id}
                className="border-b border-dashed border-foreground pb-0.5 font-semibold"
            >
                {title}
            </h3>
            {children}
        </section>
    );
}

/** A line of two: what, and how much. */
function Row({ label, value }: { label: ReactNode; value: ReactNode }) {
    return (
        <div className="flex justify-between gap-2">
            <dt>{label}</dt>
            <dd className="text-right whitespace-nowrap">{value}</dd>
        </div>
    );
}

function ShiftReportBody({
    report,
    title,
    width,
    formatDate,
    formatDateTime,
}: {
    report: ShiftReportData;
    title: string;
    width: '58mm' | '80mm' | 'a4';
    formatDate: (date: string) => string;
    formatDateTime: (iso: string) => string;
}) {
    const { t, tc } = useUiText();
    const count = report.count;
    // A reason's total only where it sums more than one listed move: one
    // pay-out with its own total looked listed twice (#135's staging fix).
    const listed = new Map<string, number>();

    for (const move of report.moves) {
        const key = `${move.reason}|${move.account ?? ''}`;
        listed.set(key, (listed.get(key) ?? 0) + 1);
    }

    // An undone move and its correction read as a pair, not two moves.
    const byId = new Map(report.moves.map((move) => [move.id, move]));
    const correctionOf = new Map(
        report.moves
            .filter((move) => (move.corrects_id ?? null) !== null)
            .map((move) => [move.corrects_id as string, move]),
    );
    // Each correction directly under the move it undoes; one whose move
    // isn't listed stays where it was.
    const inOrder = report.moves.flatMap((move) => {
        if (
            (move.corrects_id ?? null) !== null &&
            byId.has(move.corrects_id as string)
        ) {
            return [];
        }

        const correction = correctionOf.get(move.id);

        return correction === undefined ? [move] : [move, correction];
    });

    const standing = report.move_totals.filter(
        (total) =>
            (listed.get(`${total.reason}|${total.account ?? ''}`) ?? 0) > 1,
    );

    return (
        <article
            aria-label={title}
            className={cn(
                'mx-auto bg-background p-3 text-foreground',
                width === 'a4'
                    ? 'w-full max-w-[186mm] text-sm'
                    : 'font-mono text-xs leading-snug',
                width === '58mm' && 'w-[58mm]',
                width === '80mm' && 'w-[80mm]',
            )}
        >
            <header className="space-y-0.5 text-center">
                <p className="text-sm font-semibold">{title}</p>
                {!report.final && (
                    <p className="font-semibold">{t('Shift still open')}</p>
                )}
                {report.device?.provisional && (
                    <p className="font-semibold">
                        {report.device.waiting_bills > 0
                            ? tc(
                                  'Provisional: waiting for :count bill or note from the counter|Provisional: waiting for :count bills or notes from the counter',
                                  report.device.waiting_bills,
                              )
                            : t(
                                  'Provisional: the difference hasn’t posted yet',
                              )}
                    </p>
                )}
                <p className="font-semibold">{report.company.name}</p>
                {report.company.gstin !== null && (
                    <p>{t('GSTIN: :gstin', { gstin: report.company.gstin })}</p>
                )}
                <p>
                    {t(':counter, :branch', {
                        counter: report.counter,
                        branch: report.branch,
                    })}
                </p>
            </header>

            <dl className="space-y-0.5 pt-2">
                <Row
                    label={t('Shift of')}
                    value={formatDate(report.business_date)}
                />
                <Row
                    label={t('Opened')}
                    value={t(':when by :name', {
                        when: formatDateTime(report.opened_at),
                        name: report.opened_by,
                    })}
                />
                {report.closed_at !== null && (
                    <Row
                        label={t('Closed')}
                        value={t(':when by :name', {
                            when: formatDateTime(report.closed_at),
                            name: report.closed_by ?? '',
                        })}
                    />
                )}
                <Row label={t('Float')} value={rupees(report.float_paise)} />
            </dl>

            {report.handovers.length > 0 && (
                <Section title={t('Handovers')}>
                    <ul className="space-y-0.5">
                        {report.handovers.map((handover) => (
                            <li key={handover.at + handover.to}>
                                {t(':from to :to, :when', {
                                    from: handover.from,
                                    to: handover.to,
                                    when: formatDateTime(handover.at),
                                })}
                                {' · '}
                                {handover.counted_paise === null
                                    ? t('not counted')
                                    : t('counted :amount', {
                                          amount: rupees(
                                              handover.counted_paise,
                                          ),
                                      })}
                            </li>
                        ))}
                    </ul>
                </Section>
            )}

            <Section title={t('Documents')}>
                <dl className="space-y-0.5">
                    <Row
                        label={tc(
                            ':count bill|:count bills',
                            report.bills.count,
                        )}
                        value={rupees(report.bills.total_paise)}
                    />
                    {report.bills.discount_paise > 0 && (
                        <Row
                            label={t('Discounts given')}
                            value={rupees(report.bills.discount_paise)}
                        />
                    )}
                    <Row
                        label={tc(
                            ':count credit note|:count credit notes',
                            report.credit_notes.count,
                        )}
                        value={rupees(report.credit_notes.total_paise)}
                    />
                    {report.exchanges.count > 0 && (
                        <>
                            <Row
                                label={tc(
                                    ':count exchange|:count exchanges',
                                    report.exchanges.count,
                                )}
                                value=""
                            />
                            <Row
                                label={t('Customers paid')}
                                value={rupees(report.exchanges.paid_paise)}
                            />
                            <Row
                                label={t('Refunded')}
                                value={rupees(report.exchanges.refunded_paise)}
                            />
                        </>
                    )}
                    <Row
                        label={
                            report.cleared.count === 0
                                ? tc(
                                      ':count cleared bill|:count cleared bills',
                                      0,
                                  )
                                : tc(
                                      ':count cleared bill (:lines)|:count cleared bills (:lines)',
                                      report.cleared.count,
                                      {
                                          lines: tc(
                                              ':count line|:count lines',
                                              report.cleared.lines,
                                          ),
                                      },
                                  )
                        }
                        value={rupees(report.cleared.total_paise)}
                    />
                    {report.cleared.count > 1 && (
                        <Row
                            label={t('Most lines on one cleared bill')}
                            value={String(report.cleared.most_lines)}
                        />
                    )}
                </dl>
            </Section>

            <Section title={t('By payment mode')}>
                <table className="w-full">
                    <thead>
                        <tr>
                            <th scope="col" className="text-left font-normal">
                                {t('Mode')}
                            </th>
                            <th scope="col" className="text-right font-normal">
                                {t('Taken')}
                            </th>
                            <th scope="col" className="text-right font-normal">
                                {t('Refunded')}
                            </th>
                            <th scope="col" className="text-right font-normal">
                                {t('Net')}
                            </th>
                        </tr>
                    </thead>
                    <tbody>
                        {report.modes.map((mode) => (
                            <tr key={mode.mode}>
                                <th
                                    scope="row"
                                    className="text-left font-normal"
                                >
                                    {modeLabel(mode.mode, t)}
                                </th>
                                <td className="text-right">
                                    {rupees(mode.taken_paise)}
                                </td>
                                <td className="text-right">
                                    {rupees(mode.refunded_paise)}
                                </td>
                                <td className="text-right">
                                    {rupees(
                                        mode.taken_paise - mode.refunded_paise,
                                    )}
                                </td>
                            </tr>
                        ))}
                    </tbody>
                </table>
            </Section>

            {(report.cashiers ?? []).length > 0 && (
                <Section title={t('By cashier')}>
                    <ul className="space-y-1">
                        {(report.cashiers ?? []).map((cashier, index) => (
                            <li key={cashier.name + index}>
                                <h4 className="font-semibold">
                                    {cashier.name}
                                </h4>
                                <dl className="space-y-0.5">
                                    {cashier.bills > 0 && (
                                        <Row
                                            label={tc(
                                                ':count bill|:count bills',
                                                cashier.bills,
                                            )}
                                            value={rupees(cashier.bills_paise)}
                                        />
                                    )}
                                    {cashier.notes > 0 && (
                                        <Row
                                            label={tc(
                                                ':count credit note|:count credit notes',
                                                cashier.notes,
                                            )}
                                            value={rupees(cashier.notes_paise)}
                                        />
                                    )}
                                    {(cashier.bills > 0 ||
                                        cashier.notes > 0) && (
                                        <Row
                                            label={t(
                                                'Cash taken, less cash refunded',
                                            )}
                                            value={rupees(cashier.cash_paise)}
                                        />
                                    )}
                                    {cashier.moved_in_paise > 0 && (
                                        <Row
                                            label={t('Cash moved in')}
                                            value={rupees(
                                                cashier.moved_in_paise,
                                            )}
                                        />
                                    )}
                                    {cashier.moved_out_paise > 0 && (
                                        <Row
                                            label={t('Cash moved out')}
                                            value={rupees(
                                                cashier.moved_out_paise,
                                            )}
                                        />
                                    )}
                                </dl>
                            </li>
                        ))}
                    </ul>
                </Section>
            )}

            {report.moves.length > 0 && (
                <Section title={t('Cash moves')}>
                    <ul className="space-y-1">
                        {inOrder.map((move) => {
                            const correction = correctionOf.get(move.id);
                            const original =
                                (move.corrects_id ?? null) === null
                                    ? undefined
                                    : byId.get(move.corrects_id as string);

                            return (
                                <li key={move.id}>
                                    <div
                                        className={cn(
                                            'flex justify-between gap-2',
                                            correction !== undefined &&
                                                'line-through',
                                        )}
                                    >
                                        <span>
                                            {moveReasonLabel(
                                                move.reason,
                                                move.direction,
                                                t,
                                                report.by_directors,
                                            )}
                                            {move.account !== null &&
                                                `: ${move.account}`}
                                        </span>
                                        <span className="whitespace-nowrap">
                                            {move.direction === 'in'
                                                ? '+'
                                                : '−'}
                                            {rupees(move.amount_paise)}
                                        </span>
                                    </div>
                                    {move.note !== null && <p>{move.note}</p>}
                                    <p>
                                        {t(':when by :name', {
                                            when: formatDateTime(move.at),
                                            name: move.by,
                                        })}
                                        {move.voucher !== null &&
                                            ` · ${move.voucher}`}
                                    </p>
                                    {correction !== undefined && (
                                        <p className="font-semibold">
                                            {correction.voucher === null
                                                ? t('Undone')
                                                : t('Undone · :voucher', {
                                                      voucher:
                                                          correction.voucher,
                                                  })}
                                        </p>
                                    )}
                                    {original !== undefined && (
                                        <p className="font-semibold">
                                            {t(
                                                'Undoes :what ₹:amount of :when',
                                                {
                                                    what: moveReasonLabel(
                                                        original.reason,
                                                        original.direction,
                                                        t,
                                                        report.by_directors,
                                                    ),
                                                    amount: formatRupees(
                                                        original.amount_paise,
                                                    ),
                                                    when: formatDateTime(
                                                        original.at,
                                                    ),
                                                },
                                            )}
                                        </p>
                                    )}
                                    {(move.held ?? null) !== null && (
                                        <p className="font-semibold">
                                            {t(
                                                'Held for an Admin to decide: not posted yet',
                                            )}
                                        </p>
                                    )}
                                    {(move.flags ?? []).map((flag) => (
                                        <p key={flag} className="font-semibold">
                                            {voucherFlagLabel(
                                                flag,
                                                move.day ?? indiaDay(move.at),
                                                t,
                                            )}
                                        </p>
                                    ))}
                                </li>
                            );
                        })}
                    </ul>
                    {standing.length > 0 && (
                        <h4 className="mt-1 border-t border-dashed border-foreground pt-1 font-semibold">
                            {t(
                                'Total by reason, only where a reason has more than one move',
                            )}
                        </h4>
                    )}
                    {standing.length > 0 && (
                        <dl className="space-y-0.5">
                            {standing.map((total) => (
                                <Row
                                    key={total.reason + (total.account ?? '')}
                                    label={
                                        moveReasonLabel(
                                            total.reason,
                                            total.in_paise > 0 ? 'in' : 'out',
                                            t,
                                            report.by_directors,
                                        ) +
                                        (total.account === null
                                            ? ''
                                            : `: ${total.account}`)
                                    }
                                    value={rupees(
                                        total.in_paise - total.out_paise,
                                    )}
                                />
                            ))}
                        </dl>
                    )}
                </Section>
            )}

            <Section
                title={
                    count === null
                        ? t('Expected in the drawer')
                        : t('Expected and counted')
                }
            >
                <table className="w-full">
                    <thead>
                        <tr>
                            <th scope="col" className="text-left font-normal">
                                {t('Mode')}
                            </th>
                            <th scope="col" className="text-right font-normal">
                                {t('Expected')}
                            </th>
                            {count !== null && (
                                <th
                                    scope="col"
                                    className="text-right font-normal"
                                >
                                    {t('Counted')}
                                </th>
                            )}
                        </tr>
                    </thead>
                    <tbody>
                        {(
                            [
                                ['cash', count?.cash_paise ?? null],
                                ['upi', count?.upi_paise ?? null],
                                ['card', count?.card_paise ?? null],
                            ] as const
                        ).map(([mode, counted]) => (
                            <tr key={mode}>
                                <th
                                    scope="row"
                                    className="text-left font-normal"
                                >
                                    {modeLabel(mode, t)}
                                </th>
                                <td className="text-right">
                                    {rupees(report.expected[`${mode}_paise`])}
                                </td>
                                {count !== null && (
                                    <td className="text-right">
                                        {counted === null
                                            ? t('Not typed')
                                            : rupees(counted)}
                                    </td>
                                )}
                            </tr>
                        ))}
                        <tr>
                            <th scope="row" className="text-left font-normal">
                                {modeLabel('credit', t)}
                            </th>
                            <td className="text-right">
                                {rupees(report.expected.credit_paise)}
                            </td>
                            {count !== null && (
                                <td className="text-right">
                                    {t('Not counted')}
                                </td>
                            )}
                        </tr>
                    </tbody>
                </table>
                {report.device?.server_expected && (
                    <p>
                        {t(
                            'The server expected cash :cash, UPI :upi and card :card, from the bills in its books: not what the counter expected.',
                            {
                                cash: rupees(
                                    report.device.server_expected.cash_paise,
                                ),
                                upi: rupees(
                                    report.device.server_expected.upi_paise,
                                ),
                                card: rupees(
                                    report.device.server_expected.card_paise,
                                ),
                            },
                        )}
                    </p>
                )}
                {count !== null && (
                    <dl className="space-y-0.5">
                        <Row
                            label={t('Cash difference')}
                            value={rupees(count.difference_paise)}
                        />
                    </dl>
                )}
            </Section>

            {report.close !== null && (
                <Section title={t('Approval')}>
                    {!report.close.needs_approval ? (
                        <p>{t('No approval needed')}</p>
                    ) : report.approval === null ? (
                        <p>
                            {t(
                                'Waiting for someone who approves shift closes. Nothing is posted until then.',
                            )}
                        </p>
                    ) : (
                        <>
                            <p>
                                {report.approval.self_approved
                                    ? t(
                                          'Approved by the person who closed it, :when',
                                          {
                                              when: formatDateTime(
                                                  report.approval.at,
                                              ),
                                          },
                                      )
                                    : t('Approved by :name, :when', {
                                          name: report.approval.by,
                                          when: formatDateTime(
                                              report.approval.at,
                                          ),
                                      })}
                            </p>
                            {report.approval.recounted && (
                                <p>
                                    {t('The approver counted the cash again.')}
                                </p>
                            )}
                        </>
                    )}
                    {(report.approval?.voucher ?? report.close.voucher) !==
                        null && (
                        <p>
                            {t('The difference is posted as :number.', {
                                number:
                                    report.approval?.voucher ??
                                    report.close.voucher ??
                                    '',
                            })}
                        </p>
                    )}
                </Section>
            )}

            {report.after_close.length > 0 && (
                <Section title={t('Posted after the close')}>
                    <dl className="space-y-0.5">
                        {report.after_close.map((posted) => (
                            <Row
                                key={posted.number}
                                label={t(':number, :kind, :date', {
                                    number: posted.number,
                                    kind: kindLabel(posted.kind, t),
                                    date: formatDate(posted.posting_date),
                                })}
                                value={rupees(posted.amount_paise)}
                            />
                        ))}
                    </dl>
                </Section>
            )}

            <p className="pt-3 text-center">
                {t('Printed :when', {
                    when: formatDateTime(report.printed_at),
                })}
            </p>
        </article>
    );
}
