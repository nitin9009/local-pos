<?php

declare(strict_types=1);

namespace App\Shifts;

use App\Accounting\Ledgers;
use App\Models\Account;
use App\Models\Company;
use App\Models\VoucherFlag;
use App\Settings\Settings;
use App\Support\Rupees;
use App\Tax\IncomeTaxSections;

/**
 * Where the owner's cash out of or into a drawer posts (ADR 0044 amendment,
 * S7b-3b; provisional until the CA confirms). It depends on who owns the
 * company (`business.constitution`):
 *
 *  - a company (private, public or one person): a director's money taken
 *    out or put in is a director's loan, both ways to the Directors' loan
 *    account. Each is warned about, never refused (checks()):
 *     - a pay-in of ₹20,000 or more is a loan taken in cash;
 *     - a pay-out of ₹20,000 or more is a loan repaid in cash (its
 *       penalty equals the amount);
 *     - a pay-out that leaves the account in debit, as on the move's day
 *       for the whole company, is the company lending to its directors
 *       (Companies Act, 2013 s.185; a deemed dividend under income tax).
 *    The income tax sections they cite follow the move's day
 *    (IncomeTaxSections, ADR 0044 D1);
 *  - anyone else (a proprietor, partners, an HUF), or not recorded: the
 *    owner's drawings and capital, as before. Their own capital is not a
 *    loan.
 *
 * The stored reasons (owner_drawings, owner_capital) never change; only
 * the account and the words shown do.
 */
final readonly class OwnerCash
{
    public const SETTING = 'business.constitution';

    /** Constitutions whose owners are directors. */
    public const BY_DIRECTORS = ['private_company', 'one_person_company', 'public_company'];

    /** A loan of ₹20,000 or more is taken and repaid otherwise than in cash (IncomeTaxSections::LOAN_TAKEN_IN_CASH, LOAN_REPAID_IN_CASH). */
    public const LOAN_CASH_LIMIT_PAISE = 2_000_000;

    public function __construct(private Settings $settings, private Ledgers $ledgers) {}

    /** Whether the company's owners are directors, so their cash is a loan. */
    public function byDirectors(Company $company): bool
    {
        return in_array((string) $this->settings->get(self::SETTING, $company), self::BY_DIRECTORS, true);
    }

    /** The built-in account an owner's move posts to, by system key. */
    public function accountKey(Company $company, string $reason): string
    {
        if ($this->byDirectors($company)) {
            return 'directors_loan';
        }

        return $reason === ShiftCashReasons::OWNER_CAPITAL ? 'capital' : 'drawings';
    }

    /**
     * What a director's cash move warns about, as voucher flags with their
     * amounts and the sentences the web shows above its second tick. Empty
     * for anyone else's cash, and for a petty expense.
     *
     * @param  string  $day  the move's day in India
     * @return array<string, array{paise: int, warning: string}> flag => its amount and warning
     */
    public function checks(Company $company, string $reason, int $amountPaise, string $day): array
    {
        if (! in_array($reason, [ShiftCashReasons::OWNER_CAPITAL, ShiftCashReasons::OWNER_DRAWINGS], true) || ! $this->byDirectors($company)) {
            return [];
        }

        $checks = [];

        if ($reason === ShiftCashReasons::OWNER_CAPITAL) {
            if ($amountPaise >= self::LOAN_CASH_LIMIT_PAISE) {
                $checks[VoucherFlag::CASH_LOAN_LIMIT] = ['paise' => $amountPaise, 'warning' => (string) __('A loan of ₹20,000 or more isn’t to be taken in cash under :act: take it by bank transfer or cheque.', ['act' => IncomeTaxSections::cite(IncomeTaxSections::LOAN_TAKEN_IN_CASH, $day)])];
            }

            return $checks;
        }

        if ($amountPaise >= self::LOAN_CASH_LIMIT_PAISE) {
            $checks[VoucherFlag::CASH_REPAYMENT_LIMIT] = ['paise' => $amountPaise, 'warning' => (string) __('Repaying a loan or deposit of ₹20,000 or more in cash goes against :act. The penalty under :penalty equals the amount: repay it by bank transfer or cheque.', ['act' => IncomeTaxSections::cite(IncomeTaxSections::LOAN_REPAID_IN_CASH, $day), 'penalty' => IncomeTaxSections::cite(IncomeTaxSections::PENALTY_LOAN_REPAID, $day)])];
        }

        $debit = $amountPaise - $this->loanBalance($company, $day);

        if ($debit > 0) {
            $checks[VoucherFlag::DIRECTOR_LOAN_DEBIT] = ['paise' => $debit, 'warning' => (string) __('This leaves the Directors’ loan account in debit by ₹:amount, for the account as a whole (every director shares it): the company would be lending to its directors. Section 185 of the Companies Act, 2013 restricts loans to directors, and income tax can treat them as a deemed dividend (:act).', ['amount' => Rupees::shown($debit), 'act' => IncomeTaxSections::cite(IncomeTaxSections::DEEMED_DIVIDEND, $day)])];
        }

        return $checks;
    }

    /**
     * What the company owes its directors on the Directors' loan account
     * as on $day (in credit is above nil; in debit, below), however many
     * directors share it. One query.
     */
    public function loanBalance(Company $company, string $day): int
    {
        $account = Account::query()->where('company_id', $company->id)->where('system_key', 'directors_loan')->value('id');

        if (! is_string($account)) {
            return 0;
        }

        $totals = $this->ledgers->accountTotals($company, $account, $day, $day);

        return $totals['credits'] - $totals['debits'] - $totals['opening'];
    }

    /** What the reason is called for this company, in the reader's language. */
    public static function label(string $reason, bool $byDirectors): string
    {
        if (! $byDirectors) {
            return ShiftCashReasons::label($reason);
        }

        return match ($reason) {
            ShiftCashReasons::OWNER_DRAWINGS => (string) __('Director’s loan: cash out'),
            ShiftCashReasons::OWNER_CAPITAL => (string) __('Director’s loan: cash in'),
            default => ShiftCashReasons::label($reason),
        };
    }
}
