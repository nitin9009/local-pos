<?php

declare(strict_types=1);

namespace App\Shifts;

use App\Models\ShiftCashMove;

/**
 * Why cash went into or out of a shift's drawer (ADR 0042): stored keys,
 * never renamed. S5-1 has the safe's moves only, which stay in the one
 * Cash account and post nothing; S5-2 adds those that post (the owner's
 * drawings and capital, petty expenses).
 */
final class ShiftCashReasons
{
    /** Cash taken out of the drawer into the safe. */
    public const SAFE_DROP = 'safe_drop';

    /** Change brought into the drawer from the safe. */
    public const SAFE_CHANGE = 'safe_change';

    /** The opposite of a mistaken move, naming it. */
    public const CORRECTION = 'correction';

    /** The reasons a cashier chooses, and the way each moves the cash. */
    public const CHOSEN = [
        self::SAFE_DROP => ShiftCashMove::OUT,
        self::SAFE_CHANGE => ShiftCashMove::IN,
    ];

    public static function label(string $reason): string
    {
        return match ($reason) {
            self::SAFE_DROP => (string) __('Cash to the safe'),
            self::SAFE_CHANGE => (string) __('Change from the safe'),
            self::CORRECTION => (string) __('Correction'),
            default => $reason,
        };
    }
}
