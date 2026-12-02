<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Devices\DeviceKey;
use OpenSSLAsymmetricKey;
use RuntimeException;

/**
 * A device's key pair in tests, behaving like WebCrypto (ADR 0022): the
 * public key as SubjectPublicKeyInfo (base64) and signatures as raw r‖s
 * (base64url).
 */
final readonly class DeviceKeyPair
{
    private function __construct(private OpenSSLAsymmetricKey $private, public string $spki) {}

    public static function generate(string $curve = 'prime256v1'): self
    {
        $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => $curve])
            ?: throw new RuntimeException('Could not generate a test key: '.openssl_error_string());

        $details = openssl_pkey_get_details($key) ?: throw new RuntimeException('No key details.');
        $der = base64_decode((string) preg_replace('/-----[A-Z ]+-----|\s+/', '', (string) $details['key']), true);

        return new self($key, base64_encode((string) $der));
    }

    public function fingerprint(): string
    {
        return DeviceKey::fromSpki($this->spki)->fingerprint();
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
