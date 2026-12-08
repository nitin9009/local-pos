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
 * - The scheduler runs it every 5 minutes with --repair: on drift it logs
 *   CRITICAL, writes a platform audit entry, revokes the cPanel group role's
 *   grants, installs missing guard triggers, drops triggers outside the
 *   allowlist and checks again (ADR 0021).
 *
 * The scheduler runs from `current`, so while a deploy runs, and after a
 * rollback, the code is older than the schema. Then repair never drops a
 * trigger: the newer release's triggers aren't in this release's allowlist.
 */
final class DbPrivilegesCheckCommand extends Command
{
    /** The migration that reinstalls every missing guard (ADR 0021 amendment). */
    public const GUARD_MIGRATION = '2026_12_14_100000_reinstall_missing_guards';

    /** @var string */
    protected $signature = 'db:privileges:check
        {--repair : On drift, revoke the cPanel group role\'s grants, install missing guard triggers, drop triggers outside the allowlist, and check again}';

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

        $newer = [];

        try {
            $removed = $guard->revokeGroupRole() ?? 0;
            // Guards only refuse, so installing one is always safe (ADR 0021).
            $guardsInstalled = $guard->installMissingGuardsAsOwner();
            $newer = $guard->migrationsUnknownToThisRelease();

            if ($newer === []) {
                // A trigger outside the allowlist is a possible backdoor (ADR 0021).
                $triggersDropped = $guard->dropUnknownTriggersAsOwner();
            } else {
                // The schema is newer than this code: its triggers may be the
                // newer release's own. Report them; never drop them.
                $triggersDropped = 0;
                Log::warning('Database privilege repair: not dropping unknown triggers, because the database has migrations this release does not have', ['migrations' => $newer]);
            }
        } catch (Throwable $e) {
            Log::critical('Database privilege repair failed', ['error' => $e->getMessage(), 'fix' => $this->fixHint($drift, $newer)]);
            $this->components->error('Repair failed: '.$e->getMessage());
            $this->components->error($this->fixHint($drift, $newer));

            return self::FAILURE;
        }

        $remaining = $guard->drift();

        $this->safeAudit($audit, $remaining === [] ? 'database.privileges.repaired' : 'database.privileges.repair_incomplete', [
            'grants_removed' => $removed,
            'guards_installed' => $guardsInstalled,
            'triggers_dropped' => $triggersDropped,
            'newer_migrations' => $newer,
            'remaining' => $remaining,
        ]);

        if ($remaining !== []) {
            $fix = $this->fixHint($remaining, $newer);
            Log::critical('Database privilege drift remains after repair', ['problems' => $remaining, 'fix' => $fix]);
            $this->components->error('Drift remains after repair:');
            $this->components->bulletList($remaining);
            $this->components->error($fix);

            return self::FAILURE;
        }

        $installed = count($guardsInstalled);
        Log::warning('Database privilege drift repaired', ['grants_removed' => $removed, 'guards_installed' => $guardsInstalled, 'triggers_dropped' => $triggersDropped]);
        $this->components->warn("Repaired: revoked {$removed} grant(s) from the cPanel group role, installed {$installed} missing guard(s) and dropped {$triggersDropped} unknown trigger(s).");

        return self::SUCCESS;
    }

    /**
     * What an operator runs to fix what repair couldn't, named in the
     * CRITICAL log line itself.
     *
     * @param  list<string>  $problems
     * @param  list<string>  $newer
     */
    private function fixHint(array $problems, array $newer): string
    {
        $hints = [];

        if ($newer !== []) {
            $hints[] = 'The database has migrations this release does not have ('.implode(', ', $newer).'): '
                .'the code is older than the schema (a deploy in progress, or a rollback). Triggers from the newer release are reported but kept. '
                .'Activate the release that has those migrations; the next check from it passes.';
        }

        $missingGuard = array_filter($problems, fn (string $problem): bool => str_contains($problem, ' has no guard_'));
        if ($missingGuard !== []) {
            $hints[] = 'Missing guard triggers are installed as the owner role: run `php artisan db:privileges:check --repair` from `current`, '
                .'with DB_OWNER_USERNAME and DB_OWNER_PASSWORD set in the shared .env, '
                .'or run `php artisan migrate --database=pgsql_owner --force` with a release that contains '.self::GUARD_MIGRATION.'.';
        }

        if ($hints === []) {
            $hints[] = 'Grants and triggers: run `php artisan db:privileges:enforce`, then `php artisan db:privileges:check --repair`, from `current` with the owner credentials in the shared .env (runbook: deploy.md).';
        }

        return 'To fix: '.implode(' ', $hints);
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
