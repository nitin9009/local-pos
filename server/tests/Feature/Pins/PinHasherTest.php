<?php

declare(strict_types=1);

use App\Pins\PinHasher;
use App\Pins\PinPeppers;
use Illuminate\Support\Str;

/*
 * How PINs are hashed (ADR 0023 §2): bcrypt over the hex HMAC under a
 * versioned pepper, bound to the membership.
 */

beforeEach(function () {
    $this->membershipId = (string) Str::uuid7();
    $this->hasher = app(PinHasher::class);
    $this->pepper = (string) app(PinPeppers::class)->pepper(1);
});

it('gives bcrypt 64 hex characters, never the raw HMAC', function () {
    foreach (['284917', '739204', '90817263'] as $pin) {
        expect(PinHasher::input($this->pepper, $this->membershipId, $pin))->toMatch('/^[0-9a-f]{64}$/');
    }
});

it('keeps apart two PINs whose raw HMACs both begin with a NUL byte', function () {
    // Search for two PINs whose raw HMAC starts with \0: raw, bcrypt would
    // see an empty password for both, and either would open the other.
    $found = [];
    for ($i = 100_000; count($found) < 2 && $i < 999_999; $i++) {
        if (hash_hmac('sha256', $this->membershipId.':'.$i, $this->pepper, true)[0] === "\0") {
            $found[] = (string) $i;
        }
    }
    [$first, $second] = $found;

    $hashed = $this->hasher->make($this->membershipId, $first);

    expect($this->hasher->check($this->membershipId, $first, $hashed['hash'], $hashed['version']))->toBeTrue()
        ->and($this->hasher->check($this->membershipId, $second, $hashed['hash'], $hashed['version']))->toBeFalse();
});

it('binds the hash to the membership', function () {
    $hashed = $this->hasher->make($this->membershipId, '284917');

    expect($this->hasher->check((string) Str::uuid7(), '284917', $hashed['hash'], $hashed['version']))->toBeFalse();
});

it('verifies with the version a hash was made with, and fails closed when it is gone', function () {
    $hashed = $this->hasher->make($this->membershipId, '284917');
    expect($hashed['version'])->toBe(1);

    config(['pins.peppers.2' => base64_encode(random_bytes(32)), 'pins.pepper_version' => 2]);

    expect($this->hasher->check($this->membershipId, '284917', $hashed['hash'], 1))->toBeTrue()
        ->and($this->hasher->needsRehash(1))->toBeTrue()
        ->and($this->hasher->make($this->membershipId, '284917')['version'])->toBe(2);

    config(['pins.peppers' => [2 => config('pins.peppers.2')]]);

    expect($this->hasher->check($this->membershipId, '284917', $hashed['hash'], 1))->toBeFalse();
});

it('refuses to hash without a current pepper', function () {
    config(['pins.peppers' => []]);

    $this->hasher->make($this->membershipId, '284917');
})->throws(RuntimeException::class);
