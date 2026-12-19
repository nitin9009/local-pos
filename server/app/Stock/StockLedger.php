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
 * costs; while stock is valued only coming in (ADR 0032 §2), the value on
 * hand is their sum.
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
     * On hand at the branch on $asOn, a variant a row, ordered by variant
     * ID (keyset on $after): those with any move, or only those below
     * zero. $variantIds narrows it to a search.
     *
     * @param  list<string>|null  $variantIds
     * @return list<array{variant_id: string, quantity: int, value_paise: int}>
     */
    public function onHand(Branch $branch, string $asOn, bool $belowZero = false, ?array $variantIds = null, ?string $after = null, int $size = self::SUMMARY_PAGE): array
    {
        if ($variantIds === []) {
            return [];
        }

        $rows = $this->moves($branch)
            ->where('posting_date', '<=', $asOn)
            ->when($variantIds !== null, fn (QueryBuilder $query) => $query->whereIn('variant_id', $variantIds ?? []))
            ->when($after !== null, fn (QueryBuilder $query) => $query->where('variant_id', '>', $after))
            ->groupBy('variant_id')
            ->when($belowZero, fn (QueryBuilder $query) => $query->havingRaw('sum(quantity) < 0'))
            ->orderBy('variant_id')
            ->limit($size)
            ->addSelect('variant_id')
            ->get()
            ->all();

        return array_values(array_map(fn (object $row): array => self::row((array) $row), $rows));
    }

    /** How many variants are below zero at the branch on $asOn: one query. */
    public function belowZeroCount(Branch $branch, string $asOn): int
    {
        $below = $this->moves($branch)
            ->where('posting_date', '<=', $asOn)
            ->groupBy('variant_id')
            ->havingRaw('sum(quantity) < 0')
            ->select('variant_id');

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
     * A variant's quantity at the branch before $from, what came in and
     * went out from $from to $to, and what moved in the period up to and
     * including the line $after (for a later page's brought-forward line).
     *
     * @param  array{0: string, 1: string}|null  $after
     * @return array{opening: int, in: int, out: int, carried: int}
     */
    public function totals(Branch $branch, string $variantId, string $from, string $to, ?array $after = null): array
    {
        $query = $this->moves($branch)
            ->where('variant_id', $variantId)
            ->where('posting_date', '<=', $to)
            ->selectRaw('coalesce(sum(quantity) FILTER (WHERE posting_date < ?), 0) AS opening', [$from])
            ->selectRaw('coalesce(sum(quantity) FILTER (WHERE posting_date >= ? AND quantity > 0), 0) AS qty_in', [$from])
            ->selectRaw('coalesce(sum(quantity) FILTER (WHERE posting_date >= ? AND quantity < 0), 0) AS qty_out', [$from]);

        if ($after === null) {
            $query->selectRaw('0 AS carried');
        } else {
            $query->selectRaw(
                'coalesce(sum(quantity) FILTER (WHERE posting_date >= ? AND (posting_date, id) <= (?::date, ?::uuid)), 0) AS carried',
                [$from, $after[0], $after[1]],
            );
        }

        $row = (array) $query->first();

        return [
            'opening' => Quantity::toMilli((string) ($row['opening'] ?? '0')),
            'in' => Quantity::toMilli((string) ($row['qty_in'] ?? '0')),
            'out' => -Quantity::toMilli((string) ($row['qty_out'] ?? '0')),
            'carried' => Quantity::toMilli((string) ($row['carried'] ?? '0')),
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
            ->with(['voucher:id,number,kind,document_date,reported_late,narration', 'godown:id,name,code'])
            ->orderBy('posting_date')
            ->orderBy('id')
            ->limit($size)
            ->get();
    }

    /** The branch's moves, summed per row where grouped. */
    private function moves(Branch $branch): QueryBuilder
    {
        return StockMove::query()->toBase()
            ->where('company_id', $branch->company_id)
            ->whereIn('godown_id', $this->godownIds($branch))
            ->selectRaw('sum(quantity) AS quantity, sum(value_paise) AS value_paise');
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
