<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\DeviceBill;
use App\Models\Tenant;
use App\Shifts\DeviceShiftSettling;
use App\Sync\Push\BillPoster;
use App\Sync\Push\BillPosting;
use App\Tenancy\TenantContext;
use Illuminate\Console\Command;
use Illuminate\Database\DatabaseManager;

/**
 * Posts the bills counters pushed while nothing posted them (ADR 0039):
 * received and numbered under S7a, waiting for S3's poster. Each bill in
 * its own transaction; the poster returns the first result for a bill it
 * already posted, so running this again is safe.
 */
final class SyncPostWaitingCommand extends Command
{
    /** @var string */
    protected $signature = 'sync:post-waiting
        {tenant? : Only this business\'s tenant ID}';

    /** @var string */
    protected $description = 'Post the counter bills that were received before sales posting existed';

    private const CHUNK = 100;

    public function handle(TenantContext $tenants, BillPoster $poster, DatabaseManager $db, DeviceShiftSettling $settling): int
    {
        $id = $this->argument('tenant');
        $query = Tenant::query()->where('status', Tenant::STATUS_ACTIVE)->orderBy('id');
        $found = (is_string($id) ? $query->whereKey($id) : $query)->get()->all();
        $counts = [BillPosting::WAITING => 0, BillPosting::POSTED => 0, BillPosting::HELD => 0];
        $settled = 0;

        foreach ($found as $tenant) {
            if (! $tenant instanceof Tenant) {
                continue;
            }

            $tenants->run($tenant, function () use ($poster, $db, $settling, &$counts, &$settled): void {
                $after = '';

                do {
                    // Keyset on the bill's ID, never OFFSET.
                    $bills = DeviceBill::query()->where('id', '>', $after === '' ? '00000000-0000-0000-0000-000000000000' : $after)->orderBy('id')->limit(self::CHUNK)->get();

                    foreach ($bills as $bill) {
                        $posting = $db->connection()->transaction(fn (): BillPosting => $poster->post($bill));
                        $counts[$posting->status] = ($counts[$posting->status] ?? 0) + 1;
                        $after = $bill->id;
                    }
                } while ($bills->count() === self::CHUNK);

                // Device shift closes whose bills are all posted or decided now (S7b-3a).
                $settled += $settling->settleReady();
            });
        }

        $this->info(sprintf('Posted %d, held %d, still waiting %d.', $counts[BillPosting::POSTED], $counts[BillPosting::HELD], $counts[BillPosting::WAITING]));
        $this->info(sprintf('Shift closes settled: %d.', $settled));

        return self::SUCCESS;
    }
}
