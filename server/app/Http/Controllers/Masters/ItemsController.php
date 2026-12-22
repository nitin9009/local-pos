<?php

declare(strict_types=1);

namespace App\Http\Controllers\Masters;

use App\Http\Controllers\Concerns\AttemptsChanges;
use App\Http\Controllers\Controller;
use App\Http\Controllers\Stock\BranchOptions;
use App\Items\ItemAccess;
use App\Items\ItemList;
use App\Items\ItemService;
use App\Items\Matched;
use App\Masters\DefaultMasters;
use App\Masters\UnitKinds;
use App\Models\Brand;
use App\Models\Item;
use App\Models\ItemBarcode;
use App\Models\ItemCategory;
use App\Models\ItemPack;
use App\Models\ItemVariant;
use App\Models\PriceList;
use App\Models\TaxRate;
use App\Models\TaxRateVersion;
use App\Models\Unit;
use App\Models\User;
use App\Pricing\PriceListAccess;
use App\Pricing\PriceListReader;
use App\Pricing\PriceRows;
use App\Sales\SlabBand;
use App\Sales\TaxTerms;
use App\Settings\Settings;
use App\Stock\Quantity;
use App\Stock\StockAccess;
use App\Stock\StockLedger;
use App\Support\Decimal;
use App\Support\Rupees;
use App\Tax\HsnCodes;
use App\Tax\TaxRateLabels;
use App\Tax\TaxRateOrder;
use App\Tax\TaxRates;
use Closure;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Items, their variants, packs and barcodes (ADR 0028). Pages need
 * items.view; changes need items.manage, and ItemService asks for it for
 * the whole business where a price, tax or archive is involved. Cost is
 * in the props only for someone whose role may see it.
 */
final class ItemsController extends Controller
{
    use AttemptsChanges;

    public function __construct(
        private readonly ItemService $items,
        private readonly ItemAccess $access,
        private readonly HsnCodes $hsn,
        private readonly TaxRates $rates,
        private readonly PriceListReader $priceLists,
        private readonly PriceListAccess $priceListAccess,
        private readonly StockAccess $stock,
        private readonly StockLedger $ledger,
    ) {}

    /**
     * A fixed number of queries, however many items: the page, its
     * relations, today's rates, retired codes, and the filters.
     */
    public function index(Request $request, #[CurrentUser] User $user, ItemList $list): Response
    {
        $filters = $request->validate([
            'q' => ['nullable', 'string', 'max:100'],
            'category' => ['nullable', 'uuid'],
            'brand' => ['nullable', 'uuid'],
            'archived' => ['nullable', 'boolean'],
            'after' => ['nullable', 'uuid'],
        ]);
        $search = isset($filters['q']) ? (string) $filters['q'] : null;
        $category = isset($filters['category']) ? (string) $filters['category'] : null;
        $brand = isset($filters['brand']) ? (string) $filters['brand'] : null;
        $archived = (bool) ($filters['archived'] ?? false);
        $after = isset($filters['after']) ? (string) $filters['after'] : null;

        $page = $list->page($search, $category, $brand, $archived, $after);
        $seeCost = $this->access->canSeeCost($user);
        $today = $this->rates->onMany(array_values(array_unique($page['items']->pluck('tax_rate_id')->all())), TaxRates::today());
        $retired = array_flip($this->hsn->retiredAmong(array_values(array_filter($page['items']->pluck('hsn_code')->all()))));
        $matches = $page['matches'];

        return Inertia::render('masters/items', [
            'items' => $page['items']->map(fn (Item $item): array => [
                // A barcode or SKU found a variant or pack: show what it
                // scanned as, with its own price.
                'match' => isset($matches[$item->id]) ? self::matchRow($matches[$item->id], $item, $seeCost) : null,
                'id' => $item->id,
                'name' => $item->name,
                'kind' => $item->kind,
                'category' => $item->category?->name,
                'brand' => $item->brand?->name,
                'hsn_code' => $item->hsn_code,
                'hsn_retired' => $item->hsn_code !== null && isset($retired[$item->hsn_code]),
                // "Exempt (0%)", and "GST 5%" as it is: the rate only when the name doesn't say it.
                'tax_rate' => TaxRateLabels::label(
                    DefaultMasters::shownName('tax_rates', $item->taxRate->system_key, $item->taxRate->name),
                    isset($today[$item->tax_rate_id]) ? TaxRateLabels::rateText($today[$item->tax_rate_id]) : null,
                ),
                'rate_today' => isset($today[$item->tax_rate_id]) ? TaxRateLabels::rateText($today[$item->tax_rate_id]) : null,
                'unit' => self::unitSymbol($item->baseUnit),
                'sku' => $item->defaultVariant?->sku,
                'sale_price_paise' => $item->defaultVariant?->sale_price_paise,
                'mrp_paise' => $item->defaultVariant?->mrp_paise,
                ...($seeCost ? ['cost_paise' => $item->defaultVariant?->cost_paise] : []),
                'variants' => (int) $item->getAttribute('variants_count'),
                'archived' => $item->isArchived(),
            ])->all(),
            'next' => $page['next'],
            // Asked only when the whole list, unfiltered, shows nothing in
            // use: "No active items" then links to the archived ones. A
            // search that finds nothing is "No items match" instead.
            'hasArchived' => $search === null && $category === null && $brand === null && ! $archived && $after === null
                && $page['items']->isEmpty() && Item::query()->whereNotNull('archived_at')->exists(),
            'filters' => ['q' => $search ?? '', 'category' => $category, 'brand' => $brand, 'archived' => $archived, 'after' => $after],
            'categories' => $this->categoryOptions(),
            'brands' => Brand::query()->whereNull('archived_at')->orderBy('name')->get(['id', 'name'])->map(fn (Brand $b): array => ['id' => $b->id, 'name' => $b->name])->all(),
            'canManage' => $this->access->canManage($user),
            'canSeeCost' => $seeCost,
        ]);
    }

    public function create(Request $request, #[CurrentUser] User $user, Settings $settings): Response
    {
        return Inertia::render('masters/item', [
            'item' => null,
            'pricesIncludeTax' => (bool) $settings->get('items.prices_include_tax'),
            ...$this->formOptions($request, $user),
        ]);
    }

    public function store(Request $request, #[CurrentUser] User $user): RedirectResponse
    {
        $input = $request->validate([
            ...self::itemRules(),
            'kind' => ['required', 'string', Rule::in(Item::KINDS)],
            'base_unit_id' => ['required', 'uuid'],
            ...self::variantRules(),
            'barcode' => ['nullable', 'string', 'max:40'],
        ]);

        $item = null;
        $response = $this->attempt(function () use ($user, $input, $request, &$item): void {
            $item = $this->items->create($user, [
                ...self::itemData($input),
                'kind' => (string) $input['kind'],
                'base_unit_id' => (string) $input['base_unit_id'],
            ], self::variantData($input, $request), isset($input['barcode']) ? (string) $input['barcode'] : null);
            $this->warnInBand($item);
        }, __('Item added.'));

        return $item instanceof Item ? to_route('items.edit', $item->id) : $response;
    }

    public function edit(Request $request, #[CurrentUser] User $user, string $item): Response
    {
        // Archived variants and packs come too, to be restored; their
        // barcodes went with them.
        $found = Item::query()
            ->with([
                'variants',
                'variants.barcodes' => fn ($query) => $query->whereNull('archived_at'),
                'packs',
                'packs.unit:id,name,symbol,system_key',
                'category:id,name,parent_id,archived_at',
                'category.parent:id,name',
                'brand:id,name,archived_at',
                'baseUnit:id,name,symbol,decimals,uqc_code,system_key',
                'taxRate:id,name,system_key,archived_at',
            ])
            ->findOrFail($item);
        $seeCost = $this->access->canSeeCost($user);
        $hsn = $found->hsn_code === null ? null : $this->hsn->find($found->hsn_code);
        $variants = $found->variants->whereNull('archived_at');
        $packs = $found->packs->whereNull('archived_at');
        $main = $variants->firstWhere('is_default', true);

        return Inertia::render('masters/item', [
            'item' => [
                'id' => $found->id,
                'name' => $found->name,
                'kind' => $found->kind,
                'category_id' => $found->category_id,
                'brand_id' => $found->brand_id,
                // Shown as text on the read-only page of an archived item,
                // even if the category, brand or rate is archived too.
                'category' => $found->category === null ? null : $this->categoryName($found->category),
                'brand' => $found->brand?->name,
                'tax_rate' => DefaultMasters::shownName('tax_rates', $found->taxRate->system_key, $found->taxRate->name),
                'hsn_code' => $found->hsn_code,
                'hsn' => $hsn,
                'tax_rate_id' => $found->tax_rate_id,
                'base_unit' => [
                    'id' => $found->baseUnit->id,
                    'name' => self::unitName($found->baseUnit),
                    // For sentences: "Kilograms in one pack".
                    'plural' => DefaultMasters::shownPlural($found->baseUnit->system_key, $found->baseUnit->name),
                    'symbol' => self::unitSymbol($found->baseUnit),
                    // After "per" or "/": "Cost per pc".
                    'per_symbol' => DefaultMasters::shownPerSymbol($found->baseUnit->system_key, $found->baseUnit->symbol),
                    'decimals' => $found->baseUnit->decimals,
                    'kind' => UnitKinds::kind($found->baseUnit->uqc_code),
                ],
                'prices_include_tax' => $found->prices_include_tax,
                'archived' => $found->isArchived(),
                // The first extra variant asks for the main one's options.
                'main_needs_options' => $variants->count() === 1 && $main instanceof ItemVariant && $main->options === [],
                'archived_variants' => $found->variants->whereNotNull('archived_at')->map(fn (ItemVariant $variant): array => [
                    'id' => $variant->id,
                    'sku' => $variant->sku,
                    'options' => (object) $variant->options,
                ])->values()->all(),
                'archived_packs' => $found->packs->whereNotNull('archived_at')->map(fn (ItemPack $pack): array => [
                    'id' => $pack->id,
                    'symbol' => self::unitSymbol($pack->unit),
                    'factor' => Decimal::trim($pack->factor),
                ])->values()->all(),
                'variants' => $variants->values()->map(fn (ItemVariant $variant): array => [
                    'id' => $variant->id,
                    'is_default' => $variant->is_default,
                    'sku' => $variant->sku,
                    'options' => $variant->options,
                    'mrp' => $variant->mrp_paise === null ? '' : Rupees::fromPaise($variant->mrp_paise),
                    'sale_price' => Rupees::fromPaise($variant->sale_price_paise),
                    ...($seeCost ? ['cost' => $variant->cost_paise === null ? '' : Rupees::fromPaise($variant->cost_paise)] : []),
                    'barcodes' => $variant->barcodes->map(fn (ItemBarcode $barcode): array => [
                        'id' => $barcode->id,
                        'barcode' => $barcode->barcode,
                        'symbology' => $barcode->symbology,
                        'pack_id' => $barcode->pack_id,
                    ])->all(),
                ])->all(),
                'packs' => $packs->values()->map(fn (ItemPack $pack): array => [
                    'id' => $pack->id,
                    'unit' => self::unitName($pack->unit),
                    'symbol' => self::unitSymbol($pack->unit),
                    'factor' => Decimal::trim($pack->factor),
                    'purpose' => $pack->purpose,
                    'price' => $pack->price_paise === null ? '' : Rupees::fromPaise($pack->price_paise),
                ])->all(),
            ],
            'pricesIncludeTax' => $found->prices_include_tax,
            'priceLists' => $this->priceListAccess->canView($user) && ! $found->isArchived() ? $this->priceListRows($found, $seeCost) : null,
            'stock' => $found->kind === 'goods' ? $this->stockOnHand($user, $found, $seeCost) : null,
            ...$this->formOptions($request, $user),
        ]);
    }

    /**
     * On hand of each variant at each branch whose stock the user may see
     * (ADR 0032), today: null without stock.view anywhere. Two queries for
     * the branches, one for the stock.
     *
     * @return array{unit: string, rows: list<array{branch_id: string, branch: string, variant_id: string, variant: string|null, quantity: string, below_zero: bool, value_paise: int|null}>}|null
     */
    private function stockOnHand(User $user, Item $item, bool $seeCost): ?array
    {
        $branches = $this->stock->viewableBranches($user);

        if ($branches === []) {
            return null;
        }

        $names = array_column(BranchOptions::of($branches), 'name', 'id');
        // Archived variants too: they may still have stock.
        $labels = $item->variants->mapWithKeys(fn (ItemVariant $variant): array => [
            $variant->id => $variant->options === [] ? null : implode(', ', array_values($variant->options)),
        ])->all();
        $rows = $this->ledger->onHandAt(array_keys($labels), $branches, TaxRates::today()->toDateString());

        return [
            'unit' => self::unitSymbol($item->baseUnit),
            // For exactly one: "1 pc".
            'per_unit' => DefaultMasters::shownPerSymbol($item->baseUnit->system_key, $item->baseUnit->symbol),
            'rows' => array_map(fn (array $row): array => [
                'branch_id' => $row['branch_id'],
                'branch' => $names[$row['branch_id']] ?? '',
                'variant_id' => $row['variant_id'],
                'variant' => $labels[$row['variant_id']] ?? null,
                'quantity' => Quantity::fromMilli($row['quantity']),
                'below_zero' => $row['quantity'] < 0,
                'value_paise' => $seeCost ? $row['value_paise'] : null,
            ], $rows),
        ];
    }

    public function update(Request $request, #[CurrentUser] User $user, string $item): RedirectResponse
    {
        $input = $request->validate(self::itemRules());
        $found = Item::query()->findOrFail($item);

        $includedTax = $found->prices_include_tax;
        $rate = $found->tax_rate_id;

        return $this->attempt(function () use ($user, $found, $input, $includedTax, $rate): void {
            $this->items->update($user, $found, self::itemData($input));

            if ($found->prices_include_tax !== $includedTax) {
                $this->warnAboveMrp($found);
            }

            if ($found->prices_include_tax !== $includedTax || $found->tax_rate_id !== $rate) {
                $this->warnInBand($found);
            }
        }, __('Item saved.'));
    }

    public function archive(#[CurrentUser] User $user, string $item): RedirectResponse
    {
        $found = Item::query()->findOrFail($item);

        return $this->attempt(fn () => $this->items->archive($user, $found), __('Item archived.'));
    }

    /**
     * Barcodes another item has taken since stay archived, and are listed
     * on the page (flash notRestored).
     */
    public function restore(#[CurrentUser] User $user, string $item): RedirectResponse
    {
        $found = Item::query()->findOrFail($item);

        return $this->restoring(fn (): array => $this->items->restore($user, $found), __('Item restored.'));
    }

    public function storeVariant(Request $request, #[CurrentUser] User $user, string $item): RedirectResponse
    {
        $input = $request->validate([
            ...self::variantRules(),
            'main_options' => ['nullable', 'array', 'max:'.ItemVariant::OPTIONS_MAX],
            'main_options.*.name' => ['nullable', 'string', 'max:'.ItemVariant::OPTION_LENGTH_MAX],
            'main_options.*.value' => ['nullable', 'string', 'max:'.ItemVariant::OPTION_LENGTH_MAX],
        ]);
        $found = Item::query()->findOrFail($item);

        return $this->attempt(function () use ($user, $found, $input, $request): void {
            $added = $this->items->addVariant($user, $found, self::variantData($input, $request), self::options($input['main_options'] ?? []));
            $this->warnInBand($found, $added->id);
        }, __('Variant added.'));
    }

    public function updateVariant(Request $request, #[CurrentUser] User $user, string $variant): RedirectResponse
    {
        $input = $request->validate(self::variantRules());
        $found = ItemVariant::query()->with('item')->findOrFail($variant);

        $mrp = $found->mrp_paise;
        $price = $found->sale_price_paise;

        return $this->attempt(function () use ($user, $found, $input, $request, $mrp, $price): void {
            $this->items->updateVariant($user, $found, self::variantData($input, $request));

            if ($found->mrp_paise !== null && $found->mrp_paise !== $mrp) {
                $this->warnAboveMrp($found->item, $found->id);
            }

            if ($found->sale_price_paise !== $price) {
                $this->warnInBand($found->item, $found->id);
            }
        }, __('Variant saved.'));
    }

    public function archiveVariant(#[CurrentUser] User $user, string $variant): RedirectResponse
    {
        $found = ItemVariant::query()->with('item')->findOrFail($variant);

        return $this->attempt(fn () => $this->items->archiveVariant($user, $found), __('Variant archived.'));
    }

    public function restoreVariant(#[CurrentUser] User $user, string $variant): RedirectResponse
    {
        $found = ItemVariant::query()->with('item')->findOrFail($variant);

        return $this->restoring(fn (): array => $this->items->restoreVariant($user, $found), __('Variant restored.'));
    }

    public function storePack(Request $request, #[CurrentUser] User $user, string $item): RedirectResponse
    {
        $found = Item::query()->with('baseUnit')->findOrFail($item);
        $input = $request->validate([
            'unit_id' => ['required', 'uuid'],
            'factor' => ['required', 'string', 'max:20'],
            'purpose' => ['required', 'string', Rule::in(ItemPack::PURPOSES)],
            'price' => ['nullable', 'string', 'max:20'],
        ], [
            'factor.required' => __('Enter how many :unit are in one pack.', ['unit' => self::unitSymbol($found->baseUnit)]),
        ]);
        $unit = Unit::query()->findOrFail((string) $input['unit_id']);
        $price = self::paiseOrNull($input, 'price');

        return $this->attempt(fn () => $this->items->addPack($user, $found, $unit, (string) $input['factor'], (string) $input['purpose'], $price), __('Pack added.'));
    }

    public function updatePack(Request $request, #[CurrentUser] User $user, string $pack): RedirectResponse
    {
        $input = $request->validate(['price' => ['nullable', 'string', 'max:20']]);
        $found = ItemPack::query()->with('item')->findOrFail($pack);
        $price = self::paiseOrNull($input, 'price');

        return $this->attempt(fn () => $this->items->changePackPrice($user, $found, $price), __('Pack saved.'));
    }

    public function archivePack(#[CurrentUser] User $user, string $pack): RedirectResponse
    {
        $found = ItemPack::query()->with('item')->findOrFail($pack);

        return $this->attempt(fn () => $this->items->archivePack($user, $found), __('Pack archived.'));
    }

    public function restorePack(#[CurrentUser] User $user, string $pack): RedirectResponse
    {
        $found = ItemPack::query()->with('item')->findOrFail($pack);

        return $this->restoring(fn (): array => $this->items->restorePack($user, $found), __('Pack restored.'));
    }

    public function storeBarcode(Request $request, #[CurrentUser] User $user, string $variant): RedirectResponse
    {
        $input = $request->validate([
            'barcode' => ['required', 'string', 'max:40'],
            'pack_id' => ['nullable', 'uuid'],
        ]);
        $found = ItemVariant::query()->with('item')->findOrFail($variant);
        $pack = isset($input['pack_id']) ? ItemPack::query()->findOrFail((string) $input['pack_id']) : null;

        return $this->attempt(fn () => $this->items->addBarcode($user, $found, (string) $input['barcode'], $pack), __('Barcode added.'));
    }

    public function archiveBarcode(#[CurrentUser] User $user, string $barcode): RedirectResponse
    {
        $found = ItemBarcode::query()->findOrFail($barcode);

        return $this->attempt(fn () => $this->items->archiveBarcode($user, $found), __('Barcode archived.'));
    }

    /**
     * What the item form needs besides the item, and the HSN lookup it
     * asks for by partial reload (?hsn=…).
     *
     * @return array<string, mixed>
     */
    private function formOptions(Request $request, User $user): array
    {
        $rates = TaxRate::query()->whereNull('archived_at')->get(['id', 'name', 'kind', 'system_key']);
        $today = $this->rates->onMany(array_values($rates->pluck('id')->all()), TaxRates::today());
        $taxRates = $rates->map(fn (TaxRate $rate): array => [
            'id' => $rate->id,
            'name' => DefaultMasters::shownName('tax_rates', $rate->system_key, $rate->name),
            'kind' => $rate->kind,
            'rate' => isset($today[$rate->id]) ? Decimal::trim($today[$rate->id]->rate) : null,
            'rate_today' => isset($today[$rate->id]) ? TaxRateLabels::rateText($today[$rate->id]) : null,
        ])->all();
        usort($taxRates, TaxRateOrder::compare(...));

        return [
            'categories' => $this->categoryOptions(),
            'brands' => Brand::query()->whereNull('archived_at')->orderBy('name')->get(['id', 'name'])->map(fn (Brand $b): array => ['id' => $b->id, 'name' => $b->name])->all(),
            // Taxable first, then by today's rate as a number (TaxRateOrder).
            'taxRates' => array_map(fn (array $rate): array => array_diff_key($rate, ['kind' => true, 'rate' => true]), $taxRates),
            'units' => Unit::query()->whereNull('archived_at')->orderBy('name')->get(['id', 'name', 'symbol', 'decimals', 'uqc_code', 'system_key'])->map(fn (Unit $unit): array => [
                'id' => $unit->id,
                'name' => self::unitName($unit),
                'symbol' => self::unitSymbol($unit),
                'per_symbol' => DefaultMasters::shownPerSymbol($unit->system_key, $unit->symbol),
                'decimals' => $unit->decimals,
                // What it counts or measures, for the pack units on offer.
                'kind' => UnitKinds::kind($unit->uqc_code),
            ])->all(),
            // Until hsn:import has run, a code can't be checked.
            'hsnLibraryLoaded' => $this->hsn->isLoaded(),
            'canManage' => $this->access->canManage($user),
            'canManageWholeBusiness' => $this->access->canManageWholeBusiness($user),
            'canSeeCost' => $this->access->canSeeCost($user),
            'hsnLookup' => Inertia::optional(fn (): ?array => $this->hsnLookup((string) $request->query('hsn', ''), $today, $rates)),
        ];
    }

    /**
     * The code typed so far: codes in use under it, the code itself, and
     * its suggested rate with the business's matching rate. The rate is
     * only offered ("Use this rate"); nothing applies it (ADR 0028 §4).
     *
     * @param  array<string, TaxRateVersion>  $today
     * @param  EloquentCollection<int, TaxRate>  $rates
     * @return array<string, mixed>|null
     */
    private function hsnLookup(string $code, array $today, EloquentCollection $rates): ?array
    {
        $code = (string) preg_replace('/\s+/', '', $code);

        if (preg_match('/^[0-9]{2,8}$/', $code) !== 1) {
            return null;
        }

        $suggestion = strlen($code) >= 4 ? $this->hsn->suggestion($code) : null;
        $match = null;

        if ($suggestion !== null) {
            foreach ($rates as $rate) {
                $version = $today[$rate->id] ?? null;

                if ($rate->kind === 'taxable' && $version !== null && ! $version->hasSlab() && Decimal::compare($version->rate, $suggestion['rate']) === 0) {
                    $match = ['id' => $rate->id, 'name' => DefaultMasters::shownName('tax_rates', $rate->system_key, $rate->name)];

                    break;
                }
            }
        }

        return [
            'query' => $code,
            'code' => strlen($code) % 2 === 0 ? $this->hsn->find($code) : null,
            'under' => strlen($code) < 8 && strlen($code) % 2 === 0 ? $this->hsn->under($code, 20) : [],
            'suggestion' => $suggestion === null ? null : [...$suggestion, 'tax_rate' => $match],
        ];
    }

    /**
     * What the item costs on each price list in use (ADR 0030): two
     * queries, and the item's rate today.
     *
     * @return list<array<string, mixed>>
     */
    private function priceListRows(Item $item, bool $seeCost): array
    {
        $lists = $this->priceLists->inUse();
        $loaded = $this->priceLists->load($lists, array_values($item->variants->map(fn (ItemVariant $variant): string => $variant->id)->all()));
        $today = $loaded === [] ? null : $this->rates->on($item->tax_rate_id, TaxRates::today());

        return array_values($lists->map(fn (PriceList $list): array => [
            'id' => $list->id,
            'name' => $list->name,
            'discount' => $list->percentOff(),
            'rows' => PriceRows::of($item, $loaded[$list->id], $today, $seeCost),
        ])->all());
    }

    /**
     * The change is saved; the page names the price lists now above the
     * MRP, with links (ADR 0030 §5). Billing charges the MRP at most.
     */
    private function warnAboveMrp(Item $item, ?string $variantId = null): void
    {
        $above = $this->priceLists->aboveMrp($item, $variantId);

        if ($above !== []) {
            Inertia::flash('aboveMrp', $above);
        }
    }

    /**
     * The change is saved; the page names each price, tax included, in the
     * band above its tax rate's price slab, where billing charges the
     * higher rate (ADR 0030 amendment of 22 Dec 2026). A warning, never a
     * refusal. Variants' own prices only: a pack's price and a list's
     * don't warn. $variantId: only that one.
     */
    private function warnInBand(Item $item, ?string $variantId = null): void
    {
        if (! $item->prices_include_tax) {
            return;
        }

        $version = $this->rates->on($item->tax_rate_id, TaxRates::today());
        $band = $version === null ? null : SlabBand::of(TaxTerms::of($version));

        if ($band === null) {
            return;
        }

        $variants = ItemVariant::query()
            ->where('item_id', $item->id)
            ->whereNull('archived_at')
            ->when($variantId !== null, fn ($query) => $query->where('id', $variantId))
            ->orderByDesc('is_default')
            ->orderBy('id')
            ->get(['id', 'is_default', 'options', 'sale_price_paise']);
        $rows = [];

        foreach ($variants as $variant) {
            if ($band->contains($variant->sale_price_paise)) {
                $rows[] = [
                    'is_default' => $variant->is_default,
                    'options' => (object) $variant->options,
                    'pack' => null,
                    'price_paise' => $variant->sale_price_paise,
                    'rate' => $band->higherRate,
                    'lower_rate' => $band->lowerRate,
                    'lower_up_to_paise' => $band->lowerUpToPaise,
                    'clear_from_paise' => $band->clearFromPaise,
                ];
            }
        }

        if ($rows !== []) {
            Inertia::flash('inBand', $rows);
        }
    }

    /** "Clothing › Shirts" for a sub-category. */
    private function categoryName(ItemCategory $category): string
    {
        return $category->parent === null ? $category->name : $category->parent->name.' › '.$category->name;
    }

    /**
     * Categories in use, sub-categories after their parent: "Clothing ›
     * Shirts".
     *
     * @return list<array{id: string, name: string}>
     */
    private function categoryOptions(): array
    {
        $all = ItemCategory::query()->whereNull('archived_at')->orderBy('name')->get(['id', 'name', 'parent_id']);
        $children = $all->whereNotNull('parent_id')->groupBy('parent_id');
        $options = [];

        foreach ($all->whereNull('parent_id') as $top) {
            $options[] = ['id' => $top->id, 'name' => $top->name];

            foreach ($children->get($top->id, []) as $child) {
                $options[] = ['id' => $child->id, 'name' => $top->name.' › '.$child->name];
            }
        }

        return $options;
    }

    /**
     * The variant or pack a barcode or SKU found: its options, and its own
     * prices, or the pack's.
     *
     * @return array<string, mixed>
     */
    private static function matchRow(Matched $match, Item $item, bool $seeCost): array
    {
        $variant = $match->variant;
        $pack = $match->pack;

        return [
            'is_default' => $variant->is_default,
            'options' => (object) $variant->options,
            'sku' => $variant->sku,
            'sale_price_paise' => $variant->sale_price_paise,
            'mrp_paise' => $variant->mrp_paise,
            ...($seeCost ? ['cost_paise' => $variant->cost_paise] : []),
            'pack' => $pack === null ? null : [
                'unit' => self::unitName($pack->unit),
                'factor' => Decimal::trim($pack->factor),
                'base_unit' => self::unitSymbol($item->baseUnit),
                'price_paise' => $pack->price_paise,
            ],
        ];
    }

    /** A unit's symbol, for after a number: "25 kg". */
    private static function unitSymbol(Unit $unit): string
    {
        return DefaultMasters::shownSymbol($unit->system_key, $unit->symbol);
    }

    /** A unit by its name in the reader's language. */
    private static function unitName(Unit $unit): string
    {
        return DefaultMasters::shownName('units', $unit->system_key, $unit->name);
    }

    /**
     * @return array<string, list<mixed>>
     */
    private static function itemRules(): array
    {
        return [
            'name' => ['required', 'string', 'max:'.Item::NAME_MAX],
            'category_id' => ['nullable', 'uuid'],
            'brand_id' => ['nullable', 'uuid'],
            'hsn_code' => ['nullable', 'string', 'max:12'],
            'tax_rate_id' => ['required', 'uuid'],
            'prices_include_tax' => ['required', 'boolean'],
        ];
    }

    /**
     * @return array<string, list<mixed>>
     */
    private static function variantRules(): array
    {
        return [
            'sku' => ['nullable', 'string', 'max:40'],
            'options' => ['nullable', 'array', 'max:'.ItemVariant::OPTIONS_MAX],
            'options.*.name' => ['nullable', 'string', 'max:'.ItemVariant::OPTION_LENGTH_MAX],
            'options.*.value' => ['nullable', 'string', 'max:'.ItemVariant::OPTION_LENGTH_MAX],
            'sale_price' => ['required', 'string', 'max:20'],
            'mrp' => ['nullable', 'string', 'max:20'],
            'cost' => ['nullable', 'string', 'max:20'],
        ];
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array{name: string, category_id: string|null, brand_id: string|null, hsn_code: string|null, tax_rate_id: string, prices_include_tax: bool}
     */
    private static function itemData(array $input): array
    {
        return [
            'name' => (string) $input['name'],
            'category_id' => isset($input['category_id']) ? (string) $input['category_id'] : null,
            'brand_id' => isset($input['brand_id']) ? (string) $input['brand_id'] : null,
            'hsn_code' => isset($input['hsn_code']) ? (string) $input['hsn_code'] : null,
            'tax_rate_id' => (string) $input['tax_rate_id'],
            'prices_include_tax' => (bool) $input['prices_include_tax'],
        ];
    }

    /**
     * Cost is passed on only if the form sent it: the service refuses it
     * from someone who may not see cost (ADR 0028 §4).
     *
     * @param  array<string, mixed>  $input
     * @return array{sku: string|null, options: array<string, string>, mrp_paise: int|null, sale_price_paise: int, cost_paise?: int|null}
     */
    private static function variantData(array $input, Request $request): array
    {
        $options = self::options($input['options'] ?? []);
        $sale = self::paiseOrNull($input, 'sale_price');

        if ($sale === null) {
            throw ValidationException::withMessages(['sale_price' => __('Enter an amount in rupees and paise, such as 49.50.')]);
        }

        return [
            'sku' => isset($input['sku']) ? (string) $input['sku'] : null,
            'options' => $options,
            'mrp_paise' => self::paiseOrNull($input, 'mrp'),
            'sale_price_paise' => $sale,
            ...($request->exists('cost') ? ['cost_paise' => self::paiseOrNull($input, 'cost')] : []),
        ];
    }

    /**
     * @param  array<string, mixed>  $input
     */
    private static function paiseOrNull(array $input, string $field): ?int
    {
        $text = isset($input[$field]) ? trim((string) $input[$field]) : '';

        if ($text === '') {
            return null;
        }

        return Rupees::toPaise($text) ?? throw ValidationException::withMessages([
            $field => __('Enter an amount in rupees and paise, such as 49.50.'),
        ]);
    }

    /**
     * Option rows from the form, as name => value; blank rows dropped.
     *
     * @return array<string, string>
     */
    private static function options(mixed $rows): array
    {
        $options = [];

        foreach ((array) $rows as $option) {
            $name = is_array($option) ? trim((string) ($option['name'] ?? '')) : '';
            $value = is_array($option) ? trim((string) ($option['value'] ?? '')) : '';

            if ($name !== '' || $value !== '') {
                $options[$name] = $value;
            }
        }

        return $options;
    }

    /**
     * A restore, with what stayed archived listed on the page.
     *
     * @param  Closure(): list<string>  $restore
     */
    private function restoring(Closure $restore, string $done): RedirectResponse
    {
        $left = [];
        $response = $this->attempt(function () use ($restore, &$left): void {
            $left = $restore();
        }, $done);

        if ($left !== []) {
            Inertia::flash('notRestored', $left);
        }

        return $response;
    }

    /**
     * @param  Closure(): mixed  $change
     */
    private function attempt(Closure $change, string $done): RedirectResponse
    {
        return $this->attemptChange($change, $done, 'items');
    }
}
