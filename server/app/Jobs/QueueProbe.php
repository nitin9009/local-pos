<?php

declare(strict_types=1);

namespace App\Jobs;

use Carbon\CarbonImmutable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;

/**
 * Proves the queue works end to end on the host (check H7): dispatched by
 * `php artisan ops:queue-probe`, picked up by the cron-started worker
 * (ADR 0003), and logged with how long it waited.
 *
 * A real class, not a closure. Closures written in `tinker --execute`
 * can't be serialised, so a probe built that way always fails.
 */
final class QueueProbe implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public function __construct(
        public readonly string $probeId,
        public readonly string $queuedAt,
    ) {}

    public function handle(): void
    {
        $processedAt = CarbonImmutable::now();
        $queuedAt = CarbonImmutable::parse($this->queuedAt);

        Log::info('H7 queue probe processed', [
            'probe' => $this->probeId,
            'queued_at' => $queuedAt->toIso8601String(),
            'processed_at' => $processedAt->toIso8601String(),
            'waited_seconds' => (int) round($queuedAt->diffInSeconds($processedAt, absolute: true)),
        ]);
    }
}
