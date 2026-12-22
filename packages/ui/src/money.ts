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
 * 123450 paise → "1,234.50"; 1200 → "12"; -240000 → "−2,400", as a stock
 * value is after more went out than came in. Prices of items, which have
 * paise (ADR 0028 §4). Integer arithmetic only.
 *
 * Anything but whole paise is a bug in the caller: it throws in
 * development and tests, and shows nothing in production.
 */
export function formatRupees(paise: number): string {
    if (!Number.isSafeInteger(paise)) {
        if (isDevelopment()) {
            throw new RangeError(
                `formatRupees takes whole paise, not ${String(paise)}.`,
            );
        }

        return '';
    }

    if (paise < 0) {
        return `−${formatRupees(-paise)}`;
    }

    const rest = paise % 100;
    const rupees = GROUPING.format((paise - rest) / 100);

    return rest === 0 ? rupees : `${rupees}.${String(rest).padStart(2, '0')}`;
}

/**
 * "₹1,234.50", "1234.5" or "12" → 123450, 123450 or 1200 paise; null when it
 * isn't rupees with up to two digits of paise. Like App\Support\Rupees.
 */
export function rupeesToPaise(text: string): number | null {
    const match = /^(\d{1,11})(?:\.(\d{1,2}))?$/.exec(
        text.replace(/[₹,\s]/g, ''),
    );

    if (match === null) {
        return null;
    }

    return Number(match[1]) * 100 + Number((match[2] ?? '').padEnd(2, '0'));
}

/**
 * An amount with the rupee sign after the minus, as a discount shows:
 * −30 paise → "−₹0.30", 20 → "₹0.20", 0 → "₹0". For round-off and other
 * amounts that may be below zero.
 */
export function signedRupees(paise: number): string {
    return paise < 0 ? `−₹${formatRupees(-paise)}` : `₹${formatRupees(paise)}`;
}

/**
 * "1,250.50 Dr", "300 Cr" or "0": a balance, debits less credits, with Dr
 * and Cr translated by the caller's t().
 */
export function balanceText(
    paise: number,
    t: (text: string) => string,
): string {
    if (paise === 0) {
        return formatRupees(0);
    }

    return `${formatRupees(Math.abs(paise))} ${paise > 0 ? t('Dr') : t('Cr')}`;
}

/** Vite sets import.meta.env.DEV in development and tests; the Tauri app too. */
function isDevelopment(): boolean {
    return (import.meta as { env?: { DEV?: boolean } }).env?.DEV === true;
}
