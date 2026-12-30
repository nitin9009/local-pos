<?php

declare(strict_types=1);

namespace App\Counter;

use RuntimeException;

/**
 * A PIN sign-in or counter-session request that is refused (ADR 0023).
 *
 * Every refusal before the PIN matches is the same `failed` answer, so the
 * reply never says whether the cashier exists, is assigned here, has a PIN
 * or typed it wrong. Only a lock or a paused device is named: the cashier's
 * name was already on the list.
 */
final class CounterRefused extends RuntimeException
{
    public const FAILED = 'failed';

    public const LOCKED = 'locked';

    public const PAUSED = 'paused';

    public const TEMPORARY_EXPIRED = 'temporary_expired';

    public const SESSION = 'session';

    public const PIN_CHANGE_REQUIRED = 'pin_change_required';

    public const NOT_ALLOWED = 'not_allowed';

    private function __construct(public readonly string $reason, string $message, public readonly int $httpStatus, public readonly ?int $retryAfter = null)
    {
        parent::__construct($message);
    }

    public static function failed(): self
    {
        return new self(self::FAILED, (string) __('PIN sign-in failed. Check your name and PIN, and try again.'), 422);
    }

    public static function locked(int $seconds): self
    {
        return new self(self::LOCKED, (string) __('Too many wrong PINs. Try again in :minutes minutes, or ask an Admin to unlock it.', ['minutes' => max(1, (int) ceil($seconds / 60))]), 423, $seconds);
    }

    public static function paused(int $seconds): self
    {
        return new self(self::PAUSED, (string) __('Too many failed sign-ins on this counter. Try again in :minutes minutes.', ['minutes' => max(1, (int) ceil($seconds / 60))]), 429, $seconds);
    }

    public static function temporaryExpired(): self
    {
        return new self(self::TEMPORARY_EXPIRED, (string) __('Your temporary PIN has expired. Ask an Admin for a new one.'), 422);
    }

    public static function session(): self
    {
        return new self(self::SESSION, (string) __('Your counter session has ended. Sign in with your PIN again.'), 401);
    }

    public static function pinChangeRequired(): self
    {
        return new self(self::PIN_CHANGE_REQUIRED, (string) __('Change your temporary PIN first.'), 403);
    }

    /** The signed-in cashier's roles at this counter don't give them a permission, named by its description. */
    public static function notAllowed(string $description): self
    {
        return new self(self::NOT_ALLOWED, (string) __('You need the permission “:permission” at this counter.', ['permission' => $description]), 403);
    }
}
