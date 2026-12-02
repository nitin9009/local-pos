<?php

declare(strict_types=1);

namespace App\Pins;

use Illuminate\Hashing\HashManager;
use Illuminate\Support\Facades\Log;
use RuntimeException;

/**
 * Hashes cashier PINs (ADR 0023 §2):
 *
 *     pin_hash = bcrypt( hex( HMAC-SHA256(pepper_v, membership_id ":" PIN) ) )
 *
 * bcrypt gets the 64-character hex form, never the raw HMAC: bcrypt stops
 * at a NUL byte and ignores input past 72 bytes, and a raw HMAC can hold a
 * NUL anywhere. The pepper lives only in .env, so the database alone can't
 * be used to try the 10^6 PINs; binding to the membership makes equal PINs
 * of two cashiers hash differently.
 */
final readonly class PinHasher
{
    /** A bcrypt hash of nothing anyone can type: checked when there is no real hash, so timing stays the same. */
    private const DUMMY_INPUT = 'local-pos/no-pin';

    public function __construct(
        private PinPeppers $peppers,
        private HashManager $hash,
    ) {}

    /**
     * What bcrypt receives: always 64 lower-case hex characters.
     */
    public static function input(string $pepper, string $membershipId, string $pin): string
    {
        return hash_hmac('sha256', $membershipId.':'.$pin, $pepper);
    }

    /**
     * @return array{hash: string, version: int}
     *
     * @throws RuntimeException when the current pepper is missing
     */
    public function make(string $membershipId, string $pin): array
    {
        $version = $this->peppers->current();
        $pepper = $this->peppers->pepper($version)
            ?? throw new RuntimeException("PIN pepper version {$version} is missing or shorter than 32 bytes.");

        return [
            'hash' => $this->hash->driver('bcrypt')->make(self::input($pepper, $membershipId, $pin)),
            'version' => $version,
        ];
    }

    /**
     * Whether $pin matches $hash made with pepper $version. A missing
     * version fails closed and is logged: the cashier needs a reset.
     */
    public function check(string $membershipId, string $pin, string $hash, int $version): bool
    {
        $pepper = $this->peppers->pepper($version);

        if ($pepper === null) {
            Log::error('A PIN was checked against a pepper version that is missing', ['pepper_version' => $version]);
            $this->spendTime();

            return false;
        }

        return $this->hash->driver('bcrypt')->check(self::input($pepper, $membershipId, $pin), $hash);
    }

    public function needsRehash(int $version): bool
    {
        return $version !== $this->peppers->current();
    }

    /**
     * One bcrypt check against a throwaway hash, so a refusal for an unknown
     * cashier or one with no PIN takes as long as a wrong PIN.
     */
    public function spendTime(): void
    {
        static $dummy = null;
        $bcrypt = $this->hash->driver('bcrypt');
        $dummy ??= $bcrypt->make(self::DUMMY_INPUT);

        $bcrypt->check(str_repeat('0', 64), $dummy);
    }
}
