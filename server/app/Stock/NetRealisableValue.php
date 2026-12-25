<?php

declare(strict_types=1);

namespace App\Stock;

use App\Sales\TaxTerms;
use App\Support\Decimal;
use App\Support\Ratio;
use InvalidArgumentException;

/**
 * The arithmetic of a write-down to net realisable value (ADR 0032
 * amendment of 25 Dec 2026, #121; provisional until the CA confirms).
 * Pure: no queries, so every figure on the page and in the books comes
 * from the same rules.
 *
 * - NRV offered per base unit: the variant's sale price without GST, less
 *   a selling cost typed as an amount per unit or a share of that price,
 *   never below nil. GST is taken out as InvoiceMath does: at the base
 *   rate to find the piece's value, then at the rate for that value
 *   (a slab). GST collected isn't the shop's, so it isn't realised.
 * - Written down on the day: the stock's value that day less NRV × the
 *   quantity held that day, half up to the paisa.
 * - A backdated run: units held on the day that have left by the time it
 *   is posted went out at the old cost. Their share of the write-down,
 *   pro rata by quantity, comes back to Stock against Cost of goods sold,
 *   dated the day it is posted.
 */
final class NetRealisableValue
{
    /** 100%, in ten-thousandths of a percent, as InvoiceMath counts rates. */
    private const WHOLE = 1_000_000;

    /** The largest share of the price a selling cost may be: less than all of it. */
    public const MAX_PERCENT = '99.99';

    /**
     * A base unit's sale price without GST, in paise.
     *
     * @param  TaxTerms|null  $terms  the item's tax terms on the day; null for a supply without GST
     */
    public static function priceWithoutTax(int $pricePaise, bool $includesTax, ?TaxTerms $terms): int
    {
        if ($pricePaise < 0) {
            throw new InvalidArgumentException('A price is never negative.');
        }

        if (! $includesTax || $terms === null) {
            return $pricePaise;
        }

        $cess = Decimal::scaled($terms->cessRate, 4);
        $beforeTax = Ratio::halfUp($pricePaise, self::WHOLE, self::WHOLE + Decimal::scaled($terms->rate, 4) + $cess);
        $rate = Decimal::scaled($terms->rateFor($beforeTax), 4);

        return Ratio::halfUp($pricePaise, self::WHOLE, self::WHOLE + $rate + $cess);
    }

    /**
     * The selling cost per base unit: an amount, or a share of the price
     * without GST ("2.5" for 2.5%), half up to the paisa.
     */
    public static function sellingCost(int $priceWithoutTaxPaise, ?int $amountPaise, ?string $percent): int
    {
        if ($amountPaise !== null) {
            return max($amountPaise, 0);
        }

        return $percent === null ? 0 : Ratio::halfUp($priceWithoutTaxPaise, Decimal::scaled($percent, 2), 10_000);
    }

    /** NRV per base unit: the price without GST less the selling cost, never below nil. */
    public static function offered(int $priceWithoutTaxPaise, int $sellingCostPaise): int
    {
        return max($priceWithoutTaxPaise - $sellingCostPaise, 0);
    }

    /**
     * What NRV × the quantity is worth, half up to the paisa.
     *
     * @param  int  $milli  the quantity, in thousandths of the base unit
     */
    public static function worth(int $nrvPaise, int $milli): int
    {
        return Ratio::halfUp($nrvPaise, $milli, 1000);
    }

    /**
     * Written down on the day: the stock's value that day less what it is
     * worth at NRV. Nil or less means NRV isn't below cost.
     */
    public static function writeDown(int $valuePaise, int $milli, int $nrvPaise): int
    {
        return $valuePaise - self::worth($nrvPaise, $milli);
    }

    /**
     * The moves out among $outflows (each [posting date, quantity out,
     * quantity on hand before it], in thousandths, in posting order) dated
     * after $after and on or before $through, as [out, on hand before].
     *
     * @param  list<array{0: string, 1: int, 2: int}>  $outflows
     * @return list<array{0: int, 1: int}>
     */
    public static function between(array $outflows, string $after, string $through): array
    {
        $found = [];

        foreach ($outflows as [$date, $out, $before]) {
            if ($date > $after && $date <= $through) {
                $found[] = [$out, $before];
            }
        }

        return $found;
    }

    /**
     * What is left of $amountPaise spread over the stock on hand after the
     * moves out $outflows ([quantity out, quantity on hand before], in
     * posting order). Under weighted average each move out takes its share
     * of the value on hand (AdjustmentValue), so it takes the same share of
     * a write-down or write-back in it: out ÷ on hand, half up, once a move.
     * A move that takes all there is, or more, takes all that is left.
     * Stock coming in takes nothing; it only spreads what is left wider.
     *
     * @param  list<array{0: int, 1: int}>  $outflows
     */
    public static function surviving(int $amountPaise, array $outflows): int
    {
        foreach ($outflows as [$out, $before]) {
            if ($amountPaise <= 0) {
                return 0;
            }

            if ($out >= $before) {
                return 0;
            }

            $amountPaise -= Ratio::halfUp($amountPaise, $out, $before);
        }

        return max($amountPaise, 0);
    }

    /**
     * The departed units' share of $amountPaise: what the moves out since
     * the day took of it (surviving()). For a backdated run, that share
     * went out at the stock's value before it, so it goes through Cost of
     * goods sold.
     *
     * @param  list<array{0: int, 1: int}>  $outflows  since the run's day, through today
     */
    public static function departedShare(int $amountPaise, array $outflows): int
    {
        return $amountPaise - self::surviving($amountPaise, $outflows);
    }

    /**
     * What is left to write back of one write-down line on a day (#121
     * part 2): its amount, less each write-back of it, each less what the
     * moves out since its own day took of it (surviving()). Weighted average
     * doesn't track units: stock bought since spreads a write-down over more
     * units, and each move out then takes its share of it. Never below nil.
     *
     * @param  list<array{0: int, 1: int}>  $outflows  since the write-down's day, through the day
     * @param  list<array{0: int, 1: list<array{0: int, 1: int}>}>  $backs  each write-back of it: [amount, the moves out since its day, through the day]
     */
    public static function leftToWriteBack(int $amountPaise, array $outflows, array $backs): int
    {
        $left = self::surviving($amountPaise, $outflows);

        foreach ($backs as [$back, $since]) {
            $left -= self::surviving($back, $since);
        }

        return max($left, 0);
    }

    /**
     * Written back on the day: the rise of NRV × the quantity held over the
     * stock's value, at most what is left of its write-downs, never below
     * nil. So stock never goes back above its cost.
     */
    public static function writeBack(int $valuePaise, int $milli, int $nrvPaise, int $leftPaise): int
    {
        return max(min(self::worth($nrvPaise, $milli) - $valuePaise, $leftPaise), 0);
    }
}
