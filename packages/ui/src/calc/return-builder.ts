import { creditNoteReducesGst } from './documents';
import type { Rounding, TaxKind } from './invoice-math';
import { parseDecimal, scaled, small, trimDecimal } from './numbers';
import { calculateReturn, type ReturnTax } from './return-math';

/**
 * A credit note against a bill, worked out on the counter app (A7-1a,
 * ADR 0047 §18) as App\Sales\SalesReturns works it out: the same refusals
 * by key, in the same order, and the figures from calculateReturn. Pure:
 * the cases are server/tests/Fixtures/return-builder.json, which both
 * must pass.
 *
 *  - The note is dated on or after its bill.
 *  - Each line asked for is a line of the bill, once, with more than nil
 *    and no more than is left of it.
 *  - It reduces GST only up to the s.34(2) cutoff, and never against a
 *    bill of supply.
 *  - Its refund is within the cashier's return limit.
 *  - Its refunds add up to it exactly, in up to 20 parts, credit only to
 *    a bill's customer, and no mode beyond what the bill took in it less
 *    earlier refunds, unless the cashier may approve beyond.
 *
 * The bill comes as GET /api/v1/counter/return-bill shapes it
 * (App\Counter\DeviceReturnBills), or as the counter app builds the same
 * shape from a bill it saved itself.
 */

/** A return split more ways than this is refused, as a bill is. */
export const MAX_REFUNDS = 20;

/** The modes a bill is paid and refunded in (SalesInvoicePayment::MODES). */
export const REFUND_MODES = ['cash', 'upi', 'card', 'credit'] as const;

export type ReturnBillDataLine = {
    line_no: number;
    tax_kind: TaxKind;
    prices_include_tax: boolean;
    /** What was sold, in the line's unit. */
    sold: string;
    /** What earlier notes took back of it. */
    returned: string;
    gross_paise: number;
    line_discount_paise: number;
    bill_discount_paise: number;
    taxable_paise: number;
    cgst_paise: number;
    sgst_paise: number;
    igst_paise: number;
    cess_paise: number;
};

export type ReturnBillData = {
    date: string;
    document_kind: string;
    rounding: Rounding;
    total_paise: number;
    year: { ends_on: string; annual_return_filed_on: string | null };
    lines: ReturnBillDataLine[];
    earlier: { credited_paise: number; refunded_paise: number };
    /** What each mode may still refund. */
    refundable: Record<string, number>;
};

export type ReturnAsk = { lineNo: number; quantity: string };

export type ReturnLimitsData = {
    maxReturnPaise: number;
    mayExceedModeCaps: boolean;
};

export type ReturnRefusalKey =
    | 'choose_date'
    | 'date_before_bill'
    | 'choose_lines'
    | 'choose_line_once'
    | 'enter_quantity'
    | 'all_back'
    | 'more_than_left'
    | 'earlier_over_share'
    | 'over_limit';

/** Under `document_date`, `lines`, or `lines.{i}.quantity` / `.invoice_line_id`. */
export type ReturnRefusal = { field: string; key: ReturnRefusalKey };

export type BuiltReturnLine = { lineNo: number; quantity: string };

export type BuiltReturn =
    | {
          ok: true;
          gstReduced: boolean;
          afterCutoff: boolean;
          /** The lines asked for, in the order asked, as tax.lines. */
          lines: BuiltReturnLine[];
          tax: ReturnTax;
      }
    | { ok: false; refusals: ReturnRefusal[] };

export type RefundPart = { mode: string; amountPaise: number };

export type RefundProblemKey =
    | 'too_many_parts'
    | 'bad_refund'
    | 'credit_without_customer'
    | 'refunds_dont_match'
    | 'over_mode_cap';

export type RefundProblem = { key: RefundProblemKey; mode: string | null };

/** Whether `date` is a calendar day, as YYYY-MM-DD. */
function isDay(date: string): boolean {
    if (!/^\d{4}-\d{2}-\d{2}$/.test(date)) {
        return false;
    }

    const parsed = new Date(`${date}T00:00:00Z`);

    return (
        !Number.isNaN(parsed.getTime()) &&
        parsed.toISOString().slice(0, 10) === date
    );
}

/** A quantity in thousandths of its unit, as Quantity::toMilli. */
function milliOf(value: string): number {
    return small(scaled(trimDecimal(value), 3));
}

/** Thousandths as a quantity, as Quantity::fromMilli. */
function fromMilli(milli: number): string {
    const whole = Math.trunc(milli / 1000);
    const fraction = String(Math.abs(milli % 1000))
        .padStart(3, '0')
        .replace(/0+$/, '');

    return fraction === '' ? String(whole) : `${String(whole)}.${fraction}`;
}

/**
 * What is wrong with asking for `milli` of a line with `leftMilli` left,
 * if anything (SalesReturns::quantityProblem).
 */
export function quantityProblem(
    milli: number,
    leftMilli: number,
): 'enter_quantity' | 'all_back' | 'more_than_left' | null {
    if (milli <= 0) {
        return 'enter_quantity';
    }

    if (leftMilli <= 0) {
        return 'all_back';
    }

    return milli > leftMilli ? 'more_than_left' : null;
}

/** Whether a note on `kind`'s bill dated `date` reduces GST, and whether it is after the cutoff. */
export function returnGst(
    kind: string,
    date: string,
    yearEndsOn: string,
    annualReturnFiledOn: string | null,
): [boolean, boolean] {
    if (kind === 'bill_of_supply') {
        return [false, false];
    }

    const reduces = creditNoteReducesGst(date, yearEndsOn, annualReturnFiledOn);

    return [reduces, !reduces];
}

export function buildReturn(
    bill: ReturnBillData,
    asked: ReturnAsk[],
    date: string,
    limits: ReturnLimitsData,
): BuiltReturn {
    const day = date.trim();

    if (!isDay(day)) {
        return refused('document_date', 'choose_date');
    }

    if (day < bill.date) {
        return refused('document_date', 'date_before_bill');
    }

    if (asked.length === 0 || asked.length > 1000) {
        return refused('lines', 'choose_lines');
    }

    const byNo = new Map(bill.lines.map((line) => [line.line_no, line]));
    const seen = new Set<number>();
    const refusals: ReturnRefusal[] = [];
    const chosen: { line: ReturnBillDataLine; milli: number }[] = [];

    asked.forEach((wanted, i) => {
        const line = byNo.get(wanted.lineNo);

        if (line === undefined || seen.has(line.line_no)) {
            refusals.push({
                field: `lines.${String(i)}.invoice_line_id`,
                key: 'choose_line_once',
            });

            return;
        }

        seen.add(line.line_no);
        const quantity = parseDecimal(wanted.quantity.trim(), 12, 3);
        const milli = quantity === null ? 0 : milliOf(quantity);
        const left = milliOf(line.sold) - milliOf(line.returned);
        const problem = quantityProblem(milli, left);

        if (problem === null) {
            chosen.push({ line, milli });
        } else {
            refusals.push({
                field: `lines.${String(i)}.quantity`,
                key: problem,
            });
        }
    });

    if (refusals.length > 0) {
        return { ok: false, refusals };
    }

    const [gstReduced, afterCutoff] = returnGst(
        bill.document_kind,
        day,
        bill.year.ends_on,
        bill.year.annual_return_filed_on,
    );
    const completes = bill.lines.every((line) => {
        const now = chosen.find((c) => c.line.line_no === line.line_no);

        return milliOf(line.returned) + (now?.milli ?? 0) >= milliOf(line.sold);
    });
    let tax: ReturnTax;

    try {
        tax = calculateReturn(
            chosen.map(({ line, milli }) => ({
                soldQuantity: trimDecimal(line.sold),
                returnedBefore: fromMilli(milliOf(line.returned)),
                quantity: fromMilli(milli),
                taxKind: line.tax_kind,
                pricesIncludeTax: line.prices_include_tax,
                grossPaise: line.gross_paise,
                lineDiscountPaise: line.line_discount_paise,
                billDiscountPaise: line.bill_discount_paise,
                taxablePaise: line.taxable_paise,
                cgstPaise: line.cgst_paise,
                sgstPaise: line.sgst_paise,
                igstPaise: line.igst_paise,
                cessPaise: line.cess_paise,
            })),
            {
                rounding: bill.rounding,
                reducesGst: gstReduced,
                creditedBeforePaise: bill.earlier.credited_paise,
                refundedBeforePaise: bill.earlier.refunded_paise,
                completesInvoice: completes,
                invoiceTotalPaise: bill.total_paise,
            },
        );
    } catch {
        // Earlier notes (a counter app's, posted as printed) refunded more
        // than their share: what is left can't be worked out by the rule.
        return refused('lines', 'earlier_over_share');
    }

    if (tax.totalPaise > limits.maxReturnPaise) {
        return refused('lines', 'over_limit');
    }

    return {
        ok: true,
        gstReduced,
        afterCutoff,
        lines: chosen.map(({ line, milli }) => ({
            lineNo: line.line_no,
            quantity: fromMilli(milli),
        })),
        tax,
    };
}

/**
 * What is wrong with `refunds` for a note of `totalPaise`, if anything,
 * and the mode it names (SalesReturns::refundProblem).
 */
export function refundProblem(
    refunds: RefundPart[],
    totalPaise: number,
    refundable: Record<string, number>,
    hasCustomer: boolean,
    limits: ReturnLimitsData,
    exchange = false,
): RefundProblem | null {
    if (refunds.length > MAX_REFUNDS) {
        return { key: 'too_many_parts', mode: null };
    }

    const by = new Map<string, number>();
    let paid = 0;

    for (const refund of refunds) {
        const allowed =
            (REFUND_MODES as readonly string[]).includes(refund.mode) ||
            (exchange && refund.mode === 'exchange');

        if (
            !allowed ||
            !Number.isSafeInteger(refund.amountPaise) ||
            refund.amountPaise <= 0
        ) {
            return { key: 'bad_refund', mode: null };
        }

        if (refund.mode === 'credit' && !hasCustomer) {
            return { key: 'credit_without_customer', mode: null };
        }

        by.set(refund.mode, (by.get(refund.mode) ?? 0) + refund.amountPaise);
        paid += refund.amountPaise;
    }

    if (paid !== totalPaise) {
        return { key: 'refunds_dont_match', mode: null };
    }

    if (limits.mayExceedModeCaps) {
        return null;
    }

    for (const [mode, amount] of by) {
        if (mode !== 'exchange' && amount > (refundable[mode] ?? 0)) {
            return { key: 'over_mode_cap', mode };
        }
    }

    return null;
}

function refused(field: string, key: ReturnRefusalKey): BuiltReturn {
    return { ok: false, refusals: [{ field, key }] };
}
