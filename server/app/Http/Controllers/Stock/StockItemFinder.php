<?php

declare(strict_types=1);

namespace App\Http\Controllers\Stock;

use App\Items\ItemList;
use App\Masters\DefaultMasters;
use App\Models\Item;
use App\Models\ItemPack;
use App\Models\ItemVariant;
use App\Support\Decimal;
use Illuminate\Database\Eloquent\Builder;

/**
 * Finds goods for a stock entry (opening stock, stock adjustments): by
 * name, or barcode and SKU exactly, with their variants and packs in use.
 * A fixed number of queries. Costs only where see_cost_and_margin allows.
 */
final readonly class StockItemFinder
{
    /** Items a search shows. */
    public const FOUND = 20;

    public function __construct(private ItemList $list) {}

    /**
     * @return list<array{id: string, name: string, unit: string, per_unit: string, decimals: int, variants: list<array{id: string, label: string|null, sku: string|null, cost_paise: int|null, has_cost: bool}>, packs: list<array{id: string, unit: string, per_unit: string, factor: string}>}>
     */
    public function find(string $search, bool $seeCost): array
    {
        $items = $this->list->page($search, null, null, false, null, self::FOUND, fn (Builder $query) => $query->where('kind', 'goods'))['items'];

        if ($items->isEmpty()) {
            return [];
        }

        $ids = $items->pluck('id')->all();
        $variants = ItemVariant::query()->whereIn('item_id', $ids)->whereNull('archived_at')
            ->orderByDesc('is_default')->orderBy('id')
            ->get(['id', 'item_id', 'sku', 'options', 'cost_paise', 'is_default'])->groupBy('item_id');
        $packs = ItemPack::query()->with('unit:id,name,symbol,system_key')->whereIn('item_id', $ids)->whereNull('archived_at')
            ->orderBy('factor')->get(['id', 'item_id', 'unit_id', 'factor'])->groupBy('item_id');

        return array_values($items->map(fn (Item $item): array => [
            'id' => $item->id,
            'name' => $item->name,
            'unit' => DefaultMasters::shownSymbol($item->baseUnit->system_key, $item->baseUnit->symbol),
            'per_unit' => DefaultMasters::shownPerSymbol($item->baseUnit->system_key, $item->baseUnit->symbol),
            'decimals' => $item->baseUnit->decimals ?? 0,
            'variants' => array_values(($variants->get($item->id) ?? collect())->map(fn (ItemVariant $variant): array => [
                'id' => $variant->id,
                'label' => $variant->options === [] ? null : implode(', ', array_values($variant->options)),
                'sku' => $variant->sku,
                'cost_paise' => $seeCost ? $variant->cost_paise : null,
                'has_cost' => ($variant->cost_paise ?? 0) > 0,
            ])->all()),
            'packs' => array_values(($packs->get($item->id) ?? collect())->map(fn (ItemPack $pack): array => [
                'id' => $pack->id,
                'unit' => DefaultMasters::shownName('units', $pack->unit->system_key, $pack->unit->name),
                // After "/" in a rate: "₹ / bag", as for the base unit.
                'per_unit' => DefaultMasters::shownPerSymbol($pack->unit->system_key, $pack->unit->symbol),
                'factor' => Decimal::trim($pack->factor),
            ])->all()),
        ])->all());
    }
}
