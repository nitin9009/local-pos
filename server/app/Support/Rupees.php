<?php

declare(strict_types=1);

namespace App\Support;

/**
 * Rupees and paise as typed ("₹1,23,456.50", "49.5", "12") into integer
 * paise (CLAUDE.md: money is integer paise). String arithmetic only, never
 * a float.
 */
final class Rupees
{
    /** Up to ₹999,99,99,999.99. */
    private const INTEGER_DIGITS = 11;

    public static function toPaise(string $input): ?int
    {
        $text = str_replace(['₹', ',', ' '], '', trim($input));

        if (preg_match('/^(\d+)(?:\.(\d{1,2}))?$/', $text, $parts) !== 1) {
            return null;
        }

        $rupees = ltrim($parts[1], '0');

        if (strlen($rupees) > self::INTEGER_DIGITS) {
            return null;
        }

        return (int) ($rupees === '' ? '0' : $rupees) * 100 + (int) str_pad($parts[2] ?? '', 2, '0');
    }

    /**
     * 123450 → "1234.50", 1200 → "12": for a form field.
     */
    public static function fromPaise(int $paise): string
    {
        $rupees = intdiv($paise, 100);
        $rest = $paise % 100;

        return $rest === 0 ? (string) $rupees : $rupees.'.'.str_pad((string) $rest, 2, '0', STR_PAD_LEFT);
    }
}
