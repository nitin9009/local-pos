<?php

declare(strict_types=1);

namespace App\Devices;

use RuntimeException;

/**
 * A device API request that is refused (ADR 0022).
 *
 * Before the device has proved it holds its key, every refusal is the same
 * `invalid` (422), so a probe can't tell a wrong code from an unknown
 * device or a bad signature. Only a device that has proved its key learns
 * its status (403).
 */
final class DeviceRefused extends RuntimeException
{
    public const INVALID = 'invalid';

    public const PENDING = 'pending';

    public const REJECTED = 'rejected';

    public const REVOKED = 'revoked';

    public const TENANT_INACTIVE = 'tenant_inactive';

    private function __construct(public readonly string $reason, string $message, public readonly int $httpStatus)
    {
        parent::__construct($message);
    }

    public static function enrolment(): self
    {
        return new self(self::INVALID, (string) __('The sign-up code is wrong, used or expired. Ask for a new one.'), 422);
    }

    public static function verification(): self
    {
        return new self(self::INVALID, (string) __('The device could not be verified. Ask for a new challenge and sign it again.'), 422);
    }

    /**
     * A pushed batch whose signature isn't proven (ADR 0039): the same
     * answer whether the device is unknown, not revoked, revoked too long
     * ago, or the signature is wrong.
     */
    public static function batch(): self
    {
        return new self(self::INVALID, (string) __('The batch could not be verified. Sign it with the device’s key and send it again.'), 422);
    }

    public static function status(string $reason): self
    {
        return new self($reason, match ($reason) {
            self::PENDING => (string) __('This device is waiting for approval.'),
            self::REJECTED => (string) __('This device was rejected. Sign it up again with a new code.'),
            self::REVOKED => (string) __('This device was revoked. Sign it up again with a new code.'),
            default => (string) __('This business is not active.'),
        }, 403);
    }
}
