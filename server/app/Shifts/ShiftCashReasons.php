<?php

declare(strict_types=1);

namespace App\Shifts;

use App\Models\ShiftCashMove;

/**
 * Why cash went into or out of a shift's drawer (ADR 0042): stored keys,
 * never renamed. The safe's moves stay in the one Cash account and post
 * nothing (S5-1); the owner's drawings and capital and petty expenses post
 * (S5-2), each needing its own right at the counter.
 */
final class ShiftCashReasons
{
    /** Cash taken out of the drawer into the safe. */
    public const SAFE_DROP = 'safe_drop';

    /** Change brought into the drawer from the safe. */
    public const SAFE_CHANGE = 'safe_change';

    /** The owner takes cash out: Dr Owner's drawings, Cr Cash. */
    public const OWNER_DRAWINGS = 'owner_drawings';

    /** The owner puts cash in: Dr Cash, Cr Owner's capital. */
    public const OWNER_CAPITAL = 'owner_capital';

    /** A small expense paid from the drawer: Dr the chosen expense, Cr Cash. */
    public const PETTY_EXPENSE = 'petty_expense';

    /** The opposite of a mistaken move, naming it. */
    public const CORRECTION = 'correction';

    /** The safe's moves, by the shift's holder, and the way each moves the cash. */
    public const CHOSEN = [
        self::SAFE_DROP => ShiftCashMove::OUT,
        self::SAFE_CHANGE => ShiftCashMove::IN,
    ];

    /** Moves that post, the way each moves the cash, and the right each needs at the counter. */
    public const POSTED = [
        self::OWNER_DRAWINGS => [ShiftCashMove::OUT, 'shifts.owner_cash'],
        self::OWNER_CAPITAL => [ShiftCashMove::IN, 'shifts.owner_cash'],
        self::PETTY_EXPENSE => [ShiftCashMove::OUT, 'shifts.pay_expenses'],
    ];

    /**
     * $reason as a reason that posts.
     *
     * @return 'owner_drawings'|'owner_capital'|'petty_expense'
     */
    public static function posted(string $reason): string
    {
        return match ($reason) {
            self::OWNER_DRAWINGS => self::OWNER_DRAWINGS,
            self::OWNER_CAPITAL => self::OWNER_CAPITAL,
            self::PETTY_EXPENSE => self::PETTY_EXPENSE,
            default => throw new \LogicException("{$reason} doesn't post."),
        };
    }

    public static function label(string $reason): string
    {
        return match ($reason) {
            self::SAFE_DROP => (string) __('Cash to the safe'),
            self::SAFE_CHANGE => (string) __('Change from the safe'),
            self::OWNER_DRAWINGS => (string) __('Owner’s drawings'),
            self::OWNER_CAPITAL => (string) __('Owner’s cash in'),
            self::PETTY_EXPENSE => (string) __('Petty expense'),
            self::CORRECTION => (string) __('Correction'),
            default => $reason,
        };
    }
}
