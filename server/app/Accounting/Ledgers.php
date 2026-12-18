<?php

declare(strict_types=1);

namespace App\Accounting;

use App\Models\Company;
use App\Models\VoucherLine;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;

/**
 * Reads the lines of one account or one party in a company, in the order
 * they entered the books (ADR 0031 §3): posting date, then ID. Each read is
 * one index range under row-level security (= on the company, the account
 * or party, a date range), keyset-paged, never OFFSET; two queries a page,
 * whatever its length. The ledger pages (PR-13c) are built on these.
 */
final class Ledgers
{
    public const PAGE = 100;

    /**
     * @param  array{0: string, 1: string}|null  $after  [posting date, line ID] of the last line read
     * @return Collection<int, VoucherLine>
     */
    public function partyLines(Company $company, string $partyId, ?string $from = null, ?string $to = null, ?array $after = null, int $size = self::PAGE): Collection
    {
        return $this->lines($company, 'party_id', $partyId, $from, $to, $after, $size);
    }

    /**
     * @param  array{0: string, 1: string}|null  $after  [posting date, line ID] of the last line read
     * @return Collection<int, VoucherLine>
     */
    public function accountLines(Company $company, string $accountId, ?string $from = null, ?string $to = null, ?array $after = null, int $size = self::PAGE): Collection
    {
        return $this->lines($company, 'account_id', $accountId, $from, $to, $after, $size);
    }

    /**
     * @param  'party_id'|'account_id'  $column
     * @param  array{0: string, 1: string}|null  $after
     * @return Collection<int, VoucherLine>
     */
    private function lines(Company $company, string $column, string $id, ?string $from, ?string $to, ?array $after, int $size): Collection
    {
        return VoucherLine::query()
            ->where('company_id', $company->id)
            ->where($column, $id)
            ->when($from !== null, fn (Builder $query) => $query->where('posting_date', '>=', $from))
            ->when($to !== null, fn (Builder $query) => $query->where('posting_date', '<=', $to))
            ->when($after !== null, fn (Builder $query) => $query->where(function (Builder $query) use ($after): void {
                $query->where('posting_date', '>', $after[0] ?? '')
                    ->orWhere(fn (Builder $query) => $query->where('posting_date', $after[0] ?? '')->where('id', '>', $after[1] ?? ''));
            }))
            ->with('voucher:id,number,kind,document_date,reported_late,narration')
            ->orderBy('posting_date')
            ->orderBy('id')
            ->limit($size)
            ->get();
    }
}
