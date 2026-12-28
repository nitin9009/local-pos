import { useState } from 'react';
import { trimDecimal } from '../calc/numbers';
import { formatRupees } from '../money';
import { useUiText } from '../text';
import type { BillLine, KeptBill } from './bill';
import { button, PanelFrame, primary } from './panel-frame';
import type { CounterCustomer, PreviewBill } from './types';

/**
 * Holding and recalling bills (A4-2; ADR 0047 amendment of 28 Dec 2026), in
 * the counter app only: the web counter passes no `holds`, and Shift+F2
 * and Shift+F9 stay reserved there.
 *
 * A held bill keeps its lines, discounts, customer (by ID, where the app
 * keeps it) and the figures it had. Recalled, it is worked out again for
 * today, and what changed since it was held is shown before it carries on.
 * A discard is asked for first in the page.
 */

/** Who held or recalled a bill, and when (an ISO time). */
export type HeldBy = { name: string; at: string };

/** A line's figures when the bill was held. */
export type HeldFigureLine = {
    variant_id: string;
    pack_id: string | null;
    name: string;
    price_paise: number;
    rate: string;
    total_paise: number;
};

export type HeldFigures = { lines: HeldFigureLine[]; total_paise: number };

/** A held bill, as the recall list shows it. */
export type HeldSummary = {
    id: string;
    held_by: string;
    held_at: string;
    line_count: number;
    /** Null when the bill had no figures (refused) when it was held. */
    total_paise: number | null;
};

/** A recalled bill, back with its customer, figures and who held and recalled it. */
export type RecalledBill = KeptBill & {
    customer: CounterCustomer | null;
    figures: HeldFigures | null;
    held: HeldBy | null;
    recalled: HeldBy | null;
};

/** What the counter app does with held bills; each answer's refusal is already translated. */
export type BillHolds = {
    /** The most bills a counter holds; past it only when a cashier change held one. */
    limit: number;
    /** "4 Dec 2026, 7:07 pm" */
    formatTime: (iso: string) => string;
    /** Null once held; else why not. */
    hold: (
        bill: KeptBill,
        figures: HeldFigures | null,
    ) => Promise<string | null>;
    list: () => Promise<HeldSummary[]>;
    recall: (
        id: string,
    ) => Promise<
        { bill: RecalledBill; error: null } | { bill: null; error: string }
    >;
    /** Null once discarded; else why not. */
    discard: (id: string) => Promise<string | null>;
};

/** The figures to keep with a bill: none unless every line was worked out. */
export function figuresOf(
    bill: PreviewBill | null,
    lines: BillLine[],
): HeldFigures | null {
    if (bill === null || bill.lines.length !== lines.length) {
        return null;
    }

    return {
        lines: bill.lines.map((line, index) => ({
            variant_id: line.variant_id,
            pack_id: lines[index]?.packId ?? null,
            name: line.name,
            price_paise: line.price_paise,
            rate: line.rate,
            total_paise: line.total_paise,
        })),
        total_paise: bill.totals.total_paise,
    };
}

export type FigureChange =
    | { kind: 'price'; name: string; before: number; after: number }
    | { kind: 'rate'; name: string; before: string; after: string }
    | { kind: 'total'; before: number; after: number };

/** What changed between the figures a bill was held with and today's. */
export function figureChanges(
    held: HeldFigures,
    now: PreviewBill,
): FigureChange[] {
    const changes: FigureChange[] = [];

    held.lines.forEach((before, index) => {
        const after = now.lines[index];

        if (after === undefined || after.variant_id !== before.variant_id) {
            return;
        }

        if (after.price_paise !== before.price_paise) {
            changes.push({
                kind: 'price',
                name: after.name,
                before: before.price_paise,
                after: after.price_paise,
            });
        }

        if (trimDecimal(after.rate) !== trimDecimal(before.rate)) {
            changes.push({
                kind: 'rate',
                name: after.name,
                before: trimDecimal(before.rate),
                after: trimDecimal(after.rate),
            });
        }
    });

    if (now.totals.total_paise !== held.total_paise) {
        changes.push({
            kind: 'total',
            before: held.total_paise,
            after: now.totals.total_paise,
        });
    }

    return changes;
}

/**
 * The held bills, each recalled or discarded (asked first). Past the limit
 * (an open bill held when another cashier came in), it says so first.
 */
export function RecallPanel({
    held,
    limit,
    formatTime,
    onRecall,
    onDiscard,
    onClose,
}: {
    held: HeldSummary[];
    limit: number;
    formatTime: (iso: string) => string;
    onRecall: (id: string) => void;
    onDiscard: (id: string) => void;
    onClose: () => void;
}) {
    const { t, tc } = useUiText();
    const [asking, setAsking] = useState<string | null>(null);

    return (
        <PanelFrame title={t('Held bills')}>
            {held.length > limit && (
                <p
                    role="status"
                    className="mb-2 rounded-md border border-warning-foreground/40 bg-warning px-3 py-2 text-sm text-warning-foreground"
                >
                    {tc(
                        ':count bill is held, more than the :limit this counter keeps: an open bill was held when another cashier signed in. Recall or discard some; no bill can be held until fewer than :limit are.|:count bills are held, more than the :limit this counter keeps: an open bill was held when another cashier signed in. Recall or discard some; no bill can be held until fewer than :limit are.',
                        held.length,
                        { limit: String(limit) },
                    )}
                </p>
            )}
            <ul className="mb-2 space-y-2">
                {held.map((bill, index) => (
                    <li
                        key={bill.id}
                        className="rounded-md border border-border p-2 text-sm"
                    >
                        <p>
                            {t('Held by :name, :when', {
                                name: bill.held_by,
                                when: formatTime(bill.held_at),
                            })}
                        </p>
                        <p className="text-muted-foreground">
                            {tc(':count line|:count lines', bill.line_count)}
                            {bill.total_paise !== null &&
                                ` · ₹${formatRupees(bill.total_paise)}`}
                        </p>
                        {asking === bill.id ? (
                            <div className="mt-2 space-y-2">
                                <p>
                                    {t(
                                        'Discard this held bill? Its items go; who discarded it and when is recorded.',
                                    )}
                                </p>
                                <div className="flex gap-2">
                                    <button
                                        type="button"
                                        autoFocus
                                        className={primary}
                                        aria-label={t(
                                            'Yes, discard the held bill',
                                        )}
                                        onClick={() => {
                                            setAsking(null);
                                            onDiscard(bill.id);
                                        }}
                                    >
                                        {t('Discard it')}
                                    </button>
                                    <button
                                        type="button"
                                        className={button}
                                        onClick={() => setAsking(null)}
                                    >
                                        {t('Keep it')}
                                    </button>
                                </div>
                            </div>
                        ) : (
                            <div className="mt-2 flex gap-2">
                                <button
                                    type="button"
                                    autoFocus={index === 0}
                                    className={primary}
                                    onClick={() => onRecall(bill.id)}
                                >
                                    {t('Recall')}
                                </button>
                                <button
                                    type="button"
                                    className={button}
                                    onClick={() => setAsking(bill.id)}
                                >
                                    {t('Discard')}
                                </button>
                            </div>
                        )}
                    </li>
                ))}
            </ul>
            <button type="button" className={button} onClick={onClose}>
                {t('Close')}
            </button>
        </PanelFrame>
    );
}

/** What changed since the bill was held, before it carries on. */
export function ChangesPanel({
    changes,
    onDone,
}: {
    changes: FigureChange[];
    onDone: () => void;
}) {
    const { t } = useUiText();

    return (
        <PanelFrame title={t('Changed since the bill was held')}>
            <ul role="status" className="mb-2 list-disc space-y-1 pl-5 text-sm">
                {changes.map((change, index) => (
                    <li key={index}>
                        {change.kind === 'price' &&
                            t(':name: price ₹:before → ₹:after', {
                                name: change.name,
                                before: formatRupees(change.before),
                                after: formatRupees(change.after),
                            })}
                        {change.kind === 'rate' &&
                            t(':name: tax :before% → :after%', {
                                name: change.name,
                                before: change.before,
                                after: change.after,
                            })}
                        {change.kind === 'total' &&
                            t('Total ₹:before → ₹:after', {
                                before: formatRupees(change.before),
                                after: formatRupees(change.after),
                            })}
                    </li>
                ))}
            </ul>
            <button
                type="button"
                autoFocus
                className={primary}
                onClick={onDone}
            >
                {t('Carry on with the bill')}
            </button>
        </PanelFrame>
    );
}
