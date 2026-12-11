<?php

declare(strict_types=1);

namespace App\Pricing;

use App\Models\CustomerGroup;
use App\Models\Item;
use App\Models\ItemVariant;
use App\Models\PriceList;
use App\Models\PriceListPrice;
use App\Tax\TaxRates;
use Illuminate\Database\Eloquent\Collection;

/**
 * Loads price lists from the database for PriceResolver (ADR 0030 §3):
 * two queries for a customer's group, however many lines the bill has.
 */
final readonly class PriceListReader
{
    public function __construct(private TaxRates $rates) {}

    /**
     * The list a customer in this group pays by, with its fixed prices for
     * the variants, or for all of them. Null when they pay normal prices.
     *
     * @param  list<string>|null  $variantIds
     */
    public function forGroup(?string $customerGroupId, ?array $variantIds = null): ?ListPrices
    {
        if ($customerGroupId === null) {
            return null;
        }

        $list = PriceList::query()
            ->whereNull('archived_at')
            ->whereIn('id', CustomerGroup::query()->select('price_list_id')->whereKey($customerGroupId))
            ->first();

        return $list === null ? null : $this->load([$list], $variantIds)[$list->id];
    }

    /**
     * Each list with its fixed prices, in one query.
     *
     * @param  iterable<PriceList>  $lists
     * @param  list<string>|null  $variantIds
     * @return array<string, ListPrices> by list ID, in the order given
     */
    public function load(iterable $lists, ?array $variantIds = null): array
    {
        $byId = [];

        foreach ($lists as $list) {
            $byId[$list->id] = $list;
        }

        if ($byId === []) {
            return [];
        }

        $fixed = [];
        $prices = PriceListPrice::query()
            ->whereIn('price_list_id', array_keys($byId))
            ->whereNull('archived_at')
            ->when($variantIds !== null, fn ($query) => $query->whereIn('variant_id', (array) $variantIds))
            ->get(['id', 'price_list_id', 'variant_id', 'pack_id', 'price_paise']);

        foreach ($prices as $price) {
            $fixed[$price->price_list_id][$price->variant_id][$price->pack_id ?? ''] = $price->price_paise;
        }

        return array_map(fn (PriceList $list): ListPrices => new ListPrices(
            $list->id,
            $list->discount_basis_points,
            $list->round_to_rupee,
            $fixed[$list->id] ?? [],
        ), $byId);
    }

    /**
     * The lists in use, by name.
     *
     * @return Collection<int, PriceList>
     */
    public function inUse(): Collection
    {
        return PriceList::query()->whereNull('archived_at')->orderBy('name')->get();
    }

    /**
     * The lists whose price for this item is above its MRP, tax included,
     * after the MRP or the tax on its price changed (ADR 0030 §5). The
     * change stands; this is for the warning. $variantId: only that one.
     *
     * @return list<array{list_id: string, list: string, is_default: bool, options: object, pack: array{unit: string, factor: string}|null, price_paise: int, mrp_paise: int}>
     */
    public function aboveMrp(Item $item, ?string $variantId = null): array
    {
        $item = $item->fresh(['variants', 'packs.unit', 'baseUnit']);

        if ($item === null) {
            return [];
        }

        if ($variantId !== null) {
            $item->setRelation('variants', $item->variants->where('id', $variantId)->values());
        }

        $lists = $this->inUse();
        $loaded = $this->load($lists, array_values($item->variants->map(fn (ItemVariant $variant): string => $variant->id)->all()));
        $today = $loaded === [] ? null : ($this->rates->onMany([$item->tax_rate_id], TaxRates::today())[$item->tax_rate_id] ?? null);
        $above = [];

        foreach ($lists as $list) {
            foreach (PriceRows::of($item, $loaded[$list->id], $today, false) as $row) {
                // A pack priced from the variant's row adds nothing to it.
                $same = $row['source'] === PriceSource::ListItemTimesPack->value;

                if ($row['above_mrp'] && $row['from_list'] && ! $same && $row['mrp_paise'] !== null) {
                    $above[] = [
                        'list_id' => $list->id,
                        'list' => $list->name,
                        'is_default' => $row['is_default'],
                        'options' => $row['options'],
                        'pack' => $row['pack'],
                        'price_paise' => $row['with_tax_paise'] ?? $row['price_paise'],
                        'mrp_paise' => $row['mrp_paise'],
                    ];
                }
            }
        }

        return $above;
    }
}
