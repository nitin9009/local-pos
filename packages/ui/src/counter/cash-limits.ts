/**
 * Income-tax limits on cash at the counter (ADR 0042 amendment, S5-2). The
 * server holds the same figures: App\Sales\CashReceiptLimit and
 * App\Shifts\CounterShifts::CASH_EXPENSE_WARNING_PAISE.
 */

/**
 * Income-tax Act 1961 s.269ST: never ₹2,00,000 or more in cash from one
 * person for one bill. Refused.
 */
export const CASH_RECEIPT_LIMIT_PAISE = 20_000_000;

/**
 * Income-tax Act 1961 s.40A(3): a business expense paid in cash above
 * ₹10,000 to one person in a day isn't allowed for income tax. Warned
 * about, and confirmed with a tick; never refused.
 */
export const CASH_EXPENSE_WARNING_PAISE = 1_000_000;

/**
 * Income-tax Act 1961 s.269SS: a loan of ₹20,000 or more isn't to be taken
 * in cash. A director's cash in is a loan (S7b-3b): warned about, and
 * confirmed with a tick; never refused. The server holds the same figure:
 * App\Shifts\OwnerCash::LOAN_CASH_LIMIT_PAISE.
 */
export const LOAN_CASH_LIMIT_PAISE = 2_000_000;
