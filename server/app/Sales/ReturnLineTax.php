<?php

declare(strict_types=1);

namespace App\Sales;

/**
 * One line of a credit note, worked out by ReturnMath: its share of the
 * invoice line's amounts. On a note that reduces no GST, the tax share is
 * part of taxablePaise (the value credited) and each tax is nil.
 */
final readonly class ReturnLineTax
{
    public function __construct(
        public string $quantity,
        public string $taxKind,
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
}
