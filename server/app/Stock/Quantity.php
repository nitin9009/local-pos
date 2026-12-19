<?php

declare(strict_types=1);

namespace App\Stock;

use App\Masters\DefaultMasters;
use InvalidArgumentException;

/**
 * Stock quantities as whole thousandths (ADR 0032 §1: numeric(15,3) in the
 * base unit), so running balances add up exactly with integers. Signed:
 * below zero is stock out, or stock below zero.
 */
final class Quantity
{
    /** "-12.500", "12.5" or "3" (as PostgreSQL or a sum returns it) → thousandths. */
    public static function toMilli(string $value): int
    {
        if (preg_match('/^(-?)(\d{1,15})(?:\.(\d{1,3})\d*)?$/', trim($value), $match) !== 1) {
            throw new InvalidArgumentException("Not a stock quantity: [{$value}].");
        }

        $milli = (int) $match[2] * 1000 + (int) str_pad($match[3] ?? '', 3, '0');

        return $match[1] === '-' ? -$milli : $milli;
    }

    /**
     * Thousandths shown with their unit, for a reader: "12.5 kg", "−2 kg"
     * (a minus sign, not a hyphen), and the singular for exactly one,
     * "1 pc", where the unit has one (DefaultMasters::shownPerSymbol).
     */
    public static function shown(int $milli, ?string $unitKey, string $symbol): string
    {
        $unit = abs($milli) === 1000
            ? DefaultMasters::shownPerSymbol($unitKey, $symbol)
            : DefaultMasters::shownSymbol($unitKey, $symbol);

        return ($milli < 0 ? '−' : '').self::fromMilli(abs($milli)).' '.$unit;
    }

    /** Thousandths → "12.5", "-3" or "0". */
    public static function fromMilli(int $milli): string
    {
        $sign = $milli < 0 ? '-' : '';
        $milli = abs($milli);
        $fraction = rtrim(str_pad((string) ($milli % 1000), 3, '0', STR_PAD_LEFT), '0');

        return $sign.intdiv($milli, 1000).($fraction === '' ? '' : '.'.$fraction);
    }
}
