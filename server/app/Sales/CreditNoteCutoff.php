<?php

declare(strict_types=1);

namespace App\Sales;

/**
 * The last day a credit note may reduce GST on an invoice (CGST s.34(2),
 * ADR 0031 amendment of 22 Dec 2026, ADR 0041 §4): 30 November after the
 * end of the invoice's financial year, or the day that year's annual
 * return was filed, if earlier. A note dated after it is a financial
 * credit note: "GST can't be reduced". Pure: dates in, a date out.
 */
final class CreditNoteCutoff
{
    /**
     * @param  string  $yearEndsOn  the invoice's financial year's last day, YYYY-MM-DD
     * @param  string|null  $annualReturnFiledOn  the day that year's annual return was filed, if it has been
     */
    public static function lastDay(string $yearEndsOn, ?string $annualReturnFiledOn): string
    {
        // A financial year ends on 31 March, so 30 November of the same calendar year.
        $november = substr($yearEndsOn, 0, 4).'-11-30';

        return $annualReturnFiledOn !== null && $annualReturnFiledOn < $november ? $annualReturnFiledOn : $november;
    }

    public static function reducesGst(string $noteDate, string $yearEndsOn, ?string $annualReturnFiledOn): bool
    {
        return $noteDate <= self::lastDay($yearEndsOn, $annualReturnFiledOn);
    }
}
