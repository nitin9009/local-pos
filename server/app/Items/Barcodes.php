<?php

declare(strict_types=1);

namespace App\Items;

use InvalidArgumentException;

/**
 * Barcodes as stored and looked up (ADR 0028 §6). A numeric code of 8, 12
 * or 13 digits is EAN-8, UPC-A or EAN-13, and its check digit must be
 * right. UPC-A is kept in its 13-digit EAN form, so both spellings of the
 * same code find the same variant. Anything else, 1 to 32 printable
 * characters, is stored as given.
 *
 * EAN-13 codes starting with 2 (weighing scales, restricted circulation)
 * are ordinary codes for now, matched exactly.
 */
final class Barcodes
{
    public const MAX = 32;

    /**
     * The stored form and its symbology.
     *
     * @return array{barcode: string, symbology: 'ean8'|'ean13'|'upca'|'other'}
     *
     * @throws InvalidArgumentException with a translated reason
     */
    public static function normalise(string $input): array
    {
        $code = trim($input);

        if (preg_match('/^[!-~]{1,32}$/', $code) !== 1) {
            throw new InvalidArgumentException((string) __('A barcode is 1 to 32 letters, digits or symbols, with no spaces.'));
        }

        if (! ctype_digit($code)) {
            return ['barcode' => $code, 'symbology' => 'other'];
        }

        $symbology = match (strlen($code)) {
            8 => 'ean8',
            12 => 'upca',
            13 => 'ean13',
            default => null,
        };

        if ($symbology === null) {
            return ['barcode' => $code, 'symbology' => 'other'];
        }

        if (! self::checkDigitIsRight($code)) {
            throw new InvalidArgumentException((string) __('The last digit of this :kind barcode doesn’t match the others. Check the number, or scan it again.', [
                'kind' => match ($symbology) {
                    'ean8' => 'EAN-8',
                    'upca' => 'UPC-A',
                    default => 'EAN-13',
                },
            ]));
        }

        return ['barcode' => $symbology === 'upca' ? '0'.$code : $code, 'symbology' => $symbology];
    }

    /**
     * What to look up for a scanned or typed code: = on the stored form.
     */
    public static function lookupForm(string $scanned): string
    {
        $code = trim($scanned);

        return strlen($code) === 12 && ctype_digit($code) ? '0'.$code : $code;
    }

    /**
     * The GS1 check digit: weights 3 and 1 alternating from the right,
     * starting with 3 next to the check digit.
     */
    public static function checkDigitIsRight(string $digits): bool
    {
        $payload = substr($digits, 0, -1);
        $sum = 0;

        foreach (str_split(strrev($payload)) as $position => $digit) {
            $sum += (int) $digit * ($position % 2 === 0 ? 3 : 1);
        }

        return (10 - $sum % 10) % 10 === (int) substr($digits, -1);
    }
}
