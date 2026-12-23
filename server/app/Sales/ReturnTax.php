<?php

declare(strict_types=1);

namespace App\Sales;

/**
 * A credit note's figures, worked out by ReturnMath: its lines, its totals
 * by kind (as an invoice's), and its round-off.
 */
final readonly class ReturnTax
{
    /**
     * @param  list<ReturnLineTax>  $lines
     */
    public function __construct(
        public array $lines,
        public int $grossPaise,
        public int $discountPaise,
        public int $taxablePaise,
        public int $exemptPaise,
        public int $nilRatedPaise,
        public int $nonGstPaise,
        public int $cgstPaise,
        public int $sgstPaise,
        public int $igstPaise,
        public int $cessPaise,
        public int $roundOffPaise,
        public int $totalPaise,
    ) {}
}
