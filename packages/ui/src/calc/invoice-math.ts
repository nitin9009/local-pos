import {
    at,
    big,
    halfUp,
    INT_MAX,
    scaled,
    small,
    trimDecimal,
} from './numbers';

/**
 * The tax and totals of a sales invoice (ADR 0036), as the server's
 * App\Sales\InvoiceMath works them out, rule for rule. Pure: plain values
 * in, paise out. server/tests/Fixtures/invoice-tax.json holds the cases
 * both must pass; a rule changes only with its cases there.
 *
 * Per line, in this order:
 *  1. gross = quantity × unit price, half up to the paisa;
 *  2. the line's discount: a percentage of gross (half up) or an amount;
 *  3. its share of the bill's discount (allocate());
 *  4. the rate: by the value of one piece after discount, before tax
 *     (pieceValue()); a price that includes tax is taken at the lower rate
 *     first, so the band above a slab takes the higher rate;
 *  5. tax, half up per component: CGST and SGST (half the rate each)
 *     within the state, IGST between states, and cess. A price that
 *     includes tax keeps its total: taxable value is what is left.
 *
 * The bill's total is then rounded half up to the setting's step, and the
 * difference is the round-off.
 */

/** Every tax rate kind; only `taxable` charges GST. */
export const TAX_KINDS = ['taxable', 'exempt', 'nil_rated', 'non_gst'] as const;

export type TaxKind = (typeof TAX_KINDS)[number];

/** billing.rounding: none, to 50 paise, or to the rupee. */
export type Rounding = 'none' | '0.50' | '1.00';

/**
 * What one tax rate version charges (TaxTerms): `rate` up to the slab's
 * threshold a piece, `rateAbove` beyond it, plus cess. Percent strings.
 */
export type TaxTerms = {
    rate: string;
    cessRate: string;
    slabThresholdPaise: number | null;
    rateAbove: string | null;
};

/** A line's or the bill's discount: basis points (500 is 5%) or paise. */
export type Discount = { basisPoints: number } | { paise: number };

export type InvoiceLineInput = {
    quantity: string;
    unitPricePaise: number;
    pricesIncludeTax: boolean;
    terms: TaxTerms;
    /** The pack's factor: "1" for one base unit. */
    factor?: string;
    discount?: Discount | null;
    taxKind?: TaxKind;
};

export type LineTax = {
    grossPaise: number;
    lineDiscountPaise: number;
    billDiscountPaise: number;
    taxablePaise: number;
    rate: string;
    cessRate: string;
    cgstPaise: number;
    sgstPaise: number;
    igstPaise: number;
    cessPaise: number;
    totalPaise: number;
    taxKind: TaxKind;
};

export type InvoiceTax = {
    lines: LineTax[];
    grossPaise: number;
    discountPaise: number;
    taxablePaise: number;
    exemptPaise: number;
    nilRatedPaise: number;
    nonGstPaise: number;
    cgstPaise: number;
    sgstPaise: number;
    igstPaise: number;
    cessPaise: number;
    beforeRoundingPaise: number;
    roundOffPaise: number;
    totalPaise: number;
};

/** 100% at the scale of a rate (four places). */
const WHOLE = 1_000_000n;

/** A tax rate version's terms, refusing a slab without both parts. */
export function taxTerms(
    rate: string,
    cessRate = '0',
    slabThresholdPaise: number | null = null,
    rateAbove: string | null = null,
): TaxTerms {
    if ((slabThresholdPaise === null) !== (rateAbove === null)) {
        throw new RangeError(
            'A slab has both a threshold and a rate above it.',
        );
    }

    return { rate, cessRate, slabThresholdPaise, rateAbove };
}

/**
 * The rate for one piece worth `piecePaise` after discount, before tax:
 * `rate` up to and including the threshold, `rateAbove` beyond it.
 * Trimmed: "5", "18", "0.25". As TaxTerms::rateFor.
 */
export function rateFor(terms: TaxTerms, piecePaise: number): string {
    if (piecePaise < 0) {
        throw new RangeError("A piece's value is never negative.");
    }

    if (
        terms.slabThresholdPaise !== null &&
        terms.rateAbove !== null &&
        piecePaise > terms.slabThresholdPaise
    ) {
        return trimDecimal(terms.rateAbove);
    }

    return trimDecimal(terms.rate);
}

/** A percentage discount, 0 to 100% in basis points. */
export function percentDiscount(basisPoints: number): Discount {
    if (
        !Number.isInteger(basisPoints) ||
        basisPoints < 0 ||
        basisPoints > 10_000
    ) {
        throw new RangeError('A percentage discount is 0 to 100%.');
    }

    return { basisPoints };
}

/** An amount off, in paise. */
export function amountDiscount(paise: number): Discount {
    if (!Number.isInteger(paise) || paise < 0) {
        throw new RangeError('A discount is never negative.');
    }

    return { paise };
}

/** The discount on `paise`, half up to the paisa for a percentage. */
export function discountOf(discount: Discount, paise: bigint): bigint {
    return 'basisPoints' in discount
        ? halfUp(paise, big(discount.basisPoints), 10_000n)
        : big(discount.paise);
}

export function calculateInvoice(
    lines: InvoiceLineInput[],
    interState: boolean,
    billDiscount: Discount | null,
    rounding: Rounding,
): InvoiceTax {
    if (lines.length === 0) {
        throw new RangeError('An invoice has at least one line.');
    }

    // One tax basis per invoice: the bill's discount is shared by the
    // lines' values, and a value with tax and one without don't compare.
    if (new Set(lines.map((line) => line.pricesIncludeTax)).size > 1) {
        throw new RangeError(
            "An invoice's prices all include tax, or none do.",
        );
    }

    const grosses: bigint[] = [];
    const lineDiscounts: bigint[] = [];
    const afterLine: bigint[] = [];

    for (const line of lines) {
        const gross = grossOf(line);
        const discount =
            line.discount === undefined || line.discount === null
                ? 0n
                : discountOf(line.discount, gross);

        if (discount > gross) {
            throw new RangeError("A line's discount is more than its value.");
        }

        grosses.push(gross);
        lineDiscounts.push(discount);
        afterLine.push(gross - discount);
    }

    const afterLines = sum(afterLine);
    const billTotal =
        billDiscount === null ? 0n : discountOf(billDiscount, afterLines);

    if (billTotal > afterLines) {
        throw new RangeError("The bill's discount is more than its value.");
    }

    const shares = allocateBig(billTotal, afterLine);
    const results = lines.map((line, index) =>
        lineTax(
            line,
            at(grosses, index),
            at(lineDiscounts, index),
            at(shares, index),
            interState,
        ),
    );
    const total = sum(results.map((tax) => big(tax.totalPaise)));
    const rounded = roundBig(total, rounding);
    const of = (field: keyof LineTax & `${string}Paise`): number =>
        results.reduce((all, tax) => all + tax[field], 0);
    const valueOf = (kind: TaxKind): number =>
        results.reduce(
            (all, tax) => all + (tax.taxKind === kind ? tax.taxablePaise : 0),
            0,
        );

    return {
        lines: results,
        grossPaise: of('grossPaise'),
        discountPaise: small(sum(lineDiscounts) + billTotal),
        taxablePaise: valueOf('taxable'),
        exemptPaise: valueOf('exempt'),
        nilRatedPaise: valueOf('nil_rated'),
        nonGstPaise: valueOf('non_gst'),
        cgstPaise: of('cgstPaise'),
        sgstPaise: of('sgstPaise'),
        igstPaise: of('igstPaise'),
        cessPaise: of('cessPaise'),
        beforeRoundingPaise: small(total),
        roundOffPaise: small(rounded - total),
        totalPaise: small(rounded),
    };
}

/**
 * `total` split over `weights` in proportion, exactly: each share is
 * rounded down, and the paise left over go one each to the largest
 * remainders, the earlier line first on a tie.
 */
export function allocate(total: number, weights: number[]): number[] {
    return allocateBig(big(total), weights.map(big)).map(small);
}

/**
 * The value of one piece: `paise` over the line's quantity, then over the
 * pack's factor, each half up to the paisa.
 */
export function pieceValue(
    paise: number,
    quantity: string,
    factor: string,
): number {
    return small(pieceValueBig(big(paise), quantity, factor));
}

/**
 * Half up to the step: "none", "0.50" or "1.00" (billing.rounding). A
 * credit note rounds by its invoice's rule with it.
 */
export function roundTotal(paise: number, rounding: Rounding): number {
    return small(roundBig(big(paise), rounding));
}

/**
 * A line's gross: its price × quantity, half up to the paisa, before any
 * discount. As InvoiceMath::gross.
 */
export function lineGross(line: InvoiceLineInput): number {
    return small(grossOf(line));
}

function grossOf(line: InvoiceLineInput): bigint {
    if (line.unitPricePaise < 0) {
        throw new RangeError('A price is never negative.');
    }

    return halfUp(big(line.unitPricePaise), milli(line.quantity), 1000n);
}

function lineTax(
    line: InvoiceLineInput,
    gross: bigint,
    lineDiscount: bigint,
    billShare: bigint,
    interState: boolean,
): LineTax {
    const net = gross - lineDiscount - billShare;
    const { terms } = line;
    const kind = line.taxKind ?? 'taxable';

    if (!(TAX_KINDS as readonly string[]).includes(kind)) {
        throw new RangeError(`Unknown tax kind [${kind}].`);
    }

    if (
        kind !== 'taxable' &&
        (scaled(terms.rate, 4) !== 0n ||
            scaled(terms.cessRate, 4) !== 0n ||
            (terms.rateAbove !== null && scaled(terms.rateAbove, 4) !== 0n))
    ) {
        throw new RangeError('A line without GST has no rate.');
    }

    const cess = scaled(terms.cessRate, 4);
    const beforeTax = line.pricesIncludeTax
        ? halfUp(net, WHOLE, WHOLE + scaled(terms.rate, 4) + cess)
        : net;
    const applied = rateFor(
        terms,
        small(pieceValueBig(beforeTax, line.quantity, line.factor ?? '1')),
    );
    const rate = scaled(applied, 4);
    const base = line.pricesIncludeTax ? WHOLE + rate + cess : WHOLE;
    const cessPaise = halfUp(net, cess, base);
    let cgst = 0n;
    let sgst = 0n;
    let igst = 0n;

    if (interState) {
        igst = halfUp(net, rate, base);
    } else {
        cgst = halfUp(net, rate, 2n * base);
        sgst = cgst;
    }

    const taxable = line.pricesIncludeTax
        ? net - cgst - sgst - igst - cessPaise
        : net;

    return {
        grossPaise: small(gross),
        lineDiscountPaise: small(lineDiscount),
        billDiscountPaise: small(billShare),
        taxablePaise: small(taxable),
        rate: applied,
        cessRate: trimDecimal(terms.cessRate),
        cgstPaise: small(cgst),
        sgstPaise: small(sgst),
        igstPaise: small(igst),
        cessPaise: small(cessPaise),
        totalPaise: small(taxable + cgst + sgst + igst + cessPaise),
        taxKind: kind,
    };
}

function allocateBig(total: bigint, weights: bigint[]): bigint[] {
    const all = sum(weights);

    if (total === 0n || all === 0n) {
        return weights.map(() => 0n);
    }

    const shares: bigint[] = [];
    const remainders: bigint[] = [];

    for (const weight of weights) {
        const rest = weight % all;

        // Where the server's 64-bit arithmetic would overflow, it refuses.
        if (rest > 0n && total > INT_MAX / rest) {
            throw new RangeError('A discount too large to share out.');
        }

        shares.push((weight / all) * total + (rest * total) / all);
        remainders.push((rest * total) % all);
    }

    const left = Number(total - sum(shares));
    const order = weights
        .map((_, index) => index)
        .sort((a, b) => {
            const [ra, rb] = [at(remainders, a), at(remainders, b)];

            return ra === rb ? a - b : rb > ra ? 1 : -1;
        });

    for (const index of order.slice(0, left)) {
        shares[index] = at(shares, index) + 1n;
    }

    return shares;
}

function pieceValueBig(
    paise: bigint,
    quantity: string,
    factor: string,
): bigint {
    return halfUp(halfUp(paise, 1000n, milli(quantity)), 1000n, milli(factor));
}

function roundBig(paise: bigint, rounding: Rounding): bigint {
    const steps: Record<string, bigint> = {
        none: 1n,
        '0.50': 50n,
        '1.00': 100n,
    };
    const step = steps[rounding];

    if (step === undefined) {
        throw new RangeError(`Unknown rounding [${rounding}].`);
    }

    return halfUp(paise, 1n, step) * step;
}

/** A quantity or factor above 0, in thousandths. */
function milli(value: string): bigint {
    const thousandths = scaled(value, 3);

    if (thousandths <= 0n) {
        throw new RangeError(`A quantity or factor is above 0: [${value}].`);
    }

    return thousandths;
}

function sum(values: bigint[]): bigint {
    return values.reduce((all, value) => all + value, 0n);
}
