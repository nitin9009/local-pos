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
 * or party, a date range), keyset-paged, never OFFSET; a page of lines is
 * three queries whatever its length, and its totals one more.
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
        return $this->lines($company, 'party_id', $partyId, $from, $to, $after, $size)
            ->load('account:id,name,system_key');
    }

    /**
     * @param  array{0: string, 1: string}|null  $after  [posting date, line ID] of the last line read
     * @return Collection<int, VoucherLine>
     */
    public function accountLines(Company $company, string $accountId, ?string $from = null, ?string $to = null, ?array $after = null, int $size = self::PAGE): Collection
    {
        return $this->lines($company, 'account_id', $accountId, $from, $to, $after, $size)
            ->load('party:id,name');
    }

    /**
     * The figures around a page of an account's lines, in one query.
     *
     * @param  string|null  $countFrom  the first day that counts: an income or expense account starts each financial year at nil
     * @param  array{0: string, 1: string}|null  $after  [posting date, line ID] of the last line on earlier pages
     * @return array{opening: int, debits: int, credits: int, carried: int}
     */
    public function accountTotals(Company $company, string $accountId, string $from, string $to, ?string $countFrom = null, ?array $after = null): array
    {
        return $this->totals($company, 'account_id', $accountId, $from, $to, $countFrom, $after);
    }

    /**
     * Each account's balance through $to (debits less credits, so what is
     * owed to a lender is below nil), by account ID, in one query (`IN`).
     * Accounts with no lines are left out.
     *
     * @param  list<string>  $accountIds
     * @return array<string, int>
     */
    public function accountBalances(Company $company, array $accountIds, string $to): array
    {
        if ($accountIds === []) {
            return [];
        }

        return VoucherLine::query()
            ->toBase()
            ->where('company_id', $company->id)
            ->whereIn('account_id', $accountIds)
            ->where('posting_date', '<=', $to)
            ->groupBy('account_id')
            ->select('account_id')
            ->selectRaw('sum(debit_paise - credit_paise) AS balance')
            ->get()
            ->mapWithKeys(fn (object $row): array => [(string) $row->account_id => (int) $row->balance])
            ->all();
    }

    /**
     * What each of $partyIds owes on one account (debits less credits),
     * over every posting date, in one query: a party missing from the
     * answer has no lines there. The counter's pull sends customers'
     * balances on the Customers account this way (A8-0), as the web
     * counter sums one customer's for its credit limit.
     *
     * @param  list<string>  $partyIds
     * @return array<string, int>
     */
    public function partyBalances(Company $company, string $accountId, array $partyIds): array
    {
        if ($partyIds === []) {
            return [];
        }

        return VoucherLine::query()
            ->toBase()
            ->where('company_id', $company->id)
            ->where('account_id', $accountId)
            ->whereIn('party_id', $partyIds)
            ->groupBy('party_id')
            ->select('party_id')
            ->selectRaw('sum(debit_paise - credit_paise) AS balance')
            ->get()
            ->mapWithKeys(fn (object $row): array => [(string) $row->party_id => (int) $row->balance])
            ->all();
    }

    /**
     * The figures around a page of a party's lines, in one query. A party
     * is in the balance sheet, so everything before $from counts.
     *
     * @param  array{0: string, 1: string}|null  $after  [posting date, line ID] of the last line on earlier pages
     * @return array{opening: int, debits: int, credits: int, carried: int}
     */
    public function partyTotals(Company $company, string $partyId, string $from, string $to, ?array $after = null): array
    {
        return $this->totals($company, 'party_id', $partyId, $from, $to, null, $after);
    }

    /**
     * The other lines of the vouchers that $lines belong to, by voucher:
     * what a ledger shows as "particulars". Three queries, however many.
     *
     * @param  Collection<int, VoucherLine>  $lines
     * @return array<string, list<VoucherLine>>
     */
    public function otherLines(Company $company, Collection $lines): array
    {
        $vouchers = $lines->pluck('voucher_id')->unique()->values()->all();

        if ($vouchers === []) {
            return [];
        }

        $others = [];

        foreach (VoucherLine::query()
            ->where('company_id', $company->id)
            ->whereIn('voucher_id', $vouchers)
            ->with(['account:id,name,system_key', 'party:id,name'])
            ->orderBy('voucher_id')
            ->orderBy('line_no')
            ->get(['id', 'voucher_id', 'line_no', 'account_id', 'party_id', 'debit_paise', 'credit_paise']) as $line) {
            $others[$line->voucher_id][] = $line;
        }

        return $others;
    }

    /**
     * opening: the balance (debits less credits) before $from, counted from
     * $countFrom when given; debits and credits: the period's; carried: the
     * movement in the period up to and including the line $after.
     *
     * @param  'party_id'|'account_id'  $column
     * @param  array{0: string, 1: string}|null  $after
     * @return array{opening: int, debits: int, credits: int, carried: int}
     */
    private function totals(Company $company, string $column, string $id, string $from, string $to, ?string $countFrom, ?array $after): array
    {
        $query = VoucherLine::query()
            ->toBase()
            ->where('company_id', $company->id)
            ->where($column, $id)
            ->where('posting_date', '<=', $to)
            ->when($countFrom !== null, fn ($query) => $query->where('posting_date', '>=', $countFrom))
            ->selectRaw('coalesce(sum(debit_paise - credit_paise) FILTER (WHERE posting_date < ?), 0) AS opening', [$from])
            ->selectRaw('coalesce(sum(debit_paise) FILTER (WHERE posting_date >= ?), 0) AS debits', [$from])
            ->selectRaw('coalesce(sum(credit_paise) FILTER (WHERE posting_date >= ?), 0) AS credits', [$from]);

        if ($after === null) {
            $query->selectRaw('0 AS carried');
        } else {
            $query->selectRaw(
                'coalesce(sum(debit_paise - credit_paise) FILTER (WHERE posting_date >= ? AND (posting_date, id) <= (?::date, ?::uuid)), 0) AS carried',
                [$from, $after[0], $after[1]],
            );
        }

        $row = (array) $query->first();

        return [
            'opening' => (int) ($row['opening'] ?? 0),
            'debits' => (int) ($row['debits'] ?? 0),
            'credits' => (int) ($row['credits'] ?? 0),
            'carried' => (int) ($row['carried'] ?? 0),
        ];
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
            ->with('voucher:id,number,kind,source_type,document_date,reported_late,narration')
            ->orderBy('posting_date')
            ->orderBy('id')
            ->limit($size)
            ->get();
    }
}
