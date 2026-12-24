<?php

declare(strict_types=1);

namespace App\Sync\Push;

use App\Models\Company;
use App\Models\DeviceBill;
use App\Models\DeviceBillHold;
use App\Models\SyncHeldEntry;
use Illuminate\Database\Eloquent\Builder;

/**
 * Counter bills a company's books don't show yet (ADR 0039): received and
 * waiting to post, and held for an Admin (in the quarantine, or stored and
 * held by the poster, ADR 0044). Reports on the books show the counts
 * whenever any exist, so nobody reads a total as complete when it isn't.
 * A posted bill has an invoice with its ID (a credit note, a note with
 * its ID); a rejected one counts as neither. Three queries.
 */
final readonly class PendingCounterBills
{
    /**
     * @return array{waiting: int, held: int}
     */
    public function forCompany(Company $company): array
    {
        $waiting = DeviceBill::query()
            ->where('company_id', $company->id)
            ->whereNotExists(fn ($query) => $query->selectRaw('1')->from('sales_invoices')->whereColumn('sales_invoices.id', 'device_bills.id'))
            ->whereNotExists(fn ($query) => $query->selectRaw('1')->from('sales_credit_notes')->whereColumn('sales_credit_notes.id', 'device_bills.id'))
            ->whereNotExists(fn ($query) => $query->selectRaw('1')->from('device_bill_holds')->whereColumn('device_bill_holds.device_bill_id', 'device_bills.id'))
            ->count();

        $stored = DeviceBillHold::query()
            ->whereDoesntHave('decision')
            ->whereHas('deviceBill', fn (Builder $query) => $query->where('company_id', $company->id))
            ->count();

        $held = $stored + SyncHeldEntry::query()
            ->whereIn('kind', PushEntry::BILLS)
            ->whereDoesntHave('decision')
            ->whereHas('device.counter.branch', fn (Builder $query) => $query->where('company_id', $company->id))
            ->count();

        return ['waiting' => $waiting, 'held' => $held];
    }
}
