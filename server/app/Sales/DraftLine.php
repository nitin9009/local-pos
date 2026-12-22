<?php

declare(strict_types=1);

namespace App\Sales;

use App\Models\Item;
use App\Models\ItemPack;
use App\Models\ItemVariant;
use App\Models\TaxRateVersion;
use App\Models\Unit;
use App\Pricing\ResolvedPrice;

/**
 * One line of a built invoice: what was sold, at what price, the tax rate
 * version it was taxed at, and its figures.
 */
final readonly class DraftLine
{
    public function __construct(
        public Item $item,
        public ItemVariant $variant,
        public ?ItemPack $pack,
        public Unit $unit,
        public string $quantity,
        public string $factor,
        public ResolvedPrice $price,
        public TaxRateVersion $version,
        public ?Discount $discount,
        public LineTax $tax,
    ) {}

    /** The name printed on the bill: the item, and its variant's options. */
    public function name(): string
    {
        $options = array_values($this->variant->options);

        return $options === [] ? $this->item->name : $this->item->name.' ('.implode(', ', $options).')';
    }
}
