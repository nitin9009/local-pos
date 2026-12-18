<?php

declare(strict_types=1);

namespace App\Items;

use App\Models\Item;
use App\Models\ItemBarcode;
use App\Models\ItemPack;
use App\Models\ItemVariant;
use Closure;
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
     * A barcode or SKU that matched is returned too, per item: the variant
     * it found and, for a pack's barcode, the pack.
     *
     * @param  Closure(Builder<Item>): mixed|null  $narrow  narrows the list further, such as to one price list's items
     * @return array{items: Collection<int, Item>, next: string|null, matches: array<string, Matched>}
     */
    public function page(?string $search, ?string $categoryId, ?string $brandId, bool $archived, ?string $after, int $size = self::PAGE, ?Closure $narrow = null): array
    {
        $query = Item::query()
            ->when($archived, fn (Builder $query) => $query->whereNotNull('archived_at'), fn (Builder $query) => $query->whereNull('archived_at'))
            ->when($categoryId !== null, fn (Builder $query) => $query->where('category_id', $categoryId))
            ->when($brandId !== null, fn (Builder $query) => $query->where('brand_id', $brandId))
            ->when($after !== null, fn (Builder $query) => $query->where('id', '<', $after));

        if ($narrow !== null) {
            $narrow($query);
        }

        $search = $search === null ? '' : trim($search);
        $matches = [];

        if ($search !== '') {
            $matches = $this->exactMatches($search);
            $query->where(fn (Builder $query) => $query
                ->whereIn('id', array_keys($matches))
                ->orWhere('name', 'ILIKE', '%'.self::escapeLike($search).'%'));
        }

        $items = $query
            ->with([
                'category:id,name',
                'brand:id,name',
                'baseUnit:id,name,symbol,system_key,decimals',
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

        return ['items' => $items->values(), 'next' => $next, 'matches' => $matches];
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
     * Items whose barcode or SKU is exactly $search, with the variant and
     * pack it found: three = lookups at most.
     *
     * @return array<string, Matched> by item id
     */
    private function exactMatches(string $search): array
    {
        if (preg_match('/^[!-~]{1,40}$/', $search) !== 1) {
            return [];
        }

        $barcodes = ItemBarcode::query()
            ->where('barcode', Barcodes::lookupForm($search))
            ->whereNull('archived_at')
            ->get(['variant_id', 'pack_id']);
        $packs = $barcodes->pluck('pack_id', 'variant_id');

        $variants = ItemVariant::query()
            ->where(fn (Builder $query) => $query
                ->whereIn('id', $barcodes->pluck('variant_id')->all())
                ->orWhere('sku', strtoupper($search)))
            ->whereNull('archived_at')
            ->get();

        $packIds = array_values(array_filter($packs->all()));
        $packRows = $packIds === [] ? collect() : ItemPack::query()->whereKey($packIds)->with('unit:id,name,symbol,system_key')->get()->keyBy('id');
        $matches = [];

        foreach ($variants as $variant) {
            $packId = $packs->get($variant->id);
            $pack = is_string($packId) ? $packRows->get($packId) : null;
            $matches[$variant->item_id] ??= new Matched($variant, $pack instanceof ItemPack ? $pack : null);
        }

        return $matches;
    }

    private static function escapeLike(string $text): string
    {
        return str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $text);
    }
}
