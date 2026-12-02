<?php

declare(strict_types=1);

namespace App\Devices;

use App\Models\Device;

/**
 * What a device token may do (ADR 0022). Routes name one with the `device`
 * middleware: `device:device`. The counter phase adds sync, with the
 * routes that need it.
 */
final class DeviceAbility
{
    /** Read its own registration; also the heartbeat. */
    public const DEVICE = 'device';

    /** List cashiers and sign them in by PIN (ADR 0023). */
    public const PIN_LOGIN = 'pin-login';

    public const ALL = [self::DEVICE, self::PIN_LOGIN];

    /**
     * @return list<string>
     */
    public static function forKind(string $kind): array
    {
        return match ($kind) {
            Device::KIND_COUNTER => [self::DEVICE, self::PIN_LOGIN],
            default => [],
        };
    }
}
