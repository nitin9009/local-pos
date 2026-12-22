<?php

declare(strict_types=1);

namespace App\Sales;

/**
 * A whole invoice's figures, in paise: the lines, their sums, and the
 * total after rounding. roundOffPaise may be negative.
 *
 * taxablePaise counts the taxable lines only; exempt, nil-rated and
 * non-GST lines' values are counted apart, as GSTR-1 reports them. The
 * total is all of them, every tax and the round-off.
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
        public int $exemptPaise,
        public int $nilRatedPaise,
        public int $nonGstPaise,
        public int $cgstPaise,
        public int $sgstPaise,
        public int $igstPaise,
        public int $cessPaise,
        public int $beforeRoundingPaise,
        public int $roundOffPaise,
        public int $totalPaise,
    ) {}
}
