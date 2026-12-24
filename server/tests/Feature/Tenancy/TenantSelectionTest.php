<?php

declare(strict_types=1);

use App\Audit\Actor;
use App\Http\Middleware\InitializeTenantFromSession;
use App\Models\Membership;
use App\Models\Tenant;
use App\Models\User;
use App\Platform\Tenants\TenantService;
use App\Tenancy\TenantContext;
use Inertia\Testing\AssertableInertia as Assert;

/*
 * Choosing a tenant for the session, and the shells that follow from it
 * (ADR 0019). The choice is re-checked on every request.
 */

/** Gives $user a role in $tenant, from outside any tenant context. */
function memberOf(Tenant $tenant, User $user, string $role = 'admin'): Membership
{
    return app(TenantContext::class)->run($tenant, fn () => giveRole($user, $role));
}

it('opens the only business a user belongs to, straight after sign-in', function () {
    $user = User::factory()->withTwoFactor()->create();
    $tenant = tenantWithRoles('Only shop');
    memberOf($tenant, $user);

    $this->actingAs($user)->get(route('dashboard'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('dashboard')
            ->where('view', 'tenant')
            ->where('tenant.name', 'Only shop')
            ->where('navigation.1.href', '/business-settings')
            ->where('navigation.2.href', '/companies')
            ->where('navigation.3.href', '/bills')
            ->where('navigation.4.href', '/bills/credit-notes')
            ->where('navigation.5.href', '/people')
            ->where('navigation.6.href', '/roles'));
});

it('lists only the user\'s own businesses in the picker', function () {
    $user = User::factory()->withTwoFactor()->create();
    $a = tenantWithRoles('Bakery');
    $b = tenantWithRoles('Apparel');
    memberOf($a, $user);
    memberOf($b, $user);
    memberOf(tenantWithRoles('Someone else\'s'), User::factory()->create());

    $this->actingAs($user)->get(route('dashboard'))
        ->assertInertia(fn (Assert $page) => $page->where('view', 'choose')->where('tenant', null));

    $this->actingAs($user)->get(route('tenant.select'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('tenants/select')
            ->has('tenants', 2)
            ->where('tenants.0.name', 'Apparel')
            ->where('tenants.1.name', 'Bakery'));
});

it('switches business with a new session ID, and refuses one the user doesn\'t belong to', function () {
    $user = User::factory()->withTwoFactor()->create();
    $a = tenantWithRoles('Bakery');
    $b = tenantWithRoles('Apparel');
    memberOf($a, $user);
    memberOf($b, $user);
    $stranger = tenantWithRoles('Stranger');

    $this->actingAs($user)->get(route('dashboard'));
    $before = session()->getId();

    $this->post(route('tenant.switch', $b->id))->assertRedirect(route('dashboard'));
    expect(session()->getId())->not->toBe($before)
        ->and(session(InitializeTenantFromSession::SESSION_KEY))->toBe($b->id);

    $this->get(route('dashboard'))->assertInertia(fn (Assert $page) => $page->where('tenant.name', 'Apparel'));

    $this->post(route('tenant.switch', $stranger->id))->assertForbidden();
    expect(session(InitializeTenantFromSession::SESSION_KEY))->toBe($b->id);
});

it('drops the business at the next request once the membership is deactivated', function () {
    $user = User::factory()->withTwoFactor()->create();
    $tenant = tenantWithRoles('Kirana');
    $membership = memberOf($tenant, $user);

    $this->actingAs($user)->get(route('dashboard'))->assertInertia(fn (Assert $page) => $page->where('view', 'tenant'));

    app(TenantContext::class)->run($tenant, function () use ($membership) {
        $membership->status = Membership::STATUS_DEACTIVATED;
        $membership->save();
    });

    $this->get(route('dashboard'))->assertInertia(fn (Assert $page) => $page->where('view', 'none')->where('tenant', null));
    expect(session(InitializeTenantFromSession::SESSION_KEY))->toBeNull();
});

it('drops a business that is suspended', function () {
    $user = User::factory()->withTwoFactor()->create();
    $tenant = tenantWithRoles('Kirana');
    memberOf($tenant, $user);

    $this->actingAs($user)->get(route('dashboard'))->assertInertia(fn (Assert $page) => $page->where('view', 'tenant'));

    app(TenantService::class)->suspend($tenant, Actor::system(), 'Unpaid');

    $this->get(route('dashboard'))->assertInertia(fn (Assert $page) => $page->where('tenant', null));
});

it('leaves two-factor sign-in to an Admin\'s own choice (ADR 0027)', function () {
    $user = User::factory()->create();
    memberOf(tenantWithRoles(), $user, 'admin');

    $this->actingAs($user)->get(route('dashboard'))->assertOk();
});

it('shows a Super Admin the platform shell, without tenant pages', function () {
    $superAdmin = User::factory()->superAdmin()->withTwoFactor()->create();

    $this->actingAs($superAdmin)->get(route('dashboard'))
        ->assertInertia(fn (Assert $page) => $page
            ->where('view', 'platform')
            ->has('navigation', 3)
            ->where('navigation.0.group', 'Platform')
            ->where('navigation.1.title', 'Tenants'));

    $this->actingAs($superAdmin)->get(route('roles.index'))->assertRedirect(route('tenant.select'));
});

it('shares only what the shell needs about the user', function () {
    $user = User::factory()->create();

    $this->actingAs($user)->get(route('dashboard'))
        ->assertInertia(fn (Assert $page) => $page
            ->where('auth.user', fn ($shared) => array_keys(collect($shared)->all()) === [
                'id', 'name', 'email', 'email_verified_at', 'two_factor_enabled', 'is_super_admin', 'locale',
            ]));
});
