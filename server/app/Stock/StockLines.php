<?php

declare(strict_types=1);

namespace App\Stock;

use App\Masters\DefaultMasters;
use App\Models\ItemPack;
use App\Models\ItemVariant;
use App\Models\Unit;
use App\Support\Decimal;
use App\Support\Refusals;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * Reads the lines of a stock entry as typed (opening stock, stock
 * adjustments): an item's variant, a quantity, and the pack it is counted
 * in, if any (ADR 0032).
 *
 *  - Goods only: a service has no stock. Archived items are refused.
 *  - The quantity is stored in the item's base unit with at most three
 *    decimals, and no more than the unit allows (a piece isn't split).
 *
 * Two queries at most, whatever the number of lines.
 */
final readonly class StockLines
{
    /** Digits before the point in a quantity typed. */
    public const QUANTITY_DIGITS = 9;

    /** numeric(15,3): the largest base quantity, in thousandths. */
    private const MAX_MILLI = 999_999_999_999_999;

    /**
     * Each line read, or null where it is refused (the reasons go into
     * $refusals, keyed lines.N.field).
     *
     * @param  list<array<mixed>>  $rows
     * @return array<int, array{variant: ItemVariant, pack: ItemPack|null, milli: int, quantity: string, rate: string}|null>
     */
    public function read(array $rows, Refusals $refusals): array
    {
        $variants = $this->variants($rows);
        $packs = $this->packs($rows);
        $read = [];

        foreach ($rows as $i => $row) {
            $read[$i] = $this->line($i, $row, $variants, $packs, $refusals);
        }

        return $read;
    }

    public static function text(mixed $value): string
    {
        return is_string($value) || is_int($value) ? (string) $value : '';
    }

    /**
     * @param  array<mixed>  $row
     * @param  array<string, ItemVariant>  $variants
     * @param  array<string, ItemPack>  $packs
     * @return array{variant: ItemVariant, pack: ItemPack|null, milli: int, quantity: string, rate: string}|null
     */
    private function line(int $i, array $row, array $variants, array $packs, Refusals $refusals): ?array
    {
        $variant = $variants[trim(self::text($row['variant_id'] ?? null))] ?? null;

        if (! $variant instanceof ItemVariant) {
            $refusals->add("lines.{$i}.variant_id", (string) __('Choose an item.'));

            return null;
        }

        $item = $variant->item;

        if ($item->kind !== 'goods') {
            $refusals->add("lines.{$i}.variant_id", (string) __('“:name” is a service, so it has no stock.', ['name' => $item->name]));

            return null;
        }

        if ($item->archived_at !== null || $variant->archived_at !== null) {
            $refusals->add("lines.{$i}.variant_id", (string) __('“:name” is archived. Restore it, or choose another item.', ['name' => $item->name]));

            return null;
        }

        $packId = trim(self::text($row['pack_id'] ?? null));
        $pack = null;

        if ($packId !== '') {
            $pack = $packs[$packId] ?? null;

            if (! $pack instanceof ItemPack || $pack->item_id !== $item->id || $pack->archived_at !== null) {
                $refusals->add("lines.{$i}.pack_id", (string) __('Choose one of this item’s units.'));

                return null;
            }
        }

        $typed = self::text($row['quantity'] ?? null);
        $milli = $refusals->check("lines.{$i}.quantity", fn (): int => self::baseQuantity($typed, $pack?->factor, $item->baseUnit));

        return is_int($milli) ? [
            'variant' => $variant,
            'pack' => $pack,
            'milli' => $milli,
            'quantity' => (string) Decimal::parse($typed, self::QUANTITY_DIGITS, 3),
            'rate' => trim(self::text($row['rate'] ?? null)),
        ] : null;
    }

    /**
     * The quantity in the base unit, in thousandths: typed in that unit, or
     * in a pack of $factor base units. Imports check quantities with it too.
     *
     * @throws InvalidArgumentException with a translated reason
     */
    public static function baseQuantity(string $typed, ?string $factor, Unit $unit): int
    {
        $quantity = Decimal::parse($typed, self::QUANTITY_DIGITS, 3);

        if ($quantity === null || Decimal::isZero($quantity)) {
            throw new InvalidArgumentException((string) __('Enter a quantity above zero, with up to three decimal places.'));
        }

        $milli = Decimal::scaled($quantity, 3);
        $factor = $factor === null ? 1000 : Decimal::scaled($factor, 3);

        if ($milli > intdiv(PHP_INT_MAX, max($factor, 1)) || intdiv($milli * $factor, 1000) > self::MAX_MILLI) {
            throw new InvalidArgumentException((string) __('That quantity is too large.'));
        }

        $product = $milli * $factor;
        $symbol = DefaultMasters::shownSymbol($unit->system_key, $unit->symbol);

        if ($product % 1000 !== 0) {
            throw new InvalidArgumentException((string) __('That comes to more than three decimal places of :unit. Enter it in :unit instead.', ['unit' => $symbol]));
        }

        $base = intdiv($product, 1000);
        $step = 10 ** (3 - max(0, min(3, $unit->decimals)));

        if ($base % $step !== 0) {
            throw new InvalidArgumentException($unit->decimals === 0
                ? (string) __('That comes to part of a :unit, which isn’t split. Enter a whole number.', ['unit' => $symbol])
                : (string) __('Use at most :places decimal places of :unit.', ['places' => $unit->decimals, 'unit' => $symbol]));
        }

        return $base;
    }

    /**
     * The variants the rows name, with their items and base units.
     *
     * @param  list<array<mixed>>  $rows
     * @return array<string, ItemVariant>
     */
    private function variants(array $rows): array
    {
        $ids = self::ids($rows, 'variant_id');

        return $ids === [] ? [] : ItemVariant::query()
            ->with('item:id,tenant_id,name,kind,base_unit_id,archived_at', 'item.baseUnit:id,symbol,system_key,decimals')
            ->whereIn('id', $ids)
            ->get()
            ->keyBy('id')
            ->all();
    }

    /**
     * @param  list<array<mixed>>  $rows
     * @return array<string, ItemPack>
     */
    private function packs(array $rows): array
    {
        $ids = self::ids($rows, 'pack_id');

        return $ids === [] ? [] : ItemPack::query()->whereIn('id', $ids)->get()->keyBy('id')->all();
    }

    /**
     * @param  list<array<mixed>>  $rows
     * @return list<string>
     */
    private static function ids(array $rows, string $field): array
    {
        return array_values(array_unique(array_filter(
            array_map(fn (array $row): string => trim(self::text($row[$field] ?? null)), $rows),
            fn (string $id): bool => Str::isUuid($id),
        )));
    }
}
