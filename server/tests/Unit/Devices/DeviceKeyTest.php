<?php

declare(strict_types=1);

use App\Devices\DeviceKey;
use Tests\Support\DeviceKeyPair;

/*
 * Device keys (ADR 0022): ECDSA P-256 only, one canonical encoding, and
 * WebCrypto's raw r‖s signatures verified through openssl.
 */

it('verifies raw r‖s signatures from the device key, and only for the signed message', function () {
    $pair = DeviceKeyPair::generate();
    $key = DeviceKey::fromSpki($pair->spki);

    // Enough signatures that some r or s start with a zero byte or a high bit.
    foreach (range(1, 64) as $i) {
        $signature = $pair->sign("message {$i}");

        expect($key->verifies("message {$i}", $signature))->toBeTrue()
            ->and($key->verifies("message {$i}!", $signature))->toBeFalse();
    }
});

it('rejects a signature from another key', function () {
    $key = DeviceKey::fromSpki(DeviceKeyPair::generate()->spki);

    expect($key->verifies('hello', DeviceKeyPair::generate()->sign('hello')))->toBeFalse();
});

it('treats malformed signatures as not verifying', function (string $signature) {
    $key = DeviceKey::fromSpki(DeviceKeyPair::generate()->spki);

    expect($key->verifies('hello', $signature))->toBeFalse();
})->with([
    'empty' => '',
    'not base64url' => 'not/base64+',
    'too short' => DeviceKey::base64UrlEncode(str_repeat('a', 63)),
    'too long' => DeviceKey::base64UrlEncode(str_repeat('a', 65)),
    'all zero' => DeviceKey::base64UrlEncode(str_repeat("\x00", 64)),
]);

it('accepts only ECDSA P-256 public keys', function () {
    $rsa = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_RSA, 'private_key_bits' => 2048]);
    $rsaPem = (string) openssl_pkey_get_details($rsa)['key'];
    $rsaSpki = base64_encode((string) base64_decode((string) preg_replace('/-----[A-Z ]+-----|\s+/', '', $rsaPem)));

    expect(fn () => DeviceKey::fromSpki($rsaSpki))->toThrow(InvalidArgumentException::class)
        ->and(fn () => DeviceKey::fromSpki(DeviceKeyPair::generate('secp384r1')->spki))->toThrow(InvalidArgumentException::class)
        ->and(fn () => DeviceKey::fromSpki('not base64!'))->toThrow(InvalidArgumentException::class)
        ->and(fn () => DeviceKey::fromSpki(base64_encode('random bytes')))->toThrow(InvalidArgumentException::class);
});

it('gives each key one 16-character base32 fingerprint', function () {
    $pair = DeviceKeyPair::generate();
    $fingerprint = DeviceKey::fromSpki($pair->spki)->fingerprint();

    expect($fingerprint)->toMatch('/^[A-Z2-7]{16}$/')
        ->and(DeviceKey::fromSpki($pair->spki)->fingerprint())->toBe($fingerprint)
        ->and(DeviceKey::fromSpki(DeviceKeyPair::generate()->spki)->fingerprint())->not->toBe($fingerprint);
});

it('converts raw r‖s to DER with minimal, positive integers', function () {
    $raw = "\x00\x80".str_repeat("\x01", 30)."\x7f".str_repeat("\x02", 31);
    $der = DeviceKey::rawToDer($raw);

    // r: leading zero stripped, then 0x00 added back because 0x80 has the high bit set.
    expect(bin2hex(substr($der, 0, 4)))->toBe('3044'.'0220')
        ->and(bin2hex(substr($der, 4, 2)))->toBe('0080');
});
