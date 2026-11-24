<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Jobs\QueueProbe;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Str;

/**
 * Queues one QueueProbe job, for host check H7 (docs/runbooks/deploy.md §1.7).
 */
final class QueueProbeCommand extends Command
{
    /** @var string */
    protected $signature = 'ops:queue-probe';

    /** @var string */
    protected $description = 'Queue a probe job to prove the queue worker processes jobs (host check H7)';

    public function handle(): int
    {
        $probeId = (string) Str::uuid7();
        $queuedAt = CarbonImmutable::now()->toIso8601String();

        QueueProbe::dispatch($probeId, $queuedAt);

        $this->components->info("Queued probe {$probeId} at {$queuedAt}.");
        $this->line('Within about a minute, check that it was processed:');
        $this->line("  grep '{$probeId}' storage/logs/laravel.log");

        return self::SUCCESS;
    }
}
