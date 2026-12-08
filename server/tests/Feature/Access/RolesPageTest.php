<?php

declare(strict_types=1);

use App\Models\Role;
use App\Models\User;
use App\Tenancy\TenantContext;
use Inertia\Testing\AssertableInertia as Assert;

/*
 * The read-only Roles page (ADR 0018, ADR 0019): behind a chosen tenant
 * and roles.view; the Admin role is shown as "System, not editable".
 */

function signedInMember(string $role, bool $twoFactor = true): User
{
    $user = $twoFactor ? User::factory()->withTwoFactor()->create() : User::factory()->create();
    $tenant = tenantWithRoles('Roles shop');
    app(TenantContext::class)->run($tenant, fn () => giveRole($user, Role::query()->where('system_key', $role)->firstOrFail(), null));

    return $user;
}

it('lists the roles, with the Admin role locked, in a fixed number of queries', function () {
    $admin = signedInMember('admin');

    $response = assertMaxQueries(16, fn () => $this->actingAs($admin)->get(route('roles.index')));

    $response->assertOk()->assertInertia(fn (Assert $page) => $page
        ->component('roles/index')
        ->has('roles', 5)
        ->where('roles.0.name', 'Admin')
        ->where('roles.0.kind', 'locked')
        ->where('roles.0.members_count', 1)
        ->where('roles.1.kind', 'system')
        ->where('roles.0.permissions', fn ($permissions) => count($permissions) === count(config('permissions.tenant'))));
});

it('needs roles.view', function () {
    // Inventory staff don't hold roles.view; give the role tenant-wide here for brevity.
    $user = User::factory()->create();
    $tenant = tenantWithRoles();
    app(TenantContext::class)->run($tenant, function () use ($user) {
        $role = Role::query()->where('system_key', 'inventory')->firstOrFail();
        giveRole($user, $role);
    });

    $this->actingAs($user)->get(route('roles.index'))->assertForbidden();
});

it('needs a chosen business', function () {
    $this->actingAs(User::factory()->create())->get(route('roles.index'))->assertRedirect(route('tenant.select'));
});

it('leaves Roles out of the navigation for someone who can\'t view them', function () {
    $user = User::factory()->create();
    $tenant = tenantWithRoles();
    app(TenantContext::class)->run($tenant, fn () => giveRole($user, Role::query()->where('system_key', 'inventory')->firstOrFail()));

    $this->actingAs($user)->get(route('dashboard'))->assertInertia(fn (Assert $page) => $page
        ->where('navigation.0.title', 'Dashboard')
        ->where('navigation', fn ($items) => collect($items)->pluck('href')->doesntContain(route('roles.index', absolute: false))));
});

it('translates role names, scopes and permission descriptions into Hindi', function () {
    $admin = signedInMember('admin');
    $admin->forceFill(['locale' => 'hi'])->save();

    $this->actingAs($admin)->get(route('roles.index'))->assertInertia(fn (Assert $page) => $page
        ->where('locale', 'hi')
        ->where('roles.0.name', 'एडमिन')
        ->where('roles.0.permissions.0.description', fn (string $text) => preg_match('/\p{Devanagari}/u', $text) === 1));
});
