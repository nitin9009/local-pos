<?php

declare(strict_types=1);

namespace App\Stock;

use App\Models\Branch;
use App\Models\Godown;
use App\Models\StockMove;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Query\Builder as QueryBuilder;

/**
 * Reads the stock ledger (ADR 0032): what a branch has on hand, and each
 * variant's moves with a running balance. Everything by posting date, in
 * the item's base unit, as thousandths (Quantity). Values are the moves'
 * costs, fixed when posted (a move out at the weighted average then, ADR
 * 0032 amendment on stock adjustments), so the value on hand is their sum.
 *
 * The stock_moves index (tenant, company, variant, posting date, id) serves
 * both: a branch is its godowns, filtered with = and IN only (leakproof
 * under row-level security, ADR 0014).
 */
final readonly class StockLedger
{
    /** Rows a page of the summary shows. */
    public const SUMMARY_PAGE = 100;

    /** Lines a page of a variant's ledger shows. */
    public const LEDGER_PAGE = 100;

    /**
     * On hand at the branch on $asOn, a variant a row, by item name (A to
     * Z, any case), then variant options, then ID; a later page starts
     * after the variant $after. Those with any move, or only those below
     * zero. $variantIds narrows it to a search.
     *
     * Names compare with text < and >, which under row-level security
     * filter after the scan (ADR 0014): the sums read every move of the
     * branch anyway.
     *
     * @param  list<string>|null  $variantIds
     * @return list<array{variant_id: string, quantity: int, value_paise: int}>
     */
    public function onHand(Branch $branch, string $asOn, bool $belowZero = false, ?array $variantIds = null, ?string $after = null, int $size = self::SUMMARY_PAGE): array
    {
        if ($variantIds === []) {
            return [];
        }

        $order = 'lower(items.name), item_variants.options::text, stock_moves.variant_id';
        $rows = $this->moves($branch)
            ->join('item_variants', fn ($join) => $join->on('item_variants.tenant_id', '=', 'stock_moves.tenant_id')->on('item_variants.id', '=', 'stock_moves.variant_id'))
            ->join('items', fn ($join) => $join->on('items.tenant_id', '=', 'item_variants.tenant_id')->on('items.id', '=', 'item_variants.item_id'))
            ->where('stock_moves.posting_date', '<=', $asOn)
            ->when($variantIds !== null, fn (QueryBuilder $query) => $query->whereIn('stock_moves.variant_id', $variantIds ?? []))
            ->when($after !== null, fn (QueryBuilder $query) => $query->whereRaw(
                "({$order}) > (SELECT lower(i.name), v.options::text, v.id FROM public.item_variants v JOIN public.items i ON i.tenant_id = v.tenant_id AND i.id = v.item_id WHERE v.id = ?)",
                [$after],
            ))
            ->groupBy('stock_moves.variant_id', 'items.name', 'item_variants.options')
            ->when($belowZero, fn (QueryBuilder $query) => $query->havingRaw('sum(stock_moves.quantity) < 0'))
            ->orderByRaw($order)
            ->limit($size)
            ->addSelect('stock_moves.variant_id')
            ->get()
            ->all();

        return array_values(array_map(fn (object $row): array => self::row((array) $row), $rows));
    }

    /**
     * Every variant with stock held at the branch on $asOn, worth something:
     * what a write-down to net realisable value looks at. One query, at
     * most $limit rows, by variant ID.
     *
     * @return list<array{variant_id: string, quantity: int, value_paise: int}>
     */
    public function held(Branch $branch, string $asOn, int $limit): array
    {
        $rows = $this->moves($branch)
            ->where('stock_moves.posting_date', '<=', $asOn)
            ->groupBy('stock_moves.variant_id')
            ->havingRaw('sum(stock_moves.quantity) > 0')
            ->havingRaw('sum(stock_moves.value_paise) > 0')
            ->orderBy('stock_moves.variant_id')
            ->limit($limit)
            ->addSelect('stock_moves.variant_id')
            ->get()
            ->all();

        return array_values(array_map(fn (object $row): array => self::row((array) $row), $rows));
    }

    /** How many variants are below zero at the branch on $asOn: one query. */
    public function belowZeroCount(Branch $branch, string $asOn): int
    {
        $below = $this->moves($branch)
            ->where('stock_moves.posting_date', '<=', $asOn)
            ->groupBy('stock_moves.variant_id')
            ->havingRaw('sum(stock_moves.quantity) < 0')
            ->select('stock_moves.variant_id');

        return (int) $branch->getConnection()->query()->fromSub($below, 'below')->count();
    }

    /**
     * On hand of each of $variantIds at each of $branches, today: one query.
     *
     * @param  list<string>  $variantIds
     * @param  list<Branch>  $branches
     * @return list<array{variant_id: string, branch_id: string, quantity: int, value_paise: int}>
     */
    public function onHandAt(array $variantIds, array $branches, string $asOn): array
    {
        if ($variantIds === [] || $branches === []) {
            return [];
        }

        $rows = StockMove::query()->toBase()
            ->join('godowns', fn ($join) => $join->on('godowns.tenant_id', '=', 'stock_moves.tenant_id')->on('godowns.id', '=', 'stock_moves.godown_id'))
            ->whereIn('godowns.branch_id', array_map(fn (Branch $branch): string => $branch->id, $branches))
            ->whereIn('stock_moves.variant_id', $variantIds)
            ->where('stock_moves.posting_date', '<=', $asOn)
            ->groupBy('stock_moves.variant_id', 'godowns.branch_id')
            ->orderBy('godowns.branch_id')
            ->orderBy('stock_moves.variant_id')
            ->selectRaw('stock_moves.variant_id, godowns.branch_id, sum(stock_moves.quantity) AS quantity, sum(stock_moves.value_paise) AS value_paise')
            ->get()
            ->all();

        return array_values(array_map(fn (object $row): array => [
            ...self::row((array) $row),
            'branch_id' => (string) ((array) $row)['branch_id'],
        ], $rows));
    }

    /**
     * Each variant's moves out at the branch after $after, in posting order
     * (posting date, then voucher): [posting date, quantity out, quantity
     * on hand before it], in thousandths. A voucher's moves of a variant
     * count as one, so a move between the branch's godowns is none. What
     * a write-down's share follows under weighted average (NetRealisableValue::
     * surviving). Two queries: on hand at $after, and the vouchers after it.
     *
     * @param  list<string>  $variantIds
     * @return array<string, list<array{0: string, 1: int, 2: int}>>
     */
    public function outflows(Branch $branch, array $variantIds, string $after): array
    {
        if ($variantIds === []) {
            return [];
        }

        $balance = [];

        foreach ($this->onHandAt($variantIds, [$branch], $after) as $row) {
            $balance[$row['variant_id']] = $row['quantity'];
        }

        $rows = StockMove::query()->toBase()
            ->where('stock_moves.company_id', $branch->company_id)
            ->whereIn('stock_moves.godown_id', $this->godownIds($branch))
            ->whereIn('stock_moves.variant_id', $variantIds)
            ->where('stock_moves.posting_date', '>', $after)
            ->groupBy('stock_moves.variant_id', 'stock_moves.posting_date', 'stock_moves.voucher_id')
            ->orderBy('stock_moves.variant_id')
            ->orderBy('stock_moves.posting_date')
            ->orderBy('stock_moves.voucher_id')
            ->selectRaw('stock_moves.variant_id, stock_moves.posting_date, sum(stock_moves.quantity) AS quantity')
            ->get();
        $found = [];

        foreach ($rows as $row) {
            $row = (array) $row;
            $variantId = (string) $row['variant_id'];
            $moved = Quantity::toMilli((string) $row['quantity']);
            $before = $balance[$variantId] ?? 0;
            $balance[$variantId] = $before + $moved;

            if ($moved < 0) {
                $found[$variantId][] = [substr((string) $row['posting_date'], 0, 10), -$moved, $before];
            }
        }

        return $found;
    }

    /**
     * Every variant at a branch of the current business with nothing on
     * hand on $asOn but a value left over, for books:check: weighted
     * average leaves none (AdjustmentValue), so one means something valued
     * stock another way. One query over the business's moves.
     *
     * @return list<array{company_id: string, branch_id: string, variant_id: string, value_paise: int}>
     */
    public function leftovers(string $asOn): array
    {
        $rows = StockMove::query()->toBase()
            ->join('godowns', fn ($join) => $join->on('godowns.tenant_id', '=', 'stock_moves.tenant_id')->on('godowns.id', '=', 'stock_moves.godown_id'))
            ->where('stock_moves.posting_date', '<=', $asOn)
            ->groupBy('stock_moves.company_id', 'godowns.branch_id', 'stock_moves.variant_id')
            ->havingRaw('sum(stock_moves.quantity) = 0')
            ->havingRaw('sum(stock_moves.value_paise) <> 0')
            ->orderBy('stock_moves.company_id')
            ->orderBy('godowns.branch_id')
            ->orderBy('stock_moves.variant_id')
            ->selectRaw('stock_moves.company_id, godowns.branch_id, stock_moves.variant_id, sum(stock_moves.value_paise) AS value_paise')
            ->get()
            ->all();

        return array_values(array_map(fn (object $row): array => [
            'company_id' => (string) ((array) $row)['company_id'],
            'branch_id' => (string) ((array) $row)['branch_id'],
            'variant_id' => (string) ((array) $row)['variant_id'],
            'value_paise' => (int) ((array) $row)['value_paise'],
        ], $rows));
    }

    /**
     * A variant's quantity and value at the branch before $from, what came
     * in and went out from $from to $to, the value at $to, and what moved
     * in the period up to and including the line $after (for a later
     * page's brought-forward line).
     *
     * @param  array{0: string, 1: string}|null  $after
     * @return array{opening: int, in: int, out: int, carried: int, opening_value: int, closing_value: int, carried_value: int}
     */
    public function totals(Branch $branch, string $variantId, string $from, string $to, ?array $after = null): array
    {
        $query = $this->moves($branch)
            ->where('stock_moves.variant_id', $variantId)
            ->where('stock_moves.posting_date', '<=', $to)
            ->selectRaw('coalesce(sum(quantity) FILTER (WHERE posting_date < ?), 0) AS opening', [$from])
            ->selectRaw('coalesce(sum(quantity) FILTER (WHERE posting_date >= ? AND quantity > 0), 0) AS qty_in', [$from])
            ->selectRaw('coalesce(sum(quantity) FILTER (WHERE posting_date >= ? AND quantity < 0), 0) AS qty_out', [$from])
            ->selectRaw('coalesce(sum(value_paise) FILTER (WHERE posting_date < ?), 0) AS opening_value', [$from])
            ->selectRaw('coalesce(sum(value_paise), 0) AS closing_value');

        if ($after === null) {
            $query->selectRaw('0 AS carried, 0 AS carried_value');
        } else {
            $carried = 'posting_date >= ? AND (posting_date, id) <= (?::date, ?::uuid)';
            $query->selectRaw("coalesce(sum(quantity) FILTER (WHERE {$carried}), 0) AS carried", [$from, $after[0], $after[1]])
                ->selectRaw("coalesce(sum(value_paise) FILTER (WHERE {$carried}), 0) AS carried_value", [$from, $after[0], $after[1]]);
        }

        $row = (array) $query->first();

        return [
            'opening' => Quantity::toMilli((string) ($row['opening'] ?? '0')),
            'in' => Quantity::toMilli((string) ($row['qty_in'] ?? '0')),
            'out' => -Quantity::toMilli((string) ($row['qty_out'] ?? '0')),
            'carried' => Quantity::toMilli((string) ($row['carried'] ?? '0')),
            'opening_value' => (int) ($row['opening_value'] ?? 0),
            'closing_value' => (int) ($row['closing_value'] ?? 0),
            'carried_value' => (int) ($row['carried_value'] ?? 0),
        ];
    }

    /**
     * A variant's moves at the branch from $from to $to, by posting date
     * and ID, after the line $after: with their vouchers and godowns.
     *
     * @param  array{0: string, 1: string}|null  $after
     * @return Collection<int, StockMove>
     */
    public function lines(Branch $branch, string $variantId, string $from, string $to, ?array $after = null, int $size = self::LEDGER_PAGE): Collection
    {
        return StockMove::query()
            ->where('company_id', $branch->company_id)
            ->whereIn('godown_id', $this->godownIds($branch))
            ->where('variant_id', $variantId)
            ->where('posting_date', '>=', $from)
            ->where('posting_date', '<=', $to)
            ->when($after !== null, fn (Builder $query) => $query->where(function (Builder $query) use ($after): void {
                $query->where('posting_date', '>', $after[0] ?? '')
                    ->orWhere(fn (Builder $query) => $query->where('posting_date', $after[0] ?? '')->where('id', '>', $after[1] ?? ''));
            }))
            ->with(['voucher:id,number,kind,source_type,document_date,reported_late,narration', 'godown:id,name,code'])
            ->orderBy('posting_date')
            ->orderBy('id')
            ->limit($size)
            ->get();
    }

    /** The branch's moves, summed per row where grouped. */
    private function moves(Branch $branch): QueryBuilder
    {
        return StockMove::query()->toBase()
            ->where('stock_moves.company_id', $branch->company_id)
            ->whereIn('stock_moves.godown_id', $this->godownIds($branch))
            ->selectRaw('sum(stock_moves.quantity) AS quantity, sum(stock_moves.value_paise) AS value_paise');
    }

    /**
     * The branch's godowns, as a subquery: one main godown for now, more in
     * Phase 3.
     */
    private function godownIds(Branch $branch): QueryBuilder
    {
        return Godown::query()->toBase()->where('branch_id', $branch->id)->select('id');
    }

    /**
     * @param  array<string, mixed>  $row
     * @return array{variant_id: string, quantity: int, value_paise: int}
     */
    private static function row(array $row): array
    {
        return [
            'variant_id' => (string) $row['variant_id'],
            'quantity' => Quantity::toMilli((string) ($row['quantity'] ?? '0')),
            'value_paise' => (int) ($row['value_paise'] ?? 0),
        ];
    }
}
