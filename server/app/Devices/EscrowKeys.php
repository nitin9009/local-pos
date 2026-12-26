<?php

declare(strict_types=1);

namespace App\Devices;

use Illuminate\Contracts\Config\Repository;

/**
 * The escrow public keys (ADR 0047 §7), from config/escrow.php and
 * resources/escrow/. Only public keys are ever here: their private keys are
 * kept offline by Nitin (runbook counter-key-escrow.md).
 */
final class EscrowKeys
{
    /** The OAEP label a device's blob is wrapped with, before the device ID. */
    public const LABEL_PREFIX = 'com.adaptiveenterprisesolutions.localpos.counter.db-key.v1:';

    /** RSA-4096: every blob is 512 bytes. */
    public const BITS = 4096;

    public const BLOB_BYTES = 512;

    public function __construct(private readonly Repository $config) {}

    /** The key counters wrap to now, or null until the first key is in place. */
    public function current(): ?string
    {
        $current = $this->config->get('escrow.current');

        return is_string($current) && $current !== '' ? $current : null;
    }

    /**
     * @return array<string, string> id => fingerprint
     */
    public function all(): array
    {
        $keys = $this->config->get('escrow.keys', []);

        return is_array($keys) ? array_filter($keys, 'is_string') : [];
    }

    public static function label(string $deviceId): string
    {
        return self::LABEL_PREFIX.strtolower($deviceId);
    }

    /** Where a key's public PEM is: resources/escrow/escrow-<id>.pub.pem. */
    public function path(string $id): string
    {
        $directory = $this->config->get('escrow.directory');

        return (is_string($directory) && $directory !== '' ? $directory : resource_path('escrow')).'/escrow-'.$id.'.pub.pem';
    }

    /**
     * Lowercase hex SHA-256 of the DER SubjectPublicKeyInfo in a PEM file:
     * the fingerprint the runbook's openssl command prints.
     */
    public static function fingerprint(string $pem): ?string
    {
        if (preg_match('/-----BEGIN PUBLIC KEY-----(.+?)-----END PUBLIC KEY-----/s', $pem, $match) !== 1) {
            return null;
        }

        $der = base64_decode((string) preg_replace('/\s+/', '', $match[1]), true);

        return $der === false || $der === '' ? null : hash('sha256', $der);
    }

    /**
     * What is wrong with the configured keys, if anything: each must be an
     * RSA-4096 public key in its file, matching its fingerprint, and the
     * current key must be one of them.
     *
     * @return list<string>
     */
    public function problems(): array
    {
        $problems = [];
        $keys = $this->all();
        $current = $this->current();

        if ($current !== null && ! isset($keys[$current])) {
            $problems[] = "The current escrow key {$current} isn't listed in escrow.keys.";
        }

        foreach ($keys as $id => $fingerprint) {
            if (preg_match('/^v[1-9][0-9]{0,8}$/', (string) $id) !== 1) {
                $problems[] = "The escrow key ID {$id} isn't v1, v2, …";

                continue;
            }

            $path = $this->path((string) $id);
            $pem = is_file($path) ? (string) file_get_contents($path) : '';

            if (str_contains($pem, 'PRIVATE KEY')) {
                $problems[] = "escrow-{$id}.pub.pem holds a private key. Remove it now; only the public key belongs here.";

                continue;
            }

            $key = $pem === '' ? false : openssl_pkey_get_public($pem);
            $details = $key === false ? false : openssl_pkey_get_details($key);

            if ($details === false || ($details['type'] ?? null) !== OPENSSL_KEYTYPE_RSA || ($details['bits'] ?? 0) !== self::BITS) {
                $problems[] = "escrow-{$id}.pub.pem isn't an RSA-4096 public key.";

                continue;
            }

            if (self::fingerprint($pem) !== strtolower($fingerprint)) {
                $problems[] = "The fingerprint of escrow-{$id}.pub.pem doesn't match escrow.keys.";
            }
        }

        return $problems;
    }
}
