<?php

declare(strict_types=1);

namespace App\Shifts;

use App\Models\Company;
use App\Settings\Settings;

/**
 * Where the owner's cash out of or into a drawer posts (ADR 0044 amendment,
 * S7b-3b; provisional until the CA confirms). It depends on who owns the
 * company (`business.constitution`):
 *
 *  - a company (private, public or one person): a director's money taken
 *    out or put in is a director's loan, both ways to the Directors' loan
 *    account. A pay-in of ₹20,000 or more in cash is then a loan taken in
 *    cash (Income-tax Act s.269SS): warned about, never refused;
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

    /** s.269SS: a loan of ₹20,000 or more is taken otherwise than in cash. */
    public const LOAN_CASH_LIMIT_PAISE = 2_000_000;

    public function __construct(private Settings $settings) {}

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

    /** Whether $reason of $amountPaise is a loan taken in cash at or above the s.269SS limit. */
    public function isCashLoan(Company $company, string $reason, int $amountPaise): bool
    {
        return $reason === ShiftCashReasons::OWNER_CAPITAL
            && $amountPaise >= self::LOAN_CASH_LIMIT_PAISE
            && $this->byDirectors($company);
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
