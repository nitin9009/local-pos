import { formatRupees, rupeesToPaise } from '../money';
import { fromThousandths, signedThousandths } from '../quantity';
import type { HeldBy, HeldFigures } from './held';
import type {
    BillDiscount,
    BuyerInput,
    CounterCustomer,
    CounterMatch,
    PaymentInput,
    PreviewRequest,
    SaveRequest,
} from './types';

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

/**
 * An open bill, kept where the screen can find it again (W2a): a session
 * that expires mid-bill reloads the page, and the bill is back once the
 * cashier signs in. Its `id` goes with it, so a save whose answer was lost
 * returns the same invoice. Items and quantities only: never a customer's
 * details in the web's session storage.
 *
 * The counter app keeps it in its encrypted database (A4-2) with its
 * customer (`keepsCustomer`) and, once recalled, who held and recalled it.
 */
export type KeptBill = {
    id: string;
    lines: BillLine[];
    billDiscount: BillDiscount | null;
    /** Only where the keeper `keepsCustomer`. */
    customer?: CounterCustomer | null;
    held?: HeldBy | null;
    recalled?: HeldBy | null;
};

/** Where an open bill is kept: the web counter uses the tab's session storage. */
export type BillKeeper = {
    load: () => KeptBill | null;
    /** The counter app's keeper also gets the bill's last figures. */
    keep: (bill: KeptBill, figures?: HeldFigures | null) => void;
    clear: () => void;
    /** The counter app's: the customer (by ID) and figures go with the bill. */
    keepsCustomer?: boolean;
};

const UUID = /^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/;

/** Whether what was read back is a bill this screen kept; anything else is dropped. */
export function isKeptBill(value: unknown): value is KeptBill {
    if (typeof value !== 'object' || value === null) {
        return false;
    }

    const bill = value as Record<string, unknown>;

    return (
        typeof bill.id === 'string' &&
        UUID.test(bill.id) &&
        Array.isArray(bill.lines) &&
        bill.lines.every((line: unknown) => {
            const one = line as Record<string, unknown> | null;
            const match = one?.match as Record<string, unknown> | undefined;

            return (
                typeof one?.key === 'number' &&
                typeof one.quantity === 'string' &&
                typeof match?.variant_id === 'string' &&
                typeof match.name === 'string' &&
                Array.isArray(match.packs)
            );
        })
    );
}

/** The bill to save, with its UUID and payments. */
export function saveRequest(
    id: string,
    lines: BillLine[],
    billDiscount: BillDiscount | null,
    payments: PaymentInput[],
    partyId: string | null = null,
    buyer: BuyerInput | null = null,
): SaveRequest {
    const asked = previewRequest(lines, billDiscount, 0, partyId);

    return {
        id,
        lines: asked.lines,
        bill_discount_basis_points: asked.bill_discount_basis_points,
        bill_discount_paise: asked.bill_discount_paise,
        party_id: asked.party_id,
        buyer,
        payments,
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
    partyId: string | null = null,
    buyerState: string = '',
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
        party_id: partyId,
        // The preview needs only the buyer's state, which decides the place
        // of supply for a buyer not registered (IGST Act s.10(1)(ca)); only
        // the save sends the rest.
        buyer: buyerState === '' ? null : { state_code: buyerState },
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
