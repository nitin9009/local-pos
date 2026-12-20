<?php

declare(strict_types=1);

use App\Console\Commands\DbPrivilegesCheckCommand;
use App\Database\Privileges\PrivilegeGuard;
use Illuminate\Database\DatabaseManager;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/*
 * db:privileges:check and db:privileges:enforce (ADR 0016).
 */

/**
 * A guard whose drift() answers from a script, to drive the command paths.
 *
 * @param  list<list<string>>  $driftSequence  one answer per drift() call
 * @param  list<string>  $installed  what installMissingGuardsAsOwner() reports
 * @param  list<string>  $newer  migrations the database has and this release doesn't
 */
function scriptedGuard(array $driftSequence, ?int $removed = 3, array $installed = [], array $newer = []): PrivilegeGuard
{
    return new class(app(DatabaseManager::class), $driftSequence, $removed, $installed, $newer) extends PrivilegeGuard
    {
        public bool $dropped = false;

        /**
         * @param  list<list<string>>  $driftSequence
         * @param  list<string>  $installed
         * @param  list<string>  $newer
         */
        public function __construct(DatabaseManager $db, private array $driftSequence, private readonly ?int $removed, private readonly array $installed, private readonly array $newer)
        {
            parent::__construct($db);
        }

        public function drift(): array
        {
            return array_shift($this->driftSequence) ?? [];
        }

        public function revokeGroupRole(): ?int
        {
            return $this->removed;
        }

        public function installMissingGuardsAsOwner(): array
        {
            return $this->installed;
        }

        public function migrationsUnknownToThisRelease(): array
        {
            return $this->newer;
        }

        public function dropUnknownTriggersAsOwner(): int
        {
            $this->dropped = true;

            return 0;
        }
    };
}

function platformActions(): array
{
    return array_map(fn (object $row): string => (string) $row->action, DB::select('SELECT action FROM public.platform_audit_log ORDER BY seq'));
}

it('passes when the effective privileges match', function () {
    $this->artisan('db:privileges:check')
        ->expectsOutputToContain('match the matrix')
        ->assertSuccessful();
});

it('fails on drift, logs CRITICAL and writes a platform audit entry', function () {
    $this->app->instance(PrivilegeGuard::class, scriptedGuard([['table tenants: has TRUNCATE (not allowed)']]));
    Log::spy();
    $before = count(platformActions());

    $this->artisan('db:privileges:check')
        ->expectsOutputToContain('table tenants: has TRUNCATE')
        ->assertFailed();

    Log::shouldHaveReceived('critical')->withArgs(fn (string $message): bool => str_contains($message, 'privilege drift'));
    expect(array_slice(platformActions(), $before))->toBe(['database.privileges.drift']);
});

it('repairs drift with --repair and records the repair', function () {
    $this->app->instance(PrivilegeGuard::class, scriptedGuard([['table tenants: has TRUNCATE (not allowed)'], []]));
    $before = count(platformActions());

    $this->artisan('db:privileges:check --repair')
        ->expectsOutputToContain('Repaired: revoked 3 grant(s)')
        ->assertSuccessful();

    expect(array_slice(platformActions(), $before))->toBe(['database.privileges.drift', 'database.privileges.repaired']);
});

it('fails with --repair when drift remains', function () {
    $this->app->instance(PrivilegeGuard::class, scriptedGuard([
        ['table tenants: has TRUNCATE (not allowed)'],
        ['table tenants: has TRUNCATE (not allowed)'],
    ], 0));
    $before = count(platformActions());

    $this->artisan('db:privileges:check --repair')
        ->expectsOutputToContain('Drift remains after repair')
        ->assertFailed();

    expect(array_slice(platformActions(), $before))->toBe(['database.privileges.drift', 'database.privileges.repair_incomplete']);
});

it('installs a missing guard on repair, and records it', function () {
    $missing = 'table einvoice_coverage_withdrawals has no guard_delete trigger';
    $guard = scriptedGuard([[$missing], []], 0, ['guard_delete on einvoice_coverage_withdrawals']);
    $this->app->instance(PrivilegeGuard::class, $guard);
    $before = count(platformActions());

    $this->artisan('db:privileges:check --repair')
        ->expectsOutputToContain('installed 1 missing guard(s)')
        ->assertSuccessful();

    expect($guard->dropped)->toBeTrue()
        ->and(array_slice(platformActions(), $before))->toBe(['database.privileges.drift', 'database.privileges.repaired']);

    $values = DB::selectOne("SELECT new_values::text AS v FROM public.platform_audit_log WHERE action = 'database.privileges.repaired' ORDER BY seq DESC LIMIT 1");
    expect(json_decode((string) $values->v, true)['guards_installed'])->toBe(['guard_delete on einvoice_coverage_withdrawals']);
});

it('never drops a trigger while the schema is newer than this release', function () {
    // The race behind the einvoice_coverage_withdrawals outage: the previous
    // release's repair ran between the new release's migrations and its
    // activation, and took the new table's guard for an unknown trigger.
    $unknown = 'trigger guard_delete on einvoice_coverage_withdrawals (function guard_delete) is not in the allowlist';
    $guard = scriptedGuard([[$unknown], [$unknown]], 0, [], ['2099_01_01_000000_from_the_next_release']);
    $this->app->instance(PrivilegeGuard::class, $guard);
    Log::spy();

    $this->artisan('db:privileges:check --repair')
        ->expectsOutputToContain('Activate the release that has those migrations')
        ->assertFailed();

    expect($guard->dropped)->toBeFalse();
    Log::shouldHaveReceived('warning')->withArgs(fn (string $message): bool => str_contains($message, 'not dropping unknown triggers'));
});

it('names the command and the migration that fix a guard repair could not install', function () {
    $missing = 'table einvoice_coverage_withdrawals has no guard_delete trigger';
    $this->app->instance(PrivilegeGuard::class, scriptedGuard([[$missing], [$missing]], 0));
    Log::spy();

    $this->artisan('db:privileges:check --repair')
        ->expectsOutputToContain('2026_12_14_100000_reinstall_missing_guards')
        ->assertFailed();

    Log::shouldHaveReceived('critical')->withArgs(function (string $message, array $context = []): bool {
        $fix = (string) ($context['fix'] ?? '');

        return $message === 'Database privilege drift remains after repair'
            && str_contains($fix, 'db:privileges:check --repair')
            && str_contains($fix, 'DB_OWNER_USERNAME')
            && str_contains($fix, '2026_12_14_100000_reinstall_missing_guards');
    });
});

/**
 * The newest platform audit entry for $action, decoded.
 *
 * @return array<string, mixed>
 */
function lastPlatformValues(string $action): array
{
    $row = DB::selectOne('SELECT new_values::text AS v FROM public.platform_audit_log WHERE action = ? ORDER BY seq DESC LIMIT 1', [$action]);

    return (array) json_decode((string) $row->v, true);
}

it('records the drift window: the last clean check, when it was found and repaired, and the rights by kind', function () {
    $this->app->instance(PrivilegeGuard::class, scriptedGuard([[]]));
    $this->artisan('db:privileges:check --repair')->assertSuccessful();
    $cleanAt = Cache::get(DbPrivilegesCheckCommand::LAST_CLEAN_KEY);
    expect($cleanAt)->toBeString();

    $this->app->instance(PrivilegeGuard::class, scriptedGuard([[
        'table account_groups: has DELETE, TRUNCATE, REFERENCES, TRIGGER (not allowed)',
        'table accounts: has DELETE, TRUNCATE (not allowed)',
    ], []], 441));
    $this->artisan('db:privileges:check --repair')->assertSuccessful();

    $drift = lastPlatformValues('database.privileges.drift');
    $repaired = lastPlatformValues('database.privileges.repaired');

    // By kind, not every table: the host needs the times and the kinds.
    // toEqual: jsonb keeps its own key order.
    expect($drift['rights'])->toEqual(['DELETE' => 2, 'REFERENCES' => 1, 'TRIGGER' => 1, 'TRUNCATE' => 2])
        ->and($drift['relations'])->toBe(2)
        ->and($drift['problems'])->toBe([])
        ->and($drift['clean_at'])->toBe($cleanAt)
        ->and($repaired['clean_at'])->toBe($cleanAt)
        ->and($repaired['detected_at'])->toBe($drift['detected_at'])
        ->and($repaired['repaired_at'])->toBeString()
        ->and($repaired['rights'])->toEqual($drift['rights'])
        ->and($repaired['grants_removed'])->toBe(441);
});

it('logs a repaired drift of rights seen before as a WARNING, and a new kind of right as CRITICAL', function () {
    // Not a right cPanel's re-grant adds (sequences already have SELECT),
    // so no earlier repair on this database knows it.
    $new = 'sequence jobs_id_seq: has SELECT (not allowed)';

    Log::spy();
    $this->app->instance(PrivilegeGuard::class, scriptedGuard([[$new], []]));
    $this->artisan('db:privileges:check --repair')->assertSuccessful();

    Log::shouldHaveReceived('critical')->once()->withArgs(fn (string $message, array $context = []): bool => $message === 'Database privilege drift repaired: a new kind of right'
        && $context['new_rights'] === ['sequence SELECT']);
    expect(lastPlatformValues('database.privileges.repaired')['known_recurrence'])->toBeFalse();

    // The same kind again: cPanel's twice-daily re-grant, not news. (A
    // second Log::spy() keeps the first spy, so count across both runs.)
    $this->app->instance(PrivilegeGuard::class, scriptedGuard([[$new], []]));
    $this->artisan('db:privileges:check --repair')->assertSuccessful();

    Log::shouldHaveReceived('critical')->once();
    Log::shouldHaveReceived('warning')->once()->withArgs(fn (string $message, array $context = []): bool => $message === 'Database privilege drift repaired (known recurrence)'
        && $context['rights'] === ['sequence SELECT' => 1]
        && is_string($context['detected_at']) && is_string($context['repaired_at']));
    expect(lastPlatformValues('database.privileges.repaired')['known_recurrence'])->toBeTrue();
});

it('keeps CRITICAL for anything but extra rights, even when the repair fixes it', function () {
    $unknown = 'trigger sneaky on users (function guard_truncate) is not in the allowlist';

    Log::spy();
    foreach ([1, 2] as $_) {
        $this->app->instance(PrivilegeGuard::class, scriptedGuard([[$unknown], []]));
        $this->artisan('db:privileges:check --repair')->assertSuccessful();
    }

    // Both times: a trigger nobody made is never routine.
    Log::shouldHaveReceived('critical')->twice()->withArgs(fn (string $message, array $context = []): bool => $message === 'Database privilege drift repaired, with problems other than extra rights'
        && $context['problems'] === [$unknown]);

    expect(lastPlatformValues('database.privileges.drift')['problems'])->toBe([$unknown]);
});

it('summarises a drift by kind of right, and keeps every other problem in full', function () {
    expect(PrivilegeGuard::summarise([
        'table account_groups: has DELETE, TRUNCATE (not allowed)',
        'table vouchers: has UPDATE, DELETE (not allowed)',
        'sequence jobs_id_seq: has UPDATE (not allowed)',
        'table tenants: has UPDATE (not allowed) lacks SELECT',
        'table hsn_codes: lacks SELECT',
        'function public.backdoor() is owned by pos_app, not pos_owner',
    ]))->toBe([
        'rights' => ['DELETE' => 2, 'TRUNCATE' => 1, 'UPDATE' => 1, 'sequence UPDATE' => 1],
        'relations' => 3,
        'other' => [
            'table tenants: has UPDATE (not allowed) lacks SELECT',
            'table hsn_codes: lacks SELECT',
            'function public.backdoor() is owned by pos_app, not pos_owner',
        ],
    ]);
});

it('lists the recorded drift windows for the host', function () {
    $this->app->instance(PrivilegeGuard::class, scriptedGuard([['table account_groups: has DELETE, TRUNCATE (not allowed)'], []], 441));
    $this->artisan('db:privileges:check --repair')->assertSuccessful();

    $this->artisan('db:privileges:history --limit=1')
        ->expectsOutputToContain('DELETE (1), TRUNCATE (1)')
        ->expectsOutputToContain(' UTC')
        ->assertSuccessful();
});

it('enforces idempotently: nothing to revoke after CI has already revoked', function () {
    $this->artisan('db:privileges:enforce')->assertSuccessful();
    $this->artisan('db:privileges:enforce')
        ->expectsOutputToContain('holds no grants on public objects')
        ->assertSuccessful();
})->skip(fn () => DB::selectOne('SELECT 1 AS found FROM pg_catalog.pg_roles WHERE rolname = ?', [config()->string('database.cpanel_group_role')]) === null, 'no cPanel group role in this database');

it('does nothing when no group role is configured', function () {
    config(['database.cpanel_group_role' => '']);

    $this->artisan('db:privileges:enforce')
        ->expectsOutputToContain('No cPanel group role configured')
        ->assertSuccessful();
});

it('refuses to run when the group role is set to the runtime user', function () {
    config(['database.cpanel_group_role' => config()->string('database.connections.pgsql.username')]);

    $this->artisan('db:privileges:enforce')->assertFailed();
});
