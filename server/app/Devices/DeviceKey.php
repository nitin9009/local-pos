<?php

declare(strict_types=1);

namespace App\Devices;

use InvalidArgumentException;

/**
 * A device's ECDSA P-256 public key (ADR 0022).
 *
 * The host has no sodium extension, so Ed25519 isn't available; P-256 is
 * what TPM 2.0, Windows CNG and WebCrypto can all keep non-exportable.
 * Verification uses the openssl extension.
 *
 * Keys arrive as SubjectPublicKeyInfo (DER, base64), as WebCrypto's
 * exportKey('spki') gives them. Signatures arrive as WebCrypto gives them:
 * raw r‖s, 64 bytes, base64url. openssl_verify() wants DER, so they are
 * converted here.
 */
final readonly class DeviceKey
{
    private const BASE32 = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';

    private function __construct(public string $der) {}

    /**
     * Parses and checks a key: it must be an EC key on P-256, in the one
     * canonical (uncompressed) encoding, so one key has one fingerprint.
     *
     * @throws InvalidArgumentException
     */
    public static function fromSpki(string $base64): self
    {
        $der = base64_decode($base64, true);

        if ($der === false || $der === '' || strlen($der) > 512) {
            throw new InvalidArgumentException('The public key is not valid base64.');
        }

        $key = openssl_pkey_get_public(self::pem($der));
        $details = $key === false ? false : openssl_pkey_get_details($key);

        if ($details === false
            || $details['type'] !== OPENSSL_KEYTYPE_EC
            || ($details['ec']['curve_name'] ?? null) !== 'prime256v1') {
            throw new InvalidArgumentException('The public key must be ECDSA P-256.');
        }

        if (self::derFromPem((string) $details['key']) !== $der) {
            throw new InvalidArgumentException('The public key must be an uncompressed SubjectPublicKeyInfo.');
        }

        return new self($der);
    }

    public function base64(): string
    {
        return base64_encode($this->der);
    }

    /**
     * The first 80 bits of SHA-256(SPKI) in base32: 16 characters.
     */
    public function fingerprint(): string
    {
        $bits = '';
        foreach (str_split(substr(hash('sha256', $this->der, true), 0, 10)) as $byte) {
            $bits .= str_pad(decbin(ord($byte)), 8, '0', STR_PAD_LEFT);
        }

        $out = '';
        foreach (str_split($bits, 5) as $chunk) {
            $out .= self::BASE32[(int) bindec($chunk)];
        }

        return $out;
    }

    /**
     * Whether $signature (raw r‖s, base64url) signs $message under this key.
     * Malformed input is simply false.
     */
    public function verifies(string $message, string $signature): bool
    {
        $raw = self::base64UrlDecode($signature);

        if ($raw === null || strlen($raw) !== 64) {
            return false;
        }

        $key = openssl_pkey_get_public(self::pem($this->der));

        if ($key === false) {
            return false;
        }

        return openssl_verify($message, self::rawToDer($raw), $key, OPENSSL_ALGO_SHA256) === 1;
    }

    /**
     * Raw r‖s (32 + 32 bytes) to a DER SEQUENCE of two INTEGERs.
     */
    public static function rawToDer(string $raw): string
    {
        $integer = function (string $bytes): string {
            $bytes = ltrim($bytes, "\x00");
            if ($bytes === '' || (ord($bytes[0]) & 0x80) !== 0) {
                $bytes = "\x00".$bytes;
            }

            return "\x02".chr(strlen($bytes)).$bytes;
        };

        $body = $integer(substr($raw, 0, 32)).$integer(substr($raw, 32, 32));

        return "\x30".chr(strlen($body)).$body;
    }

    public static function base64UrlDecode(string $value): ?string
    {
        if ($value === '' || preg_match('/^[A-Za-z0-9_-]+={0,2}$/', $value) !== 1) {
            return null;
        }

        $decoded = base64_decode(strtr(rtrim($value, '='), '-_', '+/'), true);

        return $decoded === false ? null : $decoded;
    }

    public static function base64UrlEncode(string $bytes): string
    {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }

    private static function pem(string $der): string
    {
        return "-----BEGIN PUBLIC KEY-----\n".chunk_split(base64_encode($der), 64, "\n")."-----END PUBLIC KEY-----\n";
    }

    private static function derFromPem(string $pem): string
    {
        $body = preg_replace('/-----[A-Z ]+-----|\s+/', '', $pem) ?? '';

        return (string) base64_decode($body, true);
    }
}
