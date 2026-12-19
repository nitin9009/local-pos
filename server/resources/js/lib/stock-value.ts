import { rupeesToPaise } from '@/lib/money';

/**
 * What an opening stock line is worth, worked out as the server does
 * (App\Stock\OpeningStock): quantities in thousandths, a typed rate per
 * unit entered or the saved cost per base unit, rounded half up once.
 * Integer arithmetic only (BigInt), never a floating-point product. For
 * display: the server decides what is saved.
 */

/** "12.5" → 12500; null unless above 0 with up to 9 digits and 3 decimals. */
export function thousandths(text: string): number | null {
    const match = /^(\d{1,9})(?:\.(\d{1,3}))?$/.exec(text.trim());

    if (match === null) {
        return null;
    }

    const value =
        Number(match[1]) * 1000 + Number((match[2] ?? '').padEnd(3, '0'));

    return value > 0 ? value : null;
}

/** amount × numerator ÷ denominator, rounded half up, exactly. */
export function ratioHalfUp(
    amount: number,
    numerator: number,
    denominator: number,
): number {
    const product = BigInt(amount) * BigInt(numerator) * 2n;
    const twice = BigInt(denominator) * 2n;

    return Number((product + BigInt(denominator)) / twice);
}

/**
 * The saved cost per unit entered: per base unit, or per pack of
 * `factor` base units.
 */
export function costPerUnit(
    costPaise: number | null,
    factor: string | null,
): number | null {
    if (costPaise === null || costPaise <= 0) {
        return null;
    }

    if (factor === null) {
        return costPaise;
    }

    const milli = thousandths(factor);

    return milli === null ? null : ratioHalfUp(costPaise, milli, 1000);
}

/** The line's value in paise, or null while it can't be worked out yet. */
export function lineValue({
    quantity,
    factor,
    rate,
    costPaise,
}: {
    quantity: string;
    factor: string | null;
    rate: string;
    costPaise: number | null;
}): number | null {
    const entered = thousandths(quantity);

    if (entered === null) {
        return null;
    }

    if (rate.trim() !== '') {
        const paise = rupeesToPaise(rate);

        return paise === null || paise <= 0
            ? null
            : ratioHalfUp(paise, entered, 1000);
    }

    if (costPaise === null || costPaise <= 0) {
        return null;
    }

    const factorMilli = factor === null ? 1000 : thousandths(factor);

    if (factorMilli === null) {
        return null;
    }

    // The base quantity in thousandths, as the server converts it.
    const base = ratioHalfUp(entered, factorMilli, 1000);

    return ratioHalfUp(costPaise, base, 1000);
}
