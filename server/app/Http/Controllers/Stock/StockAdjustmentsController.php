<?php

declare(strict_types=1);

namespace App\Http\Controllers\Stock;

use App\Accounting\AccountingAccess;
use App\Accounting\FinancialYears;
use App\Accounting\TrialBalance;
use App\Http\Controllers\Controller;
use App\Items\ItemAccess;
use App\Masters\DefaultMasters;
use App\Models\Branch;
use App\Models\Company;
use App\Models\Godown;
use App\Models\StockAdjustment;
use App\Models\StockMove;
use App\Models\User;
use App\Stock\AdjustmentReasons;
use App\Stock\Quantity;
use App\Stock\StockAccess;
use App\Stock\StockAdjustments;
use App\Stock\StockLedger;
use App\Support\FieldErrors;
use App\Support\Ratio;
use App\Tax\TaxRates;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use InvalidArgumentException;

/**
 * Stock → Adjust stock and Stock adjustments (ADR 0032): stock written off
 * with a reason, or found extra in a count, at a branch's main godown; and
 * the list of them, where shrinkage shows.
 *
 *  - The form needs stock.adjust (at the branch, for the branches offered
 *    and the saving); quantities on hand show only with stock.view there.
 *  - The list needs stock.view at the branch.
 *  - Costs and values only where see_cost_and_margin allows.
 */
final class StockAdjustmentsController extends Controller
{
    /** Adjustments a page of the list shows. */
    public const PAGE = 50;

    public function __construct(
        private readonly StockAccess $stock,
        private readonly ItemAccess $items,
        private readonly FinancialYears $years,
        private readonly AccountingAccess $accounting,
        private readonly StockLedger $ledger,
    ) {}

    public function index(Request $request, #[CurrentUser] User $user): Response
    {
        $input = $request->validate([
            'branch' => ['nullable', 'uuid'],
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d'],
            'reason' => ['nullable', 'string', 'in:'.implode(',', array_keys(AdjustmentReasons::REASONS))],
            'after' => ['nullable', 'uuid'],
            'after_date' => ['nullable', 'date_format:Y-m-d'],
        ]);
        $branches = $this->stock->viewableBranches($user);
        $branch = BranchOptions::pick($branches, isset($input['branch']) ? (string) $input['branch'] : null);
        $seeCost = $this->items->canSeeCost($user);

        return Inertia::render('stock/adjustments', [
            'branches' => BranchOptions::of($branches),
            'reasons' => AdjustmentReasons::options(),
            'list' => $branch === null ? null : $this->list($user, $branch, $input, $seeCost),
            'canSeeCost' => $seeCost,
            'canAdjust' => $branch !== null && $this->stock->canAdjust($user, $branch),
        ]);
    }

    public function create(Request $request, #[CurrentUser] User $user, StockItemFinder $finder): Response
    {
        $input = $request->validate([
            'branch' => ['nullable', 'uuid'],
            'item_search' => ['nullable', 'string', 'max:60'],
        ]);
        $branches = $this->stock->adjustableBranches($user);
        $branch = BranchOptions::pick($branches, isset($input['branch']) ? (string) $input['branch'] : null);
        $seeCost = $this->items->canSeeCost($user);
        $search = trim((string) ($input['item_search'] ?? ''));

        return Inertia::render('stock/adjustment-form', [
            'branches' => BranchOptions::of($branches),
            // A closure, so a partial reload of itemLookup doesn't read the books again.
            'book' => fn (): ?array => $branch === null ? null : $this->book($user, $branch),
            'reasons' => AdjustmentReasons::options(),
            'canSeeCost' => $seeCost,
            // A new ID for each visit: sending the same entry twice posts it once.
            'entryId' => (string) Str::uuid7(),
            'itemLookup' => Inertia::optional(fn (): array => [
                'search' => $search,
                'items' => $search === '' || $branch === null ? [] : $this->found($user, $branch, $finder->find($search, $seeCost), $seeCost),
            ]),
        ]);
    }

    public function store(Request $request, #[CurrentUser] User $user, StockAdjustments $adjustments): RedirectResponse
    {
        $input = $request->validate([
            'branch_id' => ['required', 'uuid'],
            'entry_id' => ['required', 'uuid'],
            'reason' => ['nullable', 'string', 'max:20'],
            'note' => ['nullable', 'string', 'max:500'],
            'document_date' => ['nullable', 'string', 'max:10'],
            'first_open_day' => ['boolean'],
            'below_zero' => ['boolean'],
            'lines' => ['required', 'array', 'min:1', 'max:500'],
            'lines.*.variant_id' => ['nullable', 'string', 'max:36'],
            'lines.*.quantity' => ['nullable', 'string', 'max:20'],
            'lines.*.pack_id' => ['nullable', 'string', 'max:36'],
            'lines.*.rate' => ['nullable', 'string', 'max:20'],
        ]);
        $branch = Branch::query()->findOrFail((string) $input['branch_id']);

        try {
            $voucher = $adjustments->post(
                $user,
                $branch,
                (string) $input['entry_id'],
                (string) ($input['reason'] ?? ''),
                isset($input['note']) ? (string) $input['note'] : null,
                (string) ($input['document_date'] ?? ''),
                (bool) ($input['first_open_day'] ?? false),
                is_array($input['lines']) ? array_values($input['lines']) : [],
                (bool) ($input['below_zero'] ?? false),
            );
        } catch (FieldErrors $e) {
            return back()->withErrors($e->errors);
        } catch (AuthorizationException|InvalidArgumentException $e) {
            return back()->withErrors(['stock_adjustment' => $e->getMessage()]);
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Stock adjustment saved as :number.', ['number' => $voucher->number])]);

        return to_route('stock-adjustments.create', ['branch' => $branch->id]);
    }

    /**
     * The branch's books: today, and how far they are locked.
     *
     * @return array<string, mixed>
     */
    private function book(User $user, Branch $branch): array
    {
        $company = Company::query()->findOrFail($branch->company_id);
        $godown = Godown::query()->where('branch_id', $branch->id)->where('code', Godown::MAIN)->first();

        return [
            'branch_id' => $branch->id,
            'company' => $company->name,
            'godown' => $godown?->shownName() ?? Godown::mainName(),
            'begin_on' => $this->years->beginOf($this->years->years($company)),
            'locked_through' => $company->books_locked_through?->toDateString(),
            'today' => TaxRates::today()->toDateString(),
            'can_view_stock' => $this->stock->canView($user, $branch),
        ];
    }

    /**
     * The items found, with each variant's stock at the branch today (only
     * with stock.view there), its average cost (only with cost
     * visibility), and how a line of it would be valued: one query more.
     *
     * @param  list<array{id: string, name: string, unit: string, per_unit: string, decimals: int, variants: list<array{id: string, label: string|null, sku: string|null, cost_paise: int|null, has_cost: bool}>, packs: list<array{id: string, unit: string, per_unit: string, factor: string}>}>  $items
     * @return list<array<string, mixed>>
     */
    private function found(User $user, Branch $branch, array $items, bool $seeCost): array
    {
        $ids = [];

        foreach ($items as $item) {
            foreach ($item['variants'] as $variant) {
                $ids[] = $variant['id'];
            }
        }

        $onHand = [];

        foreach ($this->ledger->onHandAt($ids, [$branch], TaxRates::today()->toDateString()) as $row) {
            $onHand[$row['variant_id']] = [$row['quantity'], $row['value_paise']];
        }

        $canView = $this->stock->canView($user, $branch);

        return array_map(fn (array $item): array => [
            ...$item,
            'variants' => array_map(function (array $variant) use ($onHand, $canView, $seeCost): array {
                [$quantity, $value] = $onHand[$variant['id']] ?? [0, 0];
                $average = $quantity > 0 && $value > 0;
                $saved = $variant['has_cost'] ? 'saved' : null;

                return [
                    ...$variant,
                    'on_hand' => $canView ? Quantity::fromMilli($quantity) : null,
                    // Per base unit, as the saved cost is.
                    'average_paise' => $seeCost && $average ? Ratio::halfUp($value, 1000, $quantity) : null,
                    // How a line is valued today (AdjustmentValue), going out
                    // and coming in; a typed rate only where it says null, or
                    // for more than fills stock below zero without a saved cost.
                    'valued_by' => $average ? 'average' : $saved,
                    'valued_by_in' => $average ? 'average' : ($quantity < 0 ? 'below_zero' : $saved),
                    // What stock below zero is worth, to fill it at its own
                    // average (nil when it went out without a cost): to
                    // whoever sees both the stock and its cost.
                    'hole_paise' => $seeCost && $canView && $quantity < 0 ? max(-$value, 0) : null,
                ];
            }, $item['variants']),
        ], $items);
    }

    /**
     * A page of the branch's adjustments posted from $from to $to, latest
     * first, with their lines; and, with cost visibility, what was written
     * off and found in the period (reversed ones left out). A fixed number
     * of queries.
     *
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    private function list(User $user, Branch $branch, array $input, bool $seeCost): array
    {
        $today = TaxRates::today()->toDateString();
        $to = isset($input['to']) ? (string) $input['to'] : $today;
        $from = isset($input['from']) ? (string) $input['from'] : TrialBalance::yearStart($to);
        $reason = isset($input['reason']) ? (string) $input['reason'] : null;

        if ($from > $to) {
            throw ValidationException::withMessages(['to' => (string) __('Choose an end date on or after the start date.')]);
        }

        $period = fn (): Builder => StockAdjustment::query()
            ->join('vouchers', fn (JoinClause $join) => $join->on('vouchers.tenant_id', '=', 'stock_adjustments.tenant_id')->on('vouchers.id', '=', 'stock_adjustments.voucher_id'))
            ->where('stock_adjustments.branch_id', $branch->id)
            ->where('vouchers.posting_date', '>=', $from)
            ->where('vouchers.posting_date', '<=', $to)
            ->when($reason !== null, fn (Builder $query) => $query->where('stock_adjustments.reason', $reason));

        $after = isset($input['after'], $input['after_date']) ? [(string) $input['after_date'], (string) $input['after']] : null;
        $rows = $period()
            ->when($after !== null, fn (Builder $query) => $query->whereRaw('(vouchers.posting_date, stock_adjustments.id) < (?::date, ?::uuid)', $after ?? []))
            ->with([
                // select() before withExists(), which adds its own column.
                'voucher' => fn ($query) => $query->select(['id', 'number', 'posting_date', 'document_date', 'reported_late', 'total_paise'])->withExists('reversal'),
                'voucher.stockMoves' => fn ($query) => $query->orderBy('id')->select(['id', 'voucher_id', 'variant_id', 'quantity', 'value_paise']),
                'voucher.stockMoves.variant:id,item_id,options',
                'voucher.stockMoves.variant.item:id,name,base_unit_id',
                'voucher.stockMoves.variant.item.baseUnit:id,symbol,system_key',
                'creator:id,name',
            ])
            ->orderByDesc('vouchers.posting_date')
            ->orderByDesc('stock_adjustments.id')
            ->limit(self::PAGE + 1)
            ->get(['stock_adjustments.*']);

        $next = null;

        if ($rows->count() > self::PAGE) {
            $rows = $rows->take(self::PAGE);
            $last = $rows->last();
            $next = $last instanceof StockAdjustment ? ['date' => $last->voucher->posting_date->toDateString(), 'id' => $last->id] : null;
        }

        $totals = null;

        if ($seeCost) {
            $sums = (array) $period()->toBase()
                ->whereNotExists(fn ($query) => $query->selectRaw('1')->from('vouchers as r')
                    ->whereColumn('r.tenant_id', 'vouchers.tenant_id')->whereColumn('r.reverses_voucher_id', 'vouchers.id'))
                ->selectRaw("coalesce(sum(vouchers.total_paise) FILTER (WHERE stock_adjustments.reason <> 'found'), 0) AS written_off")
                ->selectRaw("coalesce(sum(vouchers.total_paise) FILTER (WHERE stock_adjustments.reason = 'found'), 0) AS found")
                ->first();
            $totals = ['written_off_paise' => (int) ($sums['written_off'] ?? 0), 'found_paise' => (int) ($sums['found'] ?? 0)];
        }

        $company = $branch->company;
        $canOpen = $company instanceof Company && $this->accounting->can($user, 'accounts.view', $company);

        return [
            'branch_id' => $branch->id,
            'from' => $from,
            'to' => $to,
            'today' => $today,
            'reason' => $reason,
            'totals' => $totals,
            'next' => $next,
            'later_page' => $after !== null,
            'rows' => $rows->values()->map(fn (StockAdjustment $adjustment): array => [
                'id' => $adjustment->id,
                'voucher_id' => $adjustment->voucher_id,
                'number' => $adjustment->voucher->number,
                'posting_date' => $adjustment->voucher->posting_date->toDateString(),
                'document_date' => $adjustment->voucher->document_date->toDateString(),
                'reported_late' => $adjustment->voucher->reported_late,
                'reason' => $adjustment->reason,
                'reason_label' => $adjustment->reasonLabel(),
                'note' => $adjustment->note,
                'itc' => $adjustment->itc_may_need_reversal,
                'reversed' => (bool) $adjustment->voucher->getAttribute('reversal_exists'),
                'who' => $adjustment->creator?->name,
                'link' => $canOpen,
                'value_paise' => $seeCost ? $adjustment->voucher->total_paise : null,
                'lines' => $adjustment->voucher->stockMoves->map(fn (StockMove $move): array => [
                    'id' => $move->id,
                    'variant_id' => $move->variant_id,
                    'item' => $move->variant->item->name,
                    'variant' => $move->variant->options === [] ? null : implode(', ', array_values($move->variant->options)),
                    'unit' => DefaultMasters::shownSymbol($move->variant->item->baseUnit->system_key, $move->variant->item->baseUnit->symbol),
                    'per_unit' => DefaultMasters::shownPerSymbol($move->variant->item->baseUnit->system_key, $move->variant->item->baseUnit->symbol),
                    'quantity' => Quantity::fromMilli(Quantity::toMilli($move->quantity)),
                    'value_paise' => $seeCost ? $move->value_paise : null,
                ])->values()->all(),
            ])->all(),
        ];
    }
}
