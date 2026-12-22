<?php

declare(strict_types=1);

namespace App\Sync;

use Illuminate\Contracts\Config\Repository;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Encryption\Encrypter;
use JsonException;
use LogicException;

/**
 * Seals and opens sync cursors (ADR 0038 §5): AES-256-GCM under a key
 * derived from APP_KEY for this one purpose (HKDF-SHA256, label
 * "sync-cursor"), so a cursor can't be read, forged or used as anything
 * else. URL-safe base64. A cursor that won't open, or is malformed, opens
 * as null: the counter is told to resync from zero.
 */
final class SyncCursors
{
    public const VERSION = 1;

    private const LABEL = 'sync-cursor';

    public function __construct(private readonly Repository $config) {}

    public function seal(SyncPosition $position): string
    {
        $sealed = $this->encrypter()->encryptString(json_encode($position->toArray(), JSON_THROW_ON_ERROR));

        return rtrim(strtr($sealed, '+/', '-_'), '=');
    }

    public function open(string $cursor): ?SyncPosition
    {
        if (preg_match('/^[A-Za-z0-9_-]+$/', $cursor) !== 1) {
            return null;
        }

        try {
            $data = json_decode($this->encrypter()->decryptString(strtr($cursor, '-_', '+/')), true, 4, JSON_THROW_ON_ERROR);
        } catch (DecryptException|JsonException) {
            return null;
        }

        return is_array($data) ? SyncPosition::fromArray($data) : null;
    }

    private function encrypter(): Encrypter
    {
        $key = (string) $this->config->get('app.key');

        if (str_starts_with($key, 'base64:')) {
            $key = (string) base64_decode(substr($key, 7), true);
        }

        if ($key === '') {
            throw new LogicException('APP_KEY is not set.');
        }

        return new Encrypter(hash_hkdf('sha256', $key, 32, self::LABEL), 'aes-256-gcm');
    }
}
