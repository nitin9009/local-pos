<?php

declare(strict_types=1);

namespace App\Sync\TestDevice;

use App\Devices\DeviceKey;
use OpenSSLAsymmetricKey;
use RuntimeException;

/**
 * The staging test device's key (ADR 0044): ECDSA P-256, as a counter
 * app's WebCrypto key. The public key goes to the server as
 * SubjectPublicKeyInfo (base64); signatures are raw r‖s (base64url). The
 * private key lives only in the test device's folder, never in a log.
 */
final readonly class TestDeviceKey
{
    private function __construct(private OpenSSLAsymmetricKey $private) {}

    public static function generate(): self
    {
        $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1'])
            ?: throw new RuntimeException('Could not generate a P-256 key.');

        return new self($key);
    }

    public static function fromPem(string $pem): self
    {
        $key = openssl_pkey_get_private($pem) ?: throw new RuntimeException('The test device’s key can’t be read.');

        return new self($key);
    }

    public function pem(): string
    {
        openssl_pkey_export($this->private, $pem) ?: throw new RuntimeException('Could not export the key.');

        return (string) $pem;
    }

    public function spki(): string
    {
        $details = openssl_pkey_get_details($this->private) ?: throw new RuntimeException('No key details.');
        $der = base64_decode((string) preg_replace('/-----[A-Z ]+-----|\s+/', '', (string) $details['key']), true);

        return base64_encode((string) $der);
    }

    /** Raw r‖s, base64url, as WebCrypto's sign() gives it. */
    public function sign(string $message): string
    {
        openssl_sign($message, $der, $this->private, OPENSSL_ALGO_SHA256)
            ?: throw new RuntimeException('Could not sign.');

        return DeviceKey::base64UrlEncode(self::derToRaw((string) $der));
    }

    private static function derToRaw(string $der): string
    {
        $offset = 2;
        $rLength = ord($der[$offset + 1]);
        $r = substr($der, $offset + 2, $rLength);
        $offset += 2 + $rLength;
        $sLength = ord($der[$offset + 1]);
        $s = substr($der, $offset + 2, $sLength);

        return str_pad(ltrim($r, "\x00"), 32, "\x00", STR_PAD_LEFT).str_pad(ltrim($s, "\x00"), 32, "\x00", STR_PAD_LEFT);
    }
}
