<?php

declare(strict_types=1);

namespace App\Sales;

/**
 * One invoice line coming back (ADR 0041), as ReturnMath takes it: the
 * line as sold (its quantity in its own unit and its stored amounts), what
 * earlier credit notes took back of it, and what comes back now.
 */
final readonly class ReturnLineInput
{
    public function __construct(
        public string $soldQuantity,
        public string $returnedBefore,
        public string $quantity,
        public string $taxKind,
        public bool $pricesIncludeTax,
        public int $grossPaise,
        public int $lineDiscountPaise,
        public int $billDiscountPaise,
        public int $taxablePaise,
        public int $cgstPaise,
        public int $sgstPaise,
        public int $igstPaise,
        public int $cessPaise,
    ) {}
}
