/**
 * Role limits are whole numbers on the server (CLAUDE.md: no floats): the
 * discount in basis points (1000 = 10%), the return limit in paise. People
 * type percent and rupees, so these convert with string and integer
 * arithmetic only, never through a floating-point number.
 */

const DECIMAL = /^(\d{1,13})(?:\.(\d{1,2}))?$/;

/** "12.5" → 1250; null when it isn't a number with up to 2 decimals. */
function toHundredths(text: string): number | null {
    const match = DECIMAL.exec(text.trim());

    if (!match) {
        return null;
    }

    const whole = Number(match[1]);
    const fraction = Number((match[2] ?? '').padEnd(2, '0'));

    return whole * 100 + fraction;
}

/** 1250 → "12.5"; 1200 → "12"; 5 → "0.05". */
function fromHundredths(value: number): string {
    // Exact for whole numbers: no fractional division.
    const whole = (value - (value % 100)) / 100;
    const fraction = String(value % 100)
        .padStart(2, '0')
        .replace(/0+$/, '');

    return fraction === '' ? String(whole) : `${whole}.${fraction}`;
}

export const percentToBasisPoints = toHundredths;
export const basisPointsToPercent = fromHundredths;
export const rupeesToPaise = toHundredths;
export const paiseToRupees = fromHundredths;
