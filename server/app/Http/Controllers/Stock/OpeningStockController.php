<?php

declare(strict_types=1);

namespace App\Http\Controllers\Stock;

use App\Accounting\AccountingAccess;
use App\Accounting\FinancialYears;
use App\Http\Controllers\Controller;
use App\Items\ItemAccess;
use App\Items\ItemList;
use App\Masters\DefaultMasters;
use App\Models\Branch;
use App\Models\Company;
use App\Models\Godown;
use App\Models\Item;
use App\Models\ItemPack;
use App\Models\ItemVariant;
use App\Models\User;
use App\Models\Voucher;
use App\Stock\OpeningStock;
use App\Stock\StockAccess;
use App\Support\Decimal;
use App\Support\FieldErrors;
use App\Tax\TaxRates;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Inertia\Response;
use InvalidArgumentException;

/**
 * Stock → Opening stock (ADR 0032): what each item had in a branch's main
 * godown on the day the books begin. stock.adjust somewhere for the page;
 * the branches listed, and the saving, need it at the branch. Costs and
 * values are sent only where see_cost_and_margin allows.
 */
final class OpeningStockController extends Controller
{
    /** Items a search shows. */
    public const FOUND = 20;

    /** Opening stock vouchers listed. */
    public const POSTED = 50;

    public function __construct(
        private readonly StockAccess $stock,
        private readonly ItemAccess $items,
        private readonly FinancialYears $years,
        private readonly AccountingAccess $accounting,
    ) {}

    public function create(Request $request, #[CurrentUser] User $user, ItemList $list): Response
    {
        $input = $request->validate([
            'branch' => ['nullable', 'uuid'],
            'item_search' => ['nullable', 'string', 'max:60'],
        ]);
        $branches = $this->stock->adjustableBranches($user);
        $branch = self::pick($branches, isset($input['branch']) ? (string) $input['branch'] : null);
        $seeCost = $this->items->canSeeCost($user);
        $search = trim((string) ($input['item_search'] ?? ''));
        // Branches are named with their company when there are several.
        $several = count(array_unique(array_map(fn (Branch $one): string => $one->company_id, $branches))) > 1;

        return Inertia::render('stock/opening-stock', [
            'branches' => array_map(fn (Branch $one): array => [
                'id' => $one->id,
                'name' => $several
                    ? __(':branch, :company', ['branch' => $one->name, 'company' => $one->company instanceof Company ? $one->company->name : ''])
                    : $one->name,
            ], $branches),
            'book' => $branch === null ? null : $this->book($user, $branch, $seeCost),
            'canSeeCost' => $seeCost,
            // A new ID for each visit: sending the same entry twice posts it once.
            'entryId' => (string) Str::uuid7(),
            'itemLookup' => Inertia::optional(fn (): array => [
                'search' => $search,
                'items' => $search === '' ? [] : $this->found($list, $search, $seeCost),
            ]),
        ]);
    }

    public function store(Request $request, #[CurrentUser] User $user, OpeningStock $opening): RedirectResponse
    {
        $input = $request->validate([
            'branch_id' => ['required', 'uuid'],
            'entry_id' => ['required', 'uuid'],
            'narration' => ['nullable', 'string', 'max:500'],
            'lines' => ['required', 'array', 'min:1', 'max:500'],
            'lines.*.variant_id' => ['nullable', 'string', 'max:36'],
            'lines.*.quantity' => ['nullable', 'string', 'max:20'],
            'lines.*.pack_id' => ['nullable', 'string', 'max:36'],
            'lines.*.rate' => ['nullable', 'string', 'max:20'],
        ]);
        $branch = Branch::query()->findOrFail((string) $input['branch_id']);
        $narration = trim((string) ($input['narration'] ?? ''));

        try {
            $voucher = $opening->post($user, $branch, (string) $input['entry_id'], is_array($input['lines']) ? array_values($input['lines']) : [], $narration === '' ? null : $narration);
        } catch (FieldErrors $e) {
            return back()->withErrors($e->errors);
        } catch (AuthorizationException|InvalidArgumentException $e) {
            return back()->withErrors(['opening_stock' => $e->getMessage()]);
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Opening stock saved as :number.', ['number' => $voucher->number])]);

        return to_route('opening-stock.create', ['branch' => $branch->id]);
    }

    /**
     * The branch asked for, else the first; 404 for one the user can't
     * change the stock of.
     *
     * @param  list<Branch>  $branches
     */
    private static function pick(array $branches, ?string $id): ?Branch
    {
        if ($id === null) {
            return $branches[0] ?? null;
        }

        foreach ($branches as $branch) {
            if ($branch->id === $id) {
                return $branch;
            }
        }

        abort(404);
    }

    /**
     * The branch's books: the day they begin, whether that day is locked,
     * and the opening stock posted in its company so far.
     *
     * @return array<string, mixed>
     */
    private function book(User $user, Branch $branch, bool $seeCost): array
    {
        $company = Company::query()->findOrFail($branch->company_id);
        $begin = $this->years->beginOf($this->years->years($company));
        $locked = $company->books_locked_through?->toDateString();
        $godown = Godown::query()->where('branch_id', $branch->id)->where('code', Godown::MAIN)->first();
        $canOpen = $this->accounting->can($user, 'accounts.view', $company);

        $posted = Voucher::query()
            ->where('company_id', $company->id)
            ->where('kind', 'opening_stock')
            ->withExists('reversal')
            ->withCount('stockMoves')
            ->orderByDesc('id')
            ->limit(self::POSTED)
            ->get(['id', 'number', 'posting_date', 'total_paise']);

        return [
            'branch_id' => $branch->id,
            'company' => $company->name,
            'godown' => $godown?->shownName() ?? Godown::mainName(),
            'begin_on' => $begin,
            'locked' => $begin !== null && $locked !== null && $begin <= $locked,
            // Then the page links to Financial years, rather than asking for an Admin.
            'can_unlock' => $this->accounting->can($user, 'financial_years.lock', $company),
            'today' => TaxRates::today()->toDateString(),
            'posted' => $posted->map(fn (Voucher $voucher): array => [
                'id' => $voucher->id,
                'number' => $voucher->number,
                'posting_date' => $voucher->posting_date->toDateString(),
                'items' => (int) $voucher->getAttribute('stock_moves_count'),
                // The value is cost: only for those who may see it.
                'value_paise' => $seeCost ? $voucher->total_paise : null,
                'reversed' => (bool) $voucher->getAttribute('reversal_exists'),
                'link' => $canOpen,
            ])->values()->all(),
        ];
    }

    /**
     * Goods matching the search (name, or barcode and SKU exactly), with
     * their variants and packs in use: a fixed number of queries.
     *
     * @return list<array<string, mixed>>
     */
    private function found(ItemList $list, string $search, bool $seeCost): array
    {
        $items = $list->page($search, null, null, false, null, self::FOUND, fn (Builder $query) => $query->where('kind', 'goods'))['items'];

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
            'decimals' => $item->baseUnit->decimals ?? 0,
            'variants' => ($variants->get($item->id) ?? collect())->map(fn (ItemVariant $variant): array => [
                'id' => $variant->id,
                'label' => $variant->options === [] ? null : implode(', ', array_values($variant->options)),
                'sku' => $variant->sku,
                'cost_paise' => $seeCost ? $variant->cost_paise : null,
                'has_cost' => ($variant->cost_paise ?? 0) > 0,
            ])->values()->all(),
            'packs' => ($packs->get($item->id) ?? collect())->map(fn (ItemPack $pack): array => [
                'id' => $pack->id,
                'unit' => DefaultMasters::shownName('units', $pack->unit->system_key, $pack->unit->name),
                'factor' => Decimal::trim($pack->factor),
            ])->values()->all(),
        ])->all());
    }
}
