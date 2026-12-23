<?php

declare(strict_types=1);

namespace App\Sync\Push;

use App\Pricing\PriceSource;

/**
 * One line of a counter app's bill, as printed (ADR 0044): what was sold,
 * at what price and tax terms, and every figure it printed, in paise.
 * Quantities are in the unit sold (the base unit, or a pack of `factor`).
 */
final readonly class DeviceBillLine
{
    public function __construct(
        public int $lineNo,
        public string $variantId,
        public ?string $packId,
        public string $quantity,
        public string $factor,
        public int $unitPricePaise,
        public PriceSource $priceSource,
        public string $taxKind,
        public string $rate,
        public string $cessRate,
        public ?int $discountBasisPoints,
        public int $grossPaise,
        public int $lineDiscountPaise,
        public int $billDiscountPaise,
        public int $taxablePaise,
        public int $cgstPaise,
        public int $sgstPaise,
        public int $igstPaise,
        public int $cessPaise,
        public int $totalPaise,
    ) {}

    public function taxPaise(): int
    {
        return $this->cgstPaise + $this->sgstPaise + $this->igstPaise + $this->cessPaise;
    }
}
