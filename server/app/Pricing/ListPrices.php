<?php

declare(strict_types=1);

namespace App\Pricing;

/**
 * A price list loaded into memory: its percentage, its rounding and its
 * fixed prices (ADR 0030 §3). Plain values, so the price rules run on it
 * without a query; the offline counter will build one from what it has
 * synced. PriceListReader makes one from the database.
 */
final readonly class ListPrices
{
    /**
     * @param  array<string, array<string, int>>  $fixed  paise by variant ID, then by pack ID, or '' for one base unit
     */
    public function __construct(
        public string $id,
        public ?int $discountBasisPoints = null,
        public bool $roundToRupee = false,
        private array $fixed = [],
    ) {}

    /** The list's fixed price for the variant, or for a pack of it. */
    public function fixed(string $variantId, ?string $packId = null): ?int
    {
        return $this->fixed[$variantId][$packId ?? ''] ?? null;
    }
}
