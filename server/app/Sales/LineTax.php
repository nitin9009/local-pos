<?php

declare(strict_types=1);

namespace App\Sales;

/**
 * One line's figures, in paise. `rate` is the rate applied (after any
 * slab), without cess. totalPaise = taxable + every tax. For a line without
 * GST (exempt, nil-rated or non-GST, `taxKind`), taxablePaise is its value
 * after discounts, and the bill's totals count it apart from taxable value.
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
        public string $taxKind = 'taxable',
    ) {}
}
