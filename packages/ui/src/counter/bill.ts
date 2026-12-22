import { formatRupees, rupeesToPaise } from '../money';
import { fromThousandths, signedThousandths } from '../quantity';
import type { BillDiscount, CounterMatch, PreviewRequest } from './types';

/** A line as the cashier made it; its figures come from the preview. */
export type BillLine = {
    key: number;
    match: CounterMatch;
    quantity: string;
    packId: string | null;
    discount: BillDiscount | null;
};

/**
 * Adds what was scanned. The same thing in the same pack, with no
 * discount of its own, adds to its line instead of making another.
 */
export function addToBill(
    lines: BillLine[],
    match: CounterMatch,
    quantity: string,
    packId: string | null,
    key: number,
): { lines: BillLine[]; selected: number } {
    const same = lines.findIndex(
        (line) =>
            line.match.variant_id === match.variant_id &&
            line.packId === packId &&
            line.discount === null,
    );

    if (same >= 0) {
        const line = lines[same] as BillLine;
        const sum =
            (signedThousandths(line.quantity) ?? 0) +
            (signedThousandths(quantity) ?? 0);

        return {
            lines: lines.map((one, index) =>
                index === same
                    ? { ...one, quantity: fromThousandths(sum) }
                    : one,
            ),
            selected: same,
        };
    }

    return {
        lines: [...lines, { key, match, quantity, packId, discount: null }],
        selected: lines.length,
    };
}

/** The unit a line is sold in: its pack's, or the item's own. */
export function lineUnit(line: BillLine): {
    unit: string;
    perUnit: string;
    decimals: number;
} {
    const pack = line.match.packs.find((one) => one.id === line.packId);

    return pack === undefined
        ? {
              unit: line.match.unit,
              perUnit: line.match.per_unit,
              decimals: line.match.decimals,
          }
        : { unit: pack.unit, perUnit: pack.per_unit, decimals: pack.decimals };
}

export function previewRequest(
    lines: BillLine[],
    billDiscount: BillDiscount | null,
    seq: number,
): PreviewRequest {
    return {
        seq,
        lines: lines.map((line) => ({
            variant_id: line.match.variant_id,
            quantity: line.quantity,
            pack_id: line.packId,
            discount_basis_points:
                line.discount !== null && 'basisPoints' in line.discount
                    ? line.discount.basisPoints
                    : null,
            discount_paise:
                line.discount !== null && 'paise' in line.discount
                    ? line.discount.paise
                    : null,
        })),
        bill_discount_basis_points:
            billDiscount !== null && 'basisPoints' in billDiscount
                ? billDiscount.basisPoints
                : null,
        bill_discount_paise:
            billDiscount !== null && 'paise' in billDiscount
                ? billDiscount.paise
                : null,
    };
}

/**
 * "10%" or "2.5 %" → a percentage; "50", "₹50" or "49.50" → rupees. An
 * empty entry is no discount (null); anything else is undefined.
 */
export function parseDiscount(text: string): BillDiscount | null | undefined {
    const typed = text.trim();

    if (typed === '' || typed === '0' || typed === '0%') {
        return null;
    }

    const percent = /^(\d{1,3})(?:\.(\d{1,2}))?\s*%$/.exec(typed);

    if (percent !== null) {
        const basisPoints =
            Number(percent[1]) * 100 +
            Number((percent[2] ?? '').padEnd(2, '0'));

        return basisPoints > 10000 ? undefined : { basisPoints };
    }

    const paise = rupeesToPaise(typed);

    return paise === null ? undefined : { paise };
}

/** "10%" or "₹49.50", as typed back into the field. */
export function discountText(discount: BillDiscount | null): string {
    if (discount === null) {
        return '';
    }

    return 'basisPoints' in discount
        ? `${percentText(discount.basisPoints)}%`
        : `₹${formatRupees(discount.paise)}`;
}

/** 1050 basis points → "10.5". */
export function percentText(basisPoints: number): string {
    const rest = basisPoints % 100;
    const whole = (basisPoints - rest) / 100;

    return rest === 0
        ? String(whole)
        : `${whole}.${String(rest).padStart(2, '0').replace(/0$/, '')}`;
}

/** A refusal's field, "lines.2.quantity", sorted to its line or the bill. */
export function sortErrors(errors: Record<string, string> | null): {
    byLine: Map<number, string[]>;
    bill: string[];
} {
    const byLine = new Map<number, string[]>();
    const bill: string[] = [];

    for (const [field, reason] of Object.entries(errors ?? {})) {
        const match = /^lines\.(\d+)(?:\.|$)/.exec(field);

        if (match === null) {
            bill.push(reason);
        } else {
            const index = Number(match[1]);
            byLine.set(index, [...(byLine.get(index) ?? []), reason]);
        }
    }

    return { byLine, bill };
}
