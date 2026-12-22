<?php

declare(strict_types=1);

namespace App\Stock;

use App\Support\Ratio;

/**
 * What a stock move's line is worth (ADR 0032), from what the branch has of
 * the variant. Pure: no queries.
 *
 *  - With stock on hand (quantity and value both above zero), the weighted
 *    average: value on hand × quantity moved ÷ quantity on hand, rounded
 *    half up, once. A move out that takes the whole quantity on hand takes
 *    the whole value on hand, so no paise are left behind; anything beyond
 *    it goes at the same average.
 *  - Stock coming in while the branch is below zero fills that hole (ADR
 *    0040 §5). Its incoming value is the saved cost, or a typed value, for
 *    the whole line. For the quantity that fills the hole, the difference
 *    between that incoming cost and the cost already taken out for it is a
 *    correction to Cost of goods sold (correction()), and the move is worth
 *    the incoming value less the correction: the hole at its own average,
 *    the rest at the incoming cost. Filling the hole exactly takes the
 *    hole's whole value, so stock back at zero is worth zero. With no
 *    incoming value, a move that only fills the hole goes at the hole's
 *    own average, and nothing is corrected.
 *  - Otherwise the variant's saved cost per base unit, or failing that a
 *    typed value for the whole line.
 *  - Otherwise nothing: the caller asks for a typed rate (a sale goes out
 *    at nil instead, flagged, ADR 0040 §4).
 *
 * Fixed when posted: a later move never revalues an earlier one.
 */
final class AdjustmentValue
{
    /**
     * Where a value came from, as the audit entry records it.
     */
    public const AVERAGE = 'average';

    public const SAVED = 'saved';

    public const TYPED = 'typed';

    /** Part filled the hole below zero at its average, the rest at the saved cost. */
    public const AVERAGE_AND_SAVED = 'average_and_saved';

    /** Part filled the hole below zero at its average, the rest at the typed rate. */
    public const AVERAGE_AND_TYPED = 'average_and_typed';

    /**
     * @param  int  $onHandMilli  quantity on hand, in thousandths of the base unit
     * @param  int  $onHandPaise  value on hand
     * @param  int  $milli  quantity moved, above zero, in thousandths
     * @param  int|null  $typedPaise  what a typed rate makes the whole line worth, if one was typed
     * @return array{0: int, 1: string}|null the value in paise (0 or more) and where it came from; null when a typed rate is needed and there is none
     */
    public static function of(bool $out, int $onHandMilli, int $onHandPaise, int $milli, ?int $costPaise, ?int $typedPaise = null): ?array
    {
        if ($onHandMilli > 0 && $onHandPaise > 0) {
            if (! $out || $milli < $onHandMilli) {
                return [Ratio::halfUp($onHandPaise, $milli, $onHandMilli), self::AVERAGE];
            }

            return [self::sum($onHandPaise, Ratio::halfUp($onHandPaise, $milli - $onHandMilli, $onHandMilli)), self::AVERAGE];
        }

        if (! $out && $onHandMilli < 0) {
            $filled = min($milli, -$onHandMilli);
            $incoming = self::incoming($milli, $costPaise, $typedPaise);

            if ($incoming === null) {
                return $filled === $milli ? [self::expensed($onHandMilli, $onHandPaise, $filled), self::AVERAGE] : null;
            }

            $value = $incoming - self::holeCorrection($onHandMilli, $onHandPaise, $milli, $incoming);
            $source = match (true) {
                $filled === $milli => self::AVERAGE,
                $costPaise !== null && $costPaise > 0 => self::AVERAGE_AND_SAVED,
                default => self::AVERAGE_AND_TYPED,
            };

            return [$value, $source];
        }

        $incoming = self::incoming($milli, $costPaise, $typedPaise);

        if ($incoming === null) {
            return null;
        }

        return [$incoming, $costPaise !== null && $costPaise > 0 ? self::SAVED : self::TYPED];
    }

    /**
     * What a move in that fills a hole below zero corrects in Cost of goods
     * sold (ADR 0040 §5), with the same inputs as of(): positive when what
     * was taken out cost less than the stock coming in, negative when more.
     * Nil for a move out, with no hole, or with no incoming value.
     */
    public static function correction(bool $out, int $onHandMilli, int $onHandPaise, int $milli, ?int $costPaise, ?int $typedPaise = null): int
    {
        if ($out || $onHandMilli >= 0) {
            return 0;
        }

        $incoming = self::incoming($milli, $costPaise, $typedPaise);

        return $incoming === null ? 0 : self::holeCorrection($onHandMilli, $onHandPaise, $milli, $incoming);
    }

    /**
     * The correction when $milli worth $incomingPaise comes in while the
     * branch is $onHandMilli below zero, worth $onHandPaise: for the
     * quantity that fills the hole, its share of the incoming value less
     * the cost already taken out for it. Nil when nothing is below zero.
     * The move is then worth $incomingPaise less this, never below nil.
     */
    public static function holeCorrection(int $onHandMilli, int $onHandPaise, int $milli, int $incomingPaise): int
    {
        if ($onHandMilli >= 0 || $milli <= 0) {
            return 0;
        }

        $filled = min($milli, -$onHandMilli);

        return Ratio::halfUp($incomingPaise, $filled, $milli) - self::expensed($onHandMilli, $onHandPaise, $filled);
    }

    /**
     * Whether a typed rate would be used for any of the line: neither the
     * stock on hand nor the saved cost values all of it.
     */
    public static function needsRate(bool $out, int $onHandMilli, int $onHandPaise, int $milli, ?int $costPaise): bool
    {
        return self::of($out, $onHandMilli, $onHandPaise, $milli, $costPaise) === null;
    }

    /**
     * Whether a typed rate may be given for the line: where one is needed,
     * and where stock coming in fills a hole with no saved cost, so the
     * rate can correct the cost of what was sold. A rate typed anywhere
     * else is refused.
     */
    public static function acceptsRate(bool $out, int $onHandMilli, int $onHandPaise, int $milli, ?int $costPaise): bool
    {
        return self::needsRate($out, $onHandMilli, $onHandPaise, $milli, $costPaise)
            || (! $out && $onHandMilli < 0 && ($costPaise === null || $costPaise <= 0));
    }

    /** The saved cost for the whole line, else the typed value, else none. */
    private static function incoming(int $milli, ?int $costPaise, ?int $typedPaise): ?int
    {
        if ($costPaise !== null && $costPaise > 0) {
            return Ratio::halfUp($costPaise, $milli, 1000);
        }

        return $typedPaise !== null && $typedPaise > 0 ? $typedPaise : null;
    }

    /**
     * The cost already taken out for $filled of a hole: its share of the
     * value below zero, all of it when the hole is filled exactly, nil when
     * the value isn't below zero.
     */
    private static function expensed(int $onHandMilli, int $onHandPaise, int $filled): int
    {
        if ($onHandPaise >= 0) {
            return 0;
        }

        return $filled === -$onHandMilli ? -$onHandPaise : Ratio::halfUp(-$onHandPaise, $filled, -$onHandMilli);
    }

    /** Never more than an int holds: the caller refuses anything that large. */
    private static function sum(int $a, int $b): int
    {
        return $b > PHP_INT_MAX - $a ? PHP_INT_MAX : $a + $b;
    }
}
