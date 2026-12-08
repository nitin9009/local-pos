<?php

declare(strict_types=1);

namespace App\Items;

use App\Models\Item;
use App\Models\ItemBarcode;
use App\Models\ItemVariant;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;

/**
 * Reads items for lists and lookups (ADR 0028 §7):
 *  - a barcode or SKU is found with = only, which uses its index under
 *    row-level security;
 *  - a name with ILIKE and a limit, which reads the business's rows;
 *  - pages are keyset on the UUIDv7 id, newest first (uuid comparison is
 *    leakproof), never OFFSET.
 * A page is a fixed number of queries, however many items it shows.
 */
final class ItemList
{
    public const PAGE = 50;

    /**
     * @return array{items: Collection<int, Item>, next: string|null}
     */
    public function page(?string $search, ?string $categoryId, ?string $brandId, bool $archived, ?string $after, int $size = self::PAGE): array
    {
        $query = Item::query()
            ->when($archived, fn (Builder $query) => $query->whereNotNull('archived_at'), fn (Builder $query) => $query->whereNull('archived_at'))
            ->when($categoryId !== null, fn (Builder $query) => $query->where('category_id', $categoryId))
            ->when($brandId !== null, fn (Builder $query) => $query->where('brand_id', $brandId))
            ->when($after !== null, fn (Builder $query) => $query->where('id', '<', $after));

        $search = $search === null ? '' : trim($search);

        if ($search !== '') {
            $exact = $this->exactMatches($search);
            $query->where(fn (Builder $query) => $query
                ->whereIn('id', $exact)
                ->orWhere('name', 'ILIKE', '%'.self::escapeLike($search).'%'));
        }

        $items = $query
            ->with([
                'category:id,name',
                'brand:id,name',
                'baseUnit:id,symbol',
                'taxRate:id,name,system_key',
                'defaultVariant:id,item_id,sku,mrp_paise,sale_price_paise,cost_paise',
            ])
            ->withCount(['variants' => fn (Builder $query) => $query->whereNull('archived_at')])
            ->orderByDesc('id')
            ->limit($size + 1)
            ->get();

        $next = null;

        if ($items->count() > $size) {
            $items = $items->take($size);
            $next = $items->last()?->id;
        }

        return ['items' => $items->values(), 'next' => $next];
    }

    /**
     * The active barcode, for a scan: = on the stored form only.
     */
    public function byBarcode(string $scanned): ?ItemBarcode
    {
        return ItemBarcode::query()
            ->where('barcode', Barcodes::lookupForm($scanned))
            ->whereNull('archived_at')
            ->with(['variant.item', 'pack'])
            ->first();
    }

    public function bySku(string $sku): ?ItemVariant
    {
        return ItemVariant::query()
            ->where('sku', strtoupper(trim($sku)))
            ->whereNull('archived_at')
            ->with('item')
            ->first();
    }

    /**
     * Items whose barcode or SKU is exactly $search: two = lookups.
     *
     * @return list<string>
     */
    private function exactMatches(string $search): array
    {
        if (preg_match('/^[!-~]{1,40}$/', $search) !== 1) {
            return [];
        }

        $variantIds = ItemBarcode::query()
            ->where('barcode', Barcodes::lookupForm($search))
            ->whereNull('archived_at')
            ->pluck('variant_id')
            ->all();

        return array_values(array_map(strval(...), ItemVariant::query()
            ->where(fn (Builder $query) => $query
                ->whereIn('id', $variantIds)
                ->orWhere('sku', strtoupper($search)))
            ->pluck('item_id')
            ->unique()
            ->all()));
    }

    private static function escapeLike(string $text): string
    {
        return str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $text);
    }
}
