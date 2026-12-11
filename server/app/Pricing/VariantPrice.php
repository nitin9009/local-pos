<?php

declare(strict_types=1);

namespace App\Pricing;

use App\Models\ItemVariant;

/**
 * What the price rules need to know of a variant: plain values, so the
 * rules run without a database.
 */
final readonly class VariantPrice
{
    public function __construct(
        public string $variantId,
        public int $salePaise,
    ) {}

    public static function of(ItemVariant $variant): self
    {
        return new self($variant->id, $variant->sale_price_paise);
    }
}
