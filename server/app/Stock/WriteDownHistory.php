<?php

declare(strict_types=1);

namespace App\Stock;

use App\Models\Branch;
use App\Models\StockWriteDownLine;

/**
 * The write-downs and write-backs of some variants at a branch (ADR 0032
 * amendment of 25 Dec 2026, #121 part 2): what a write-back may still
 * draw on, and the latest day either was dated, which a new run of the
 * same item may not precede. One query, by branch and variant (`=` and
 * `IN`).
 */
final readonly class WriteDownHistory
{
    /**
     * The variants written down at the branch on or before $asOn, at most
     * $limit, by ID: what a write-back looks at. One query.
     *
     * @return list<string>
     */
    public function writtenDown(Branch $branch, string $asOn, int $limit): array
    {
        return array_values(StockWriteDownLine::query()->toBase()
            ->join('stock_write_downs as runs', fn ($join) => $join->on('runs.tenant_id', '=', 'stock_write_down_lines.tenant_id')->on('runs.id', '=', 'stock_write_down_lines.write_down_id'))
            ->where('runs.branch_id', $branch->id)
            ->where('runs.kind', 'write_down')
            ->where('runs.as_on', '<=', $asOn)
            ->distinct()
            ->orderBy('stock_write_down_lines.variant_id')
            ->limit($limit)
            ->pluck('stock_write_down_lines.variant_id')
            ->map(fn (mixed $id): string => (string) $id)
            ->all());
    }

    /**
     * By variant: its write-down lines, oldest first, each with its
     * write-backs as [amount, its day]; and the latest day
     * any run of it was dated.
     *
     * @param  list<string>  $variantIds
     * @return array<string, array{latest: string|null, downs: list<array{line_id: string, run_id: string, voucher_id: string, number: string, as_on: string, held: int, amount: int, backs: list<array{0: int, 1: string}>}>}>
     */
    public function of(Branch $branch, array $variantIds): array
    {
        if ($variantIds === []) {
            return [];
        }

        $rows = StockWriteDownLine::query()->toBase()
            ->join('stock_write_downs as runs', fn ($join) => $join->on('runs.tenant_id', '=', 'stock_write_down_lines.tenant_id')->on('runs.id', '=', 'stock_write_down_lines.write_down_id'))
            ->join('vouchers', fn ($join) => $join->on('vouchers.tenant_id', '=', 'runs.tenant_id')->on('vouchers.id', '=', 'runs.voucher_id'))
            ->where('runs.branch_id', $branch->id)
            ->whereIn('stock_write_down_lines.variant_id', $variantIds)
            ->orderBy('runs.as_on')
            ->orderBy('stock_write_down_lines.id')
            ->get([
                'stock_write_down_lines.id', 'stock_write_down_lines.variant_id', 'stock_write_down_lines.held_on_date',
                'stock_write_down_lines.amount_paise', 'stock_write_down_lines.writes_back_line_id',
                'runs.id as run_id', 'runs.kind', 'runs.as_on', 'vouchers.id as voucher_id', 'vouchers.number',
            ]);

        /** @var array<string, string> $latest */
        $latest = [];
        /** @var array<string, list<array{int, string}>> $backs */
        $backs = [];
        /** @var array<string, list<array{line_id: string, run_id: string, voucher_id: string, number: string, as_on: string, held: int, amount: int}>> $downs */
        $downs = [];

        foreach ($rows as $row) {
            $row = (array) $row;
            $variantId = (string) $row['variant_id'];
            $asOn = substr((string) $row['as_on'], 0, 10);
            $latest[$variantId] = max($latest[$variantId] ?? $asOn, $asOn);

            if ($row['kind'] === 'write_back') {
                $backs[(string) $row['writes_back_line_id']][] = [(int) $row['amount_paise'], $asOn];

                continue;
            }

            $downs[$variantId][] = [
                'line_id' => (string) $row['id'],
                'run_id' => (string) $row['run_id'],
                'voucher_id' => (string) $row['voucher_id'],
                'number' => (string) $row['number'],
                'as_on' => $asOn,
                'held' => Quantity::toMilli((string) $row['held_on_date']),
                'amount' => (int) $row['amount_paise'],
            ];
        }

        $found = [];

        foreach ($variantIds as $variantId) {
            $found[$variantId] = [
                'latest' => $latest[$variantId] ?? null,
                'downs' => array_map(
                    fn (array $down): array => $down + ['backs' => $backs[$down['line_id']] ?? []],
                    $downs[$variantId] ?? [],
                ),
            ];
        }

        return $found;
    }
}
