<?php

declare(strict_types=1);

namespace App\Http\Controllers\Stock;

use App\Accounting\AccountingAccess;
use App\Accounting\TrialBalance;
use App\Http\Controllers\Controller;
use App\Items\ItemAccess;
use App\Items\ItemList;
use App\Masters\DefaultMasters;
use App\Models\Branch;
use App\Models\Company;
use App\Models\ItemVariant;
use App\Models\StockMove;
use App\Models\User;
use App\Stock\Quantity;
use App\Stock\StockAccess;
use App\Stock\StockLedger;
use App\Tax\TaxRates;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Stock → Stock summary and a variant's stock ledger (ADR 0032): what a
 * branch has on hand, the variants below zero, and each move with a running
 * balance. stock.view somewhere for the pages; the branches listed need it
 * at the branch. Values are costs: sent only where see_cost_and_margin
 * allows.
 */
final class StockController extends Controller
{
    /** Items a summary search narrows to. */
    public const SEARCHED = 50;

    public function __construct(
        private readonly StockAccess $stock,
        private readonly StockLedger $ledger,
        private readonly ItemAccess $items,
        private readonly AccountingAccess $accounting,
    ) {}

    public function index(Request $request, #[CurrentUser] User $user, ItemList $list): Response
    {
        $input = $request->validate([
            'branch' => ['nullable', 'uuid'],
            'search' => ['nullable', 'string', 'max:60'],
            'below_zero' => ['nullable', 'boolean'],
            'as_on' => ['nullable', 'date_format:Y-m-d'],
            'after' => ['nullable', 'uuid'],
        ]);
        $branches = $this->stock->viewableBranches($user);
        $branch = BranchOptions::pick($branches, isset($input['branch']) ? (string) $input['branch'] : null);
        $seeCost = $this->items->canSeeCost($user);

        return Inertia::render('stock/summary', [
            'branches' => BranchOptions::of($branches),
            'summary' => $branch === null ? null : $this->summary($branch, $input, $list, $seeCost),
            'canSeeCost' => $seeCost,
        ]);
    }

    public function ledger(Request $request, #[CurrentUser] User $user, string $variant): Response
    {
        $input = $request->validate([
            'branch' => ['nullable', 'uuid'],
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d'],
            'after' => ['nullable', 'uuid'],
            'after_date' => ['nullable', 'date_format:Y-m-d'],
        ]);
        $found = ItemVariant::query()
            ->with(['item:id,tenant_id,name,kind,base_unit_id,archived_at', 'item.baseUnit:id,symbol,system_key'])
            ->findOrFail($variant);

        if ($found->item->kind !== 'goods') {
            abort(404);
        }

        $branches = $this->stock->viewableBranches($user);
        $branch = BranchOptions::pick($branches, isset($input['branch']) ? (string) $input['branch'] : null);
        $seeCost = $this->items->canSeeCost($user);

        return Inertia::render('stock/ledger', [
            'branches' => BranchOptions::of($branches),
            'subject' => [
                'variant_id' => $found->id,
                'item_id' => $found->item_id,
                'item' => $found->item->name,
                'variant' => self::variantLabel($found),
                'sku' => $found->sku,
                'unit' => DefaultMasters::shownSymbol($found->item->baseUnit->system_key, $found->item->baseUnit->symbol),
                'per_unit' => DefaultMasters::shownPerSymbol($found->item->baseUnit->system_key, $found->item->baseUnit->symbol),
                'archived' => $found->item->archived_at !== null || $found->archived_at !== null,
            ],
            'statement' => $branch === null ? null : $this->statement($user, $branch, $found, $input, $seeCost),
            'canSeeCost' => $seeCost,
        ]);
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    private function summary(Branch $branch, array $input, ItemList $list, bool $seeCost): array
    {
        $today = TaxRates::today()->toDateString();
        $asOn = isset($input['as_on']) ? (string) $input['as_on'] : $today;
        $search = trim((string) ($input['search'] ?? ''));
        $belowZero = (bool) ($input['below_zero'] ?? false);
        $after = isset($input['after']) ? (string) $input['after'] : null;

        [$searched, $limited] = $search === '' ? [null, false] : $this->searched($list, $search);
        $rows = $this->ledger->onHand($branch, $asOn, $belowZero, $searched, $after, StockLedger::SUMMARY_PAGE + 1);
        $next = null;

        if (count($rows) > StockLedger::SUMMARY_PAGE) {
            $rows = array_slice($rows, 0, StockLedger::SUMMARY_PAGE);
            $next = $rows[count($rows) - 1]['variant_id'];
        }

        $variants = ItemVariant::query()
            ->with(['item:id,tenant_id,name,base_unit_id,archived_at', 'item.baseUnit:id,symbol,system_key'])
            ->whereIn('id', array_column($rows, 'variant_id'))
            ->get(['id', 'tenant_id', 'item_id', 'sku', 'options', 'archived_at'])
            ->keyBy('id');

        return [
            'branch_id' => $branch->id,
            'company' => $branch->company?->name,
            'as_on' => $asOn,
            'today' => $today,
            'search' => $search,
            // How many goods the search narrowed to, when it found more.
            'search_limited' => $limited ? self::SEARCHED : null,
            'below_zero' => $belowZero,
            'below_zero_count' => $this->ledger->belowZeroCount($branch, $asOn),
            'rows' => array_values(array_filter(array_map(function (array $row) use ($variants, $seeCost): ?array {
                $variant = $variants->get($row['variant_id']);

                if (! $variant instanceof ItemVariant) {
                    return null;
                }

                return [
                    'variant_id' => $variant->id,
                    'item' => $variant->item->name,
                    'variant' => self::variantLabel($variant),
                    'sku' => $variant->sku,
                    'unit' => DefaultMasters::shownSymbol($variant->item->baseUnit->system_key, $variant->item->baseUnit->symbol),
                    'per_unit' => DefaultMasters::shownPerSymbol($variant->item->baseUnit->system_key, $variant->item->baseUnit->symbol),
                    'quantity' => Quantity::fromMilli($row['quantity']),
                    'below_zero' => $row['quantity'] < 0,
                    'archived' => $variant->item->archived_at !== null || $variant->archived_at !== null,
                    'value_paise' => $seeCost ? $row['value_paise'] : null,
                ];
            }, $rows))),
            'next' => $next,
            'later_page' => $after !== null,
        ];
    }

    /**
     * A variant's moves at the branch for the period, with its opening,
     * running and closing quantities.
     *
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    private function statement(User $user, Branch $branch, ItemVariant $variant, array $input, bool $seeCost): array
    {
        $today = TaxRates::today()->toDateString();
        $to = isset($input['to']) ? (string) $input['to'] : $today;
        $from = isset($input['from']) ? (string) $input['from'] : TrialBalance::yearStart($to);

        if ($from > $to) {
            throw ValidationException::withMessages(['to' => (string) __('Choose an end date on or after the start date.')]);
        }

        $after = isset($input['after'], $input['after_date']) ? [(string) $input['after_date'], (string) $input['after']] : null;
        $totals = $this->ledger->totals($branch, $variant->id, $from, $to, $after);
        $lines = $this->ledger->lines($branch, $variant->id, $from, $to, $after, StockLedger::LEDGER_PAGE + 1);
        $next = null;

        if ($lines->count() > StockLedger::LEDGER_PAGE) {
            $lines = $lines->take(StockLedger::LEDGER_PAGE);
            $last = $lines->last();
            $next = $last instanceof StockMove ? ['date' => $last->posting_date->toDateString(), 'id' => $last->id] : null;
        }

        $company = $branch->company;
        $canOpen = $company instanceof Company && $this->accounting->can($user, 'accounts.view', $company);
        $balance = $totals['opening'] + $totals['carried'];
        $worth = $totals['opening_value'] + $totals['carried_value'];
        $cost = fn (int $paise): ?int => $seeCost ? $paise : null;

        return [
            'branch_id' => $branch->id,
            'from' => $from,
            'to' => $to,
            'today' => $today,
            'opening' => Quantity::fromMilli($totals['opening']),
            'opening_value_paise' => $cost($totals['opening_value']),
            'brought_forward' => $after === null ? null : Quantity::fromMilli($balance),
            'brought_forward_value_paise' => $after === null ? null : $cost($worth),
            'in' => Quantity::fromMilli($totals['in']),
            'out' => Quantity::fromMilli($totals['out']),
            'closing' => Quantity::fromMilli($totals['opening'] + $totals['in'] - $totals['out']),
            'closing_value_paise' => $cost($totals['closing_value']),
            'lines' => $lines->values()->map(function (StockMove $move) use (&$balance, &$worth, $cost, $canOpen): array {
                $balance += Quantity::toMilli($move->quantity);
                $worth += $move->value_paise;

                return [
                    'id' => $move->id,
                    'posting_date' => $move->posting_date->toDateString(),
                    // A voucher reported late shows its own date beside it.
                    'document_date' => $move->voucher->document_date->toDateString(),
                    'reported_late' => $move->voucher->reported_late,
                    'voucher_id' => $move->voucher_id,
                    'number' => $move->voucher->number,
                    'kind' => $move->voucher->shownKind(),
                    // A value written down or back moves no quantity (ADR 0032, #121): neither in nor out.
                    'value_only' => Quantity::toMilli($move->quantity) !== 0 ? null : ($move->value_paise < 0 ? 'down' : 'up'),
                    'link' => $canOpen,
                    'godown' => $move->godown->shownName(),
                    'quantity' => Quantity::fromMilli(Quantity::toMilli($move->quantity)),
                    'balance' => Quantity::fromMilli($balance),
                    'value_paise' => $cost($move->value_paise),
                    'value_balance_paise' => $cost($worth),
                ];
            })->all(),
            'next' => $next,
        ];
    }

    /**
     * The variants of the goods a search finds (name, or barcode and SKU
     * exactly), archived ones too: they may still have stock. At most
     * SEARCHED items of each; true when it found more.
     *
     * @return array{0: list<string>, 1: bool}
     */
    private function searched(ItemList $list, string $search): array
    {
        $narrow = fn (Builder $query) => $query->where('kind', 'goods');
        $ids = [];
        $limited = false;

        foreach ([false, true] as $archived) {
            $found = $list->page($search, null, null, $archived, null, self::SEARCHED, $narrow);
            $limited = $limited || $found['next'] !== null;

            foreach ($found['items'] as $item) {
                $ids[] = $item->id;
            }
        }

        return [
            $ids === [] ? [] : array_values(ItemVariant::query()->whereIn('item_id', $ids)->pluck('id')->map(fn (mixed $id): string => (string) $id)->all()),
            $limited,
        ];
    }

    private static function variantLabel(ItemVariant $variant): ?string
    {
        return $variant->options === [] ? null : implode(', ', array_values($variant->options));
    }
}
