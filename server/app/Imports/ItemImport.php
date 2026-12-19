<?php

declare(strict_types=1);

namespace App\Imports;

use App\Items\Barcodes;
use App\Items\ItemAccess;
use App\Items\ItemCatalogueService;
use App\Items\ItemService;
use App\Masters\DefaultMasters;
use App\Models\Brand;
use App\Models\Item;
use App\Models\ItemBarcode;
use App\Models\ItemCategory;
use App\Models\ItemVariant;
use App\Models\Unit;
use App\Models\User;
use App\Settings\Settings;
use App\Support\Rupees;
use App\Tax\HsnCodes;
use App\Tax\HsnImport;
use App\Tax\TaxRateLabels;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\Eloquent\Collection;
use InvalidArgumentException;

/**
 * Items from a CSV file (ADR 0033), created through ItemService as the
 * form creates them. One line per variant: lines with the same name are
 * one item, and must agree on everything about the item. The first line is
 * its main variant; with more than one line, each needs its own options.
 * Names that differ only in capitals or spaces are refused, in the file and
 * against an item in use: one spelling, never two items.
 *
 * Only creates. An item is already there when each of its lines matches a
 * variant in use, by SKU, or by the item's name and the variant's options:
 * it is skipped, and the columns where the file differs are listed. A
 * category or brand not yet in use is created first.
 *
 * @phpstan-type ItemFields array{name: string, kind: string, base_unit_id: string, tax_rate_id: string, hsn_code: string|null, prices_include_tax: bool, category: string|null, brand: string|null}
 * @phpstan-type VariantFields array{line: int, sku: string|null, options: array<string, string>, mrp_paise: int|null, sale_price_paise: int, cost_paise?: int|null, barcode: string|null}
 * @phpstan-type Line array{line: int, item: ItemFields, variant: VariantFields, shown: array{unit: string, tax_rate: string}}
 */
final readonly class ItemImport implements ImportKind
{
    public const OPTIONS = 3;

    /** The columns that must agree on every line of one item. */
    private const ITEM_COLUMNS = [
        'kind' => 'kind',
        'base_unit_id' => 'unit',
        'tax_rate_id' => 'tax_rate',
        'hsn_code' => 'hsn_code',
        'prices_include_tax' => 'prices_include_tax',
        'category' => 'category',
        'brand' => 'brand',
    ];

    public function __construct(
        private ItemAccess $access,
        private ItemService $items,
        private ItemCatalogueService $catalogue,
        private HsnCodes $hsn,
        private TaxRateLabels $taxRates,
        private Settings $settings,
        private DatabaseManager $db,
    ) {}

    public function permission(): string
    {
        return ItemAccess::PERMISSION;
    }

    public function columns(): array
    {
        $columns = ['name', 'kind', 'unit', 'tax_rate', 'hsn_code', 'prices_include_tax', 'sale_price', 'mrp', 'cost', 'sku', 'barcode', 'category', 'brand'];

        for ($n = 1; $n <= self::OPTIONS; $n++) {
            $columns[] = "option{$n}_name";
            $columns[] = "option{$n}_value";
        }

        return $columns;
    }

    public function required(): array
    {
        return ['name', 'unit', 'tax_rate', 'sale_price'];
    }

    public function preview(User $actor, CsvFile $file): Preview
    {
        $errors = new LineErrors;
        $seeCost = $this->access->canSeeCost($actor);
        $withCost = $file->has('cost') && $seeCost;

        if ($file->has('cost') && ! $seeCost && array_filter(array_column(array_column($file->rows, 'cells'), 'cost'), fn (string $cost): bool => $cost !== '') !== []) {
            $errors->add(null, 'cost', (string) __('Your role doesn’t allow “:limit”, so leave the cost column empty, or take it out.', [
                'limit' => __((string) config('permissions.limits.see_cost_and_margin.label')),
            ]));
        }

        $lookups = $this->lookups($file);
        $default = (bool) $this->settings->get('items.prices_include_tax');
        $lines = [];

        foreach ($file->rows as $row) {
            $line = $this->line($row, $lookups, $errors, $default, $withCost);

            if ($line !== null) {
                $lines[] = $line;
            }
        }

        $groups = [];

        foreach ($lines as $line) {
            $groups[self::nameKey($line['item']['name'])][] = $line;
        }

        $this->checkAcrossLines($groups, $errors);
        $records = [];
        $newCategories = [];
        $newBrands = [];

        foreach ($groups as $group) {
            $record = $this->record($group[0]['item']['name'], $group, $lookups, $errors, $withCost);

            if ($record === null) {
                continue;
            }

            $records[] = $record;

            $category = $group[0]['item']['category'];
            $brand = $group[0]['item']['brand'];

            if (! $record['skip'] && $category !== null && ! isset($lookups['categories'][mb_strtolower($category)])) {
                $newCategories[mb_strtolower($category)] ??= $category;
            }

            if (! $record['skip'] && $brand !== null && ! isset($lookups['brands'][mb_strtolower($brand)])) {
                $newBrands[mb_strtolower($brand)] ??= $brand;
            }
        }

        usort($records, fn (array $a, array $b): int => $a['first_line'] <=> $b['first_line']);

        return new Preview($records, $errors, array_filter([
            'categories' => array_values($newCategories),
            'brands' => array_values($newBrands),
        ]));
    }

    public function save(User $actor, array $data): array
    {
        /** @var ItemFields $item */
        $item = $data['item'];
        /** @var list<VariantFields> $variants */
        $variants = $data['variants'];

        return $this->db->connection()->transaction(function () use ($actor, $item, $variants): array {
            $existing = $this->existingFor($item['name'], $variants);

            if ($existing !== null) {
                return ['skipped', $existing];
            }

            $fields = [
                'name' => $item['name'],
                'kind' => $item['kind'],
                'category_id' => $item['category'] === null ? null : $this->category($actor, $item['category']),
                'brand_id' => $item['brand'] === null ? null : $this->brand($actor, $item['brand']),
                'hsn_code' => $item['hsn_code'],
                'tax_rate_id' => $item['tax_rate_id'],
                'base_unit_id' => $item['base_unit_id'],
                'prices_include_tax' => $item['prices_include_tax'],
            ];
            $main = array_shift($variants) ?? throw new InvalidArgumentException('An item has at least one line.');
            $created = $this->items->create($actor, $fields, self::variantData($main), $main['barcode']);

            foreach ($variants as $variant) {
                $added = $this->items->addVariant($actor, $created, self::variantData($variant));

                if ($variant['barcode'] !== null) {
                    $this->items->addBarcode($actor, $added, $variant['barcode']);
                }
            }

            return ['created', $created->id];
        });
    }

    /**
     * What the file is checked against, a query each: units, tax rates,
     * categories, brands, the HSN codes it uses, and the items its SKUs,
     * names and barcodes may already be.
     *
     * @return array{units: array<string, Unit>, rates: array<string, array{id: string, name: string}>, categories: array<string, list<ItemCategory>>, brands: array<string, Brand>, hsn: array<string, array{code: string, kind: string, description: string, retired: bool}>, hsn_loaded: bool, by_sku: array<string, ItemVariant>, by_name: array<string, list<Item>>, barcodes: array<string, string>}
     */
    private function lookups(CsvFile $file): array
    {
        $cells = array_column($file->rows, 'cells');
        $units = [];

        foreach (Unit::query()->whereNull('archived_at')->get() as $unit) {
            foreach ([$unit->symbol, $unit->name, DefaultMasters::shownSymbol($unit->system_key, $unit->symbol), DefaultMasters::shownName('units', $unit->system_key, $unit->name), DefaultMasters::shownPlural($unit->system_key, $unit->name)] as $name) {
                $units[mb_strtolower($name)] ??= $unit;
            }
        }

        $rates = [];

        foreach ($this->taxRates->today() as $rate) {
            $found = ['id' => $rate['id'], 'name' => $rate['name']];

            // By its name, as saved or shown, or as the item form lists it
            // with today's rate ("Exempt (0%)").
            foreach ([$rate['stored_name'], $rate['name'], $rate['label'], TaxRateLabels::label($rate['stored_name'], $rate['rate_today'])] as $name) {
                $rates[mb_strtolower(self::cleanName($name))] ??= $found;
            }
        }

        $categories = [];

        foreach (ItemCategory::query()->whereNull('archived_at')->get() as $category) {
            $categories[mb_strtolower($category->name)][] = $category;
        }

        $brands = [];

        foreach (Brand::query()->whereNull('archived_at')->get() as $brand) {
            $brands[mb_strtolower($brand->name)] ??= $brand;
        }

        $hsn = array_values(array_filter(array_map(fn (array $row): string => (string) ItemService::hsnOrNull($row['hsn_code'] ?? null), $cells)));
        $skus = array_values(array_unique(array_filter(array_map(fn (array $row): string => (string) ItemService::skuOrNull($row['sku'] ?? null), $cells))));
        $names = array_values(array_unique(array_filter(array_map(fn (array $row): string => self::nameKey($row['name']), $cells))));
        $codes = [];

        foreach ($cells as $row) {
            try {
                if (($row['barcode'] ?? '') !== '') {
                    $codes[] = Barcodes::normalise($row['barcode'])['barcode'];
                }
            } catch (InvalidArgumentException) {
                // Said on its line.
            }
        }

        $active = ['barcodes' => fn ($query) => $query->whereNull('archived_at')];
        $bySku = $skus === [] ? [] : ItemVariant::query()
            ->whereIn('sku', $skus)
            ->whereNull('archived_at')
            ->with(['item', ...$active])
            ->get()
            ->keyBy(fn (ItemVariant $variant): string => (string) $variant->sku)
            ->all();
        $byName = [];

        if ($names !== []) {
            /** @var Collection<int, Item> $found */
            $found = Item::query()
                // Spelt any way: "Cotton Shirt" for a line's "Cotton shirt".
                ->whereIn($this->db->connection()->raw("lower(replace(name, ' ', ''))"), $names)
                ->whereNull('archived_at')
                ->with(['variants' => fn ($query) => $query->whereNull('archived_at')->orderBy('id'), 'variants.barcodes' => $active['barcodes']])
                ->orderBy('id')
                ->get();

            foreach ($found as $item) {
                $byName[self::nameKey($item->name)][] = $item;
            }
        }

        $barcodes = [];

        if ($codes !== []) {
            foreach (ItemBarcode::query()->whereIn('barcode', array_values(array_unique($codes)))->whereNull('archived_at')->with('variant.item:id,name')->get() as $barcode) {
                $barcodes[$barcode->barcode] = $barcode->variant->item->name;
            }
        }

        return [
            'units' => $units,
            'rates' => $rates,
            'categories' => $categories,
            'brands' => $brands,
            'hsn' => $this->hsn->findMany($hsn),
            'hsn_loaded' => $hsn === [] || $this->hsn->isLoaded(),
            'by_sku' => $bySku,
            'by_name' => $byName,
            'barcodes' => $barcodes,
        ];
    }

    /**
     * One line, read and checked on its own; null when it has errors.
     *
     * @param  array{line: int, cells: array<string, string>, extra: bool}  $row
     * @param  array<string, mixed>  $lookups
     * @return Line|null
     */
    private function line(array $row, array $lookups, LineErrors $errors, bool $default, bool $withCost): ?array
    {
        $n = $row['line'];
        $cells = $row['cells'];
        $add = fn (string $column, string $message) => $errors->add($n, $column, $message);

        if ($row['extra']) {
            $errors->add($n, null, (string) __('This line has more values than the file has columns. Check for a comma in a value that isn’t in quotes.'));
        }

        // A SKU may have letters ("12E3"), so only Excel's own shape counts.
        if (CsvFile::isExcelScientific($cells['sku'] ?? '')) {
            $add('sku', self::scientific());
        }

        if (CsvFile::isScientific($cells['barcode'] ?? '')) {
            $add('barcode', self::scientific());
        }

        $name = self::cleanName($cells['name']);

        if ($name === '' || mb_strlen($name) > Item::NAME_MAX) {
            $add('name', (string) __('Give the item a name of up to :max characters.', ['max' => Item::NAME_MAX]));
        }

        $kind = mb_strtolower($cells['kind'] ?? '');
        $kind = $kind === '' ? 'goods' : $kind;

        if (! in_array($kind, Item::KINDS, true)) {
            $add('kind', (string) __('Write goods or service, or leave it empty for goods.'));
        }

        /** @var array<string, Unit> $units */
        $units = $lookups['units'];
        $unit = $units[mb_strtolower($cells['unit'])] ?? null;

        if ($unit === null) {
            $add('unit', $cells['unit'] === ''
                ? (string) __('Enter the unit the item is counted in, such as kg or pcs.')
                : (string) __('There is no unit “:unit”. Use a unit’s symbol or name from Masters → Units, such as kg.', ['unit' => $cells['unit']]));
        }

        /** @var array<string, array{id: string, name: string}> $rates */
        $rates = $lookups['rates'];
        $rate = $rates[mb_strtolower(self::cleanName($cells['tax_rate']))] ?? null;

        if ($rate === null) {
            $add('tax_rate', $cells['tax_rate'] === ''
                ? (string) __('Enter the item’s tax rate, as named in Masters → Tax rates, such as GST 5%.')
                : (string) __('There is no tax rate “:rate”. Use a name from Masters → Tax rates, such as GST 5%.', ['rate' => $cells['tax_rate']]));
        }

        $hsn = ItemService::hsnOrNull($cells['hsn_code'] ?? null);

        if ($hsn !== null) {
            /** @var array<string, array{code: string, kind: string, description: string, retired: bool}> $codes */
            $codes = $lookups['hsn'];

            try {
                ItemService::assertHsnFound($hsn, $kind, $codes[HsnImport::normaliseCode($hsn) ?? ''] ?? null, (bool) $lookups['hsn_loaded']);
            } catch (InvalidArgumentException $e) {
                $add('hsn_code', $e->getMessage());
            }
        }

        $includesTax = null;

        try {
            $includesTax = self::yesNo($cells['prices_include_tax'] ?? '');
        } catch (InvalidArgumentException $e) {
            $add('prices_include_tax', $e->getMessage());
        }

        $sale = Rupees::toPaise($cells['sale_price']);
        $mrp = ($cells['mrp'] ?? '') === '' ? null : Rupees::toPaise($cells['mrp']);
        $cost = ! $withCost || ($cells['cost'] ?? '') === '' ? null : Rupees::toPaise($cells['cost']);

        foreach (['sale_price' => $sale === null, 'mrp' => ($cells['mrp'] ?? '') !== '' && $mrp === null, 'cost' => $withCost && ($cells['cost'] ?? '') !== '' && $cost === null] as $column => $wrong) {
            if ($wrong) {
                $add($column, (string) __('Enter an amount in rupees and paise, such as 49.50.'));
            }
        }

        $pricesIncludeTax = $includesTax ?? $default;

        if ($pricesIncludeTax && $sale !== null && ! ($mrp === null && ($cells['mrp'] ?? '') !== '')) {
            try {
                ItemService::assertWithinMrp($sale, $mrp);
            } catch (InvalidArgumentException $e) {
                $add('sale_price', $e->getMessage());
            }
        }

        $sku = ItemService::skuOrNull($cells['sku'] ?? null);

        if ($sku !== null && ! CsvFile::isExcelScientific($cells['sku'] ?? '') && ! ItemService::isSku($sku)) {
            $add('sku', (string) __('A SKU is up to 40 letters, digits or symbols, with no spaces.'));
        }

        $barcode = null;

        $code = $cells['barcode'] ?? '';

        if ($code !== '' && ! CsvFile::isScientific($code)) {
            try {
                $barcode = Barcodes::normalise($code)['barcode'];
            } catch (InvalidArgumentException $e) {
                $add('barcode', $e->getMessage());
            }
        }

        $options = [];

        for ($i = 1; $i <= self::OPTIONS; $i++) {
            $optionName = $cells["option{$i}_name"] ?? '';

            if ($optionName !== '' || ($cells["option{$i}_value"] ?? '') !== '') {
                $options[$optionName] = $cells["option{$i}_value"] ?? '';
            }
        }

        try {
            $options = ItemService::validOptions($options);
        } catch (InvalidArgumentException $e) {
            $add('option1_name', $e->getMessage());
        }

        $category = self::cleanName($cells['category'] ?? '');
        $brand = self::cleanName($cells['brand'] ?? '');

        if ($category !== '') {
            /** @var array<string, list<ItemCategory>> $categories */
            $categories = $lookups['categories'];

            if (mb_strlen($category) > ItemCategory::NAME_MAX) {
                $add('category', (string) __('Give the category a name of up to :max characters.', ['max' => ItemCategory::NAME_MAX]));
            } elseif (count($categories[mb_strtolower($category)] ?? []) > 1) {
                $add('category', (string) __('More than one category is called “:name”. Rename one of them in Masters → Categories and brands first.', ['name' => $category]));
            }
        }

        if ($brand !== '' && mb_strlen($brand) > Brand::NAME_MAX) {
            $add('brand', (string) __('Give the brand a name of up to :max characters.', ['max' => Brand::NAME_MAX]));
        }

        if ($errors->onLine($n) || $unit === null || $rate === null || $sale === null) {
            return null;
        }

        $variant = ['line' => $n, 'sku' => $sku, 'options' => $options, 'mrp_paise' => $mrp, 'sale_price_paise' => $sale, 'barcode' => $barcode];

        if ($withCost) {
            $variant['cost_paise'] = $cost;
        }

        return [
            'line' => $n,
            'item' => [
                'name' => $name,
                'kind' => $kind,
                'base_unit_id' => $unit->id,
                'tax_rate_id' => $rate['id'],
                'hsn_code' => $hsn,
                'prices_include_tax' => $pricesIncludeTax,
                'category' => $category === '' ? null : $category,
                'brand' => $brand === '' ? null : $brand,
            ],
            'variant' => $variant,
            'shown' => [
                'unit' => DefaultMasters::shownSymbol($unit->system_key, $unit->symbol),
                'tax_rate' => $rate['name'],
            ],
        ];
    }

    /**
     * Lines of one item are spelt alike and agree; each variant has its own
     * options; no SKU or barcode is on two lines, or already on another item.
     *
     * @param  array<string, non-empty-list<Line>>  $groups
     */
    private function checkAcrossLines(array $groups, LineErrors $errors): void
    {
        $skus = [];
        $codes = [];

        foreach ($groups as $group) {
            $first = $group[0];
            $name = $first['item']['name'];
            $spelling = false;

            foreach ($group as $line) {
                if ($line['item']['name'] !== $name) {
                    $errors->add($line['line'], 'name', (string) __('Lines :first and :line spell “:name” differently: use one spelling.', [
                        'first' => $first['line'],
                        'line' => $line['line'],
                        'name' => $name,
                    ]));
                    $spelling = true;
                }
            }

            // Whether they are one item is unclear until they agree.
            if ($spelling) {
                continue;
            }

            foreach ($group as $line) {
                foreach (self::ITEM_COLUMNS as $field => $column) {
                    $mine = $line['item'][$field];
                    $theirs = $first['item'][$field];

                    if (is_string($mine) && is_string($theirs) ? mb_strtolower($mine) !== mb_strtolower($theirs) : $mine !== $theirs) {
                        $errors->add($line['line'], $column, (string) __('Line :first is also “:name”, with a different :column. The lines of one item share its kind, unit, tax rate, HSN code, category, brand and whether prices include tax.', [
                            'first' => $first['line'],
                            'name' => $name,
                            'column' => $column,
                        ]));
                    }
                }

                if (count($group) > 1 && $line['variant']['options'] === []) {
                    $errors->add($line['line'], 'option1_name', (string) __('“:name” is on more than one line, so each line is a variant and needs its options, such as Size: M.', ['name' => $name]));
                }

                foreach ($group as $other) {
                    if ($other['line'] < $line['line'] && $line['variant']['options'] !== [] && self::sameOptions($other['variant']['options'], $line['variant']['options'])) {
                        $errors->add($line['line'], 'option1_name', (string) __('Line :line is the same variant of “:name”. Give each variant different options.', ['line' => $other['line'], 'name' => $name]));

                        break;
                    }
                }

                $sku = $line['variant']['sku'];

                if ($sku !== null) {
                    if (isset($skus[$sku])) {
                        $errors->add($line['line'], 'sku', (string) __('This SKU is also on line :line.', ['line' => $skus[$sku]]));
                    }

                    $skus[$sku] ??= $line['line'];
                }

                $code = $line['variant']['barcode'];

                if ($code !== null) {
                    if (isset($codes[$code])) {
                        $errors->add($line['line'], 'barcode', (string) __('This barcode is also on line :line.', ['line' => $codes[$code]]));
                    }

                    $codes[$code] ??= $line['line'];
                }
            }
        }
    }

    /**
     * The item to create or skip from its lines, once they are all right.
     *
     * @param  non-empty-list<Line>  $group
     * @param  array<string, mixed>  $lookups
     * @return array{first_line: int, last_line: int, skip: bool, existing_id: string|null, differs: list<string>, data: array<string, mixed>}|null
     */
    private function record(string $name, array $group, array $lookups, LineErrors $errors, bool $withCost): ?array
    {
        $lines = array_column($group, 'line');
        $wrong = array_filter($lines, fn (int $line): bool => $errors->onLine($line));

        if ($wrong !== []) {
            return null;
        }

        /** @var array<string, ItemVariant> $bySku */
        $bySku = $lookups['by_sku'];
        /** @var array<string, list<Item>> $byName */
        $byName = $lookups['by_name'];
        $named = $byName[self::nameKey($name)] ?? [];
        $exact = array_values(array_filter($named, fn (Item $item): bool => $item->name === $name));
        $matches = [];

        foreach ($group as $line) {
            $matches[$line['line']] = $this->match($line['variant'], $bySku, $exact);
        }

        $found = array_filter($matches);
        $items = array_values(array_unique(array_map(fn (ItemVariant $variant): string => $variant->item_id, $found)));

        if ($found === []) {
            if ($exact !== []) {
                $errors->add($group[0]['line'], 'name', (string) __('An item called “:name” is already in use, without these variants. Give this item another name, or add the variants on its page.', ['name' => $name]));

                return null;
            }

            if ($named !== []) {
                $errors->add($group[0]['line'], 'name', (string) __('There’s already an item “:item”, spelt differently. Use that spelling if this is the same item, or choose a different name.', ['item' => $named[0]->name]));

                return null;
            }

            /** @var array<string, string> $barcodes */
            $barcodes = $lookups['barcodes'];

            foreach ($group as $line) {
                $code = $line['variant']['barcode'];

                if ($code !== null && isset($barcodes[$code])) {
                    $errors->add($line['line'], 'barcode', (string) __('This barcode is already on “:item”. Archive it there first.', ['item' => $barcodes[$code]]));
                }
            }

            if (array_filter($lines, fn (int $line): bool => $errors->onLine($line)) !== []) {
                return null;
            }

            return [
                'first_line' => min($lines),
                'last_line' => max($lines),
                'skip' => false,
                'existing_id' => null,
                'differs' => [],
                'data' => self::data($group),
            ];
        }

        if (count($found) < count($group) || count($items) > 1) {
            foreach ($group as $line) {
                if ($matches[$line['line']] === null) {
                    $errors->add($line['line'], 'option1_name', (string) __('“:name” is already in use without this variant. Add the variant on the item’s page, or leave this line out.', ['name' => $name]));
                } elseif (count($items) > 1) {
                    $errors->add($line['line'], 'sku', (string) __('The lines of “:name” match variants of different items.', ['name' => $name]));
                }
            }

            return null;
        }

        $differs = [];

        foreach ($group as $line) {
            $variant = $found[$line['line']];
            $differs = [...$differs, ...$this->differences($line, $variant, $lookups, $withCost)];
        }

        return [
            'first_line' => min($lines),
            'last_line' => max($lines),
            'skip' => true,
            'existing_id' => $items[0],
            'differs' => array_values(array_unique($differs)),
            'data' => self::data($group),
        ];
    }

    /**
     * The variant in use a line is: by SKU, else by the item's name and the
     * variant's options.
     *
     * @param  VariantFields  $variant
     * @param  array<string, ItemVariant>  $bySku
     * @param  array<int, Item>  $named
     */
    private function match(array $variant, array $bySku, array $named): ?ItemVariant
    {
        if ($variant['sku'] !== null && isset($bySku[$variant['sku']])) {
            return $bySku[$variant['sku']];
        }

        foreach ($named as $item) {
            foreach ($item->variants as $existing) {
                if (self::sameOptions($existing->options, $variant['options'])) {
                    return $existing->setRelation('item', $item);
                }
            }
        }

        return null;
    }

    /**
     * The columns where a skipped line differs from what is saved: names
     * only, so the preview can say "different prices in the file".
     *
     * @param  Line  $line
     * @param  array<string, mixed>  $lookups
     * @return list<string>
     */
    private function differences(array $line, ItemVariant $variant, array $lookups, bool $withCost): array
    {
        $item = $variant->item;
        $file = $line['item'];
        $mine = $line['variant'];
        /** @var array<string, list<ItemCategory>> $categories */
        $categories = $lookups['categories'];
        /** @var array<string, Brand> $brands */
        $brands = $lookups['brands'];
        $category = $file['category'] === null ? null : ($categories[mb_strtolower($file['category'])][0] ?? null);
        $brand = $file['brand'] === null ? null : ($brands[mb_strtolower($file['brand'])] ?? null);
        $categoryId = $file['category'] === null ? null : ($category->id ?? 'new');
        $brandId = $file['brand'] === null ? null : ($brand->id ?? 'new');

        $differs = [
            'name' => $item->name !== $file['name'],
            'kind' => $item->kind !== $file['kind'],
            'unit' => $item->base_unit_id !== $file['base_unit_id'],
            'tax_rate' => $item->tax_rate_id !== $file['tax_rate_id'],
            'hsn_code' => $item->hsn_code !== $file['hsn_code'],
            'prices_include_tax' => $item->prices_include_tax !== $file['prices_include_tax'],
            'category' => $item->category_id !== $categoryId,
            'brand' => $item->brand_id !== $brandId,
            'sku' => $mine['sku'] !== null && $variant->sku !== $mine['sku'],
            'option1_name' => ! self::sameOptions($variant->options, $mine['options']),
            'sale_price' => $variant->sale_price_paise !== $mine['sale_price_paise'],
            'mrp' => $variant->mrp_paise !== $mine['mrp_paise'],
            'cost' => $withCost && ($mine['cost_paise'] ?? null) !== null && $variant->cost_paise !== $mine['cost_paise'],
            'barcode' => $mine['barcode'] !== null && ! $variant->barcodes->contains('barcode', $mine['barcode']),
        ];

        return array_keys(array_filter($differs));
    }

    /**
     * At saving: whether the item has been added since the preview, by
     * each line's SKU or the name and options. Its ID if so.
     *
     * @param  list<VariantFields>  $variants
     */
    private function existingFor(string $name, array $variants): ?string
    {
        $skus = array_values(array_filter(array_column($variants, 'sku')));
        $bySku = $skus === [] ? [] : ItemVariant::query()->whereIn('sku', $skus)->whereNull('archived_at')->with('item')->get()->keyBy(fn (ItemVariant $variant): string => (string) $variant->sku)->all();
        $named = Item::query()->where('name', $name)->whereNull('archived_at')->with(['variants' => fn ($query) => $query->whereNull('archived_at')])->get()->all();

        foreach ($variants as $variant) {
            $found = $this->match($variant, $bySku, $named);

            if ($found !== null) {
                return $found->item_id;
            }
        }

        return null;
    }

    private function category(User $actor, string $name): string
    {
        $found = ItemCategory::query()->whereNull('archived_at')->whereRaw('lower(name) = lower(?)', [$name])->orderBy('id')->value('id');

        return is_string($found) ? $found : $this->catalogue->createCategory($actor, $name)->id;
    }

    private function brand(User $actor, string $name): string
    {
        $found = Brand::query()->whereNull('archived_at')->whereRaw('lower(name) = lower(?)', [$name])->orderBy('id')->value('id');

        return is_string($found) ? $found : $this->catalogue->createBrand($actor, $name)->id;
    }

    /**
     * @param  list<Line>  $group
     * @return array<string, mixed>
     */
    private static function data(array $group): array
    {
        return [
            'item' => $group[0]['item'],
            'variants' => array_column($group, 'variant'),
            'shown' => $group[0]['shown'],
        ];
    }

    /**
     * @param  VariantFields  $variant
     * @return array{sku: string|null, options: array<string, string>, mrp_paise: int|null, sale_price_paise: int, cost_paise?: int|null}
     */
    private static function variantData(array $variant): array
    {
        $data = [
            'sku' => $variant['sku'],
            'options' => $variant['options'],
            'mrp_paise' => $variant['mrp_paise'],
            'sale_price_paise' => $variant['sale_price_paise'],
        ];

        if (array_key_exists('cost_paise', $variant)) {
            $data['cost_paise'] = $variant['cost_paise'];
        }

        return $data;
    }

    /**
     * @param  array<string, string>  $a
     * @param  array<string, string>  $b
     */
    private static function sameOptions(array $a, array $b): bool
    {
        ksort($a);
        ksort($b);

        return $a === $b;
    }

    public static function cleanName(string $name): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', $name));
    }

    /** A name without capitals or spaces: "Cotton Shirt" is "cottonshirt". */
    public static function nameKey(string $name): string
    {
        return mb_strtolower((string) preg_replace('/\s+/u', '', $name));
    }

    /**
     * Yes or no (or y, n), or null when empty.
     *
     * @throws InvalidArgumentException with a translated reason
     */
    public static function yesNo(string $value): ?bool
    {
        return match (mb_strtolower(trim($value))) {
            '' => null,
            'yes', 'y' => true,
            'no', 'n' => false,
            default => throw new InvalidArgumentException((string) __('Write yes or no.')),
        };
    }

    public static function scientific(): string
    {
        return (string) __('Excel has turned this number into scientific notation, which loses its digits. Format the column as Text in Excel, type the values again, and save the file again.');
    }
}
