<?php

declare(strict_types=1);

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;

/*
 * Sign-in rate limits (ADR 0017, ASVS 2.2.1): 5 a minute per email and IP,
 * 10 per 15 minutes per email from any IP. A lockout is a form error and an
 * audit entry.
 */

function attemptSignIn(string $email, string $password, string $ip = '127.0.0.1'): TestResponse
{
    return test()->withServerVariables(['REMOTE_ADDR' => $ip])
        ->post(route('login.store'), ['email' => $email, 'password' => $password]);
}

function lockedOut(TestResponse $response): bool
{
    return str_contains((string) session('errors')?->first('email'), 'Too many login attempts');
}

it('locks out the sixth attempt in a minute from one address', function () {
    $user = User::factory()->create();

    for ($i = 0; $i < 5; $i++) {
        expect(lockedOut(attemptSignIn($user->email, 'wrong')))->toBeFalse();
    }

    expect(lockedOut(attemptSignIn($user->email, 'password')))->toBeTrue();
    $this->assertGuest();
});

it('locks out an account guessed from many addresses', function () {
    $user = User::factory()->create();

    for ($i = 1; $i <= 10; $i++) {
        attemptSignIn($user->email, 'wrong', "10.0.0.{$i}");
    }

    expect(lockedOut(attemptSignIn($user->email, 'password', '10.0.0.99')))->toBeTrue();
    $this->assertGuest();
});

it('does not lock out other accounts', function () {
    $victim = User::factory()->create();
    $other = User::factory()->create();

    for ($i = 1; $i <= 10; $i++) {
        attemptSignIn($victim->email, 'wrong', "10.0.1.{$i}");
    }

    attemptSignIn($other->email, 'password', '10.0.1.50')->assertRedirect(route('dashboard', absolute: false));
    $this->assertAuthenticatedAs($other);
});

it('treats the email address case-insensitively when counting', function () {
    $user = User::factory()->create(['email' => 'counter@example.com']);

    for ($i = 0; $i < 5; $i++) {
        attemptSignIn($i % 2 === 0 ? 'COUNTER@example.com' : 'counter@example.com', 'wrong');
    }

    expect(lockedOut(attemptSignIn('Counter@Example.com', 'password')))->toBeTrue();
});

it('records a lockout in the platform audit log', function () {
    $user = User::factory()->create();

    for ($i = 0; $i < 6; $i++) {
        attemptSignIn($user->email, 'wrong');
    }

    $entry = DB::selectOne("SELECT context FROM public.platform_audit_log WHERE action = 'auth.locked_out' ORDER BY seq DESC LIMIT 1");
    expect(json_decode($entry->context, true))->toMatchArray(['email' => $user->email]);
});
