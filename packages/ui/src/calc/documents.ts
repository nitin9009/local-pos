import type { DocumentKind } from '../counter/types';
import { TAX_KINDS, type TaxKind, type TaxTerms } from './invoice-math';

/**
 * Which document a sale is, when a credit note can reduce GST, and which
 * tax rate version is in force: the server's App\Sales\DocumentKind,
 * App\Sales\CreditNoteCutoff and the choice App\Tax\TaxRates::on makes in
 * SQL, as pure functions. Their cases are in server/tests/Fixtures.
 */

/**
 * By the lines' tax kinds (CGST Rules 46, 46A and 49), for a registered
 * supplier and a buyer who isn't registered: every line taxable is a tax
 * invoice; every line exempt, nil-rated or non-GST a bill of supply; both
 * an invoice-cum-bill of supply.
 */
export function documentKind(taxKinds: TaxKind[]): DocumentKind {
    if (taxKinds.length === 0) {
        throw new RangeError('A bill has at least one line.');
    }

    let taxed = false;
    let notTaxed = false;

    for (const kind of taxKinds) {
        if (!(TAX_KINDS as readonly string[]).includes(kind)) {
            throw new RangeError(`Unknown tax kind: ${kind}`);
        }

        if (kind === 'taxable') {
            taxed = true;
        } else {
            notTaxed = true;
        }
    }

    if (taxed && notTaxed) {
        return 'invoice_cum_bill_of_supply';
    }

    return taxed ? 'tax_invoice' : 'bill_of_supply';
}

/**
 * The last day a credit note may reduce GST on an invoice (CGST s.34(2)):
 * 30 November after the end of the invoice's financial year, or the day
 * that year's annual return was filed, if earlier. Dates are YYYY-MM-DD.
 */
export function creditNoteLastDay(
    yearEndsOn: string,
    annualReturnFiledOn: string | null,
): string {
    // A financial year ends on 31 March, so 30 November of that calendar year.
    const november = `${yearEndsOn.slice(0, 4)}-11-30`;

    return annualReturnFiledOn !== null && annualReturnFiledOn < november
        ? annualReturnFiledOn
        : november;
}

export function creditNoteReducesGst(
    noteDate: string,
    yearEndsOn: string,
    annualReturnFiledOn: string | null,
): boolean {
    return noteDate <= creditNoteLastDay(yearEndsOn, annualReturnFiledOn);
}

/** One version of a tax rate, from the day it takes effect. */
export type TaxRateVersion = TaxTerms & { effectiveFrom: string };

/**
 * The version in force on `date` (YYYY-MM-DD, a calendar date in India):
 * the latest that took effect on or before it, or null before the first
 * (billing refuses such a line).
 */
export function versionOn(
    versions: TaxRateVersion[],
    date: string,
): TaxRateVersion | null {
    let found: TaxRateVersion | null = null;

    for (const version of versions) {
        if (
            version.effectiveFrom <= date &&
            (found === null || version.effectiveFrom > found.effectiveFrom)
        ) {
            found = version;
        }
    }

    return found;
}
