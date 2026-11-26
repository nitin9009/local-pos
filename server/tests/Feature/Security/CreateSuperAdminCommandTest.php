<?php

declare(strict_types=1);

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

/*
 * `php artisan platform:create-super-admin` (ADR 0012, ADR 0017).
 */

it('creates a verified Super Admin who must still set up two-factor sign-in', function () {
    $this->artisan('platform:create-super-admin', ['email' => ' Owner@Example.com ', 'name' => 'Platform Owner'])
        ->expectsQuestion('Password', 'a long new password 2026')
        ->expectsQuestion('Repeat the password', 'a long new password 2026')
        ->expectsOutputToContain('Two-factor sign-in must be set up')
        ->assertSuccessful();

    $user = User::query()->where('email', 'owner@example.com')->firstOrFail();

    expect($user->is_super_admin)->toBeTrue()
        ->and($user->email_verified_at)->not->toBeNull()
        ->and(Hash::check('a long new password 2026', $user->password))->toBeTrue()
        ->and($user->mustUseTwoFactor())->toBeTrue()
        ->and($user->hasConfirmedTwoFactor())->toBeFalse();

    $created = DB::selectOne("SELECT new_values FROM public.platform_audit_log WHERE action = 'user.created' AND subject_id = ?", [$user->id]);
    expect(json_decode($created->new_values, true))->toMatchArray(['email' => 'owner@example.com', 'is_super_admin' => true]);
});

it('refuses a weak, breached or mistyped password', function (string $first, string $second) {
    $this->markPasswordAsBreached('correct horse battery staple');

    $this->artisan('platform:create-super-admin', ['email' => 'owner@example.com', 'name' => 'Owner'])
        ->expectsQuestion('Password', $first)
        ->expectsQuestion('Repeat the password', $second)
        ->assertFailed();

    expect(User::query()->where('email', 'owner@example.com')->exists())->toBeFalse();
})->with([
    'too short' => ['short', 'short'],
    'breached' => ['correct horse battery staple', 'correct horse battery staple'],
    'mismatch' => ['a long new password 2026', 'a long new password 2027'],
]);

it('refuses an email address that is already used, in any case', function () {
    User::factory()->create(['email' => 'taken@example.com']);

    $this->artisan('platform:create-super-admin', ['email' => 'TAKEN@example.com', 'name' => 'Owner'])
        ->assertFailed();
});
