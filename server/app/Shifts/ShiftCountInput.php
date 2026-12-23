<?php

declare(strict_types=1);

namespace App\Shifts;

use App\Support\FieldErrors;

/**
 * Cash counted in a drawer: one total, or notes by count and coins as one
 * amount, and what the card machine and the UPI app say, if typed.
 */
final readonly class ShiftCountInput
{
    /** Notes counted one by one (ADR 0042): ₹500 to ₹10; coins as one amount. */
    public const NOTES = [500, 200, 100, 50, 20, 10];

    /**
     * @param  array<int|string, int>|null  $denominations  500 => count, …, "coins" => paise
     */
    public function __construct(
        public int $cashPaise,
        public ?array $denominations = null,
        public ?int $upiPaise = null,
        public ?int $cardPaise = null,
    ) {}

    /**
     * The count from notes and coins: the cash is their sum.
     *
     * @param  array<int|string, mixed>  $notes  500 => count
     */
    public static function byDenomination(array $notes, int $coinsPaise, ?int $upiPaise = null, ?int $cardPaise = null): self
    {
        $denominations = [];
        $cash = 0;

        foreach (self::NOTES as $note) {
            $given = $notes[$note] ?? 0;
            $count = is_int($given) ? $given : -1;

            if ($count < 0 || $count > 100_000) {
                throw FieldErrors::of("notes.{$note}", (string) __('Type how many notes, 0 or more.'));
            }

            $denominations[$note] = $count;
            $cash += $count * $note * 100;
        }

        if ($coinsPaise < 0) {
            throw FieldErrors::of('coins_paise', (string) __('Type the coins as an amount, 0 or more.'));
        }

        $denominations['coins'] = $coinsPaise;

        return new self($cash + $coinsPaise, $denominations, $upiPaise, $cardPaise);
    }
}
