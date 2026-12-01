<?php

declare(strict_types=1);

use App\Database\Privileges\PrivilegeGuard;
use Illuminate\Database\DatabaseManager;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/*
 * db:privileges:check and db:privileges:enforce (ADR 0016).
 */

/**
 * A guard whose drift() answers from a script, to drive the command paths.
 *
 * @param  list<list<string>>  $driftSequence  one answer per drift() call
 */
function scriptedGuard(array $driftSequence, ?int $removed = 3): PrivilegeGuard
{
    return new class(app(DatabaseManager::class), $driftSequence, $removed) extends PrivilegeGuard
    {
        /** @param list<list<string>> $driftSequence */
        public function __construct(DatabaseManager $db, private array $driftSequence, private readonly ?int $removed)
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

        public function dropUnknownTriggersAsOwner(): int
        {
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
