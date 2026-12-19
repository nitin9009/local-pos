<?php

declare(strict_types=1);

namespace App\Stock;

use App\Support\Ratio;

/**
 * What a stock adjustment's line is worth (ADR 0032), from what the branch
 * has of the variant on the posting date. Pure: no queries.
 *
 *  - With stock on hand (quantity and value both above zero), the weighted
 *    average: value on hand × quantity moved ÷ quantity on hand, rounded
 *    half up, once. A move out that takes the whole quantity on hand takes
 *    the whole value on hand, so no paise are left behind; anything beyond
 *    it goes at the same average.
 *  - Stock coming in while the branch is below zero (quantity and value
 *    both below zero) first fills that hole at the hole's own average, and
 *    filling it exactly takes the hole's whole value, so stock back at zero
 *    is worth zero whatever the saved cost is now. Only the rest goes by
 *    the rule below.
 *  - Otherwise the variant's saved cost per base unit, or failing that a
 *    typed value (for the whole line; only the part beyond any hole is
 *    taken from it, pro rata).
 *  - Otherwise nothing: the caller asks for a typed rate.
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

        $filled = 0;
        $hole = 0;

        if (! $out && $onHandMilli < 0 && $onHandPaise < 0) {
            $filled = min($milli, -$onHandMilli);
            $hole = $filled === -$onHandMilli ? -$onHandPaise : Ratio::halfUp(-$onHandPaise, $filled, -$onHandMilli);

            if ($filled === $milli) {
                return [$hole, self::AVERAGE];
            }
        }

        $rest = $milli - $filled;

        if ($costPaise !== null && $costPaise > 0) {
            return [self::sum($hole, Ratio::halfUp($costPaise, $rest, 1000)), $filled > 0 ? self::AVERAGE_AND_SAVED : self::SAVED];
        }

        if ($typedPaise !== null && $typedPaise > 0) {
            return [self::sum($hole, Ratio::halfUp($typedPaise, $rest, $milli)), $filled > 0 ? self::AVERAGE_AND_TYPED : self::TYPED];
        }

        return null;
    }

    /**
     * Whether a typed rate would be used for any of the line: neither the
     * stock on hand nor the saved cost values all of it. A rate typed where
     * it wouldn't be used is refused.
     */
    public static function needsRate(bool $out, int $onHandMilli, int $onHandPaise, int $milli, ?int $costPaise): bool
    {
        return self::of($out, $onHandMilli, $onHandPaise, $milli, $costPaise) === null;
    }

    /** Never more than an int holds: the caller refuses anything that large. */
    private static function sum(int $a, int $b): int
    {
        return $b > PHP_INT_MAX - $a ? PHP_INT_MAX : $a + $b;
    }
}
