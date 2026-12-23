<?php

declare(strict_types=1);

namespace App\Sales;

use App\Support\Decimal;
use App\Support\Ratio;
use InvalidArgumentException;
use LogicException;

/**
 * A credit note's figures (ADR 0041 §2), on plain values with no queries:
 * the counters run the same rules, and a rule changes only with its cases
 * in tests/Fixtures/credit-note-tax.json.
 *
 *  - Each amount of a line is shared by running total. Of a line sold as
 *    Q, the first n back take round_half_up(amount × n ÷ Q); a return of q
 *    after r takes share(r + q) − share(r). So all of a line's returns add
 *    up to the line exactly, and the last unit takes the remainder.
 *  - Taxable value and each tax are shared on their own: a return is
 *    taxed as the sale was, never worked out again. Gross is the line
 *    discount's share, the bill discount's share and what is credited (the
 *    total when prices include tax, else the taxable value), so gross less
 *    discount is what comes back, and all returns add up to the line's.
 *  - On a note that reduces no GST (after the s.34(2) cutoff, or against a
 *    bill of supply), a line's tax share is credited as value with its
 *    taxable share, and each tax is nil.
 *  - The refund rounds by running total too, with the invoice's own rule:
 *    each note refunds the rounding of everything credited so far, less
 *    what earlier notes refunded. The note that completes the invoice
 *    refunds up to its total exactly, so a full return nets the sale to
 *    nil, round-off included. One note's round-off stays within ₹1.
 */
final class ReturnMath
{
    /** The most one note's round-off can be: two roundings of ₹0.50. */
    public const MAX_ROUND_OFF = 100;

    /**
     * @param  list<ReturnLineInput>  $lines
     * @param  string  $rounding  the invoice's: none, 0.50 or 1.00
     * @param  bool  $reducesGst  false after the s.34(2) cutoff, and against a bill of supply
     * @param  int  $creditedBeforePaise  what earlier notes credited before rounding: the sum of their lines' totals
     * @param  int  $refundedBeforePaise  what earlier notes refunded: the sum of their totals
     * @param  bool  $completesInvoice  whether every line of the invoice is back once this note is
     * @param  int  $invoiceTotalPaise  the invoice's total, rounded
     */
    public static function calculate(array $lines, string $rounding, bool $reducesGst, int $creditedBeforePaise, int $refundedBeforePaise, bool $completesInvoice, int $invoiceTotalPaise): ReturnTax
    {
        if ($lines === []) {
            throw new InvalidArgumentException('A credit note has at least one line.');
        }

        $taxed = [];

        foreach ($lines as $line) {
            $taxed[] = self::line($line, $reducesGst);
        }

        $sum = fn (string $field, ?string $kind = null): int => array_sum(array_map(
            fn (ReturnLineTax $line): int => $kind === null || $line->taxKind === $kind ? $line->{$field} : 0,
            $taxed,
        ));
        $unrounded = $sum('totalPaise');
        $through = $completesInvoice ? $invoiceTotalPaise : InvoiceMath::round($creditedBeforePaise + $unrounded, $rounding);
        $total = $through - $refundedBeforePaise;
        $roundOff = $total - $unrounded;

        if (abs($roundOff) > self::MAX_ROUND_OFF || $total < 0) {
            throw new LogicException('A credit note’s refund is its lines’ value, rounded by the invoice’s rule.');
        }

        return new ReturnTax(
            lines: $taxed,
            grossPaise: $sum('grossPaise'),
            discountPaise: $sum('lineDiscountPaise') + $sum('billDiscountPaise'),
            taxablePaise: $sum('taxablePaise', 'taxable'),
            exemptPaise: $sum('taxablePaise', 'exempt'),
            nilRatedPaise: $sum('taxablePaise', 'nil_rated'),
            nonGstPaise: $sum('taxablePaise', 'non_gst'),
            cgstPaise: $sum('cgstPaise'),
            sgstPaise: $sum('sgstPaise'),
            igstPaise: $sum('igstPaise'),
            cessPaise: $sum('cessPaise'),
            roundOffPaise: $roundOff,
            totalPaise: $total,
        );
    }

    /**
     * What a return of $nowMilli after $doneMilli of $soldMilli takes of
     * $amount: share(done + now) − share(done), each half up.
     */
    public static function share(int $amount, int $doneMilli, int $nowMilli, int $soldMilli): int
    {
        if ($amount < 0 || $doneMilli < 0 || $nowMilli <= 0 || $soldMilli <= 0 || $doneMilli + $nowMilli > $soldMilli) {
            throw new InvalidArgumentException('A return takes back more than nothing, and no more than is left.');
        }

        return Ratio::halfUp($amount, $doneMilli + $nowMilli, $soldMilli) - Ratio::halfUp($amount, $doneMilli, $soldMilli);
    }

    private static function line(ReturnLineInput $line, bool $reducesGst): ReturnLineTax
    {
        $sold = Decimal::scaled($line->soldQuantity, 3);
        $done = Decimal::scaled($line->returnedBefore, 3);
        $now = Decimal::scaled($line->quantity, 3);
        $share = fn (int $amount): int => self::share($amount, $done, $now, $sold);

        $lineDiscount = $share($line->lineDiscountPaise);
        $billDiscount = $share($line->billDiscountPaise);
        $taxable = $share($line->taxablePaise);
        $cgst = $share($line->cgstPaise);
        $sgst = $share($line->sgstPaise);
        $igst = $share($line->igstPaise);
        $cess = $share($line->cessPaise);

        $credited = $line->pricesIncludeTax ? $taxable + $cgst + $sgst + $igst + $cess : $taxable;

        if (! $reducesGst) {
            $taxable += $cgst + $sgst + $igst + $cess;
            $cgst = $sgst = $igst = $cess = 0;
        }

        return new ReturnLineTax(
            quantity: Decimal::trim($line->quantity),
            taxKind: $line->taxKind,
            grossPaise: $lineDiscount + $billDiscount + $credited,
            lineDiscountPaise: $lineDiscount,
            billDiscountPaise: $billDiscount,
            taxablePaise: $taxable,
            cgstPaise: $cgst,
            sgstPaise: $sgst,
            igstPaise: $igst,
            cessPaise: $cess,
            totalPaise: $taxable + $cgst + $sgst + $igst + $cess,
        );
    }
}
