import { roundTotal, type Rounding, type TaxKind } from './invoice-math';
import { big, halfUp, scaled, small, trimDecimal } from './numbers';

/**
 * A credit note's figures (ADR 0041 §2), as the server's
 * App\Sales\ReturnMath works them out, rule for rule. Pure: the cases are
 * server/tests/Fixtures/credit-note-tax.json, which both must pass.
 *
 *  - Each amount of a line is shared by running total. Of a line sold as
 *    Q, the first n back take round_half_up(amount × n ÷ Q); a return of q
 *    after r takes share(r + q) − share(r). So all of a line's returns add
 *    up to the line exactly, and the last unit takes the remainder.
 *  - Taxable value and each tax are shared on their own: a return is
 *    taxed as the sale was, never worked out again.
 *  - On a note that reduces no GST (after the s.34(2) cutoff, or against a
 *    bill of supply), a line's tax share is credited as value with its
 *    taxable share, and each tax is nil.
 *  - The refund rounds by running total too, with the invoice's own rule;
 *    the note that completes the invoice refunds up to its total exactly.
 */

/** The most one note's round-off can be: two roundings of ₹0.50. */
export const MAX_RETURN_ROUND_OFF = 100;

export type ReturnLineAmounts = {
    soldQuantity: string;
    returnedBefore: string;
    quantity: string;
    taxKind: TaxKind;
    pricesIncludeTax: boolean;
    grossPaise: number;
    lineDiscountPaise: number;
    billDiscountPaise: number;
    taxablePaise: number;
    cgstPaise: number;
    sgstPaise: number;
    igstPaise: number;
    cessPaise: number;
};

export type ReturnLineTax = {
    quantity: string;
    taxKind: TaxKind;
    grossPaise: number;
    lineDiscountPaise: number;
    billDiscountPaise: number;
    taxablePaise: number;
    cgstPaise: number;
    sgstPaise: number;
    igstPaise: number;
    cessPaise: number;
    totalPaise: number;
};

export type ReturnTax = {
    lines: ReturnLineTax[];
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
    roundOffPaise: number;
    totalPaise: number;
};

export type ReturnContext = {
    /** The invoice's rounding. */
    rounding: Rounding;
    /** False after the s.34(2) cutoff, and against a bill of supply. */
    reducesGst: boolean;
    /** What earlier notes credited before rounding: their lines' totals. */
    creditedBeforePaise: number;
    /** What earlier notes refunded: their totals. */
    refundedBeforePaise: number;
    /** Whether every line of the invoice is back once this note is. */
    completesInvoice: boolean;
    /** The invoice's total, rounded. */
    invoiceTotalPaise: number;
};

export function calculateReturn(
    lines: ReturnLineAmounts[],
    context: ReturnContext,
): ReturnTax {
    if (lines.length === 0) {
        throw new RangeError('A credit note has at least one line.');
    }

    const taxed = lines.map((line) => returnLine(line, context.reducesGst));
    const of = (
        field: keyof ReturnLineTax & `${string}Paise`,
        kind?: TaxKind,
    ): number =>
        taxed.reduce(
            (all, line) =>
                all +
                (kind === undefined || line.taxKind === kind ? line[field] : 0),
            0,
        );
    const unrounded = of('totalPaise');
    const through = context.completesInvoice
        ? context.invoiceTotalPaise
        : roundTotal(context.creditedBeforePaise + unrounded, context.rounding);
    const total = through - context.refundedBeforePaise;
    const roundOff = total - unrounded;

    if (Math.abs(roundOff) > MAX_RETURN_ROUND_OFF || total < 0) {
        throw new RangeError(
            "A credit note's refund is its lines' value, rounded by the invoice's rule.",
        );
    }

    return {
        lines: taxed,
        grossPaise: of('grossPaise'),
        discountPaise: of('lineDiscountPaise') + of('billDiscountPaise'),
        taxablePaise: of('taxablePaise', 'taxable'),
        exemptPaise: of('taxablePaise', 'exempt'),
        nilRatedPaise: of('taxablePaise', 'nil_rated'),
        nonGstPaise: of('taxablePaise', 'non_gst'),
        cgstPaise: of('cgstPaise'),
        sgstPaise: of('sgstPaise'),
        igstPaise: of('igstPaise'),
        cessPaise: of('cessPaise'),
        roundOffPaise: roundOff,
        totalPaise: total,
    };
}

/**
 * What a return of `nowMilli` after `doneMilli` of `soldMilli` takes of
 * `amount`: share(done + now) − share(done), each half up.
 */
export function returnShare(
    amount: number,
    doneMilli: number,
    nowMilli: number,
    soldMilli: number,
): number {
    return small(
        shareBig(big(amount), big(doneMilli), big(nowMilli), big(soldMilli)),
    );
}

function shareBig(
    amount: bigint,
    done: bigint,
    now: bigint,
    sold: bigint,
): bigint {
    if (
        amount < 0n ||
        done < 0n ||
        now <= 0n ||
        sold <= 0n ||
        done + now > sold
    ) {
        throw new RangeError(
            'A return takes back more than nothing, and no more than is left.',
        );
    }

    return halfUp(amount, done + now, sold) - halfUp(amount, done, sold);
}

function returnLine(
    line: ReturnLineAmounts,
    reducesGst: boolean,
): ReturnLineTax {
    const sold = scaled(line.soldQuantity, 3);
    const done = scaled(line.returnedBefore, 3);
    const now = scaled(line.quantity, 3);
    const share = (amount: number): bigint =>
        shareBig(big(amount), done, now, sold);

    const lineDiscount = share(line.lineDiscountPaise);
    const billDiscount = share(line.billDiscountPaise);
    let taxable = share(line.taxablePaise);
    let cgst = share(line.cgstPaise);
    let sgst = share(line.sgstPaise);
    let igst = share(line.igstPaise);
    let cess = share(line.cessPaise);

    const credited = line.pricesIncludeTax
        ? taxable + cgst + sgst + igst + cess
        : taxable;

    if (!reducesGst) {
        taxable += cgst + sgst + igst + cess;
        cgst = 0n;
        sgst = 0n;
        igst = 0n;
        cess = 0n;
    }

    return {
        quantity: trimDecimal(line.quantity),
        taxKind: line.taxKind,
        grossPaise: small(lineDiscount + billDiscount + credited),
        lineDiscountPaise: small(lineDiscount),
        billDiscountPaise: small(billDiscount),
        taxablePaise: small(taxable),
        cgstPaise: small(cgst),
        sgstPaise: small(sgst),
        igstPaise: small(igst),
        cessPaise: small(cess),
        totalPaise: small(taxable + cgst + sgst + igst + cess),
    };
}
