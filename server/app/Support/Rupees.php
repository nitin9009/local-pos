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
     * 12345650 → "1,23,456.50", 5000000 → "50,000": Indian grouping, for a
     * sentence or a narration (the "₹" is the sentence's).
     */
    public static function shown(int $paise): string
    {
        $sign = $paise < 0 ? '−' : '';
        $plain = self::fromPaise(abs($paise));
        $dot = strpos($plain, '.');
        $rupees = $dot === false ? $plain : substr($plain, 0, $dot);
        $rest = $dot === false ? '' : substr($plain, $dot);

        if (strlen($rupees) > 3) {
            $head = substr($rupees, 0, -3);
            $rupees = ltrim((string) preg_replace('/(\d)(?=(\d{2})+$)/', '$1,', $head), ',').','.substr($rupees, -3);
        }

        return $sign.$rupees.$rest;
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
