<?php

declare(strict_types=1);

use App\Audit\Actor;
use App\Authorization\TenantAccess;
use App\Models\Branch;
use App\Models\Company;
use App\Models\Counter;
use App\Models\Device;
use App\Models\Membership;
use App\Models\MembershipRole;
use App\Models\Role;
use App\Models\Tenant;
use App\Models\User;
use App\Platform\Tenants\TenantService;
use App\Tenancy\TenantContext;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\MessageBag;
use Illuminate\Support\Str;
use Illuminate\Support\ViewErrorBag;
use Tests\Support\DeviceKeyPair;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| Database
|--------------------------------------------------------------------------
|
| Tests run on PostgreSQL 10.23 as the runtime role, which can't create or
| drop tables (ADR 0006). CI migrates the schema once as the owner role
| before the suite, and every test runs in a transaction that is rolled
| back. Never use RefreshDatabase: it needs migrate:fresh, which is blocked.
|
*/

pest()->extend(TestCase::class)->use(DatabaseTransactions::class)->in('Feature');

/*
|--------------------------------------------------------------------------
| Helpers
|--------------------------------------------------------------------------
*/

/**
 * Runs $callback and fails when it issues more than $max database queries.
 *
 * Use it on list pages and API endpoints to catch N+1 queries. Every query
 * from India to the US East database costs latency (ADR 0001).
 *
 * @template T
 *
 * @param  Closure(): T  $callback
 * @return T
 */
function assertMaxQueries(int $max, Closure $callback): mixed
{
    $queries = [];
    $counting = true;

    DB::listen(function (QueryExecuted $query) use (&$queries, &$counting): void {
        if ($counting) {
            $queries[] = $query->sql;
        }
    });

    try {
        $result = $callback();
    } finally {
        $counting = false;
    }

    expect(count($queries))->toBeLessThanOrEqual(
        $max,
        sprintf("Expected at most %d queries, got %d:\n- %s", $max, count($queries), implode("\n- ", $queries)),
    );

    return $result;
}

/**
 * Runs $callback in a savepoint and fails unless PostgreSQL rejects it with
 * $sqlState, for example 42501 (row-level security or privilege), 23503
 * (foreign key) or 23505 (unique). The savepoint keeps the test's own
 * transaction usable after the error.
 */
function expectSqlState(string $sqlState, Closure $callback, ?ConnectionInterface $connection = null): void
{
    $connection ??= DB::connection();

    try {
        $connection->transaction(fn () => $callback());
    } catch (QueryException $e) {
        expect((string) $e->getCode())->toBe($sqlState, 'Unexpected SQLSTATE: '.$e->getMessage());

        return;
    }

    test()->fail("Expected the database to reject this with SQLSTATE {$sqlState}, but it succeeded.");
}

/**
 * The first validation error for $key in the current session, whichever
 * shape the session holds it in: an error bag, or a plain array.
 */
function sessionError(string $key): string
{
    $errors = session('errors');

    if ($errors instanceof ViewErrorBag || $errors instanceof MessageBag) {
        return (string) $errors->first($key);
    }

    if (! is_array($errors)) {
        return '';
    }

    $find = function (array $values) use (&$find, $key): ?string {
        foreach ($values as $name => $value) {
            if ($name === $key) {
                return is_array($value) ? (string) (array_values($value)[0] ?? '') : (string) $value;
            }
            if (is_array($value) && ($found = $find($value)) !== null) {
                return $found;
            }
        }

        return null;
    };

    return $find($errors) ?? '';
}

/**
 * A tenant created the real way (TenantService), so it has its system roles.
 * Needs the permission catalogue synced: CI runs permissions:sync first.
 */
function tenantWithRoles(?string $name = null): Tenant
{
    return app(TenantService::class)
        ->create($name ?? 'Tenant '.Str::random(8), Actor::system());
}

/**
 * Test set-up only: gives $user a role in the current tenant directly,
 * without the hierarchy checks that MembershipService applies. Pass a
 * system key (admin, manager…) or a Role.
 */
function giveRole(
    User $user,
    string|Role $role,
    Company|Branch|null $scope = null,
    bool $owner = false,
): Membership {
    $role = $role instanceof Role
        ? $role
        : Role::query()->where('system_key', $role)->firstOrFail();

    $membership = Membership::query()->firstOrCreate(['user_id' => $user->id]);

    if ($owner) {
        $membership->is_owner = true;
        $membership->save();
    }

    MembershipRole::query()->create([
        'membership_id' => $membership->id,
        'role_id' => $role->id,
        'company_id' => $scope instanceof Company ? $scope->id : null,
        'branch_id' => $scope instanceof Branch ? $scope->id : null,
    ]);

    app(TenantAccess::class)->forget();

    return $membership->refresh();
}

/**
 * The full limit set for a test role, with overrides.
 *
 * @param  array<string, int|bool>  $overrides
 * @return array<string, int|bool>
 */
function roleLimits(array $overrides = []): array
{
    return [
        'max_discount_basis_points' => 0,
        'bill_edit_window_minutes' => 0,
        'max_return_paise' => 0,
        'see_cost_and_margin' => false,
        ...$overrides,
    ];
}

/**
 * An approved counter device with an hour-long token (ADR 0022), made
 * directly rather than through sign-up: [device, "Bearer" token].
 *
 * @param  list<string>  $abilities
 * @return array{Device, string}
 */
function approvedCounterDevice(Tenant $tenant, Counter $counter, array $abilities = ['device', 'pin-login'], ?DeviceKeyPair $pair = null): array
{
    $pair ??= DeviceKeyPair::generate();

    $device = app(TenantContext::class)->run($tenant, function () use ($counter, $pair): Device {
        $device = new Device;
        $device->forceFill([
            'branch_id' => $counter->branch_id,
            'counter_id' => $counter->id,
            'kind' => Device::KIND_COUNTER,
            'name' => 'Counter PC '.Str::random(4),
            'public_key' => $pair->spki,
            'key_fingerprint' => $pair->fingerprint(),
            'status' => Device::STATUS_ACTIVE,
            'approved_at' => now(),
        ])->save();

        return $device;
    });

    $secret = 'lpd_'.Str::random(40);
    $token = $device->tokens()->create([
        'name' => 'counter',
        'token' => hash('sha256', $secret),
        'abilities' => $abilities,
        // Longer than a real token, so tests can travel in time.
        'expires_at' => now()->addDays(3),
        'device_tenant_id' => $tenant->id,
    ]);

    return [$device, $token->id.'|'.$secret];
}
