/**
 * Exact integer and decimal arithmetic for the counter's calculators, as
 * the server's App\Support\Ratio and App\Support\Decimal do it: paise as
 * integers, rates, factors and quantities as decimal strings, never a
 * float. Worked in bigint, so a product beyond 2^53 stays exact, and
 * checked against PHP's 64-bit integers where the server's would overflow.
 */

/** PHP_INT_MAX: where the server's integers stop. */
export const INT_MAX = 9_223_372_036_854_775_807n;

/**
 * The canonical form of `input` ("18", "0.25", "1000"), or null if it
 * isn't a plain non-negative decimal with at most `integerDigits` before
 * the point and `scale` after it (trailing zeros don't count). As
 * Decimal::parse.
 */
export function parseDecimal(
    input: string,
    integerDigits: number,
    scale: number,
): string | null {
    const parts = /^([0-9]+)(?:\.([0-9]+))?$/.exec(input.trim());

    if (parts === null) {
        return null;
    }

    const integer = (parts[1] ?? '').replace(/^0+/, '') || '0';
    const fraction = (parts[2] ?? '').replace(/0+$/, '');

    if (integer.length > integerDigits || fraction.length > scale) {
        return null;
    }

    return fraction === '' ? integer : `${integer}.${fraction}`;
}

/** A stored value ("18.0000") in canonical form, as Decimal::trim. */
export function trimDecimal(stored: string): string {
    return (
        parseDecimal(
            stored,
            Number.MAX_SAFE_INTEGER,
            Number.MAX_SAFE_INTEGER,
        ) ?? stored
    );
}

/**
 * `value` × 10^places as an integer: "18" at 4 places is 180000. As
 * Decimal::scaled, refusing what isn't a decimal with up to `places`.
 */
export function scaled(value: string, places: number): bigint {
    const canonical = parseDecimal(value, 18 - places, places);

    if (canonical === null) {
        throw new RangeError(
            `Not a decimal with up to ${places} places: [${value}].`,
        );
    }

    const [integer, fraction = ''] = canonical.split('.');

    return BigInt(integer + fraction.padEnd(places, '0'));
}

/**
 * `amount` × `numerator` ÷ `denominator`, rounded half up, exactly. As
 * Ratio::halfUp, including its answer of PHP_INT_MAX where the server's
 * 64-bit arithmetic would overflow, for the caller to cap.
 */
export function halfUp(
    amount: bigint,
    numerator: bigint,
    denominator: bigint,
): bigint {
    if (amount < 0n || numerator < 0n || denominator <= 0n) {
        throw new RangeError(
            'A ratio takes amounts of 0 or more, and a denominator above 0.',
        );
    }

    if (numerator === 0n) {
        return 0n;
    }

    const whole = amount / denominator;
    const rest = amount % denominator;

    if (rest > (INT_MAX / 2n - denominator) / numerator) {
        return INT_MAX;
    }

    const part = (2n * rest * numerator + denominator) / (2n * denominator);

    return whole > (INT_MAX - part) / numerator
        ? INT_MAX
        : whole * numerator + part;
}

/** A whole number of paise as a bigint, refusing a fraction. */
export function big(paise: number): bigint {
    if (!Number.isSafeInteger(paise)) {
        throw new RangeError(`Not a whole number of paise: [${paise}].`);
    }

    return BigInt(paise);
}

/** A bigint back as a number, refusing one beyond 2^53. */
export function small(value: bigint): number {
    if (
        value > BigInt(Number.MAX_SAFE_INTEGER) ||
        value < BigInt(Number.MIN_SAFE_INTEGER)
    ) {
        throw new RangeError('An amount too large to hold exactly.');
    }

    return Number(value);
}

/** `list[index]`, which the caller knows is there. */
export function at<T>(list: readonly T[], index: number): T {
    const value = list[index];

    if (value === undefined) {
        throw new RangeError(`Nothing at ${index}.`);
    }

    return value;
}
