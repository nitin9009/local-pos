<?php

declare(strict_types=1);

namespace App\Audit;

use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * Who did something, as recorded in the audit log (ADR 0015).
 */
final readonly class Actor
{
    public const TYPES = ['user', 'device', 'system', 'support'];

    private function __construct(
        public string $type,
        public ?string $id = null,
        public ?string $deviceId = null,
    ) {
        if (! in_array($type, self::TYPES, true)) {
            throw new InvalidArgumentException("Unknown actor type [{$type}].");
        }

        foreach ([$id, $deviceId] as $uuid) {
            if ($uuid !== null && ! Str::isUuid($uuid)) {
                throw new InvalidArgumentException('Actor and device IDs must be UUIDs.');
            }
        }
    }

    /** Scheduled jobs, migrations and other work with no person behind it. */
    public static function system(): self
    {
        return new self('system');
    }

    public static function user(string $userId, ?string $deviceId = null): self
    {
        return new self('user', $userId, $deviceId);
    }

    /** A registered counter, PWA or connector acting under its own token. */
    public static function device(string $deviceId): self
    {
        return new self('device', null, $deviceId);
    }

    /** A Super Admin working inside a tenant through support access (ADR 0004). */
    public static function support(string $superAdminUserId): self
    {
        return new self('support', $superAdminUserId);
    }
}
