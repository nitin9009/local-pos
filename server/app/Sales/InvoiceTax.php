<?php

declare(strict_types=1);

namespace App\Sales;

/**
 * A whole invoice's figures, in paise: the lines, their sums, and the
 * total after rounding. roundOffPaise may be negative.
 */
final readonly class InvoiceTax
{
    /**
     * @param  list<LineTax>  $lines
     */
    public function __construct(
        public array $lines,
        public int $grossPaise,
        public int $discountPaise,
        public int $taxablePaise,
        public int $cgstPaise,
        public int $sgstPaise,
        public int $igstPaise,
        public int $cessPaise,
        public int $beforeRoundingPaise,
        public int $roundOffPaise,
        public int $totalPaise,
    ) {}
}
