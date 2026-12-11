<?php

declare(strict_types=1);

namespace App\Support;

use InvalidArgumentException;

/**
 * Integer amounts multiplied by a ratio: a percentage, a pack factor, tax.
 * Integers only, never a float (CLAUDE.md).
 */
final class Ratio
{
    /**
     * $amount × $numerator ÷ $denominator, rounded half up, exactly: the
     * amount is split first, so nothing overflows on the way. A result too
     * large for an integer is PHP_INT_MAX, for the caller to cap.
     */
    public static function halfUp(int $amount, int $numerator, int $denominator): int
    {
        if ($amount < 0 || $numerator < 0 || $denominator <= 0) {
            throw new InvalidArgumentException('A ratio takes amounts of 0 or more, and a denominator above 0.');
        }

        if ($numerator === 0) {
            return 0;
        }

        $whole = intdiv($amount, $denominator);
        $rest = $amount % $denominator;

        if ($rest > intdiv(intdiv(PHP_INT_MAX, 2) - $denominator, $numerator)) {
            return PHP_INT_MAX;
        }

        $part = intdiv(2 * $rest * $numerator + $denominator, 2 * $denominator);

        return $whole > intdiv(PHP_INT_MAX - $part, $numerator) ? PHP_INT_MAX : $whole * $numerator + $part;
    }
}
