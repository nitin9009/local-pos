<?php

declare(strict_types=1);

namespace App\Support;

use InvalidArgumentException;

/**
 * Non-negative decimals as strings, for PostgreSQL numeric columns: rates,
 * factors, quantities. Never floats (CLAUDE.md). Canonical form has no
 * leading zeros and no trailing fractional zeros: "18", "0.25", "1000".
 */
final class Decimal
{
    /**
     * The canonical form of $input, or null if it isn't a plain
     * non-negative decimal with at most $integerDigits before the point
     * and $scale after it (trailing zeros don't count).
     */
    public static function parse(string $input, int $integerDigits, int $scale): ?string
    {
        $input = trim($input);

        if (preg_match('/^(\d+)(?:\.(\d+))?$/', $input, $parts) !== 1) {
            return null;
        }

        $integer = ltrim($parts[1], '0');
        $fraction = rtrim($parts[2] ?? '', '0');
        $integer = $integer === '' ? '0' : $integer;

        if (strlen($integer) > $integerDigits || strlen($fraction) > $scale) {
            return null;
        }

        return $fraction === '' ? $integer : $integer.'.'.$fraction;
    }

    /**
     * A value read from a numeric column ("18.0000"), in canonical form.
     */
    public static function trim(string $stored): string
    {
        return self::parse($stored, PHP_INT_MAX, PHP_INT_MAX) ?? $stored;
    }

    /**
     * -1, 0 or 1, like the spaceship operator, for canonical values.
     */
    public static function compare(string $a, string $b): int
    {
        [$ai, $af] = array_pad(explode('.', self::trim($a), 2), 2, '');
        [$bi, $bf] = array_pad(explode('.', self::trim($b), 2), 2, '');

        if (strlen($ai) !== strlen($bi)) {
            return strlen($ai) <=> strlen($bi);
        }

        $width = max(strlen($af), strlen($bf));

        return strcmp($ai.str_pad($af, $width, '0'), $bi.str_pad($bf, $width, '0')) <=> 0;
    }

    public static function isZero(string $value): bool
    {
        return self::trim($value) === '0';
    }

    /**
     * A decimal as a whole number of its last place: "0.5" at 3 places is
     * 500. For integer arithmetic; it refuses to lose digits.
     */
    public static function scaled(string $value, int $places): int
    {
        $canonical = self::parse($value, 18 - $places, $places)
            ?? throw new InvalidArgumentException("Not a decimal with up to {$places} places: [{$value}].");
        [$integer, $fraction] = array_pad(explode('.', $canonical, 2), 2, '');

        return (int) ($integer.str_pad($fraction, $places, '0'));
    }
}
