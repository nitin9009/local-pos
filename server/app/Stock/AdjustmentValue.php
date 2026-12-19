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
 *  - Otherwise the variant's saved cost per base unit.
 *  - Otherwise nothing: the caller asks for a typed rate.
 *
 * Fixed when posted: a later move never revalues an earlier one.
 */
final class AdjustmentValue
{
    /**
     * @param  int  $onHandMilli  quantity on hand, in thousandths of the base unit
     * @param  int  $onHandPaise  value on hand
     * @param  int  $milli  quantity moved, above zero, in thousandths
     * @return array{0: int, 1: 'average'|'saved'}|null the value in paise (0 or more) and where it came from
     */
    public static function of(bool $out, int $onHandMilli, int $onHandPaise, int $milli, ?int $costPaise): ?array
    {
        if ($onHandMilli > 0 && $onHandPaise > 0) {
            if (! $out || $milli < $onHandMilli) {
                return [Ratio::halfUp($onHandPaise, $milli, $onHandMilli), 'average'];
            }

            $beyond = Ratio::halfUp($onHandPaise, $milli - $onHandMilli, $onHandMilli);

            return [$beyond > PHP_INT_MAX - $onHandPaise ? PHP_INT_MAX : $onHandPaise + $beyond, 'average'];
        }

        if ($costPaise !== null && $costPaise > 0) {
            return [Ratio::halfUp($costPaise, $milli, 1000), 'saved'];
        }

        return null;
    }
}
