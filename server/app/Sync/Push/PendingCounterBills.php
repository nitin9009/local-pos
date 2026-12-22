<?php

declare(strict_types=1);

namespace App\Sync\Push;

use App\Models\Company;
use App\Models\DeviceBill;
use App\Models\SyncHeldEntry;
use Illuminate\Database\Eloquent\Builder;

/**
 * Counter bills a company's books don't show yet (ADR 0039): received and
 * waiting to post, and held for an Admin. Reports on the books show the
 * counts whenever any exist, so nobody reads a total as complete when it
 * isn't. Two queries.
 */
final readonly class PendingCounterBills
{
    /**
     * @return array{waiting: int, held: int}
     */
    public function forCompany(Company $company): array
    {
        // Until S3 every received bill waits; S3's postings narrow this.
        $waiting = DeviceBill::query()->where('company_id', $company->id)->count();

        $held = SyncHeldEntry::query()
            ->whereIn('kind', PushEntry::BILLS)
            ->whereDoesntHave('decision')
            ->whereHas('device.counter.branch', fn (Builder $query) => $query->where('company_id', $company->id))
            ->count();

        return ['waiting' => $waiting, 'held' => $held];
    }
}
