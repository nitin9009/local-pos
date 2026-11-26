<?php

declare(strict_types=1);

use App\Models\User;

/*
 * Two-factor sign-in is required for Super Admins (brief §6, ADR 0017),
 * and inside a tenant for roles that need it: Admin and Accountant by
 * default (ADR 0004; tested in TenantAccessTest).
 */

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
