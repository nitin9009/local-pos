<?php

declare(strict_types=1);

use App\Devices\EscrowKeys;

/*
 * The escrow public keys (ADR 0047 §7, runbook counter-key-escrow.md): the
 * real config must list only RSA-4096 public keys that match their
 * fingerprints, with the current key among them, and no private key in
 * any file. The fixtures are throwaway public keys whose private halves
 * were never kept.
 */

const EK_V1 = '5d24fff750121055485dd9bc03776e7ffe8cf60c990b5f287f7968b2c04a210a';
const EK_V2 = 'b9d136b7b7cc3f3f05e6b85eb72e8132fa7d067c20f2ee05a2488cf8cf4cd4ef';
const EK_V9 = '5f546000d34e883d4599cf3fc136c03a370d46ffe91e9c06fd133c1623c5083f';

/**
 * @param  array<string, string>  $keys
 */
function ekUse(?string $current, array $keys, ?string $directory = null): EscrowKeys
{
    config([
        'escrow.directory' => $directory ?? base_path('tests/Fixtures/escrow'),
        'escrow.current' => $current,
        'escrow.keys' => $keys,
    ]);

    return app(EscrowKeys::class);
}

it('finds nothing wrong with the configured keys', function () {
    expect(app(EscrowKeys::class)->problems())->toBe([]);

    // Every key file in resources/escrow is listed, so none is forgotten there.
    $files = array_map(fn (string $path): string => basename($path), glob(resource_path('escrow/*.pem')) ?: []);
    $listed = array_map(fn (string $id): string => "escrow-{$id}.pub.pem", array_keys(app(EscrowKeys::class)->all()));
    sort($files);
    sort($listed);

    expect($files)->toBe($listed);
});

it('keeps no private key in the escrow folders, fixtures included', function () {
    foreach ([...(glob(resource_path('escrow/*')) ?: []), ...(glob(base_path('tests/Fixtures/escrow/*')) ?: [])] as $path) {
        expect((string) file_get_contents($path))->not->toContain('PRIVATE KEY', basename($path));
    }
});

it('accepts RSA-4096 public keys that match their fingerprints', function () {
    expect(ekUse('v2', ['v1' => EK_V1, 'v2' => strtoupper(EK_V2)])->problems())->toBe([]);
});

it('computes the fingerprint the runbook\'s openssl commands print', function () {
    expect(EscrowKeys::fingerprint((string) file_get_contents(base_path('tests/Fixtures/escrow/escrow-v1.pub.pem'))))->toBe(EK_V1)
        ->and(EscrowKeys::fingerprint('not a key'))->toBeNull();
});

it('names a current key that is not listed, a wrong fingerprint, a short key, a missing file and a bad ID', function () {
    $problems = ekUse('v3', [
        'v1' => EK_V2,
        'v9' => EK_V9,
        'v4' => EK_V1,
        'version1' => EK_V1,
    ])->problems();

    expect($problems)->toBe([
        'The current escrow key v3 isn\'t listed in escrow.keys.',
        'The fingerprint of escrow-v1.pub.pem doesn\'t match escrow.keys.',
        'escrow-v9.pub.pem isn\'t an RSA-4096 public key.',
        'escrow-v4.pub.pem isn\'t an RSA-4096 public key.',
        'The escrow key ID version1 isn\'t v1, v2, …',
    ]);
});

it('refuses a file that holds a private key', function () {
    $directory = sys_get_temp_dir().'/escrow-test-'.bin2hex(random_bytes(6));
    mkdir($directory);
    // Not a real key: only the marker matters.
    file_put_contents("{$directory}/escrow-v1.pub.pem", "-----BEGIN PRIVATE KEY-----\nAAAA\n-----END PRIVATE KEY-----\n");

    try {
        expect(ekUse('v1', ['v1' => EK_V1], $directory)->problems())
            ->toBe(['escrow-v1.pub.pem holds a private key. Remove it now; only the public key belongs here.']);
    } finally {
        unlink("{$directory}/escrow-v1.pub.pem");
        rmdir($directory);
    }
});

it('has no current key until one is configured', function () {
    expect(ekUse(null, [])->current())->toBeNull()
        ->and(ekUse('', [])->current())->toBeNull()
        ->and(ekUse('v1', ['v1' => EK_V1])->current())->toBe('v1');
});

it('binds the label to the device ID in lowercase', function () {
    expect(EscrowKeys::label('0194F3A2-0000-7000-8000-000000000001'))
        ->toBe('com.adaptiveenterprisesolutions.localpos.counter.db-key.v1:0194f3a2-0000-7000-8000-000000000001');
});
