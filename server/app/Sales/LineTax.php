<?php

declare(strict_types=1);

namespace App\Sales;

/**
 * One line's figures, in paise. `rate` is the rate applied (after any
 * slab), without cess. totalPaise = taxable + every tax.
 */
final readonly class LineTax
{
    public function __construct(
        public int $grossPaise,
        public int $lineDiscountPaise,
        public int $billDiscountPaise,
        public int $taxablePaise,
        public string $rate,
        public string $cessRate,
        public int $cgstPaise,
        public int $sgstPaise,
        public int $igstPaise,
        public int $cessPaise,
        public int $totalPaise,
    ) {}
}
