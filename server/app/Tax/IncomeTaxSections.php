<?php

declare(strict_types=1);

namespace App\Tax;

/**
 * Which Income-tax Act section a warning cites, by the transaction's day
 * in India (ADR 0044 amendment D1, S7b-3c; provisional until the CA
 * confirms). The Income-tax Act, 2025 took effect on 1 April 2026: income
 * from that day falls under it, and earlier years stay under the 1961 Act
 * (s.536). The day is a bill's or note's document date, or the day a cash
 * move was recorded, never the later day it posted.
 *
 * This is the only place a section number is written. A sentence takes it
 * through cite() as `:act`. The counter's copy is
 * packages/ui/src/calc/income-tax-sections.ts; both pass
 * tests/Fixtures/income-tax-sections.json.
 */
final class IncomeTaxSections
{
    /** The first day under the Income-tax Act, 2025. */
    public const ACT_2025_FROM = '2026-04-01';

    public const LOAN_TAKEN_IN_CASH = 'loan_taken_in_cash';

    public const CASH_RECEIVED = 'cash_received';

    public const LOAN_REPAID_IN_CASH = 'loan_repaid_in_cash';

    public const PENALTY_LOAN_TAKEN = 'penalty_loan_taken';

    public const PENALTY_CASH_RECEIVED = 'penalty_cash_received';

    public const PENALTY_LOAN_REPAID = 'penalty_loan_repaid';

    public const CASH_EXPENSE = 'cash_expense';

    public const DEEMED_DIVIDEND = 'deemed_dividend';

    /**
     * What => [its 1961 Act section, its 2025 Act section]. Null is a
     * number still to be confirmed by the CA (CA pack question 12): until
     * then a sentence names the Act without one.
     *
     * @var array<string, array{0: string, 1: string|null}>
     */
    public const SECTIONS = [
        // A loan or deposit of ₹20,000 or more taken in cash.
        self::LOAN_TAKEN_IN_CASH => ['269SS', '185'],
        // Cash of ₹2,00,000 or more received from one person.
        self::CASH_RECEIVED => ['269ST', '186'],
        // A loan or deposit of ₹20,000 or more repaid in cash.
        self::LOAN_REPAID_IN_CASH => ['269T', '188'],
        self::PENALTY_LOAN_TAKEN => ['271D', '450'],
        self::PENALTY_CASH_RECEIVED => ['271DA', '451'],
        self::PENALTY_LOAN_REPAID => ['271E', '453'],
        // A business expense paid in cash above ₹10,000 to one person in a day.
        self::CASH_EXPENSE => ['40A(3)', null],
        // A company's loan to a director treated as a dividend.
        self::DEEMED_DIVIDEND => ['2(22)(e)', null],
    ];

    /** The Act a transaction on $day (Y-m-d, in India) falls under: 1961 or 2025. */
    public static function act(string $day): int
    {
        return $day >= self::ACT_2025_FROM ? 2025 : 1961;
    }

    /** The section's number under that day's Act, or null while it is still to be confirmed. */
    public static function number(string $provision, string $day): ?string
    {
        $sections = self::SECTIONS[$provision] ?? throw new \InvalidArgumentException("Unknown provision {$provision}.");

        return self::act($day) === 2025 ? $sections[1] : $sections[0];
    }

    /**
     * The section as a sentence names it, in the reader's language:
     * "s.269SS of the Income-tax Act, 1961", "s.185 of the Income-tax Act,
     * 2025", or "the Income-tax Act, 2025" while its number is unconfirmed.
     */
    public static function cite(string $provision, string $day): string
    {
        $number = self::number($provision, $day);
        $year = (string) self::act($day);

        return $number === null
            ? (string) __('the Income-tax Act, :year', ['year' => $year])
            : (string) __('s.:number of the Income-tax Act, :year', ['number' => $number, 'year' => $year]);
    }
}
