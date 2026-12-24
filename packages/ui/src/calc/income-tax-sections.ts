/**
 * Which Income-tax Act section a warning cites, by the transaction's day
 * in India (ADR 0044 amendment D1, S7b-3c; provisional until the CA
 * confirms): the Income-tax Act, 2025 from 1 April 2026, the 1961 Act
 * before. A copy of App\Tax\IncomeTaxSections; both pass
 * server/tests/Fixtures/income-tax-sections.json. No section number is
 * written anywhere else in packages/ui.
 */

/** The first day under the Income-tax Act, 2025. */
export const ACT_2025_FROM = '2026-04-01';

export type IncomeTaxProvision =
    | 'loan_taken_in_cash'
    | 'cash_received'
    | 'loan_repaid_in_cash'
    | 'penalty_loan_taken'
    | 'penalty_cash_received'
    | 'penalty_loan_repaid'
    | 'cash_expense'
    | 'deemed_dividend';

/**
 * What => [its 1961 Act section, its 2025 Act section]. Null is a number
 * still to be confirmed by the CA: a sentence names the Act without one.
 */
export const INCOME_TAX_SECTIONS: Record<
    IncomeTaxProvision,
    readonly [string, string | null]
> = {
    loan_taken_in_cash: ['269SS', '185'],
    cash_received: ['269ST', '186'],
    loan_repaid_in_cash: ['269T', '188'],
    penalty_loan_taken: ['271D', '450'],
    penalty_cash_received: ['271DA', '451'],
    penalty_loan_repaid: ['271E', '453'],
    cash_expense: ['40A(3)', null],
    deemed_dividend: ['2(22)(e)', null],
};

/** The Act a transaction on `day` (YYYY-MM-DD, in India) falls under. */
export function incomeTaxAct(day: string): 1961 | 2025 {
    return day >= ACT_2025_FROM ? 2025 : 1961;
}

/** The section's number under that day's Act, or null while it is still to be confirmed. */
export function incomeTaxSection(
    provision: IncomeTaxProvision,
    day: string,
): string | null {
    const [old, current] = INCOME_TAX_SECTIONS[provision];

    return incomeTaxAct(day) === 2025 ? current : old;
}
