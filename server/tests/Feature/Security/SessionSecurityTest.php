<?php

declare(strict_types=1);

use App\Http\Middleware\EnforceAbsoluteSessionLifetime;
use App\Models\User;
use Illuminate\Support\Facades\Auth;

/*
 * Session rules (ADR 0017, ASVS V3): no "remember me", 30-minute idle
 * timeout, 12-hour absolute limit, HttpOnly SameSite cookies.
 */

it('ignores a "remember me" request at sign-in', function () {
    $user = User::factory()->create();

    $response = $this->post(route('login.store'), [
        'email' => $user->email,
        'password' => 'password',
        'remember' => 'on',
    ]);

    $response->assertCookieMissing(Auth::guard('web')->getRecallerName());
    expect($user->fresh()?->remember_token)->toBe($user->remember_token);
});

it('times out idle sessions after 30 minutes and caps them at 12 hours', function () {
    expect(config('session.lifetime'))->toBe(30)
        ->and(config('session.absolute_lifetime'))->toBe(720)
        ->and(config('session.expire_on_close'))->toBeFalse()
        ->and(config('session.http_only'))->toBeTrue()
        ->and(config('session.same_site'))->toBe('lax');
});

it('records the sign-in time in the session', function () {
    $user = User::factory()->create();

    $this->post(route('login.store'), ['email' => $user->email, 'password' => 'password']);

    expect(session(EnforceAbsoluteSessionLifetime::SESSION_KEY))->toBeInt();
});

it('signs the user out 12 hours after sign-in, however active', function () {
    $user = User::factory()->create();

    $this->actingAs($user)
        ->withSession([EnforceAbsoluteSessionLifetime::SESSION_KEY => now()->subHours(12)->subMinute()->getTimestamp()])
        ->get(route('dashboard'))
        ->assertRedirect(route('login'));

    $this->assertGuest();
});

it('keeps the user signed in within 12 hours of sign-in', function () {
    $user = User::factory()->create();

    $this->actingAs($user)
        ->withSession([EnforceAbsoluteSessionLifetime::SESSION_KEY => now()->subHours(11)->getTimestamp()])
        ->get(route('dashboard'))
        ->assertOk();
});
