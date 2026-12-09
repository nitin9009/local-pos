<?php

declare(strict_types=1);

namespace App\Parties;

use App\Models\Party;

/**
 * Whether a party owes or is owed money, for refusing to anonymise it
 * while a balance is open (ADR 0029 §5).
 *
 * Nothing is posted to a party until the Posting Service (PR-14), so no
 * party has a balance yet. PR-14 answers this from the ledger, and the
 * refusal in PartyService::anonymise() then applies.
 */
class PartyBalances
{
    public function hasOpenBalance(Party $party): bool
    {
        return false;
    }
}
