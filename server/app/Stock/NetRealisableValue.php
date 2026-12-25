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
     * The departed units' share of $amountPaise: held on the day, less what
     * is still held (at most what was held on the day, at least nil), pro
     * rata, half up.
     *
     * @param  int  $heldOnDateMilli  above nil
     * @param  int  $heldNowMilli  may be nil or below
     */
    public static function departedShare(int $amountPaise, int $heldOnDateMilli, int $heldNowMilli): int
    {
        if ($heldOnDateMilli <= 0) {
            throw new InvalidArgumentException('A write-down is of stock held on the day.');
        }

        $departed = $heldOnDateMilli - max(min($heldNowMilli, $heldOnDateMilli), 0);

        return $departed === $heldOnDateMilli ? $amountPaise : Ratio::halfUp($amountPaise, $departed, $heldOnDateMilli);
    }
}
