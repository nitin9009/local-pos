<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Audit\Actor;
use App\Audit\PlatformAuditLogger;
use App\Database\Privileges\PrivilegeGuard;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Compares the runtime user's EFFECTIVE privileges, including those inherited
 * from group roles, with the pinned matrix (ADR 0016).
 *
 * - The deploy runs it before activating a release, and stops on drift.
 * - The scheduler runs it every minute with --repair: on drift it writes a
 *   platform audit entry, revokes the cPanel group role's grants, installs
 *   missing guard triggers, drops triggers outside the allowlist and checks
 *   again (ADR 0021).
 *
 * Each drift is recorded as a window (ADR 0021 amendment of 19 Dec 2026):
 * the last clean check before it, when it was found and when it was
 * repaired, and the rights that came back by kind. A repaired drift of
 * kinds already repaired before is a known recurrence (cPanel's grant
 * synchronisation) and logs a WARNING. A new kind of right, any other
 * problem, or a drift the repair can't fix logs CRITICAL.
 *
 * The scheduler runs from `current`, so while a deploy runs, and after a
 * rollback, the code is older than the schema. Then repair never drops a
 * trigger: the newer release's triggers aren't in this release's allowlist.
 */
final class DbPrivilegesCheckCommand extends Command
{
    /** The migration that reinstalls every missing guard (ADR 0021 amendment). */
    public const GUARD_MIGRATION = '2026_12_14_100000_reinstall_missing_guards';

    /** When the check last found nothing wrong: the start of the next window is after it. */
    public const LAST_CLEAN_KEY = 'db-privileges:last-clean-check';

    /** How many earlier repairs decide what a known recurrence is. */
    private const KNOWN_FROM_REPAIRS = 20;

    /** @var string */
    protected $signature = 'db:privileges:check
        {--repair : On drift, revoke the cPanel group role\'s grants, install missing guard triggers, drop triggers outside the allowlist, and check again}';

    /** @var string */
    protected $description = 'Check the runtime user\'s effective database privileges against the pinned matrix';

    public function handle(PrivilegeGuard $guard, PlatformAuditLogger $audit): int
    {
        $drift = $guard->drift();

        if ($drift === []) {
            $this->rememberCleanCheck();
            $this->components->info('The runtime user\'s effective privileges match the matrix.');

            return self::SUCCESS;
        }

        $summary = PrivilegeGuard::summarise($drift);
        $window = [
            'clean_at' => $this->lastCleanCheck(),
            'detected_at' => CarbonImmutable::now('UTC')->toIso8601String(),
        ];

        $this->report($drift, $summary, $window, $audit);

        if ($this->option('repair') !== true) {
            Log::critical('Database privilege drift: the runtime user has rights it must not have', ['problems' => $drift]);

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
            Log::critical('Database privilege repair failed', ['error' => $e->getMessage(), 'problems' => $drift, 'fix' => $this->fixHint($drift, $newer)]);
            $this->components->error('Repair failed: '.$e->getMessage());
            $this->components->error($this->fixHint($drift, $newer));

            return self::FAILURE;
        }

        $remaining = $guard->drift();
        // Read before this repair's own entry joins them.
        $known = $this->knownRights();
        $newRights = array_values(array_diff(array_keys($summary['rights']), $known));
        $recurrence = $remaining === [] && $summary['other'] === [] && $summary['rights'] !== [] && $newRights === [];
        $window['repaired_at'] = CarbonImmutable::now('UTC')->toIso8601String();

        $this->safeAudit($audit, $remaining === [] ? 'database.privileges.repaired' : 'database.privileges.repair_incomplete', [
            ...$window,
            'rights' => $summary['rights'],
            'known_recurrence' => $recurrence,
            'grants_removed' => $removed,
            'guards_installed' => $guardsInstalled,
            'triggers_dropped' => $triggersDropped,
            'newer_migrations' => $newer,
            'remaining' => $remaining,
        ]);

        if ($remaining !== []) {
            $fix = $this->fixHint($remaining, $newer);
            Log::critical('Database privilege drift remains after repair', ['problems' => $remaining, 'fix' => $fix, ...$window]);
            $this->components->error('Drift remains after repair:');
            $this->components->bulletList($remaining);
            $this->components->error($fix);

            return self::FAILURE;
        }

        $this->rememberCleanCheck();

        $context = [
            ...$window,
            'rights' => $summary['rights'],
            'relations' => $summary['relations'],
            'grants_removed' => $removed,
            'guards_installed' => $guardsInstalled,
            'triggers_dropped' => $triggersDropped,
        ];

        if ($recurrence) {
            Log::warning('Database privilege drift repaired (known recurrence)', $context);
        } elseif ($summary['other'] !== []) {
            Log::critical('Database privilege drift repaired, with problems other than extra rights', [...$context, 'problems' => $summary['other']]);
        } else {
            Log::critical('Database privilege drift repaired: a new kind of right', [...$context, 'new_rights' => $newRights]);
        }

        $installed = count($guardsInstalled);
        $this->components->warn("Repaired: revoked {$removed} grant(s) from the cPanel group role, installed {$installed} missing guard(s) and dropped {$triggersDropped} unknown trigger(s).");

        return self::SUCCESS;
    }

    /**
     * The kinds of right that earlier repairs removed: a drift of only these
     * is a known recurrence. Read from the platform audit chain, so it
     * survives deploys and a cleared cache. Unreadable means nothing is
     * known, and the drift logs CRITICAL.
     *
     * @return list<string>
     */
    private function knownRights(): array
    {
        try {
            $entries = DB::table('platform_audit_log')
                ->where('action', 'database.privileges.repaired')
                ->orderByDesc('seq')
                ->limit(self::KNOWN_FROM_REPAIRS)
                ->pluck('new_values');
        } catch (Throwable) {
            return [];
        }

        $known = [];
        foreach ($entries as $values) {
            $decoded = is_string($values) ? json_decode($values, true) : null;
            $rights = is_array($decoded) ? ($decoded['rights'] ?? null) : null;

            if (is_array($rights)) {
                array_push($known, ...array_map(fn (int|string $kind): string => (string) $kind, array_keys($rights)));
            }
        }

        return array_values(array_unique($known));
    }

    private function rememberCleanCheck(): void
    {
        try {
            Cache::forever(self::LAST_CLEAN_KEY, CarbonImmutable::now('UTC')->toIso8601String());
        } catch (Throwable $e) {
            // The window's start is then unknown; the check itself stands.
            Log::warning('Could not record the last clean privilege check', ['error' => $e->getMessage()]);
        }
    }

    private function lastCleanCheck(): ?string
    {
        try {
            $at = Cache::get(self::LAST_CLEAN_KEY);
        } catch (Throwable) {
            return null;
        }

        return is_string($at) ? $at : null;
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
     * The audit entry for the drift found: rights by kind, and every other
     * problem in full.
     *
     * @param  list<string>  $drift
     * @param  array{rights: array<string, int>, relations: int, other: list<string>}  $summary
     * @param  array{clean_at: string|null, detected_at: string}  $window
     */
    private function report(array $drift, array $summary, array $window, PlatformAuditLogger $audit): void
    {
        $this->safeAudit($audit, 'database.privileges.drift', [
            ...$window,
            'rights' => $summary['rights'],
            'relations' => $summary['relations'],
            'problems' => $summary['other'],
        ]);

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
