<?php

declare(strict_types=1);

namespace App\Accounting;

use App\Models\Account;
use App\Models\AccountGroup;
use App\Models\Company;
use App\Models\FinancialYear;
use App\Models\VoucherLine;
use App\Settings\SeriesFormat;
use App\Tax\TaxRates;
use Carbon\CarbonImmutable;

/**
 * A company's trial balance as on a day, by posting date (ADR 0031): each
 * account's balance, debits less credits, in its group. Balance-sheet
 * accounts count everything up to the day; income and expense accounts
 * only the financial year the day falls in, and what they made in earlier
 * years shows as one row, "profit and loss from earlier years". Every
 * voucher balances, so the debits equal the credits; check() says
 * whether they do. Three queries, however many accounts and lines.
 */
final class TrialBalance
{
    private const PROFIT_AND_LOSS = ['income', 'expense'];

    /** The first day of the financial year $date falls in. */
    public static function yearStart(string $date): string
    {
        return FinancialYear::spanStarting(SeriesFormat::yearOf(CarbonImmutable::parse($date, TaxRates::TIMEZONE)))['starts_on'];
    }

    /**
     * @return array{
     *     natures: list<array{key: string, groups: list<array{id: string, name: string, depth: int, balance: int, accounts: list<array{id: string, name: string, balance: int}>}>}>,
     *     earlier_profit: int,
     *     debits: int,
     *     credits: int,
     *     opening_difference: int,
     * }
     *
     * opening_difference: the Difference in opening balances account's
     * balance; nil once opening balances and opening stock are all in.
     */
    public function asOn(Company $company, string $date): array
    {
        $yearStart = self::yearStart($date);
        $rows = VoucherLine::query()
            ->toBase()
            ->where('company_id', $company->id)
            ->where('posting_date', '<=', $date)
            ->groupBy('account_id')
            ->select('account_id')
            ->selectRaw('sum(debit_paise - credit_paise) AS total')
            ->selectRaw('coalesce(sum(debit_paise - credit_paise) FILTER (WHERE posting_date >= ?), 0) AS this_year', [$yearStart])
            ->get();

        $accounts = $rows->isEmpty() ? collect() : Account::query()
            ->where('company_id', $company->id)
            ->whereIn('id', $rows->pluck('account_id')->all())
            ->get(['id', 'group_id', 'name', 'system_key'])
            ->keyBy('id');
        $groups = AccountGroup::query()
            ->where('company_id', $company->id)
            ->get(['id', 'parent_id', 'nature', 'name', 'system_key'])
            ->keyBy('id');

        $balances = [];
        $openingDifference = 0;
        $earlier = 0;
        $debits = 0;
        $credits = 0;

        foreach ($rows as $row) {
            $account = $accounts->get((string) $row->account_id);
            $group = $account === null ? null : $groups->get($account->group_id);

            if (! $account instanceof Account || ! $group instanceof AccountGroup) {
                continue;
            }

            $total = (int) $row->total;
            $balance = $total;

            if ($account->system_key === 'opening_difference') {
                $openingDifference = $total;
            }

            if (in_array($group->nature, self::PROFIT_AND_LOSS, true)) {
                $balance = (int) $row->this_year;
                $earlier += $total - $balance;
            }

            if ($balance !== 0) {
                $balances[$account->group_id][] = ['id' => $account->id, 'name' => $account->shownName(), 'balance' => $balance];
                $debits += max($balance, 0);
                $credits += max(-$balance, 0);
            }
        }

        $debits += max($earlier, 0);
        $credits += max(-$earlier, 0);

        return [
            'natures' => array_map(fn (string $nature): array => [
                'key' => $nature,
                'groups' => self::groups($groups->where('nature', $nature)->all(), $balances),
            ], ChartOfAccounts::NATURES),
            'earlier_profit' => $earlier,
            'debits' => $debits,
            'credits' => $credits,
            'opening_difference' => $openingDifference,
        ];
    }

    /**
     * Whether the debits equal the credits; false means the books need
     * looking at (books:check logs the company).
     *
     * @param  array{debits: int, credits: int}  $balance
     */
    public static function check(array $balance): bool
    {
        return $balance['debits'] === $balance['credits'];
    }

    /**
     * The groups with a balance in them or below them, each after its
     * parent: built-in groups in the chart's order, the business's own by
     * name. A group's balance includes the groups inside it.
     *
     * @param  array<string, AccountGroup>  $groups
     * @param  array<string, list<array{id: string, name: string, balance: int}>>  $balances
     * @return list<array{id: string, name: string, depth: int, balance: int, accounts: list<array{id: string, name: string, balance: int}>}>
     */
    private static function groups(array $groups, array $balances): array
    {
        $order = array_flip(array_keys(ChartOfAccounts::GROUPS));
        $children = [];

        foreach ($groups as $group) {
            $children[$group->parent_id ?? ''][] = $group;
        }

        foreach ($children as &$siblings) {
            usort($siblings, fn (AccountGroup $a, AccountGroup $b): int => [$order[$a->system_key] ?? PHP_INT_MAX, mb_strtolower($a->shownName())]
                <=> [$order[$b->system_key] ?? PHP_INT_MAX, mb_strtolower($b->shownName())]);
        }
        unset($siblings);

        $walk = function (string $parent, int $depth) use (&$walk, $children, $balances): array {
            $rows = [];

            foreach ($children[$parent] ?? [] as $group) {
                $accounts = $balances[$group->id] ?? [];
                usort($accounts, fn (array $a, array $b): int => strnatcasecmp($a['name'], $b['name']));
                $below = $walk($group->id, $depth + 1);

                if ($accounts === [] && $below === []) {
                    continue;
                }

                $rows[] = [
                    'id' => $group->id,
                    'name' => $group->shownName(),
                    'depth' => $depth,
                    'balance' => array_sum(array_column($accounts, 'balance'))
                        + array_sum(array_map(fn (array $row): int => $row['depth'] === $depth + 1 ? $row['balance'] : 0, $below)),
                    'accounts' => $accounts,
                ];
                array_push($rows, ...$below);
            }

            return $rows;
        };

        return $walk('', 0);
    }
}
