<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Imports\Imports;
use App\Models\Tenant;
use App\Tenancy\TenantContext;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Throwable;

/**
 * Saves the next chunk of a confirmed import, then queues itself again
 * until every record is done (ADR 0033). The payload holds only IDs: never
 * a line of the file. Dispatched inside its tenant, which the queue
 * tenancy bootstrapper restores here.
 */
final class RunImport implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;

    public int $tries = 3;

    public function __construct(
        public readonly string $importId,
        public readonly string $tenantId,
    ) {}

    public function handle(Imports $imports): void
    {
        if ($imports->runChunk($this->importId)) {
            self::dispatch($this->importId, $this->tenantId);
        }
    }

    /**
     * Stops the import, so whoever confirmed it can carry on. What was
     * saved stays saved: each chunk is its own transaction.
     */
    public function failed(?Throwable $e): void
    {
        $tenant = Tenant::query()->find($this->tenantId);

        if ($tenant instanceof Tenant) {
            app(TenantContext::class)->run($tenant, fn () => app(Imports::class)->stopAfterFailure($this->importId));
        }
    }
}
