<?php

declare(strict_types=1);

namespace App\Parties;

use App\Models\Party;
use App\Models\VoucherLine;
use stdClass;

/**
 * Whether a party owes or is owed money in any company of the business,
 * for refusing to anonymise it while a balance is open (ADR 0029 §5,
 * ADR 0031). One query over the party's lines (voucher_lines_party_index).
 *
 * PartyService::anonymise() asks under the party's row lock, and the
 * Posting Service reads the party FOR SHARE: a posting either commits
 * first, and its lines are counted here, or waits and finds the party
 * archived.
 */
class PartyBalances
{
    public function hasOpenBalance(Party $party): bool
    {
        return VoucherLine::query()
            ->where('party_id', $party->id)
            ->select('company_id')
            ->groupBy('company_id')
            ->havingRaw('sum(debit_paise) <> sum(credit_paise)')
            ->toBase()
            ->exists();
    }

    /**
     * The party's balance in each company where it has lines, debits less
     * credits, by company name: one query. Archived companies too, since a
     * balance there still stops anonymising.
     *
     * @return list<array{company_id: string, company: string, balance_paise: int}>
     */
    public function byCompany(Party $party): array
    {
        return array_values(VoucherLine::query()
            ->toBase()
            ->join('companies', 'companies.id', '=', 'voucher_lines.company_id')
            ->where('voucher_lines.party_id', $party->id)
            ->groupBy('voucher_lines.company_id', 'companies.name')
            ->orderBy('companies.name')
            ->orderBy('voucher_lines.company_id')
            ->selectRaw('voucher_lines.company_id, companies.name, sum(voucher_lines.debit_paise) - sum(voucher_lines.credit_paise) AS balance')
            ->get()
            ->map(fn (stdClass $row): array => [
                'company_id' => (string) $row->company_id,
                'company' => (string) $row->name,
                'balance_paise' => (int) $row->balance,
            ])
            ->all());
    }
}
