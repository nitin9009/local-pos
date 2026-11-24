<?php

declare(strict_types=1);

use Laravel\Fortify\Features;

/*
 * Tenants are invite-only (ADR 0012). Public sign-up stays off until the
 * platform setting `tenancy.self_signup_enabled` and its own flow (phone
 * OTP, GSTIN validation) are built in PR-06/07.
 */

it('has public registration switched off', function () {
    expect(Features::enabled(Features::registration()))->toBeFalse();
});

it('does not serve a registration page or accept sign-ups', function () {
    $this->get('/register')->assertNotFound();

    $this->post('/register', [
        'name' => 'Someone',
        'email' => 'someone@example.com',
        'password' => 'a-long-password-123',
        'password_confirmation' => 'a-long-password-123',
    ])->assertNotFound();

    $this->assertGuest();
});
