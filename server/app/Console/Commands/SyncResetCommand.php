<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Audit\Actor;
use App\Models\Tenant;
use App\Platform\Tenants\TenantService;
use Illuminate\Console\Command;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * Makes counters pull again from zero (ADR 0038 §4), by giving their
 * business a new sync epoch. Run for every business after a database
 * restore (deploy runbook §5), because the restored sequence and snapshots
 * no longer match what the counters hold.
 */
final class SyncResetCommand extends Command
{
    /** @var string */
    protected $signature = 'sync:reset
        {tenant? : The business\'s tenant ID}
        {--all : Every business}
        {--reason= : Why; recorded in the audit log}';

    /** @var string */
    protected $description = 'Make every counter of a business (or of all) pull again from zero';

    public function handle(TenantService $tenants): int
    {
        $id = $this->argument('tenant');
        $all = (bool) $this->option('all');
        $reason = trim((string) $this->option('reason'));

        if (($id === null) === ! $all) {
            $this->error('Name one tenant ID, or pass --all.');

            return self::FAILURE;
        }

        if ($reason === '') {
            $this->error('Give a --reason; it is recorded in the audit log.');

            return self::FAILURE;
        }

        if (is_string($id) && ! Str::isUuid($id)) {
            $this->error('No such tenant.');

            return self::FAILURE;
        }

        $query = Tenant::query()->orderBy('id');
        $found = (is_string($id) ? $query->whereKey($id) : $query)->get()->all();

        if ($found === []) {
            $this->error('No such tenant.');

            return self::FAILURE;
        }

        $count = 0;

        foreach ($found as $tenant) {
            if (! $tenant instanceof Tenant) {
                continue;
            }

            try {
                $tenants->resetSync($tenant, Actor::system(), $reason);
            } catch (InvalidArgumentException $e) {
                $this->error($e->getMessage());

                return self::FAILURE;
            }

            $count++;
        }

        $this->info("Counters of {$count} business(es) will pull again from zero.");

        return self::SUCCESS;
    }
}
