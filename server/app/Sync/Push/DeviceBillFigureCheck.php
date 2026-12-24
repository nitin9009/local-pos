<?php

declare(strict_types=1);

namespace App\Sync\Push;

use App\Support\Decimal;
use App\Support\Rupees;

/**
 * Whether a counter app's printed figures add up among themselves (ADR
 * 0044). Pure: no queries. A bill whose figures don't add up is held as
 * figures_inconsistent; an Admin may accept it, and it posts as printed
 * with the gap to Round-off, unless an amount itself is one the books
 * can't hold (blocking()).
 *
 * This is not the server's working of the bill (DeviceBillPoster does
 * that, and flags what differs): only the printed figures against each
 * other.
 */
final class DeviceBillFigureCheck
{
    /** The largest round-off each rounding step can make. */
    private const ROUND_OFF_LIMIT = ['none' => 0, '0.50' => 25, '1.00' => 50];

    /**
     * Every way the printed figures fail to add up; empty when they do.
     *
     * @return list<string> translated
     */
    public static function problems(DeviceBillData $bill): array
    {
        $problems = self::blocking($bill);
        $sum = 0;

        foreach ($bill->lines as $line) {
            $sum += $line->totalPaise;
            $discounted = $line->grossPaise - $line->lineDiscountPaise - $line->billDiscountPaise;

            if ($line->totalPaise !== $line->taxablePaise + $line->taxPaise()) {
                $problems[] = (string) __('Line :line: its total isn’t its taxable value and tax.', ['line' => $line->lineNo]);
            }

            if (($bill->pricesIncludeTax ? $line->totalPaise : $line->taxablePaise) !== $discounted) {
                $problems[] = (string) __('Line :line: its value after discounts isn’t its gross less its discounts.', ['line' => $line->lineNo]);
            }
        }

        if ($sum + $bill->roundOffPaise !== $bill->totalPaise) {
            $problems[] = (string) __('The lines and round-off come to ₹:sum, but the bill’s total is ₹:total.', [
                'sum' => Rupees::fromPaise($sum + $bill->roundOffPaise),
                'total' => Rupees::fromPaise($bill->totalPaise),
            ]);
        }

        if (abs($bill->roundOffPaise) > self::roundOffLimit($bill->rounding)) {
            $problems[] = (string) __('The round-off of ₹:amount is more than its rounding allows.', ['amount' => Rupees::fromPaise(abs($bill->roundOffPaise))]);
        }

        if ($bill->paidPaise() !== $bill->totalPaise) {
            $problems[] = (string) __('The payments come to ₹:paid, but the bill’s total is ₹:total.', [
                'paid' => Rupees::fromPaise($bill->paidPaise()),
                'total' => Rupees::fromPaise($bill->totalPaise),
            ]);
        }

        return $problems;
    }

    /** The largest round-off, in paise, a rounding step makes. */
    public static function roundOffLimit(string $rounding): int
    {
        return self::ROUND_OFF_LIMIT[$rounding] ?? 0;
    }

    /**
     * What stops even an accepted posting: a line whose tax the books can't
     * hold as printed (CGST and SGST unequal, both they and IGST, tax on a
     * line without GST or of the wrong kind for the place of supply), or
     * discounts above the line's value.
     *
     * @return list<string> translated
     */
    public static function blocking(DeviceBillData $bill): array
    {
        $problems = [];

        foreach ($bill->lines as $line) {
            $wrongLevy = $line->cgstPaise !== $line->sgstPaise
                || ($bill->interState ? $line->cgstPaise !== 0 : $line->igstPaise !== 0);

            if ($wrongLevy) {
                $problems[] = (string) __('Line :line: its tax isn’t split as the place of supply needs.', ['line' => $line->lineNo]);
            }

            if ($line->taxKind !== 'taxable' && ($line->taxPaise() !== 0 || ! Decimal::isZero($line->rate) || ! Decimal::isZero($line->cessRate))) {
                $problems[] = (string) __('Line :line: it carries tax, but its goods are without GST.', ['line' => $line->lineNo]);
            }

            if ($line->lineDiscountPaise + $line->billDiscountPaise > $line->grossPaise) {
                $problems[] = (string) __('Line :line: its discounts are more than its value.', ['line' => $line->lineNo]);
            }
        }

        return $problems;
    }
}
