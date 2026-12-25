import { signedThousandths } from '@/lib/quantity';
import { ratioHalfUp } from '@/lib/stock-value';

/**
 * A write-down or write-back line's figures as the server works them out
 * (App\Stock\NetRealisableValue, ADR 0032 amendment of 25 Dec 2026, #121):
 * quantities in thousandths, money in paise, rounded half up once. For
 * display: the server decides what posts.
 */

/** Paise as typed rupees: 1250 → "12.50". */
export function typedRupees(paise: number): string {
    return `${Math.floor(paise / 100)}.${String(paise % 100).padStart(2, '0')}`;
}

/**
 * What is left of `amount` after the moves out, each [quantity out,
 * quantity on hand before it] in thousandths: under weighted average each
 * takes its share, half up, and one that takes all there is takes the rest.
 */
export function surviving(
    amount: number,
    outflows: ReadonlyArray<readonly [number, number]>,
): number {
    let left = amount;

    for (const [out, before] of outflows) {
        if (left <= 0 || out >= before) {
            return 0;
        }

        left -= ratioHalfUp(left, out, before);
    }

    return Math.max(left, 0);
}

/** The share of `amount` the moves out since the day took. */
function departedShare(
    amount: number,
    outflows: ReadonlyArray<readonly [number, number]>,
): number {
    return amount - surviving(amount, outflows);
}

type Held = {
    held_on_date: string;
    value_on_date_paise: number;
    /** The moves out since the day, as [out, on hand before], in thousandths. */
    outflows_since: ReadonlyArray<readonly [number, number]>;
};

function heldOnDate(line: Held): number | null {
    const held = signedThousandths(line.held_on_date);

    return held === null || held <= 0 ? null : held;
}

/**
 * Written down on the day (nil or less: not below cost), and the share the
 * moves out since took, back from cost of goods sold.
 */
export function writeDownFigures(
    line: Held,
    nrvPaise: number | null,
): { amount: number; corrected: number } | null {
    const held = heldOnDate(line);

    if (nrvPaise === null || held === null) {
        return null;
    }

    const amount = line.value_on_date_paise - ratioHalfUp(nrvPaise, held, 1000);

    return amount <= 0
        ? { amount, corrected: 0 }
        : { amount, corrected: departedShare(amount, line.outflows_since) };
}

/**
 * Written back on the day: the rise of NRV × the quantity over the value,
 * at most what is left of its write-downs (`capped` when that limits it),
 * and the share the moves out since took, to cost of goods sold.
 */
export function writeBackFigures(
    line: Held & { left_paise: number },
    nrvPaise: number | null,
): { amount: number; corrected: number; capped: boolean } | null {
    const held = heldOnDate(line);

    if (nrvPaise === null || held === null) {
        return null;
    }

    const rise = ratioHalfUp(nrvPaise, held, 1000) - line.value_on_date_paise;
    const amount = Math.max(Math.min(rise, line.left_paise), 0);

    return {
        amount,
        corrected: amount > 0 ? departedShare(amount, line.outflows_since) : 0,
        capped: rise > line.left_paise,
    };
}
