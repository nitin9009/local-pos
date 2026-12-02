<?php

declare(strict_types=1);

namespace App\Pins;

/**
 * The versioned PIN peppers (ADR 0023 §2), read from config/pins.php, which
 * reads PIN_PEPPER_V1..V9 from .env. A pepper counts only when it decodes
 * from base64 to at least 32 bytes.
 */
final readonly class PinPeppers
{
    public const MIN_BYTES = 32;

    private const CHECK_MESSAGE = 'local-pos/pin-pepper-check';

    /** The version new hashes use. */
    public function current(): int
    {
        return (int) config('pins.pepper_version', 1);
    }

    /** The pepper bytes for $version, or null when missing or too short. */
    public function pepper(int $version): ?string
    {
        $encoded = config("pins.peppers.{$version}");

        if (! is_string($encoded) || $encoded === '') {
            return null;
        }

        $bytes = base64_decode($encoded, true);

        return is_string($bytes) && strlen($bytes) >= self::MIN_BYTES ? $bytes : null;
    }

    public function hasCurrent(): bool
    {
        return $this->pepper($this->current()) !== null;
    }

    /**
     * Versions present in .env, whether or not they are valid.
     *
     * @return list<int>
     */
    public function configuredVersions(): array
    {
        /** @var array<int, mixed> $peppers */
        $peppers = (array) config('pins.peppers', []);

        return array_map('intval', array_keys($peppers));
    }

    /**
     * What pin_peppers records for a pepper: an HMAC that reveals nothing
     * about it, but changes if the pepper does.
     */
    public static function checkValue(string $pepper): string
    {
        return hash_hmac('sha256', self::CHECK_MESSAGE, $pepper);
    }
}
