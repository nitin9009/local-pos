<?php

declare(strict_types=1);

namespace App\Parties;

use App\Models\Party;
use App\Models\VoucherLine;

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
}
