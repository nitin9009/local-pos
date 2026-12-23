<?php

declare(strict_types=1);

namespace App\Sales;

/**
 * How many digits of HSN code a bill's lines need (Notification 78/2020 –
 * Central Tax, ADR 0035 §11 and §13), from the aggregate turnover in the
 * latest declaration before the bill's financial year:
 *
 *  - above ₹5 crore: 6 digits on every line, to registered buyers or not;
 *  - up to ₹5 crore, or with no declaration: 4 digits on a bill to a
 *    GST-registered buyer, none required otherwise.
 *
 * Pure: the counters run the same rule.
 */
final class HsnRule
{
    /** ₹5 crore, in paise. */
    public const TURNOVER_PAISE = 5_000_000_000;

    /** The digits each line needs; 0 when none are required. */
    public static function digits(bool $registeredBuyer, ?int $turnoverPaise): int
    {
        if ($turnoverPaise !== null && $turnoverPaise > self::TURNOVER_PAISE) {
            return 6;
        }

        return $registeredBuyer ? 4 : 0;
    }

    /** Whether an item's HSN or SAC code has the digits needed. */
    public static function enough(?string $code, int $digits): bool
    {
        return $digits === 0 || ($code !== null && preg_match('/^[0-9]{'.$digits.',8}$/', $code) === 1);
    }
}
