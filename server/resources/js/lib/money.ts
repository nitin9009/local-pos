/**
 * Whole-rupee amounts typed and read with Indian grouping (₹5,00,00,000),
 * stored as integer paise (CLAUDE.md: money is integer paise). String and
 * integer arithmetic only, never a floating-point division.
 */

const GROUPING = new Intl.NumberFormat('en-IN', { maximumFractionDigits: 0 });

/** 5000000000 paise → "5,00,00,000"; null when it isn't whole rupees. */
export function groupWholeRupees(paise: number): string | null {
    if (!Number.isSafeInteger(paise) || paise < 0 || paise % 100 !== 0) {
        return null;
    }

    return GROUPING.format((paise - (paise % 100)) / 100);
}

/**
 * "₹5,00,00,000", "5,00,00,000" or "500000000" → 50000000000 paise. Commas,
 * spaces and the rupee sign are ignored; anything else, or paise, is null.
 */
export function wholeRupeesToPaise(text: string): number | null {
    const digits = text.replace(/[₹,\s]/g, '');

    if (!/^\d{1,13}$/.test(digits)) {
        return null;
    }

    return Number(digits) * 100;
}

/** Re-groups what was typed, or leaves it alone if it isn't whole rupees. */
export function regroupRupees(text: string): string {
    const paise = wholeRupeesToPaise(text);

    return paise === null ? text : (groupWholeRupees(paise) ?? text);
}

/**
 * 123450 paise → "1,234.50"; 1200 → "12". Prices of items, which have
 * paise (ADR 0028 §4). Integer arithmetic only.
 */
export function formatRupees(paise: number): string {
    if (!Number.isSafeInteger(paise) || paise < 0) {
        return '';
    }

    const rest = paise % 100;
    const rupees = GROUPING.format((paise - rest) / 100);

    return rest === 0 ? rupees : `${rupees}.${String(rest).padStart(2, '0')}`;
}
