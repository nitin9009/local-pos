import { isKeptBill } from '@local-pos/ui';
import type {
    BillHolds,
    BillKeeper,
    CounterCustomer,
    HeldBy,
    HeldFigures,
    HeldSummary,
    KeptBill,
    RecalledBill,
    Translate,
} from '@local-pos/ui';
import { invoke } from '@tauri-apps/api/core';
import gstStatesFile from '../../server/tests/Fixtures/gst-states.json';
import { log } from './log';

/**
 * The open bill and held bills in the counter's encrypted database (A4-2;
 * ADR 0047 amendment of 28 Dec 2026), through Rust's `bill_*` commands.
 *
 * Every call that changes them goes through one queue, in order, so a
 * hold, a recall or signing out never overtakes a keep still on its way.
 * A bill goes to Rust as `{id, lines, billDiscount, customerId}`: the
 * customer by ID only. Nothing about a bill is logged.
 */

/** store::held::HELD_LIMIT */
export const HELD_LIMIT = 10;

/** Runs jobs one after another, in the order they were asked for. */
export class BillQueue {
    private last: Promise<unknown> = Promise.resolve();

    run<T>(job: () => Promise<T>): Promise<T> {
        const next = this.last.then(job, job);
        this.last = next.catch(() => undefined);

        return next;
    }
}

/** The one queue for this window's open bill. */
export const billQueue = new BillQueue();

export type CustomerRow = {
    id: string;
    name: string;
    gstin: string | null;
    phone: string | null;
    state_code: string | null;
    /** Whether an address is on file, never the address (A5-1). */
    has_address: boolean;
};

type StateRow = { code: string; name: string };
const STATE_NAMES = new Map(
    (gstStatesFile as { states: StateRow[] }).states.map((row) => [
        row.code,
        row.name,
    ]),
);

/** A customer as the picker shows them, with their state's name. */
export function customerOf(row: CustomerRow): CounterCustomer {
    const code = row.state_code ?? '';

    return {
        id: row.id,
        name: row.name,
        gstin: row.gstin,
        phone: row.phone,
        state: { code, name: STATE_NAMES.get(code) ?? code },
        has_address: row.has_address,
    };
}

type StoredBill = Pick<KeptBill, 'id' | 'lines' | 'billDiscount'> & {
    customerId: string | null;
};

/** What Rust keeps of a bill. */
export function stored(bill: KeptBill): StoredBill {
    return {
        id: bill.id,
        lines: bill.lines,
        billDiscount: bill.billDiscount,
        customerId: bill.customer?.id ?? null,
    };
}

/** An open or recalled bill as Rust gives it back. */
export type BillBackRow = {
    id: string;
    bill: unknown;
    figures: HeldFigures | null;
    held: HeldBy | null;
    recalled: HeldBy | null;
    customer: CustomerRow | null;
};

/** The bill again, if it is one this screen made; else null. */
export function billBack(row: BillBackRow): RecalledBill | null {
    const bill = row.bill as Partial<StoredBill> | null;
    const kept = {
        id: row.id,
        lines: bill?.lines,
        billDiscount: bill?.billDiscount ?? null,
    };

    if (!isKeptBill(kept)) {
        return null;
    }

    return {
        ...kept,
        customer: row.customer === null ? null : customerOf(row.customer),
        figures: row.figures,
        held: row.held,
        recalled: row.recalled,
    };
}

/**
 * The open bill kept as it changes, in order, through the queue, with how
 * many lines it has now (a shift isn't closed under an open bill, A8-3a).
 */
export function billKeeper(
    initial: KeptBill | null,
    queue = billQueue,
): BillKeeper & { openLines: () => number } {
    const failed = () =>
        void log('warn', 'The open bill could not be kept on this PC');
    let lines = initial?.lines.length ?? 0;

    return {
        keepsCustomer: true,
        load: () => initial,
        openLines: () => lines,
        keep: (bill, figures) => {
            lines = bill.lines.length;
            void queue
                .run(() =>
                    invoke('bill_keep', {
                        bill: stored(bill),
                        figures: figures ?? null,
                    }),
                )
                .catch(failed);
        },
        clear: () => {
            lines = 0;
            void queue.run(() => invoke('bill_clear')).catch(failed);
        },
    };
}

/** Why Rust refused, in words. */
export function heldRefusal(
    error: unknown,
    t: Translate,
    tc: (text: string, count: number) => string,
): string {
    switch (error) {
        case 'held_limit':
            return tc(
                ':count bill is held, the most this counter keeps. Recall or discard one first.|:count bills are held, the most this counter keeps. Recall or discard one first.',
                HELD_LIMIT,
            );
        case 'open_not_empty':
            return t('Hold or clear this bill first, then recall another.');
        case 'not_held':
            return t(
                'That bill isn’t held any more: another cashier may have recalled or discarded it.',
            );
        default:
            return t(
                'That couldn’t be done on this PC. Try again; if it keeps happening, restart the app.',
            );
    }
}

/** Holding, recalling and discarding, for BillingScreen. */
export function billHolds(
    t: Translate,
    tc: (text: string, count: number) => string,
    formatTime: (iso: string) => string,
    queue = billQueue,
): BillHolds {
    return {
        limit: HELD_LIMIT,
        formatTime,
        hold: (bill, figures) =>
            queue
                .run(() => invoke('bill_hold', { bill: stored(bill), figures }))
                .then(
                    () => null,
                    (error: unknown) => heldRefusal(error, t, tc),
                ),
        list: () => queue.run(() => invoke<HeldSummary[]>('held_bills')),
        recall: (id) =>
            queue
                .run(() => invoke<BillBackRow>('bill_recall', { id }))
                .then(
                    (row) => {
                        const bill = billBack(row);

                        return bill === null
                            ? { bill: null, error: heldRefusal(null, t, tc) }
                            : { bill, error: null };
                    },
                    (error: unknown) => ({
                        bill: null,
                        error: heldRefusal(error, t, tc),
                    }),
                ),
        discard: (id) =>
            queue
                .run(() => invoke('bill_discard', { id }))
                .then(
                    () => null,
                    (error: unknown) => heldRefusal(error, t, tc),
                ),
    };
}

/** What signing in finds. */
export type OpenAnswer = {
    open: BillBackRow | null;
    held_from: string | null;
};
