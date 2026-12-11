<?php

declare(strict_types=1);

namespace App\Pricing;

use JsonSerializable;

/**
 * A price, and where it came from (ADR 0030 §3). toArray() is what an
 * invoice line will store: its keys, like PriceSource's values, never
 * change meaning.
 */
final readonly class ResolvedPrice implements JsonSerializable
{
    public function __construct(
        public int $pricePaise,
        public PriceSource $source,
        /** The list that set the price; null when it is the normal price. */
        public ?string $priceListId,
        /** What a customer on no list pays. */
        public int $normalPaise,
    ) {}

    /**
     * @return array{price_paise: int, source: string, price_list_id: string|null, normal_price_paise: int}
     */
    public function toArray(): array
    {
        return [
            'price_paise' => $this->pricePaise,
            'source' => $this->source->value,
            'price_list_id' => $this->priceListId,
            'normal_price_paise' => $this->normalPaise,
        ];
    }

    /**
     * @return array{price_paise: int, source: string, price_list_id: string|null, normal_price_paise: int}
     */
    public function jsonSerialize(): array
    {
        return $this->toArray();
    }
}
