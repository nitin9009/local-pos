/**
 * Income-tax limits on cash at the counter (ADR 0042 amendment, S5-2). The
 * server holds the same figures: App\Sales\CashReceiptLimit and
 * App\Shifts\CounterShifts::CASH_EXPENSE_WARNING_PAISE. The sections they
 * cite follow the transaction's day (calc/income-tax-sections.ts, ADR 0044
 * amendment D1).
 */
import { incomeTaxAct, incomeTaxSection } from '../calc/income-tax-sections';
import type { IncomeTaxProvision } from '../calc/income-tax-sections';
import type { TextReplacements } from '../text';

/**
 * Never ₹2,00,000 or more in cash from one person for one bill
 * (`cash_received`). Refused.
 */
export const CASH_RECEIPT_LIMIT_PAISE = 20_000_000;

/**
 * A business expense paid in cash above ₹10,000 to one person in a day
 * isn't allowed for income tax (`cash_expense`). Warned about, and
 * confirmed with a tick; never refused.
 */
export const CASH_EXPENSE_WARNING_PAISE = 1_000_000;

/**
 * A loan of ₹20,000 or more isn't to be taken in cash
 * (`loan_taken_in_cash`). A director's cash in is a loan (S7b-3b): warned
 * about, and confirmed with a tick; never refused. The server holds the
 * same figure: App\Shifts\OwnerCash::LOAN_CASH_LIMIT_PAISE.
 */
export const LOAN_CASH_LIMIT_PAISE = 2_000_000;

/**
 * The section as a sentence names it, in the reader's language, like
 * App\Tax\IncomeTaxSections::cite(): "s.269SS of the Income-tax Act,
 * 1961", "s.185 of the Income-tax Act, 2025", or "the Income-tax Act,
 * 2025" while its number is unconfirmed.
 */
export function citeIncomeTax(
    provision: IncomeTaxProvision,
    day: string,
    t: (text: string, replacements?: TextReplacements) => string,
): string {
    const number = incomeTaxSection(provision, day);
    const year = String(incomeTaxAct(day));

    return number === null
        ? t('the Income-tax Act, :year', { year })
        : t('s.:number of the Income-tax Act, :year', { number, year });
}

/** The calendar day in India (YYYY-MM-DD) of a moment, like App\Tax\TaxRates::day(). */
export function indiaDay(at: string | Date): string {
    const parts = new Intl.DateTimeFormat('en-GB', {
        timeZone: 'Asia/Kolkata',
        year: 'numeric',
        month: '2-digit',
        day: '2-digit',
    }).formatToParts(new Date(at));
    const part = (type: string) =>
        parts.find((each) => each.type === type)?.value ?? '';

    return `${part('year')}-${part('month')}-${part('day')}`;
}

/** Today in India, for a page the server sent no day with. */
export function indiaToday(): string {
    return indiaDay(new Date());
}
