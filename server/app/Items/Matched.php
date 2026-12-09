<?php

declare(strict_types=1);

namespace App\Items;

use App\Models\ItemPack;
use App\Models\ItemVariant;

/**
 * What an exact barcode or SKU search found in an item: the variant, and
 * the pack when the barcode is a pack's (ItemList::page).
 */
final readonly class Matched
{
    public function __construct(
        public ItemVariant $variant,
        public ?ItemPack $pack,
    ) {}
}
