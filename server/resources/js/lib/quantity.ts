/**
 * Stock quantities shown to a reader (ADR 0032), as the server's
 * App\Stock\Quantity::shown() does: "12.5 kg", "−2 kg" with a minus sign
 * (U+2212, as formatRupees shows values), and the unit's singular for
 * exactly one, "1 pc", where the unit has one (`perUnit`, the symbol shown
 * after "/" in a rate).
 */
export function formatQuantity(
    quantity: string,
    unit: string,
    perUnit: string = unit,
): string {
    const one = /^-?1(?:\.0*)?$/.test(quantity.trim());

    return `${signedQuantity(quantity)} ${one ? perUnit : unit}`;
}

/**
 * The number alone, "−2" or "12.5", for a column whose heading names the
 * unit ("Balance (kg)").
 */
export function signedQuantity(quantity: string): string {
    const text = quantity.trim();

    return text.startsWith('-') ? `−${text.slice(1)}` : text;
}

/** "-12.5", "12.5" or "3" → signed thousandths; null if it isn't one. */
export function signedThousandths(text: string): number | null {
    const match = /^(-?)(\d{1,12})(?:\.(\d{1,3}))?$/.exec(text.trim());

    if (match === null) {
        return null;
    }

    const value =
        Number(match[2]) * 1000 + Number((match[3] ?? '').padEnd(3, '0'));

    return match[1] === '-' ? -value : value;
}

/** Signed thousandths → "12.5", "-3" or "0". */
export function fromThousandths(milli: number): string {
    const size = Math.abs(milli);
    const fraction = String(size % 1000)
        .padStart(3, '0')
        .replace(/0+$/, '');
    const whole = Math.floor(size / 1000);

    return `${milli < 0 ? '-' : ''}${whole}${fraction === '' ? '' : `.${fraction}`}`;
}
