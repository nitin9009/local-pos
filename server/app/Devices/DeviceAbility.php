<?php

declare(strict_types=1);

namespace App\Devices;

use App\Models\Device;

/**
 * What a device token may do (ADR 0022). Routes name one with the `device`
 * middleware: `device:device`. Later phases add pin-login (ADR 0023) and
 * sync, with the routes that need them.
 */
final class DeviceAbility
{
    /** Read its own registration; also the heartbeat. */
    public const DEVICE = 'device';

    public const ALL = [self::DEVICE];

    /**
     * @return list<string>
     */
    public static function forKind(string $kind): array
    {
        return match ($kind) {
            Device::KIND_COUNTER => [self::DEVICE],
            default => [],
        };
    }
}
