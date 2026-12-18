<?php

declare(strict_types=1);

namespace App\Http\Controllers\Masters;

use App\Http\Controllers\Concerns\AttemptsChanges;
use App\Http\Controllers\Controller;
use App\Items\ItemAccess;
use App\Items\ItemList;
use App\Masters\DefaultMasters;
use App\Models\CustomerGroup;
use App\Models\Item;
use App\Models\ItemVariant;
use App\Models\PriceList;
use App\Models\PriceListPrice;
use App\Models\User;
use App\Pricing\PriceListAccess;
use App\Pricing\PriceListReader;
use App\Pricing\PriceListService;
use App\Pricing\PriceRows;
use App\Support\Rupees;
use App\Tax\TaxRates;
use Closure;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Masters → Price lists (ADR 0030). The pages need price_lists.view;
 * every change needs price_lists.manage for the whole business, which
 * PriceListService asks for. Cost and margin are in the props only for
 * someone whose role may see them.
 */
final class PriceListsController extends Controller
{
    use AttemptsChanges;

    /** Items a page: each shows all its variants and packs. */
    public const PAGE = 25;

    public function __construct(
        private readonly PriceListService $lists,
        private readonly PriceListAccess $access,
        private readonly PriceListReader $reader,
        private readonly ItemAccess $itemAccess,
        private readonly TaxRates $rates,
    ) {}

    /** Two queries: the lists with how many prices each fixes, and their groups. */
    public function index(#[CurrentUser] User $user): Response
    {
        $all = PriceList::query()
            ->with('customerGroups:id,name,price_list_id')
            ->withCount(['prices' => fn (Builder $query) => $query->whereNull('archived_at')])
            ->orderBy('name')
            ->get();

        return Inertia::render('masters/price-lists', [
            'lists' => $all->whereNull('archived_at')->map(fn (PriceList $list): array => [
                'id' => $list->id,
                'name' => $list->name,
                'discount' => $list->percentOff(),
                'round_to_rupee' => $list->round_to_rupee,
                'fixed' => (int) $list->getAttribute('prices_count'),
                'groups' => $list->customerGroups->map(fn (CustomerGroup $group): string => $group->name)->all(),
            ])->values()->all(),
            'archivedLists' => $all->whereNotNull('archived_at')->map(fn (PriceList $list): array => [
                'id' => $list->id,
                'name' => $list->name,
            ])->values()->all(),
            'nameMax' => PriceListService::NAME_MAX,
            'canManage' => $this->access->canManage($user),
        ]);
    }

    /**
     * A list's terms, groups and prices: a fixed number of queries, however
     * many items, variants and packs the page shows.
     */
    public function show(Request $request, #[CurrentUser] User $user, ItemList $items, string $list): Response
    {
        $filters = $request->validate([
            'q' => ['nullable', 'string', 'max:100'],
            'fixed' => ['nullable', 'boolean'],
            'item' => ['nullable', 'uuid'],
            'after' => ['nullable', 'uuid'],
        ]);
        $search = isset($filters['q']) ? (string) $filters['q'] : null;
        $fixed = (bool) ($filters['fixed'] ?? false);
        $item = isset($filters['item']) ? (string) $filters['item'] : null;
        $after = isset($filters['after']) ? (string) $filters['after'] : null;

        $found = PriceList::query()->findOrFail($list);
        $page = $items->page($search, null, null, false, $after, self::PAGE, fn (Builder $query) => $query
            ->when($item !== null, fn (Builder $query) => $query->whereKey($item))
            ->when($fixed, fn (Builder $query) => $query->whereIn('id', ItemVariant::query()
                ->select('item_id')
                ->whereNull('archived_at')
                ->whereIn('id', PriceListPrice::query()->select('variant_id')->where('price_list_id', $found->id)->whereNull('archived_at')))));
        $shown = $page['items']->load([
            'variants' => fn ($query) => $query->whereNull('archived_at'),
            'packs' => fn ($query) => $query->whereNull('archived_at')->where('purpose', '<>', 'purchase'),
            'packs.unit:id,name,symbol,system_key',
        ]);
        $variantIds = [];

        foreach ($shown as $row) {
            array_push($variantIds, ...array_map(strval(...), $row->variants->modelKeys()));
        }

        $prices = $this->reader->load([$found], $variantIds)[$found->id];
        $today = $this->rates->onMany(array_values($shown->pluck('tax_rate_id')->all()), TaxRates::today());
        $seeCost = $this->itemAccess->canSeeCost($user);
        $groups = CustomerGroup::query()->with('priceList:id,name')->orderBy('name')->get(['id', 'name', 'price_list_id', 'archived_at']);

        return Inertia::render('masters/price-list', [
            'list' => [
                'id' => $found->id,
                'name' => $found->name,
                'discount' => $found->percentOff(),
                'round_to_rupee' => $found->round_to_rupee,
                'archived' => $found->isArchived(),
                'groups' => $groups->where('price_list_id', $found->id)->map(fn (CustomerGroup $group): array => [
                    'id' => $group->id,
                    'name' => $group->name,
                    'archived' => $group->isArchived(),
                ])->values()->all(),
            ],
            // To put on this list, with the list each would leave.
            'otherGroups' => $groups->whereNull('archived_at')->where('price_list_id', '<>', $found->id)->map(fn (CustomerGroup $group): array => [
                'id' => $group->id,
                'name' => $group->name,
                'list' => $group->priceList?->name,
            ])->values()->all(),
            'items' => $shown->map(fn (Item $row): array => [
                'id' => $row->id,
                'name' => $row->name,
                'unit' => DefaultMasters::shownSymbol($row->baseUnit->system_key, $row->baseUnit->symbol),
                'prices_include_tax' => $row->prices_include_tax,
                'rows' => PriceRows::of($row, $prices, $today[$row->tax_rate_id] ?? null, $seeCost),
            ])->all(),
            'next' => $page['next'],
            'filters' => ['q' => $search ?? '', 'fixed' => $fixed, 'item' => $item, 'after' => $after],
            'nameMax' => PriceListService::NAME_MAX,
            'canManage' => $this->access->canManage($user),
            'canSeeCost' => $seeCost,
        ]);
    }

    public function store(Request $request, #[CurrentUser] User $user): RedirectResponse
    {
        $input = $request->validate(self::listRules());
        $list = null;
        $response = $this->attempt(function () use ($user, $input, &$list): void {
            $list = $this->lists->create($user, ...self::listData($input));
        }, __('Price list added.'));

        return $list instanceof PriceList ? to_route('price-lists.show', $list->id) : $response;
    }

    public function update(Request $request, #[CurrentUser] User $user, string $list): RedirectResponse
    {
        $input = $request->validate(self::listRules());
        $found = PriceList::query()->findOrFail($list);

        return $this->attempt(fn () => $this->lists->update($user, $found, ...self::listData($input)), __('Price list saved.'));
    }

    public function archive(#[CurrentUser] User $user, string $list): RedirectResponse
    {
        $found = PriceList::query()->findOrFail($list);

        return $this->attempt(fn () => $this->lists->archive($user, $found), __('Price list archived.'));
    }

    public function restore(#[CurrentUser] User $user, string $list): RedirectResponse
    {
        $found = PriceList::query()->findOrFail($list);

        return $this->attempt(fn () => $this->lists->restore($user, $found), __('Price list restored.'));
    }

    /** One item's fixed prices: a row for each of its variants and packs. */
    public function updatePrices(Request $request, #[CurrentUser] User $user, string $list, string $item): RedirectResponse
    {
        $input = $request->validate([
            'prices' => ['required', 'array', 'max:300'],
            'prices.*.variant_id' => ['required', 'uuid'],
            'prices.*.pack_id' => ['nullable', 'uuid'],
            'prices.*.price' => ['nullable', 'string', 'max:20'],
        ]);
        $found = PriceList::query()->findOrFail($list);
        $priced = Item::query()->findOrFail($item);
        $rows = [];
        $errors = [];

        foreach ((array) $input['prices'] as $number => $row) {
            $text = trim((string) ($row['price'] ?? ''));
            $paise = $text === '' ? null : Rupees::toPaise($text);

            if ($text !== '' && $paise === null) {
                $errors["prices.{$number}.price"] = __('Enter an amount in rupees and paise, such as 49.50.');
            }

            $rows[(int) $number] = [
                'variant_id' => (string) $row['variant_id'],
                'pack_id' => isset($row['pack_id']) ? (string) $row['pack_id'] : null,
                'price_paise' => $paise,
            ];
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        return $this->attempt(function () use ($user, $found, $priced, $rows): void {
            if ($this->lists->setPrices($user, $found, $priced, $rows) > 0) {
                $this->warnAboutPrices($user, $found, $priced, array_column($rows, 'variant_id'));
            }
        }, __('Prices saved.'));
    }

    /**
     * The prices are saved; the page lists the item's fixed prices on this
     * list that are above the MRP or, for those who may see cost, below it.
     *
     * @param  list<string>  $variantIds  those on the form
     */
    private function warnAboutPrices(User $user, PriceList $list, Item $item, array $variantIds): void
    {
        $item->load(['variants', 'packs.unit:id,name,symbol,system_key', 'baseUnit']);
        $prices = $this->reader->load([$list], $variantIds)[$list->id];
        $today = $this->rates->on($item->tax_rate_id, TaxRates::today());
        $warnings = [];

        foreach (PriceRows::of($item, $prices, $today, $this->itemAccess->canSeeCost($user)) as $row) {
            $belowCost = ($row['margin_paise'] ?? 0) < 0;

            if ($row['fixed'] !== '' && ($row['above_mrp'] || $belowCost)) {
                $warnings[] = [
                    'item' => $item->name,
                    'unit' => DefaultMasters::shownSymbol($item->baseUnit->system_key, $item->baseUnit->symbol),
                    'is_default' => $row['is_default'],
                    'options' => $row['options'],
                    'pack' => $row['pack'],
                    'price_paise' => $row['price_paise'],
                    'above_mrp' => $row['above_mrp'],
                ];
            }
        }

        if ($warnings !== []) {
            Inertia::flash('priceWarnings', $warnings);
        }
    }

    public function storeGroup(Request $request, #[CurrentUser] User $user, string $list): RedirectResponse
    {
        $input = $request->validate(['group_id' => ['required', 'uuid']]);
        $found = PriceList::query()->findOrFail($list);
        $group = CustomerGroup::query()->findOrFail((string) $input['group_id']);

        return $this->attempt(fn () => $this->lists->addGroup($user, $found, $group), __('Customer group added to the price list.'));
    }

    public function removeGroup(#[CurrentUser] User $user, string $list, string $group): RedirectResponse
    {
        $found = PriceList::query()->findOrFail($list);
        $member = CustomerGroup::query()->findOrFail($group);

        return $this->attempt(fn () => $this->lists->removeGroup($user, $found, $member), __('Customer group taken off the price list.'));
    }

    /**
     * @return array<string, list<mixed>>
     */
    private static function listRules(): array
    {
        return [
            'name' => ['required', 'string', 'max:'.PriceListService::NAME_MAX],
            'discount' => ['nullable', 'string', 'max:10'],
            'round_to_rupee' => ['required', 'boolean'],
        ];
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array{name: string, discount: string|null, roundToRupee: bool}
     */
    private static function listData(array $input): array
    {
        return [
            'name' => (string) $input['name'],
            'discount' => isset($input['discount']) ? (string) $input['discount'] : null,
            'roundToRupee' => (bool) $input['round_to_rupee'],
        ];
    }

    /**
     * @param  Closure(): mixed  $change
     */
    private function attempt(Closure $change, string $done): RedirectResponse
    {
        return $this->attemptChange($change, $done, 'price_list');
    }
}
