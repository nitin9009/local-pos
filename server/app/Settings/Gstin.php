<?php

declare(strict_types=1);

namespace App\Settings;

use InvalidArgumentException;

/**
 * GSTIN checks (ADR 0025 §5): the format and state the database already
 * enforces on companies, plus the 15th character's mod-36 check digit.
 */
final class Gstin
{
    private const CHARACTERS = '0123456789ABCDEFGHIJKLMNOPQRSTUVWXYZ';

    private const FORMAT = '/^[0-9]{2}[A-Z]{5}[0-9]{4}[A-Z][1-9A-Z]Z[0-9A-Z]$/';

    /**
     * The reason $gstin can't be used for a company in $stateCode, or null.
     */
    public static function refusal(string $gstin, string $stateCode): ?string
    {
        if (preg_match(self::FORMAT, $gstin) !== 1) {
            return (string) __('A GSTIN is 15 characters: the state code, the PAN, the entity number, Z and a check character.');
        }

        if (substr($gstin, 0, 2) !== $stateCode) {
            return (string) __('The GSTIN begins with :code, which is not the company’s state.', ['code' => substr($gstin, 0, 2)]);
        }

        if ($gstin[14] !== self::checkCharacter(substr($gstin, 0, 14))) {
            return (string) __('This GSTIN’s last character doesn’t match the rest. Check it for a typing mistake.');
        }

        return null;
    }

    /**
     * The reason $gstin is malformed, or null: the format and the check
     * character, for a party's GSTIN in any state (ADR 0029 §3).
     */
    public static function formatRefusal(string $gstin): ?string
    {
        if (preg_match(self::FORMAT, $gstin) !== 1) {
            return (string) __('A GSTIN is 15 characters: the state code, the PAN, the entity number, Z and a check character.');
        }

        if ($gstin[14] !== self::checkCharacter(substr($gstin, 0, 14))) {
            return (string) __('This GSTIN’s last character doesn’t match the rest. Check it for a typing mistake.');
        }

        return null;
    }

    public static function isValid(string $gstin, string $stateCode): bool
    {
        return self::refusal($gstin, $stateCode) === null;
    }

    /**
     * @throws InvalidArgumentException with the translated reason
     */
    public static function assertValid(string $gstin, string $stateCode): void
    {
        $refusal = self::refusal($gstin, $stateCode);

        if ($refusal !== null) {
            throw new InvalidArgumentException($refusal);
        }
    }

    /**
     * The GSTN check character for the first 14 characters: each value
     * (0–35) times 1 or 2 alternately, its base-36 digits summed, and the
     * complement of that sum modulo 36.
     */
    public static function checkCharacter(string $first14): string
    {
        $sum = 0;

        foreach (str_split($first14) as $position => $character) {
            $product = strpos(self::CHARACTERS, $character) * ($position % 2 === 0 ? 1 : 2);
            $sum += intdiv($product, 36) + $product % 36;
        }

        return self::CHARACTERS[(36 - $sum % 36) % 36];
    }
}
