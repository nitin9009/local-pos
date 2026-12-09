<?php

declare(strict_types=1);

namespace App\Tax;

use App\Models\TaxRate;
use App\Support\Decimal;

/**
 * The order tax rates are listed in: taxable first, then exempt, nil-rated
 * and non-GST (TaxRate::KINDS); within a kind by today's rate as a number
 * (0.25% before 3% before 18%), never as text; then by name. A rate with
 * no version in force today goes last in its kind.
 */
final class TaxRateOrder
{
    /**
     * @param  array{kind: string, rate: string|null, name: string}  $a
     * @param  array{kind: string, rate: string|null, name: string}  $b
     */
    public static function compare(array $a, array $b): int
    {
        $kinds = array_flip(TaxRate::KINDS);
        $byKind = ($kinds[$a['kind']] ?? PHP_INT_MAX) <=> ($kinds[$b['kind']] ?? PHP_INT_MAX);

        if ($byKind !== 0) {
            return $byKind;
        }

        if ($a['rate'] !== $b['rate']) {
            if ($a['rate'] === null || $b['rate'] === null) {
                return $a['rate'] === null ? 1 : -1;
            }

            $byRate = Decimal::compare($a['rate'], $b['rate']);

            if ($byRate !== 0) {
                return $byRate;
            }
        }

        return strnatcasecmp($a['name'], $b['name']);
    }
}
