<?php

declare(strict_types=1);

namespace App\Sales;

use App\Support\Decimal;
use App\Support\Ratio;

/**
 * The band above a price slab, for prices that include tax (ADR 0030
 * amendment of 22 Dec 2026). Up to `lowerUpToPaise` a piece, the lower rate
 * fits; from `clearFromPaise`, the higher rate does. Between them neither
 * fits, and billing charges the higher rate: for apparel at ₹2,500, above
 * ₹2,625 and up to ₹2,950.
 *
 * It only warns: billing never asks it. The lower edge is billing's own
 * test (InvoiceMath: the price before tax at the lower rate, half up, at
 * most the threshold), so the two never disagree on which rate applies.
 */
final readonly class SlabBand
{
    /** 100% at the scale of a rate (four places), as InvoiceMath. */
    private const WHOLE = 1_000_000;

    private function __construct(
        public string $lowerRate,
        public string $higherRate,
        public int $lowerUpToPaise,
        public int $clearFromPaise,
    ) {}

    /** Null for a rate without a slab, or a slab with no band above it. */
    public static function of(TaxTerms $terms): ?self
    {
        if ($terms->slabThresholdPaise === null || $terms->rateAbove === null) {
            return null;
        }

        $threshold = $terms->slabThresholdPaise;
        $cess = Decimal::scaled($terms->cessRate, 4);
        $lowerBase = self::WHOLE + Decimal::scaled($terms->rate, 4) + $cess;
        $higherBase = self::WHOLE + Decimal::scaled($terms->rateAbove, 4) + $cess;

        // The highest price whose value before tax at the lower rate, half
        // up, is still within the threshold.
        $lowerUpTo = intdiv($threshold * $lowerBase, self::WHOLE);

        while (Ratio::halfUp($lowerUpTo + 1, self::WHOLE, $lowerBase) <= $threshold) {
            $lowerUpTo++;
        }

        while ($lowerUpTo > 0 && Ratio::halfUp($lowerUpTo, self::WHOLE, $lowerBase) > $threshold) {
            $lowerUpTo--;
        }

        // The lowest price whose value before tax at the higher rate is
        // above the threshold: one paisa past the threshold plus that tax.
        $clearFrom = intdiv($threshold * $higherBase, self::WHOLE) + 1;

        if ($clearFrom <= $lowerUpTo + 1) {
            return null;
        }

        return new self(Decimal::trim($terms->rate), Decimal::trim($terms->rateAbove), $lowerUpTo, $clearFrom);
    }

    /** Whether one piece at $pricePaise, tax included, falls in the band. */
    public function contains(int $pricePaise): bool
    {
        return $pricePaise > $this->lowerUpToPaise && $pricePaise < $this->clearFromPaise;
    }
}
