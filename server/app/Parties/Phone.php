<?php

declare(strict_types=1);

namespace App\Parties;

/**
 * Indian phone numbers, stored as E.164 (+91 and 10 digits) and compared
 * on that form (ADR 0029 §4). Mobiles and landlines with their STD code
 * both have 10 digits after +91.
 */
final class Phone
{
    /**
     * "98123 45621", "+91-98123-45621", "091 9812345621", "011 2345 6789"
     * → "+919812345621" or "+911123456789"; null if it isn't an Indian
     * number.
     */
    public static function normalise(string $input): ?string
    {
        $text = trim($input);

        if (preg_match('/^\+?[0-9 ().\-]+$/', $text) !== 1) {
            return null;
        }

        $plus = str_starts_with($text, '+');
        $digits = (string) preg_replace('/\D/', '', $text);

        $national = match (true) {
            $plus && str_starts_with($digits, '91') && strlen($digits) === 12 => substr($digits, 2),
            $plus => null,
            strlen($digits) === 10 => $digits,
            strlen($digits) === 11 && str_starts_with($digits, '0') => substr($digits, 1),
            strlen($digits) === 12 && str_starts_with($digits, '91') => substr($digits, 2),
            strlen($digits) === 13 && str_starts_with($digits, '091') => substr($digits, 3),
            default => null,
        };

        if ($national === null || preg_match('/^[1-9][0-9]{9}$/', $national) !== 1) {
            return null;
        }

        return '+91'.$national;
    }

    /**
     * "+919812345621" → "98xxxxxx21": for someone who may see a party but
     * not change it (ADR 0029 §5).
     */
    public static function mask(string $e164): string
    {
        $national = str_starts_with($e164, '+91') ? substr($e164, 3) : $e164;

        if (strlen($national) < 5) {
            return str_repeat('x', strlen($national));
        }

        return substr($national, 0, 2).str_repeat('x', strlen($national) - 4).substr($national, -2);
    }

    /** "+919812345621" → "98123 45621", for the form and the page. */
    public static function display(string $e164): string
    {
        $national = str_starts_with($e164, '+91') ? substr($e164, 3) : $e164;

        return strlen($national) === 10 ? substr($national, 0, 5).' '.substr($national, 5) : $national;
    }
}
