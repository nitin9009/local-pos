<?php

declare(strict_types=1);

namespace App\Sync;

use App\Accounting\Ledgers;
use App\Models\Account;
use App\Models\Company;
use App\Models\Counter;
use App\Models\Party;
use Carbon\CarbonImmutable;
use LogicException;

/**
 * What each customer with a credit limit owes at a counter's company, sent
 * in full on every pull's first page (ADR 0038 amendment of 31 Dec 2026,
 * A8-0), for the counter app's credit limit: what it may still give on
 * credit is the limit less this balance, less the credit bills it has
 * saved that the server hasn't acknowledged yet (A8-2).
 *
 * The balance is the Customers account's lines for the party at the
 * company, every posting date (as the web counter sums it), when the pull
 * read it (`as_of`). Customers only (archived and anonymised ones left
 * out), by ID; the limit itself comes with the customer's synced row.
 * A customer with a limit and no lines owes 0. Three queries.
 */
final readonly class CounterCredit
{
    public function __construct(private Ledgers $ledgers) {}

    /**
     * @return array{as_of: string, balances: list<array{party_id: string, balance_paise: int}>}
     */
    public function of(Counter $counter): array
    {
        $company = $counter->branch->company ?? throw new LogicException('A branch belongs to a company.');
        $asOf = CarbonImmutable::now('UTC')->format('Y-m-d\TH:i:s\Z');

        /** @var list<string> $partyIds */
        $partyIds = Party::query()
            ->where('is_customer', true)
            ->whereNotNull('credit_limit_paise')
            ->whereNull('archived_at')
            ->whereNull('anonymised_at')
            ->orderBy('id')
            ->pluck('id')
            ->all();

        $balances = $partyIds === [] ? [] : $this->balancesAt($company, $partyIds);

        return [
            'as_of' => $asOf,
            'balances' => array_map(fn (string $id): array => [
                'party_id' => $id,
                'balance_paise' => $balances[$id] ?? 0,
            ], $partyIds),
        ];
    }

    /**
     * @param  list<string>  $partyIds
     * @return array<string, int>
     */
    private function balancesAt(Company $company, array $partyIds): array
    {
        $customers = Account::query()->where('company_id', $company->id)->where('system_key', 'customers')->value('id');

        return is_string($customers) ? $this->ledgers->partyBalances($company, $customers, $partyIds) : [];
    }
}
