<?php

declare(strict_types=1);

namespace App\Pricing;

use App\Models\ItemPack;

/**
 * What the price rules need to know of a pack: how many base units it
 * holds, and its own price if it has one.
 */
final readonly class PackPrice
{
    public function __construct(
        public string $packId,
        /** A decimal with up to 3 places, as a string. */
        public string $factor,
        public ?int $pricePaise,
    ) {}

    public static function of(ItemPack $pack): self
    {
        return new self($pack->id, $pack->factor, $pack->price_paise);
    }
}
