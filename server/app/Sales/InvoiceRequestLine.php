<?php

declare(strict_types=1);

namespace App\Sales;

/**
 * One line asked for: a variant, optionally sold by one of its packs, a
 * quantity of that unit, and the line's own discount.
 */
final readonly class InvoiceRequestLine
{
    public function __construct(
        public string $variantId,
        public string $quantity,
        public ?string $packId = null,
        public ?Discount $discount = null,
    ) {}
}
