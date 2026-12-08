<?php

declare(strict_types=1);

use App\Models\Company;
use App\Models\User;
use App\Tenancy\TenantContext;

/*
 * Two-factor sign-in is each user's choice, except for Super Admins, who
 * must set it up and can't turn it off (ADR 0027, replacing brief §6 and
 * ADR 0017 on this point).
 */

it('lets an Admin or Accountant without two-factor sign-in use the business', function (string $role) {
    $user = User::factory()->create();
    $tenant = tenantWithRoles();
    app(TenantContext::class)->run($tenant, fn () => giveRole($user, $role, $role === 'accountant' ? Company::factory()->create() : null));

    $this->actingAs($user)->get(route('dashboard'))->assertOk();
    $this->actingAs($user)->get(route('security.edit'))->assertOk();
})->with(['admin', 'accountant']);

it('lets anyone but a Super Admin turn two-factor sign-in off', function () {
    $user = User::factory()->withTwoFactor()->create();
    $tenant = tenantWithRoles();
    app(TenantContext::class)->run($tenant, fn () => giveRole($user, 'admin', owner: true));

    $this->actingAs($user)->withSession(['auth.password_confirmed_at' => time()])
        ->get(route('security.edit'))
        ->assertInertia(fn ($page) => $page->where('mustKeepTwoFactor', false));

    $this->actingAs($user)->withSession(['auth.password_confirmed_at' => time()])
        ->delete(route('two-factor.disable'))
        ->assertSessionHasNoErrors();

    expect($user->fresh()?->hasEnabledTwoFactorAuthentication())->toBeFalse();
});

it('refuses to let a Super Admin turn two-factor sign-in off', function () {
    $admin = User::factory()->superAdmin()->withTwoFactor()->create();

    $this->actingAs($admin)->withSession(['auth.password_confirmed_at' => time()])
        ->get(route('security.edit'))
        ->assertInertia(fn ($page) => $page->where('mustKeepTwoFactor', true));

    $this->actingAs($admin)->withSession(['auth.password_confirmed_at' => time()])
        ->from(route('security.edit'))
        ->delete(route('two-factor.disable'))
        ->assertRedirect(route('security.edit'))
        ->assertSessionHasErrors('two_factor');

    $this->actingAs($admin)->withSession(['auth.password_confirmed_at' => time()])
        ->deleteJson(route('two-factor.disable'))
        ->assertForbidden();

    expect($admin->fresh()?->hasConfirmedTwoFactor())->toBeTrue();
});

it('sends a Super Admin without two-factor sign-in to set it up', function () {
    $admin = User::factory()->superAdmin()->create();

    $this->actingAs($admin)
        ->get(route('dashboard'))
        ->assertRedirect(route('security.edit'));
});

it('still lets that Super Admin reach the pages needed to set it up, and sign out', function () {
    $admin = User::factory()->superAdmin()->create();

    $security = $this->actingAs($admin)->get(route('security.edit'));
    expect($security->isRedirect(route('security.edit')))->toBeFalse();

    $this->actingAs($admin)->post(route('two-factor.enable'))->assertSessionHasNoErrors();

    $this->actingAs($admin)->post(route('logout'))->assertRedirect();
    $this->assertGuest();
});

it('lets a Super Admin with confirmed two-factor sign-in in', function () {
    $admin = User::factory()->superAdmin()->withTwoFactor()->create();

    $this->actingAs($admin)->get(route('dashboard'))->assertOk();
});

it('does not count two-factor sign-in that was enabled but never confirmed', function () {
    $admin = User::factory()->superAdmin()->create([
        'two_factor_secret' => encrypt('secret'),
        'two_factor_confirmed_at' => null,
    ]);

    $this->actingAs($admin)->get(route('dashboard'))->assertRedirect(route('security.edit'));
});

it('does not require it of a user with no such role', function () {
    $user = User::factory()->create();

    $this->actingAs($user)->get(route('dashboard'))->assertOk();
});

it('can only be granted Super Admin outside mass assignment', function () {
    $user = User::query()->create([
        'name' => 'Sneaky',
        'email' => 'sneaky@example.com',
        'password' => 'a long new password 2026',
        'is_super_admin' => true,
    ]);

    expect($user->fresh()?->is_super_admin)->toBeFalse();
});
