<?php

declare(strict_types=1);

namespace App\Imports;

use App\Accounting\PostingService;
use App\Authorization\PermissionCatalogue;
use App\Items\Barcodes;
use App\Items\ItemAccess;
use App\Items\ItemService;
use App\Masters\DefaultMasters;
use App\Models\Branch;
use App\Models\Company;
use App\Models\Godown;
use App\Models\Item;
use App\Models\ItemBarcode;
use App\Models\ItemPack;
use App\Models\ItemVariant;
use App\Models\StockMove;
use App\Models\Unit;
use App\Models\User;
use App\Stock\OpeningStock;
use App\Stock\Quantity;
use App\Stock\StockAccess;
use App\Stock\StockLines;
use App\Support\Decimal;
use App\Support\FieldErrors;
use App\Support\Ratio;
use App\Support\Rupees;
use Illuminate\Database\DatabaseManager;
use InvalidArgumentException;

/**
 * Opening stock from a CSV file (ADR 0033, amendment of 20 Dec 2026),
 * posted through OpeningStock as the page posts it: dated the day the books
 * begin, into each branch's main godown.
 *
 *  - Each line names a branch by its code (or none, with one branch), an
 *    item by its SKU, a barcode, or its name and options, a quantity in its
 *    base unit or one of its packs, and a rate per unit written.
 *  - A rate needs see_cost_and_margin. Without one, the saved cost per base
 *    unit is used; a line without a saved cost is a problem.
 *  - One voucher per branch, of up to 500 lines; a longer branch is posted
 *    in parts, each whole (StopsOnFailure).
 *  - Goods only, never archived; quantities follow the unit's decimals, as
 *    on the page (StockLines). The books' first day must be open.
 *  - Lines for a variant that already has opening stock at that branch add
 *    to it: the check counts them, and confirming needs a tick.
 *
 * @phpstan-type Line array{line: int, variant_id: string, pack_id: string|null, quantity: string, rate: string, item: string, options: array<string, string>, quantity_shown: string, base_shown: string, value_paise: int, saved_cost: bool, again: bool}
 */
final readonly class OpeningStockImport implements StopsOnFailure
{
    public function __construct(
        private OpeningStock $opening,
        private OpeningEntries $entries,
        private StockAccess $stock,
        private ItemAccess $items,
        private PermissionCatalogue $permissions,
        private DatabaseManager $db,
    ) {}

    public function permission(): string
    {
        return StockAccess::PERMISSION;
    }

    public function columns(): array
    {
        $columns = ['branch', 'sku', 'barcode', 'item'];

        for ($n = 1; $n <= ItemImport::OPTIONS; $n++) {
            $columns[] = "option{$n}_name";
            $columns[] = "option{$n}_value";
        }

        return [...$columns, 'quantity', 'unit', 'rate'];
    }

    public function required(): array
    {
        return ['quantity'];
    }

    public function preview(User $actor, CsvFile $file): Preview
    {
        $errors = new LineErrors;
        $seeCost = $this->items->canSeeCost($actor);

        if (! $seeCost && array_filter(array_column(array_column($file->rows, 'cells'), 'rate'), fn (string $rate): bool => $rate !== '') !== []) {
            $errors->add(null, 'rate', (string) __('Your role doesn’t allow “:limit”, so leave the rate column empty, or take it out: the saved cost is used.', [
                'limit' => __((string) config('permissions.limits.see_cost_and_margin.label')),
            ]));
        }

        $branches = array_values(Branch::query()->whereNull('archived_at')->orderBy('name')->orderBy('id')->get()->all());
        $companies = $branches === [] ? [] : Company::query()->whereIn('id', array_values(array_unique(array_map(fn (Branch $branch): string => $branch->company_id, $branches))))->get()->keyBy('id')->all();
        $byCode = [];
        $byId = [];

        foreach ($branches as $branch) {
            $byCode[$branch->code] = $branch;
            $byId[$branch->id] = $branch;
        }

        $books = $this->entries->books(array_values($companies));
        $lookups = $this->lookups($file);
        $refused = [];
        /** @var array<string, list<Line>> $byBranch */
        $byBranch = [];

        foreach ($file->rows as $row) {
            $n = $row['line'];
            $cells = $row['cells'];
            $branch = $this->branch($cells['branch'] ?? '', $branches, $byCode, $n, $errors);

            if ($branch !== null && ! array_key_exists($branch->id, $refused)) {
                $refused[$branch->id] = $this->branchRefused($actor, $branch, $companies[$branch->company_id], $books, $n, $errors);
            }

            $line = $this->line($n, $cells, $lookups, $seeCost, $errors);

            if ($branch !== null && $line !== null && ! $refused[$branch->id]) {
                $byBranch[$branch->id][] = $line;
            }
        }

        $byBranch = $this->markAgain($byBranch);
        $records = [];
        $totals = [];
        $again = 0;

        foreach ($byBranch as $branchId => $lines) {
            $branch = $byId[$branchId];
            $value = 0;
            $savedCost = 0;
            $branchAgain = 0;

            foreach ($lines as $line) {
                $value += $line['value_paise'];
                $savedCost += $line['saved_cost'] ? 1 : 0;
                $branchAgain += $line['again'] ? 1 : 0;
            }

            foreach (OpeningEntries::parts($lines, $file->name) as $part) {
                $records[] = [
                    'first_line' => $part['first_line'],
                    'last_line' => $part['last_line'],
                    'skip' => false,
                    'existing_id' => null,
                    'differs' => [],
                    'data' => [
                        'branch_id' => $branch->id,
                        'branch' => $branch->name,
                        'code' => $branch->code,
                        'company' => $companies[$branch->company_id]->name,
                        'entry_id' => $part['entry_id'],
                        'narration' => $part['narration'],
                        'part' => $part['part'],
                        'parts' => $part['parts'],
                        'value_paise' => array_sum(array_column($part['lines'], 'value_paise')),
                        'lines' => $part['lines'],
                    ],
                ];
            }

            $totals[] = [
                'branch' => $branch->name,
                'code' => $branch->code,
                'company' => $companies[$branch->company_id]->name,
                'lines' => count($lines),
                'saved_cost' => $savedCost,
                'again' => $branchAgain,
                'value_paise' => $value,
            ];
            $again += $branchAgain;
        }

        usort($records, fn (array $a, array $b): int => $a['first_line'] <=> $b['first_line']);

        return new Preview($records, $errors, notes: array_filter(['again' => $again]), totals: $totals);
    }

    public function save(User $actor, array $data): array
    {
        $branch = Branch::query()->find(self::text($data['branch_id'] ?? null))
            ?? throw new InvalidArgumentException((string) __('This branch can no longer be found.'));
        $lines = is_array($data['lines'] ?? null) ? array_values($data['lines']) : [];
        $narration = self::text($data['narration'] ?? null);

        try {
            $voucher = $this->opening->post($actor, $branch, self::text($data['entry_id'] ?? null), $lines, $narration === '' ? null : $narration);
        } catch (FieldErrors $e) {
            throw new InvalidArgumentException(OpeningEntries::onLines($e, $lines));
        }

        return ['created', $voucher->id];
    }

    /**
     * @param  list<Branch>  $branches
     * @param  array<string, Branch>  $byCode
     */
    private function branch(string $code, array $branches, array $byCode, int $n, LineErrors $errors): ?Branch
    {
        $code = mb_strtoupper(trim($code));

        if ($code === '') {
            if (count($branches) === 1) {
                return $branches[0];
            }

            $errors->add($n, 'branch', $branches === []
                ? (string) __('This business has no branch in use.')
                : (string) __('Write the branch’s code, such as :code: this business has more than one branch.', ['code' => $branches[0]->code]));

            return null;
        }

        $branch = $byCode[$code] ?? null;

        if ($branch === null) {
            $errors->add($n, 'branch', (string) __('No branch in use has the code “:code”.', ['code' => $code]));
        }

        return $branch;
    }

    /**
     * Whether a branch can't take opening stock from this user now; said
     * once, on its first line.
     *
     * @param  array<string, array{begin: string|null, locked: bool}>  $books
     */
    private function branchRefused(User $actor, Branch $branch, Company $company, array $books, int $n, LineErrors $errors): bool
    {
        if (! $this->stock->canAdjust($actor, $branch)) {
            $errors->add($n, 'branch', (string) __('You need the permission “:permission” at :branch.', [
                'permission' => __($this->permissions->tenantPermissions()[StockAccess::PERMISSION] ?? StockAccess::PERMISSION),
                'branch' => $branch->name,
            ]));

            return true;
        }

        $book = $books[$branch->company_id] ?? ['begin' => null, 'locked' => false];
        $refusal = OpeningEntries::bookRefusal($book, $company->name);

        if ($refusal !== null) {
            $errors->add($n, 'branch', $refusal, $book['locked'] ? 'financial_years' : null);

            return true;
        }

        return false;
    }

    /**
     * One line, read and checked on its own; null when it has problems.
     *
     * @param  array<string, string>  $cells
     * @param  array{by_sku: array<string, ItemVariant>, by_barcode: array<string, ItemBarcode>, by_name: array<string, list<Item>>, packs: array<string, list<ItemPack>>, units: array<string, Unit>}  $lookups
     * @return Line|null
     */
    private function line(int $n, array $cells, array $lookups, bool $seeCost, LineErrors $errors): ?array
    {
        $before = $errors->count();
        $add = function (string $column, string $message) use ($errors, $n): void {
            $errors->add($n, $column, $message);
        };
        [$variant, $column, $barcodePack] = $this->variant($cells, $lookups, $add);

        if ($variant === null) {
            return null;
        }

        $item = $variant->item;

        if ($item->kind !== 'goods') {
            $add($column, (string) __('“:name” is a service, so it has no stock.', ['name' => $item->name]));

            return null;
        }

        if ($item->archived_at !== null || $variant->archived_at !== null) {
            $add($column, (string) __('“:name” is archived. Restore it, or leave this line out.', ['name' => $item->name]));

            return null;
        }

        $base = $lookups['units'][$item->base_unit_id];
        $pack = $this->pack(trim($cells['unit'] ?? ''), $item, $base, $barcodePack, $lookups, $add);

        if ($pack === false) {
            return null;
        }

        $typed = $cells['quantity'] ?? '';

        try {
            $milli = StockLines::baseQuantity($typed, $pack?->factor, $base);
        } catch (InvalidArgumentException $e) {
            $add('quantity', $e->getMessage());

            return null;
        }

        $quantity = (string) Decimal::parse($typed, StockLines::QUANTITY_DIGITS, 3);
        $rate = $seeCost ? trim($cells['rate'] ?? '') : '';
        $value = $this->value($rate, $quantity, $milli, $variant, $seeCost, $add);

        if ($value === null || $errors->count() > $before) {
            return null;
        }

        $unit = $pack === null ? $base : $lookups['units'][$pack->unit_id];

        return [
            'line' => $n,
            // What OpeningStock::post reads.
            'variant_id' => $variant->id,
            'pack_id' => $pack?->id,
            'quantity' => $quantity,
            'rate' => $rate,
            // What the check shows.
            'item' => $item->name,
            'options' => $variant->options,
            'quantity_shown' => Quantity::shown(Decimal::scaled($quantity, 3), $unit->system_key, $unit->symbol),
            'base_shown' => Quantity::shown($milli, $base->system_key, $base->symbol),
            'value_paise' => $value,
            'saved_cost' => $rate === '',
            'again' => false,
        ];
    }

    /**
     * The variant a line names: by SKU, else barcode, else the item's name
     * and the variant's options. With the column that named it, and the
     * pack a pack's barcode is for.
     *
     * @param  array<string, string>  $cells
     * @param  array{by_sku: array<string, ItemVariant>, by_barcode: array<string, ItemBarcode>, by_name: array<string, list<Item>>, packs: array<string, list<ItemPack>>, units: array<string, Unit>}  $lookups
     * @param  \Closure(string, string): void  $add
     * @return array{0: ItemVariant|null, 1: string, 2: ItemPack|null}
     */
    private function variant(array $cells, array $lookups, \Closure $add): array
    {
        $sku = $cells['sku'] ?? '';
        $barcode = $cells['barcode'] ?? '';
        $name = ItemImport::cleanName($cells['item'] ?? '');

        if ($sku !== '') {
            if (CsvFile::isScientific($sku)) {
                $add('sku', ItemImport::scientific());

                return [null, 'sku', null];
            }

            $variant = $lookups['by_sku'][(string) ItemService::skuOrNull($sku)] ?? null;

            if ($variant === null) {
                $add('sku', (string) __('No item has the SKU “:sku”.', ['sku' => (string) ItemService::skuOrNull($sku)]));
            }

            return [$variant, 'sku', null];
        }

        if ($barcode !== '') {
            if (CsvFile::isScientific($barcode)) {
                $add('barcode', ItemImport::scientific());

                return [null, 'barcode', null];
            }

            try {
                $code = Barcodes::normalise($barcode)['barcode'];
            } catch (InvalidArgumentException $e) {
                $add('barcode', $e->getMessage());

                return [null, 'barcode', null];
            }

            $found = $lookups['by_barcode'][$code] ?? null;

            if ($found === null) {
                $add('barcode', (string) __('No item has the barcode “:barcode”.', ['barcode' => $code]));

                return [null, 'barcode', null];
            }

            $pack = $found->pack_id === null ? null : $this->packById($found->pack_id, $found->variant->item_id, $lookups);

            return [$found->variant, 'barcode', $pack];
        }

        if ($name === '') {
            $add('sku', (string) __('Say which item: write its sku, its barcode, or its name (with its options, if it has variants).'));

            return [null, 'sku', null];
        }

        $named = $lookups['by_name'][ItemImport::nameKey($name)] ?? [];
        usort($named, fn (Item $a, Item $b): int => ($a->archived_at === null ? 0 : 1) <=> ($b->archived_at === null ? 0 : 1));
        $item = $named[0] ?? null;

        if ($item === null) {
            $add('item', (string) __('No item is called “:name”. Import items first, or check the spelling.', ['name' => $name]));

            return [null, 'item', null];
        }

        $options = [];

        for ($i = 1; $i <= ItemImport::OPTIONS; $i++) {
            $optionName = $cells["option{$i}_name"] ?? '';

            if ($optionName !== '' || ($cells["option{$i}_value"] ?? '') !== '') {
                $options[$optionName] = $cells["option{$i}_value"] ?? '';
            }
        }

        try {
            $options = ItemService::validOptions($options);
        } catch (InvalidArgumentException $e) {
            $add('option1_name', $e->getMessage());

            return [null, 'option1_name', null];
        }

        $variants = $item->variants->all();
        $active = array_values(array_filter($variants, fn (ItemVariant $v): bool => $v->archived_at === null));

        if ($options === []) {
            if (count($active) === 1) {
                return [$active[0]->setRelation('item', $item), 'item', null];
            }

            $add('option1_name', (string) __('“:name” has variants. Add the options of the one you mean, such as Size and M, or write its sku.', ['name' => $item->name]));

            return [null, 'option1_name', null];
        }

        ksort($options);

        foreach ($variants as $variant) {
            $mine = $variant->options;
            ksort($mine);

            if ($mine === $options) {
                return [$variant->setRelation('item', $item), 'option1_name', null];
            }
        }

        $add('option1_name', (string) __('“:name” has no variant with these options.', ['name' => $item->name]));

        return [null, 'option1_name', null];
    }

    /**
     * The pack a line is counted in: none for the base unit (or no unit
     * written, unless the line names a pack's barcode); false when the unit
     * isn't the item's.
     *
     * @param  array{by_sku: array<string, ItemVariant>, by_barcode: array<string, ItemBarcode>, by_name: array<string, list<Item>>, packs: array<string, list<ItemPack>>, units: array<string, Unit>}  $lookups
     * @param  \Closure(string, string): void  $add
     */
    private function pack(string $typed, Item $item, Unit $base, ?ItemPack $barcodePack, array $lookups, \Closure $add): ItemPack|false|null
    {
        if ($typed === '') {
            return $barcodePack;
        }

        if (self::unitIs($base, $typed)) {
            return null;
        }

        $packs = $lookups['packs'][$item->id] ?? [];
        $matching = array_values(array_filter($packs, fn (ItemPack $pack): bool => self::unitIs($lookups['units'][$pack->unit_id], $typed)));

        if (count($matching) === 1) {
            return $matching[0];
        }

        $baseSymbol = DefaultMasters::shownSymbol($base->system_key, $base->symbol);

        if ($matching === []) {
            $add('unit', (string) __('“:unit” isn’t a unit of “:name”. Use :units.', [
                'unit' => $typed,
                'name' => $item->name,
                'units' => implode(', ', [$baseSymbol, ...array_map(fn (ItemPack $pack): string => self::packLabel($pack, $lookups['units'][$pack->unit_id], $base), $packs)]),
            ]));

            return false;
        }

        $add('unit', (string) __('“:name” has more than one pack in :unit. Write this line in :base instead.', ['name' => $item->name, 'unit' => $typed, 'base' => $baseSymbol]));

        return false;
    }

    /**
     * The line's value in paise, as OpeningStock works it out; null when
     * it can't be.
     *
     * @param  \Closure(string, string): void  $add
     */
    private function value(string $rate, string $quantity, int $baseMilli, ItemVariant $variant, bool $seeCost, \Closure $add): ?int
    {
        if ($rate !== '') {
            $paise = Rupees::toPaise($rate);

            if ($paise === null) {
                $add('rate', (string) __('Enter a rate in rupees, such as 12.50.'));

                return null;
            }

            $value = Ratio::halfUp($paise, Decimal::scaled($quantity, 3), 1000);
        } else {
            $cost = $variant->cost_paise;

            if ($cost === null || $cost === 0) {
                $add('rate', $seeCost
                    ? (string) __('No saved cost: add a rate, or set the item’s cost first.')
                    : (string) __('No saved cost: set the item’s cost first, or ask someone who can see costs to add a rate.'));

                return null;
            }

            $value = Ratio::halfUp($cost, $baseMilli, 1000);
        }

        if ($value <= 0) {
            $add('rate', (string) __('Enter a rate above zero.'));

            return null;
        }

        if ($value > PostingService::MAX_PAISE) {
            $add('rate', (string) __('That line is worth more than one voucher can hold. Split it over more lines.'));

            return null;
        }

        return $value;
    }

    /**
     * Marks the lines for a variant that already has opening stock at its
     * branch (not reversed): importing adds to it. Two queries.
     *
     * @param  array<string, list<Line>>  $byBranch
     * @return array<string, list<Line>>
     */
    private function markAgain(array $byBranch): array
    {
        $variantIds = [];

        foreach ($byBranch as $lines) {
            foreach ($lines as $line) {
                $variantIds[$line['variant_id']] = true;
            }
        }

        if ($variantIds === []) {
            return $byBranch;
        }

        $godowns = Godown::query()->whereIn('branch_id', array_keys($byBranch))->pluck('branch_id', 'id')->all();

        if ($godowns === []) {
            return $byBranch;
        }

        $opened = [];
        $moves = StockMove::query()
            ->whereIn('godown_id', array_keys($godowns))
            ->whereIn('variant_id', array_keys($variantIds))
            ->whereHas('voucher', fn ($query) => $query->where('kind', 'opening_stock')->whereDoesntHave('reversal'))
            ->get(['godown_id', 'variant_id']);

        foreach ($moves as $move) {
            $opened[$godowns[$move->godown_id].'|'.$move->variant_id] = true;
        }

        $marked = [];

        foreach ($byBranch as $branchId => $lines) {
            $marked[$branchId] = array_map(function (array $line) use ($opened, $branchId): array {
                $line['again'] = isset($opened[$branchId.'|'.$line['variant_id']]);

                return $line;
            }, $lines);
        }

        return $marked;
    }

    /**
     * Everything the lines name, whatever the file's length: at most eight
     * queries.
     *
     * @return array{by_sku: array<string, ItemVariant>, by_barcode: array<string, ItemBarcode>, by_name: array<string, list<Item>>, packs: array<string, list<ItemPack>>, units: array<string, Unit>}
     */
    private function lookups(CsvFile $file): array
    {
        $cells = array_column($file->rows, 'cells');
        $skus = [];
        $codes = [];
        $names = [];

        foreach ($cells as $row) {
            $sku = ItemService::skuOrNull($row['sku'] ?? null);

            if ($sku !== null && ! CsvFile::isScientific($sku)) {
                $skus[$sku] = true;
            }

            if (($row['barcode'] ?? '') !== '') {
                try {
                    $codes[Barcodes::normalise($row['barcode'])['barcode']] = true;
                } catch (InvalidArgumentException) {
                    // Said on its line.
                }
            }

            $name = ItemImport::nameKey($row['item'] ?? '');

            if ($name !== '') {
                $names[$name] = true;
            }
        }

        $bySku = $skus === [] ? [] : ItemVariant::query()
            ->whereIn('sku', array_keys($skus))
            ->with('item')
            // One in use wins over an archived one with the same SKU.
            ->orderByRaw('archived_at IS NULL')
            ->orderBy('id')
            ->get()
            ->keyBy(fn (ItemVariant $variant): string => (string) $variant->sku)
            ->all();
        $byBarcode = $codes === [] ? [] : ItemBarcode::query()
            ->whereIn('barcode', array_map('strval', array_keys($codes)))
            ->whereNull('archived_at')
            ->with('variant.item')
            ->get()
            ->keyBy('barcode')
            ->all();
        $byName = [];
        $itemIds = [];

        if ($names !== []) {
            $found = Item::query()
                // Spelt any way: "Toor Dal" for a line's "Toor dal".
                ->whereIn($this->db->connection()->raw("lower(replace(name, ' ', ''))"), array_map('strval', array_keys($names)))
                ->with(['variants' => fn ($query) => $query->orderBy('id')])
                ->orderBy('id')
                ->get();

            foreach ($found as $item) {
                $byName[ItemImport::nameKey($item->name)][] = $item;
                $itemIds[$item->id] = true;
            }
        }

        foreach ($bySku as $variant) {
            $itemIds[$variant->item_id] = true;
        }

        foreach ($byBarcode as $barcode) {
            $itemIds[$barcode->variant->item_id] = true;
        }

        $packs = [];

        if ($itemIds !== []) {
            foreach (ItemPack::query()->whereIn('item_id', array_keys($itemIds))->whereNull('archived_at')->orderBy('id')->get() as $pack) {
                $packs[$pack->item_id][] = $pack;
            }
        }

        return [
            'by_sku' => $bySku,
            'by_barcode' => $byBarcode,
            'by_name' => $byName,
            'packs' => $packs,
            'units' => Unit::query()->get()->keyBy('id')->all(),
        ];
    }

    /**
     * @param  array{packs: array<string, list<ItemPack>>}  $lookups
     */
    private function packById(string $packId, string $itemId, array $lookups): ?ItemPack
    {
        foreach ($lookups['packs'][$itemId] ?? [] as $pack) {
            if ($pack->id === $packId) {
                return $pack;
            }
        }

        return null;
    }

    /** Whether a unit is written $typed: its symbol or name, either language, any capitals. */
    public static function unitIs(Unit $unit, string $typed): bool
    {
        $typed = mb_strtolower(trim($typed));

        return in_array($typed, array_map(mb_strtolower(...), [
            $unit->symbol,
            $unit->name,
            DefaultMasters::shownSymbol($unit->system_key, $unit->symbol),
            DefaultMasters::shownName('units', $unit->system_key, $unit->name),
        ]), true);
    }

    /** "bag (30 kg)": a pack's unit and what it holds. */
    public static function packLabel(ItemPack $pack, Unit $unit, Unit $base): string
    {
        return DefaultMasters::shownSymbol($unit->system_key, $unit->symbol).' ('.Quantity::shown(Decimal::scaled($pack->factor, 3), $base->system_key, $base->symbol).')';
    }

    private static function text(mixed $value): string
    {
        return is_string($value) ? $value : '';
    }
}
