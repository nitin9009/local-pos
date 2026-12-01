<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Audit\Actor;
use App\Audit\PlatformAuditLogger;
use App\Database\Privileges\PrivilegeGuard;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Compares the runtime user's EFFECTIVE privileges, including those inherited
 * from group roles, with the pinned matrix (ADR 0016).
 *
 * - The deploy runs it before activating a release, and stops on drift.
 * - The scheduler runs it hourly with --repair: on drift it logs CRITICAL,
 *   writes a platform audit entry, revokes the cPanel group role's grants and
 *   checks again.
 */
final class DbPrivilegesCheckCommand extends Command
{
    /** @var string */
    protected $signature = 'db:privileges:check
        {--repair : On drift, revoke the cPanel group role\'s grants, drop triggers outside the allowlist, and check again}';

    /** @var string */
    protected $description = 'Check the runtime user\'s effective database privileges against the pinned matrix';

    public function handle(PrivilegeGuard $guard, PlatformAuditLogger $audit): int
    {
        $drift = $guard->drift();

        if ($drift === []) {
            $this->components->info('The runtime user\'s effective privileges match the matrix.');

            return self::SUCCESS;
        }

        $this->report($drift, $audit);

        if ($this->option('repair') !== true) {
            return self::FAILURE;
        }

        try {
            $removed = $guard->revokeGroupRole() ?? 0;
            // A trigger outside the allowlist is a possible backdoor (ADR 0021).
            $triggersDropped = $guard->dropUnknownTriggersAsOwner();
        } catch (Throwable $e) {
            Log::critical('Database privilege repair failed', ['error' => $e->getMessage()]);
            $this->components->error('Repair failed: '.$e->getMessage());

            return self::FAILURE;
        }

        $remaining = $guard->drift();

        $this->safeAudit($audit, $remaining === [] ? 'database.privileges.repaired' : 'database.privileges.repair_incomplete', [
            'grants_removed' => $removed,
            'triggers_dropped' => $triggersDropped,
            'remaining' => $remaining,
        ]);

        if ($remaining !== []) {
            Log::critical('Database privilege drift remains after repair', ['problems' => $remaining]);
            $this->components->error('Drift remains after repair:');
            $this->components->bulletList($remaining);

            return self::FAILURE;
        }

        Log::warning('Database privilege drift repaired', ['grants_removed' => $removed, 'triggers_dropped' => $triggersDropped]);
        $this->components->warn("Repaired: revoked {$removed} grant(s) from the cPanel group role and dropped {$triggersDropped} unknown trigger(s).");

        return self::SUCCESS;
    }

    /**
     * @param  list<string>  $drift
     */
    private function report(array $drift, PlatformAuditLogger $audit): void
    {
        Log::critical('Database privilege drift: the runtime user has rights it must not have', ['problems' => $drift]);
        $this->safeAudit($audit, 'database.privileges.drift', ['problems' => $drift]);

        $this->components->error('The runtime user\'s effective privileges differ from the matrix:');
        $this->components->bulletList($drift);
    }

    /**
     * Writes a platform audit entry, but never lets an audit failure hide the
     * alert itself: it is already in the CRITICAL log line.
     *
     * @param  array<string, mixed>  $values
     */
    private function safeAudit(PlatformAuditLogger $audit, string $action, array $values): void
    {
        try {
            $audit->record($action, Actor::system(), null, null, null, $values);
        } catch (Throwable $e) {
            Log::critical('Could not write the platform audit entry for '.$action, ['error' => $e->getMessage()]);
        }
    }
}
