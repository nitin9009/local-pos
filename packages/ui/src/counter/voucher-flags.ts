import type { TextReplacements } from '../text';
import { citeIncomeTax } from './cash-limits';

type Translate = (text: string, replacements?: TextReplacements) => string;

/**
 * What a voucher flag (`voucher_flags`, App\Models\VoucherFlag) says, in
 * the reader's language: on the X and Z reports and the voucher page.
 * An Income-tax Act section is cited by the transaction's day in India
 * (ADR 0044 D1): the move's day, or the voucher's document date.
 */
export function voucherFlagLabel(
    flag: string,
    day: string,
    t: Translate,
): string {
    switch (flag) {
        case 'without_right':
            return t('Recorded without the right to');
        case 'cash_loan_limit':
            return t('Cash loan of ₹20,000 or more (:act)', {
                act: citeIncomeTax('loan_taken_in_cash', day, t),
            });
        case 'cash_repayment_limit':
            return t('Loan of ₹20,000 or more repaid in cash (:act)', {
                act: citeIncomeTax('loan_repaid_in_cash', day, t),
            });
        case 'director_loan_debit':
            return t(
                'Director’s loan account left in debit (s.185 of the Companies Act, 2013; deemed dividend: :act)',
                { act: citeIncomeTax('deemed_dividend', day, t) },
            );
        case 'account_not_chosen':
            return t('Not one of the petty expense accounts');
        case 'cash_receipt_limit':
            return t('Cash of ₹2,00,000 or more (:act)', {
                act: citeIncomeTax('cash_received', day, t),
            });
        case 'figures_differ':
            return t('Figures differ from the server’s');
        case 'gst_not_reduced':
            return t('Doesn’t reduce GST');
        case 'itc_reversal_pending':
            return t('Waiting for the buyer’s ITC reversal');
        case 'over_credit_limit':
            return t('Over the credit limit');
        case 'sold_without_cost':
            return t('Sold at ₹0 cost');
        case 'cost_corrected':
            return t(
                'Cost of goods sold corrected for stock that was below zero',
            );
        default:
            return flag;
    }
}
