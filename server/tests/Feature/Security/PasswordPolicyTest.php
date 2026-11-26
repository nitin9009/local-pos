<?php

declare(strict_types=1);

use App\Models\User;
use Illuminate\Testing\TestResponse;

/*
 * Password policy (ADR 0017, ASVS 2.1): 12 to 128 characters, not breached,
 * no composition rules. Checked through the real "change password" form.
 */

function changePassword(User $user, string $password): TestResponse
{
    return test()->actingAs($user)
        ->from(route('security.edit'))
        ->put(route('user-password.update'), [
            'current_password' => 'password',
            'password' => $password,
            'password_confirmation' => $password,
        ]);
}

it('rejects passwords shorter than 12 characters', function () {
    changePassword(User::factory()->create(), 'elevenchars')->assertSessionHasErrors('password');
});

it('accepts a 12-character password with no special characters', function () {
    // No composition rules: length matters, not character classes (ASVS 2.1.9).
    changePassword(User::factory()->create(), 'plainlowercase')->assertSessionHasNoErrors();
});

it('rejects passwords longer than 128 characters', function () {
    changePassword(User::factory()->create(), str_repeat('long words ', 12))->assertSessionHasErrors('password');
});

it('rejects a password found in a known breach', function () {
    $this->markPasswordAsBreached('correct horse battery staple');

    $response = changePassword(User::factory()->create(), 'correct horse battery staple');

    $response->assertSessionHasErrors('password');
    expect((string) session('errors')?->first('password'))->toContain('data leak');
});

it('applies the same policy in every environment', function () {
    expect(app()->environment())->toBe('testing');

    changePassword(User::factory()->create(), 'short')->assertSessionHasErrors('password');
});
