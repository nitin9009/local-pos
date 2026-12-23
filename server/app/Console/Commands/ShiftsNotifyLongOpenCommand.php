<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\Tenant;
use App\Shifts\CounterShifts;
use App\Tenancy\TenantContext;
use Illuminate\Console\Command;

/**
 * Tells those who approve shift closes at its branch about each shift open
 * more than a day (ADR 0042), once per shift. Run hourly by the scheduler.
 */
final class ShiftsNotifyLongOpenCommand extends Command
{
    /** @var string */
    protected $signature = 'shifts:notify-long-open
        {tenant? : Only this business\'s tenant ID}';

    /** @var string */
    protected $description = 'Notify approvers of shifts open more than a day';

    public function handle(TenantContext $tenants, CounterShifts $shifts): int
    {
        $id = $this->argument('tenant');
        $query = Tenant::query()->where('status', Tenant::STATUS_ACTIVE)->orderBy('id');
        $told = 0;

        foreach ((is_string($id) ? $query->whereKey($id) : $query)->get() as $tenant) {
            if (! $tenant instanceof Tenant) {
                continue;
            }

            $told += $tenants->run($tenant, fn (): int => $shifts->noticeLongOpen());
        }

        $this->info(sprintf('Told about %d shift(s) open more than a day.', $told));

        return self::SUCCESS;
    }
}
