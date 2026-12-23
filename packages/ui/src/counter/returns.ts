import {
    formatQuantity,
    fromThousandths,
    signedThousandths,
} from '../quantity';
import type { UiText } from '../text';
import { isKeptBill } from './bill';
import type { KeptBill } from './bill';
import type { ReturnBill, ReturnBillLine, ReturnLineInput } from './types';

/**
 * An open return, kept in the tab while the session lasts (W2b-1): the
 * note's UUID, the bill's number and the quantities typed. Never the
 * customer: the bill is looked up again by its number. An exchange
 * (W2b-2) keeps the new bill too (its UUID, lines and discount), and
 * whether it was open.
 */
export type KeptReturn = {
    id: string;
    number: string;
    quantities: Record<string, string>;
    exchanging?: boolean;
    bill?: KeptBill | null;
};

/** Where an open return is kept: the web counter uses the tab's session storage. */
export type ReturnKeeper = {
    load: () => KeptReturn | null;
    keep: (kept: KeptReturn) => void;
    clear: () => void;
};

const UUID = /^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/;

/** Whether what was read back is a return this screen kept; anything else is dropped. */
export function isKeptReturn(value: unknown): value is KeptReturn {
    if (typeof value !== 'object' || value === null) {
        return false;
    }

    const kept = value as Record<string, unknown>;
    const quantities = kept.quantities;

    return (
        typeof kept.id === 'string' &&
        UUID.test(kept.id) &&
        typeof kept.number === 'string' &&
        kept.number.length <= 40 &&
        typeof quantities === 'object' &&
        quantities !== null &&
        !Array.isArray(quantities) &&
        Object.entries(quantities).every(
            ([key, quantity]) =>
                UUID.test(key) &&
                typeof quantity === 'string' &&
                quantity.length <= 20,
        ) &&
        (kept.exchanging === undefined ||
            typeof kept.exchanging === 'boolean') &&
        (kept.bill === undefined || kept.bill === null || isKeptBill(kept.bill))
    );
}

/**
 * Why a typed quantity can't come back, or null: a number of the line's
 * unit, with no more decimals than the unit allows, and no more than is
 * left. Empty means none of the line comes back.
 */
export function quantityRefusal(
    text: string,
    line: ReturnBillLine,
    { t, tc }: UiText,
): string | null {
    const typed = text.trim();

    if (typed === '') {
        return null;
    }

    if (!/^(\d+(\.\d*)?|\.\d+)$/.test(typed)) {
        return t('Enter a quantity, such as 1 or 0.5.');
    }

    const decimals = typed.includes('.')
        ? (typed.split('.')[1] ?? '').length
        : 0;

    if (decimals > line.decimals) {
        return line.decimals === 0
            ? t('Enter whole :unit.', { unit: line.unit })
            : tc(
                  'Enter at most :count decimal.|Enter at most :count decimals.',
                  line.decimals,
              );
    }

    const milli = signedThousandths(typed);

    if (milli === null) {
        return t('Enter a quantity, such as 1 or 0.5.');
    }

    const left = signedThousandths(line.left) ?? 0;

    if (milli > left) {
        return left === 0
            ? t('All of this line has come back already.')
            : t('Only :left of this line is left to return.', {
                  left: formatQuantity(
                      fromThousandths(left),
                      line.unit,
                      line.per_unit,
                  ),
              });
    }

    return null;
}

/** What comes back, in the bill's order: lines with a quantity above nil. */
export function returnLines(
    bill: ReturnBill,
    quantities: Record<string, string>,
): ReturnLineInput[] {
    return bill.lines.flatMap((line) => {
        const typed = (quantities[line.id] ?? '').trim();
        const milli = signedThousandths(typed);

        return milli === null || milli <= 0
            ? []
            : [{ invoice_line_id: line.id, quantity: typed }];
    });
}

/**
 * The server's refusals: those of a line ("lines.2.quantity", by the
 * line's place among those asked for) by the bill's line, the rest for
 * the return as a whole.
 */
export function returnErrors(
    errors: Record<string, string> | null,
    asked: ReturnLineInput[],
): { byLine: Map<string, string[]>; general: string[] } {
    const byLine = new Map<string, string[]>();
    const general: string[] = [];

    for (const [field, reason] of Object.entries(errors ?? {})) {
        const match = /^lines\.(\d+)\./.exec(field);
        const line = match === null ? undefined : asked[Number(match[1])];

        if (line === undefined) {
            general.push(reason);
        } else {
            byLine.set(line.invoice_line_id, [
                ...(byLine.get(line.invoice_line_id) ?? []),
                reason,
            ]);
        }
    }

    return { byLine, general };
}
