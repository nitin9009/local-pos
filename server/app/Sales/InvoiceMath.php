<?php

declare(strict_types=1);

namespace App\Sales;

use App\Support\Decimal;
use App\Support\Ratio;
use InvalidArgumentException;

/**
 * The tax and totals of a sales invoice (ADR 0036). Pure: plain values in,
 * paise out, never a query and never a float. The counter's TypeScript
 * calculator runs the same rules, and tests/Fixtures/invoice-tax.json holds
 * the cases both must pass.
 *
 * Per line, in this order:
 *  1. gross = quantity × unit price, half up to the paisa;
 *  2. the line's discount: a percentage of gross (half up) or an amount;
 *  3. its share of the bill's discount (allocate());
 *  4. the rate: by the value of one piece after discount, before tax
 *     (pieceValue()); a price that includes tax is taken at the lower rate
 *     first, so the band above a slab takes the higher rate;
 *  5. tax, half up per component: CGST and SGST (half the rate each)
 *     within the state, IGST between states, and cess. A price that
 *     includes tax keeps its total: taxable value is what is left.
 *
 * The bill's total is then rounded half up to the setting's step, and the
 * difference is the round-off. Every line has the same tax basis: prices
 * that include tax, or prices before tax.
 *
 * A line without GST (exempt, nil-rated or non-GST) takes no tax, and its
 * rate must be 0. The bill's taxable value counts taxable lines only; the
 * others' values are totalled by kind (ADR 0035 §10).
 */
final class InvoiceMath
{
    /** 100% at the scale of a rate (four places). */
    private const WHOLE = 1_000_000;

    /** The kind of tax rate that charges GST; the others never do. */
    private const TAXABLE = 'taxable';

    /** Every tax rate kind (TaxRate::KINDS). */
    private const TAX_KINDS = ['taxable', 'exempt', 'nil_rated', 'non_gst'];

    /**
     * @param  list<InvoiceLineInput>  $lines
     */
    public static function calculate(array $lines, bool $interState, ?Discount $billDiscount, string $rounding): InvoiceTax
    {
        if ($lines === []) {
            throw new InvalidArgumentException('An invoice has at least one line.');
        }

        // One tax basis per invoice: the bill's discount is shared by the
        // lines' values, and a value with tax and one without don't compare.
        if (count(array_unique(array_map(fn (InvoiceLineInput $line): bool => $line->pricesIncludeTax, $lines))) > 1) {
            throw new InvalidArgumentException('An invoice\'s prices all include tax, or none do.');
        }

        $grosses = [];
        $afterLine = [];
        $lineDiscounts = [];

        foreach ($lines as $line) {
            $gross = self::gross($line);
            $grosses[] = $gross;
            $discount = $line->discount?->of($gross) ?? 0;

            if ($discount > $gross) {
                throw new InvalidArgumentException('A line\'s discount is more than its value.');
            }

            $lineDiscounts[] = $discount;
            $afterLine[] = $gross - $discount;
        }

        $billTotal = $billDiscount?->of(array_sum($afterLine)) ?? 0;

        if ($billTotal > array_sum($afterLine)) {
            throw new InvalidArgumentException('The bill\'s discount is more than its value.');
        }

        $shares = self::allocate($billTotal, $afterLine);
        $results = [];

        foreach ($lines as $index => $line) {
            $results[] = self::line($line, $grosses[$index], $lineDiscounts[$index], $shares[$index], $interState);
        }

        $total = array_sum(array_map(fn (LineTax $tax): int => $tax->totalPaise, $results));
        $rounded = self::round($total, $rounding);
        $valueOf = fn (string $kind): int => array_sum(array_map(
            fn (LineTax $tax): int => $tax->taxKind === $kind ? $tax->taxablePaise : 0,
            $results,
        ));

        return new InvoiceTax(
            lines: $results,
            grossPaise: array_sum(array_map(fn (LineTax $tax): int => $tax->grossPaise, $results)),
            discountPaise: array_sum($lineDiscounts) + $billTotal,
            taxablePaise: $valueOf(self::TAXABLE),
            exemptPaise: $valueOf('exempt'),
            nilRatedPaise: $valueOf('nil_rated'),
            nonGstPaise: $valueOf('non_gst'),
            cgstPaise: array_sum(array_map(fn (LineTax $tax): int => $tax->cgstPaise, $results)),
            sgstPaise: array_sum(array_map(fn (LineTax $tax): int => $tax->sgstPaise, $results)),
            igstPaise: array_sum(array_map(fn (LineTax $tax): int => $tax->igstPaise, $results)),
            cessPaise: array_sum(array_map(fn (LineTax $tax): int => $tax->cessPaise, $results)),
            beforeRoundingPaise: $total,
            roundOffPaise: $rounded - $total,
            totalPaise: $rounded,
        );
    }

    /**
     * $total split over $weights in proportion, exactly: each share is
     * rounded down, and the paise left over go one each to the largest
     * remainders, the earlier line first on a tie.
     *
     * @param  list<int>  $weights
     * @return list<int>
     */
    public static function allocate(int $total, array $weights): array
    {
        $sum = array_sum($weights);

        if ($total === 0 || $sum === 0) {
            return array_fill(0, count($weights), 0);
        }

        $shares = [];
        $remainders = [];

        foreach ($weights as $index => $weight) {
            // $weight × $total ÷ $sum, split so nothing overflows on the way.
            $rest = $weight % $sum;

            if ($rest > 0 && $total > intdiv(PHP_INT_MAX, $rest)) {
                throw new InvalidArgumentException('A discount too large to share out.');
            }

            $shares[$index] = intdiv($weight, $sum) * $total + intdiv($rest * $total, $sum);
            $remainders[$index] = ($rest * $total) % $sum;
        }

        $left = $total - array_sum($shares);
        $order = array_keys($remainders);
        usort($order, fn (int $a, int $b): int => [$remainders[$b], $a] <=> [$remainders[$a], $b]);

        foreach (array_slice($order, 0, $left) as $index) {
            $shares[$index]++;
        }

        return array_values($shares);
    }

    /**
     * The value of one piece: $paise over the line's quantity, then over
     * the pack's factor, each half up to the paisa.
     */
    public static function pieceValue(int $paise, string $quantity, string $factor): int
    {
        return Ratio::halfUp(Ratio::halfUp($paise, 1000, self::milli($quantity)), 1000, self::milli($factor));
    }

    /** A line's quantity × its unit price, half up to the paisa. */
    public static function gross(InvoiceLineInput $line): int
    {
        if ($line->unitPricePaise < 0) {
            throw new InvalidArgumentException('A price is never negative.');
        }

        return Ratio::halfUp($line->unitPricePaise, self::milli($line->quantity), 1000);
    }

    private static function line(InvoiceLineInput $line, int $gross, int $lineDiscount, int $billShare, bool $interState): LineTax
    {
        $net = $gross - $lineDiscount - $billShare;
        $terms = $line->terms;

        if (! in_array($line->taxKind, self::TAX_KINDS, true)) {
            throw new InvalidArgumentException("Unknown tax kind [{$line->taxKind}].");
        }

        if ($line->taxKind !== self::TAXABLE && (Decimal::scaled($terms->rate, 4) !== 0 || Decimal::scaled($terms->cessRate, 4) !== 0
            || ($terms->rateAbove !== null && Decimal::scaled($terms->rateAbove, 4) !== 0))) {
            throw new InvalidArgumentException('A line without GST has no rate.');
        }
        $cess = Decimal::scaled($terms->cessRate, 4);

        $beforeTax = $line->pricesIncludeTax
            ? Ratio::halfUp($net, self::WHOLE, self::WHOLE + Decimal::scaled($terms->rate, 4) + $cess)
            : $net;
        $applied = $terms->rateFor(self::pieceValue($beforeTax, $line->quantity, $line->factor));
        $rate = Decimal::scaled($applied, 4);

        $base = $line->pricesIncludeTax ? self::WHOLE + $rate + $cess : self::WHOLE;
        $cessPaise = Ratio::halfUp($net, $cess, $base);

        if ($interState) {
            $cgst = 0;
            $sgst = 0;
            $igst = Ratio::halfUp($net, $rate, $base);
        } else {
            $cgst = Ratio::halfUp($net, $rate, 2 * $base);
            $sgst = $cgst;
            $igst = 0;
        }

        $taxable = $line->pricesIncludeTax ? $net - $cgst - $sgst - $igst - $cessPaise : $net;

        return new LineTax(
            grossPaise: $gross,
            lineDiscountPaise: $lineDiscount,
            billDiscountPaise: $billShare,
            taxablePaise: $taxable,
            rate: $applied,
            cessRate: Decimal::trim($terms->cessRate),
            cgstPaise: $cgst,
            sgstPaise: $sgst,
            igstPaise: $igst,
            cessPaise: $cessPaise,
            totalPaise: $taxable + $cgst + $sgst + $igst + $cessPaise,
            taxKind: $line->taxKind,
        );
    }

    /**
     * Half up to the step: "none", "0.50" or "1.00" (billing.rounding).
     * A credit note rounds by its invoice's rule with it (ReturnMath).
     */
    public static function round(int $paise, string $rounding): int
    {
        $step = match ($rounding) {
            'none' => 1,
            '0.50' => 50,
            '1.00' => 100,
            default => throw new InvalidArgumentException("Unknown rounding [{$rounding}]."),
        };

        return Ratio::halfUp($paise, 1, $step) * $step;
    }

    /** A quantity or factor above 0, in thousandths. */
    private static function milli(string $value): int
    {
        $milli = Decimal::scaled($value, 3);

        if ($milli <= 0) {
            throw new InvalidArgumentException("A quantity or factor is above 0: [{$value}].");
        }

        return $milli;
    }
}
