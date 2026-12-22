<?php

declare(strict_types=1);

namespace App\Imports;

use App\Items\Barcodes;
use App\Items\ItemAccess;
use App\Items\ItemService;
use App\Masters\DefaultMasters;
use App\Models\Item;
use App\Models\ItemBarcode;
use App\Models\ItemPack;
use App\Models\ItemVariant;
use App\Models\Unit;
use App\Models\UnitConversion;
use App\Models\User;
use App\Stock\Quantity;
use App\Support\Decimal;
use App\Support\Rupees;
use Illuminate\Database\DatabaseManager;
use InvalidArgumentException;

/**
 * Packs from a CSV file (ADR 0033, amendment of 22 Dec 2026), added
 * through ItemService as the item form adds them: for selling and buying,
 * as the form's default. One line per variant: its SKU finds the variant,
 * and so the item, which the pack belongs to. Lines for the same item,
 * unit and factor are one pack, each line adding its variant's barcode
 * for it, and agree on its price.
 *
 * Only creates. A pack in use on the item with the same unit and factor is
 * already there: it is skipped, saying whether the file's price or
 * barcodes differ. A barcode already on anything else, or on two lines, is
 * a problem. Adding a pack, with its price, needs items.manage anywhere,
 * as on the item's page; changing a price never happens here.
 *
 * @phpstan-type Line array{line: int, variant: ItemVariant, base: Unit, unit: Unit, factor: string, price: int|null, barcode: string|null}
 * @phpstan-type Lookups array{by_sku: array<string, ItemVariant>, units: array<string, Unit>, typed: array<string, Unit>, packs: array<string, list<ItemPack>>, barcodes: array<string, ItemBarcode>, conversions: array<string, UnitConversion>}
 */
final readonly class PackImport implements ImportKind
{
    /** Packs are added as the item form adds them: for selling and buying. */
    public const PURPOSE = 'both';

    public function __construct(
        private ItemService $items,
        private DatabaseManager $db,
    ) {}

    public function permission(): string
    {
        return ItemAccess::PERMISSION;
    }

    public function columns(): array
    {
        return ['sku', 'pack_unit', 'factor', 'pack_barcode', 'pack_price'];
    }

    public function required(): array
    {
        return ['sku', 'pack_unit', 'factor'];
    }

    public function preview(User $actor, CsvFile $file): Preview
    {
        $errors = new LineErrors;
        $lookups = $this->lookups($file);
        $groups = [];
        $codes = [];

        foreach ($file->rows as $row) {
            $line = $this->line($row, $lookups, $errors);

            if ($line === null) {
                continue;
            }

            if ($line['barcode'] !== null) {
                if (isset($codes[$line['barcode']])) {
                    $errors->add($line['line'], 'pack_barcode', (string) __('This barcode is also on line :line.', ['line' => $codes[$line['barcode']]]));
                }

                $codes[$line['barcode']] ??= $line['line'];
            }

            $groups[$line['variant']->item_id.'|'.$line['unit']->id.'|'.$line['factor']][] = $line;
        }

        $records = [];

        foreach ($groups as $group) {
            $record = $this->record($group, $lookups, $errors);

            if ($record !== null) {
                $records[] = $record;
            }
        }

        return new Preview($records, $errors);
    }

    public function save(User $actor, array $data): array
    {
        $itemId = self::text($data['item_id'] ?? null);
        $unitId = self::text($data['unit_id'] ?? null);
        $factor = self::text($data['factor'] ?? null);
        $price = is_int($data['price_paise'] ?? null) ? $data['price_paise'] : null;
        $barcodes = [];

        foreach (is_array($data['variants'] ?? null) ? $data['variants'] : [] as $variant) {
            if (is_array($variant) && is_string($variant['barcode'] ?? null)) {
                $barcodes[self::text($variant['variant_id'] ?? null)] = $variant['barcode'];
            }
        }

        return $this->db->connection()->transaction(function () use ($actor, $itemId, $unitId, $factor, $price, $barcodes): array {
            // Added since the check: the pack is there, so it is skipped.
            $existing = ItemPack::query()
                ->where('item_id', $itemId)
                ->where('unit_id', $unitId)
                ->where('factor', $factor)
                ->whereNull('archived_at')
                ->value('id');

            if (is_string($existing)) {
                return ['skipped', $existing];
            }

            $item = Item::query()->with('baseUnit')->findOrFail($itemId);
            $pack = $this->items->addPack($actor, $item, Unit::query()->findOrFail($unitId), $factor, self::PURPOSE, $price);

            foreach ($barcodes as $variantId => $barcode) {
                $this->items->addBarcode($actor, ItemVariant::query()->with('item')->findOrFail($variantId), $barcode, $pack);
            }

            return ['created', $pack->id];
        });
    }

    /**
     * Everything the lines name, whatever the file's length: at most eight
     * queries.
     *
     * @return Lookups
     */
    private function lookups(CsvFile $file): array
    {
        $skus = [];
        $codes = [];

        foreach (array_column($file->rows, 'cells') as $cells) {
            $sku = ItemService::skuOrNull($cells['sku'] ?? null);

            if ($sku !== null && ! CsvFile::isExcelScientific($sku)) {
                $skus[$sku] = true;
            }

            if (($cells['pack_barcode'] ?? '') !== '' && ! CsvFile::isScientific($cells['pack_barcode'])) {
                try {
                    $codes[Barcodes::normalise($cells['pack_barcode'])['barcode']] = true;
                } catch (InvalidArgumentException) {
                    // Said on its line.
                }
            }
        }

        $bySku = $skus === [] ? [] : ItemVariant::query()
            ->whereIn('sku', array_map('strval', array_keys($skus)))
            ->with('item')
            // One in use wins over an archived one with the same SKU.
            ->orderByRaw('archived_at IS NULL')
            ->orderBy('id')
            ->get()
            ->keyBy(fn (ItemVariant $variant): string => (string) $variant->sku)
            ->all();
        $units = Unit::query()->get()->keyBy('id')->all();
        $typed = [];

        foreach ($units as $unit) {
            if ($unit->isArchived()) {
                continue;
            }

            foreach ([$unit->symbol, $unit->name, DefaultMasters::shownSymbol($unit->system_key, $unit->symbol), DefaultMasters::shownName('units', $unit->system_key, $unit->name), DefaultMasters::shownPlural($unit->system_key, $unit->name)] as $name) {
                $typed[mb_strtolower($name)] ??= $unit;
            }
        }

        $itemIds = array_values(array_unique(array_map(fn (ItemVariant $variant): string => $variant->item_id, $bySku)));
        $packs = [];

        if ($itemIds !== []) {
            foreach (ItemPack::query()->whereIn('item_id', $itemIds)->whereNull('archived_at')->orderBy('id')->get() as $pack) {
                $packs[$pack->item_id][] = $pack;
            }
        }

        $barcodes = $codes === [] ? [] : ItemBarcode::query()
            ->whereIn('barcode', array_map('strval', array_keys($codes)))
            ->whereNull('archived_at')
            ->with('variant.item:id,name')
            ->get()
            ->keyBy('barcode')
            ->all();
        $conversions = [];

        foreach (UnitConversion::query()->whereNull('archived_at')->get() as $conversion) {
            $conversions[$conversion->from_unit_id.'|'.$conversion->to_unit_id] = $conversion;
        }

        return [
            'by_sku' => $bySku,
            'units' => $units,
            'typed' => $typed,
            'packs' => $packs,
            'barcodes' => $barcodes,
            'conversions' => $conversions,
        ];
    }

    /**
     * One line, read and checked on its own; null when it has errors.
     *
     * @param  array{line: int, cells: array<string, string>, extra: bool}  $row
     * @param  Lookups  $lookups
     * @return Line|null
     */
    private function line(array $row, array $lookups, LineErrors $errors): ?array
    {
        $n = $row['line'];
        $cells = $row['cells'];
        $add = fn (string $column, string $message) => $errors->add($n, $column, $message);

        if ($row['extra']) {
            $errors->add($n, null, (string) __('This line has more values than the file has columns. Check for a comma in a value that isn’t in quotes.'));
        }

        $variant = $this->variant($cells['sku'], $lookups, $add);
        $base = $variant === null ? null : $lookups['units'][$variant->item->base_unit_id] ?? null;
        $typedUnit = trim($cells['pack_unit']);
        $unit = $lookups['typed'][mb_strtolower($typedUnit)] ?? null;

        if ($unit === null) {
            $add('pack_unit', $typedUnit === ''
                ? (string) __('Enter the pack’s unit, such as bag or box.')
                : (string) __('There is no unit “:unit”. Use a unit’s symbol or name from Masters → Units, such as kg.', ['unit' => $typedUnit]));
        } elseif ($base !== null) {
            $refusal = ItemService::packUnitRefusal($base, $unit);

            if ($refusal !== null) {
                $add('pack_unit', $refusal);
                $unit = null;
            }
        }

        $factor = Decimal::parse(trim($cells['factor']), 12, 3);

        if ($factor === null || Decimal::isZero($factor)) {
            if ($base !== null) {
                $add('factor', ItemService::packFactorMissing($base));
            } else {
                $add('factor', (string) __('Enter how many of the item’s own unit are in one pack, such as 30.'));
            }

            $factor = null;
        } elseif ($base !== null && $unit !== null) {
            $conversion = $lookups['conversions'][$unit->id.'|'.$base->id] ?? $lookups['conversions'][$base->id.'|'.$unit->id] ?? null;
            $refusal = ItemService::packFactorRefusal($base, $unit, $factor, $conversion);

            if ($refusal !== null) {
                $add('factor', $refusal);
            }
        }

        $price = null;
        $typedPrice = $cells['pack_price'] ?? '';

        if ($typedPrice !== '') {
            $price = Rupees::toPaise($typedPrice);

            if ($price === null || $price > ItemService::PAISE_MAX) {
                $add('pack_price', (string) __('Enter an amount in rupees and paise, such as 49.50.'));
            }
        }

        $barcode = null;
        $code = $cells['pack_barcode'] ?? '';

        if (CsvFile::isScientific($code)) {
            $add('pack_barcode', ItemImport::scientific());
        } elseif ($code !== '') {
            try {
                $barcode = Barcodes::normalise($code)['barcode'];
            } catch (InvalidArgumentException $e) {
                $add('pack_barcode', $e->getMessage());
            }
        }

        if ($errors->onLine($n) || $variant === null || $base === null || $unit === null || $factor === null) {
            return null;
        }

        return [
            'line' => $n,
            'variant' => $variant,
            'base' => $base,
            'unit' => $unit,
            'factor' => $factor,
            'price' => $price,
            'barcode' => $barcode,
        ];
    }

    /**
     * The goods variant in use the SKU names, or null with its problem.
     *
     * @param  Lookups  $lookups
     * @param  \Closure(string, string): void  $add
     */
    private function variant(string $typed, array $lookups, \Closure $add): ?ItemVariant
    {
        if (CsvFile::isExcelScientific($typed)) {
            $add('sku', ItemImport::scientific());

            return null;
        }

        $sku = ItemService::skuOrNull($typed);

        if ($sku === null) {
            $add('sku', (string) __('Enter the SKU of the item, or of the variant whose barcode this is.'));

            return null;
        }

        $variant = $lookups['by_sku'][$sku] ?? null;

        if ($variant === null) {
            $add('sku', (string) __('No item has the SKU “:sku”.', ['sku' => $sku]));

            return null;
        }

        $item = $variant->item;

        if ($item->kind !== 'goods') {
            $add('sku', (string) __('Packs are for goods, not services.'));

            return null;
        }

        if ($item->archived_at !== null || $variant->archived_at !== null) {
            $add('sku', (string) __('“:name” is archived. Restore it, or leave this line out.', ['name' => $item->name]));

            return null;
        }

        return $variant;
    }

    /**
     * The pack to add or skip from its lines, once they are all right: one
     * line per variant, one price, and barcodes free.
     *
     * @param  non-empty-list<Line>  $group
     * @param  Lookups  $lookups
     * @return array{first_line: int, last_line: int, skip: bool, existing_id: string|null, differs: list<string>, data: array<string, mixed>}|null
     */
    private function record(array $group, array $lookups, LineErrors $errors): ?array
    {
        $first = $group[0];
        $variants = [];
        $price = null;

        foreach ($group as $line) {
            if (isset($variants[$line['variant']->id])) {
                $errors->add($line['line'], 'sku', (string) __('Line :line adds the same pack for this SKU.', ['line' => $variants[$line['variant']->id]]));
            }

            $variants[$line['variant']->id] ??= $line['line'];

            if ($line['price'] !== null) {
                if ($price !== null && $price['paise'] !== $line['price']) {
                    $errors->add($line['line'], 'pack_price', (string) __('Line :line is the same pack with another price. A pack has one price.', ['line' => $price['line']]));
                }

                $price ??= ['paise' => $line['price'], 'line' => $line['line']];
            }
        }

        $existing = null;

        foreach ($lookups['packs'][$first['variant']->item_id] ?? [] as $pack) {
            if ($pack->unit_id === $first['unit']->id && Decimal::compare($pack->factor, $first['factor']) === 0) {
                $existing = $pack;

                break;
            }
        }

        $newBarcodes = false;

        foreach ($group as $line) {
            $holder = $line['barcode'] === null ? null : $lookups['barcodes'][$line['barcode']] ?? null;

            if ($holder === null) {
                $newBarcodes = $newBarcodes || $line['barcode'] !== null;
            } elseif ($existing === null || $holder->pack_id !== $existing->id || $holder->variant_id !== $line['variant']->id) {
                $errors->add($line['line'], 'pack_barcode', (string) __('This barcode is already on “:item”. Archive it there first.', ['item' => $holder->variant->item->name]));
            }
        }

        $lines = array_column($group, 'line');

        if (array_filter($lines, fn (int $line): bool => $errors->onLine($line)) !== []) {
            return null;
        }

        $item = $first['variant']->item;

        return [
            'first_line' => min($lines),
            'last_line' => max($lines),
            'skip' => $existing !== null,
            'existing_id' => $existing?->id,
            'differs' => $existing === null ? [] : array_keys(array_filter([
                'pack_price' => $price !== null && $price['paise'] !== $existing->price_paise,
                'pack_barcode' => $newBarcodes,
            ])),
            'data' => [
                'item_id' => $item->id,
                'item' => $item->name,
                'unit_id' => $first['unit']->id,
                'factor' => $first['factor'],
                'pack' => self::label($first['unit'], $first['factor'], $first['base']),
                'price_paise' => $price['paise'] ?? null,
                'variants' => array_map(fn (array $line): array => [
                    'line' => $line['line'],
                    'variant_id' => $line['variant']->id,
                    'sku' => $line['variant']->sku,
                    'options' => $line['variant']->options,
                    'barcode' => $line['barcode'],
                ], $group),
            ],
        ];
    }

    /** "bag (30 kg)": a pack's unit and what it holds. */
    public static function label(Unit $unit, string $factor, Unit $base): string
    {
        return DefaultMasters::shownSymbol($unit->system_key, $unit->symbol).' ('.Quantity::shown(Decimal::scaled($factor, 3), $base->system_key, $base->symbol).')';
    }

    private static function text(mixed $value): string
    {
        return is_string($value) ? $value : '';
    }
}
