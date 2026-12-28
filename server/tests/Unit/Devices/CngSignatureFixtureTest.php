<?php

declare(strict_types=1);

use App\Devices\DeviceKey;
use App\Devices\DeviceTokens;

/*
 * A token signature made by the counter app with Windows CNG (A2-1), written
 * by its `writes_the_signature_fixture` test and checked by its
 * `the_signature_fixture_is_what_this_app_makes_and_checks`. The key it came
 * from was deleted; nothing here is secret. If either side's encoding of the
 * key, the key code, the message or the signature drifts, one of the two
 * fails.
 */

function cngFixture(): array
{
    return json_decode((string) file_get_contents(dirname(__DIR__, 2).'/Fixtures/devices/cng-signature.json'), true, flags: JSON_THROW_ON_ERROR);
}

it('reads the counter app’s public key and gives the key code the app shows', function () {
    $fixture = cngFixture();
    $key = DeviceKey::fromSpki($fixture['public_key']);

    expect(implode('-', str_split($key->fingerprint(), 4)))->toBe($fixture['fingerprint'])
        ->and($key->base64())->toBe($fixture['public_key']);
});

it('verifies the token signature the counter app made with CNG', function () {
    $fixture = cngFixture();
    $message = DeviceTokens::message($fixture['tenant_id'], $fixture['device_id'], $fixture['nonce']);

    expect($message)->toBe($fixture['message'])
        ->and(DeviceKey::fromSpki($fixture['public_key'])->verifies($message, $fixture['signature']))->toBeTrue();
});

it('refuses that signature for another nonce, device or business', function (string $field) {
    $fixture = cngFixture();
    $fixture[$field] = $field === 'nonce' ? $fixture['nonce'].'x' : '01a2b1bb-0000-7000-8000-0000000000ff';
    $message = DeviceTokens::message($fixture['tenant_id'], $fixture['device_id'], $fixture['nonce']);

    expect(DeviceKey::fromSpki($fixture['public_key'])->verifies($message, $fixture['signature']))->toBeFalse();
})->with(['nonce', 'device_id', 'tenant_id']);
