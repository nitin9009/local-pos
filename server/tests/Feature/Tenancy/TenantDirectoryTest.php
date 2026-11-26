<?php

declare(strict_types=1);

use App\Audit\Actor;
use App\Models\Membership;
use App\Models\Tenant;
use App\Models\User;
use App\Platform\Tenants\TenantService;
use App\Tenancy\TenantContext;
use App\Tenancy\UserTenants;
use Illuminate\Support\Facades\DB;

/*
 * The tenant picker's source (ADR 0019): a trigger keeps
 * user_tenant_directory in step with memberships, and only
 * public.platform_user_tenants() reads it. memberships keeps its
 * tenant-only policy.
 */

function joinTenant(Tenant $tenant, User $user): Membership
{
    return app(TenantContext::class)->run($tenant, fn () => Membership::query()->create(['user_id' => $user->id]));
}

/** @return list<string> */
function tenantNamesFor(User $user): array
{
    return array_map(fn (object $row): string => $row->tenant_name, DB::select('SELECT tenant_name FROM public.platform_user_tenants(?)', [$user->id]));
}

it('lists a user\'s active memberships in active tenants, by name', function () {
    $user = User::factory()->create();
    $other = User::factory()->create();
    $bakery = tenantWithRoles('Bakery');
    $apparel = tenantWithRoles('Apparel');
    $notMine = tenantWithRoles('Not mine');

    joinTenant($bakery, $user);
    joinTenant($apparel, $user);
    joinTenant($notMine, $other);

    expect(tenantNamesFor($user))->toBe(['Apparel', 'Bakery'])
        ->and(tenantNamesFor($other))->toBe(['Not mine']);
});

it('follows a membership being deactivated and reactivated', function () {
    $user = User::factory()->create();
    $tenant = tenantWithRoles('Kirana');
    $membership = joinTenant($tenant, $user);

    app(TenantContext::class)->run($tenant, function () use ($membership) {
        $membership->status = Membership::STATUS_DEACTIVATED;
        $membership->save();
    });
    expect(tenantNamesFor($user))->toBe([]);

    app(TenantContext::class)->run($tenant, function () use ($membership) {
        $membership->status = Membership::STATUS_ACTIVE;
        $membership->save();
    });
    expect(tenantNamesFor($user))->toBe(['Kirana']);
});

it('leaves out a suspended tenant', function () {
    $user = User::factory()->create();
    $tenant = tenantWithRoles('Suspended shop');
    joinTenant($tenant, $user);

    app(TenantService::class)->suspend($tenant, Actor::system(), 'Unpaid');

    expect(tenantNamesFor($user))->toBe([]);
});

it('gives the runtime user no way into the directory except the function', function () {
    expectSqlState('42501', fn () => DB::select('SELECT * FROM public.user_tenant_directory'));
    expectSqlState('42501', fn () => DB::insert('INSERT INTO public.user_tenant_directory (user_id, tenant_id, status, updated_at) VALUES (?, ?, ?, now())', [
        User::factory()->create()->id, tenantWithRoles()->id, 'active',
    ]));
});

it('still hides other tenants\' memberships from the runtime user', function () {
    $user = User::factory()->create();
    joinTenant(tenantWithRoles(), $user);

    // No tenant set: the memberships policy shows nothing, not even the user's own.
    expect(DB::select('SELECT id FROM public.memberships WHERE user_id = ?', [$user->id]))->toBe([]);
});

it('lists only the signed-in user\'s own tenants through UserTenants', function () {
    $user = User::factory()->create();
    $someoneElse = User::factory()->create();
    joinTenant(tenantWithRoles('Mine'), $user);

    $this->actingAs($user);

    expect(app(UserTenants::class)->forSignedInUser($user))->toHaveCount(1)
        ->and(fn () => app(UserTenants::class)->forSignedInUser($someoneElse))->toThrow(LogicException::class);
});
