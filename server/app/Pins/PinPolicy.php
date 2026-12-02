<?php

declare(strict_types=1);

namespace App\Pins;

use InvalidArgumentException;

/**
 * What a cashier PIN may be (ADR 0023 §2). Every refusal is translated and
 * names the rule. The "last 3 PINs" rule needs the hashes, so CashierPins
 * applies it; everything else is here.
 */
final class PinPolicy
{
    public const MIN_LENGTH = 6;

    public const MAX_LENGTH = 8;

    /** Common PINs that no other rule catches. */
    private const COMMON = [
        '112233', '113355', '102030', '147258', '159753', '159357', '147369', '258456', '369258',
        '123321', '654456', '135790', '246810', '112211', '121314', '131313', '112112', '100200',
        '696969', '420420', '786786', '110011', '101010', '202020', '111222', '123654', '789456',
        '12341234', '11223344', '12344321', '13579135', '24682468', '10203040',
    ];

    /**
     * The reason $pin can't be used, or null when it can.
     *
     * @param  list<string>  $reservedCodes  branch and counter codes where the cashier is assigned
     */
    public static function refusal(string $pin, array $reservedCodes = []): ?string
    {
        if (preg_match('/^\d{'.self::MIN_LENGTH.','.self::MAX_LENGTH.'}$/', $pin) !== 1) {
            return (string) __('A PIN is 6 to 8 digits.');
        }

        if (count(array_unique(str_split($pin))) === 1) {
            return (string) __('A PIN can’t be one digit repeated.');
        }

        if (self::isRun($pin)) {
            return (string) __('A PIN can’t be a run of digits, like 123456 or 987654.');
        }

        if (self::isRepeatedPattern($pin)) {
            return (string) __('A PIN can’t repeat a short pattern, like 121212 or 123123.');
        }

        if (in_array($pin, self::COMMON, true)) {
            return (string) __('This PIN is too common. Choose another.');
        }

        if (self::isDate($pin)) {
            return (string) __('A PIN can’t be a date, such as a birthday.');
        }

        if (in_array($pin, $reservedCodes, true)) {
            return (string) __('A PIN can’t be the code of your branch or counter.');
        }

        return null;
    }

    /**
     * @param  list<string>  $reservedCodes
     *
     * @throws InvalidArgumentException with the translated reason
     */
    public static function assertAcceptable(string $pin, array $reservedCodes = []): void
    {
        $refusal = self::refusal($pin, $reservedCodes);

        if ($refusal !== null) {
            throw new InvalidArgumentException($refusal);
        }
    }

    /**
     * A random PIN that passes every rule: for temporary PINs.
     *
     * @param  list<string>  $reservedCodes
     */
    public static function generate(array $reservedCodes = []): string
    {
        do {
            $pin = str_pad((string) random_int(0, 999_999), self::MIN_LENGTH, '0', STR_PAD_LEFT);
        } while (self::refusal($pin, $reservedCodes) !== null);

        return $pin;
    }

    /** 123456, 987654, 01234567: each digit one more, or one less, than the last. */
    private static function isRun(string $pin): bool
    {
        foreach ([1, -1] as $step) {
            $run = true;
            for ($i = 1, $length = strlen($pin); $i < $length; $i++) {
                if ((int) $pin[$i] - (int) $pin[$i - 1] !== $step) {
                    $run = false;
                    break;
                }
            }

            if ($run) {
                return true;
            }
        }

        return false;
    }

    /** 121212, 123123, 12341234: a shorter block repeated to fill the PIN. */
    private static function isRepeatedPattern(string $pin): bool
    {
        $length = strlen($pin);

        for ($block = 1; $block <= intdiv($length, 2); $block++) {
            if ($length % $block === 0 && str_repeat(substr($pin, 0, $block), intdiv($length, $block)) === $pin) {
                return true;
            }
        }

        return false;
    }

    /**
     * DDMMYY or MMDDYY for 6 digits; DDMMYYYY, MMDDYYYY or YYYYMMDD (years
     * 1900 to 2099) for 8. Checked against a leap year, so 29 February counts.
     */
    private static function isDate(string $pin): bool
    {
        $valid = fn (string $month, string $day): bool => checkdate((int) $month, (int) $day, 2000);
        $year = fn (string $digits): bool => (int) $digits >= 1900 && (int) $digits <= 2099;

        if (strlen($pin) === 6) {
            return $valid(substr($pin, 2, 2), substr($pin, 0, 2))
                || $valid(substr($pin, 0, 2), substr($pin, 2, 2));
        }

        if (strlen($pin) === 8) {
            return ($valid(substr($pin, 2, 2), substr($pin, 0, 2)) && $year(substr($pin, 4, 4)))
                || ($valid(substr($pin, 0, 2), substr($pin, 2, 2)) && $year(substr($pin, 4, 4)))
                || ($year(substr($pin, 0, 4)) && $valid(substr($pin, 4, 2), substr($pin, 6, 2)));
        }

        return false;
    }
}
