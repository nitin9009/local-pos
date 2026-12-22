<?php

declare(strict_types=1);

namespace App\Sync\Push;

use JsonException;

/**
 * One JSON text for one value (ADR 0039): object keys sorted, slashes and
 * Unicode unescaped. A counter that resends an entry with its keys in
 * another order sends the same entry, so it compares as the same.
 */
final class CanonicalJson
{
    /**
     * @throws JsonException
     */
    public static function encode(mixed $value): string
    {
        return json_encode(self::sorted($value), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR);
    }

    private static function sorted(mixed $value): mixed
    {
        if (! is_array($value)) {
            return $value;
        }

        if (array_is_list($value)) {
            return array_map(self::sorted(...), $value);
        }

        ksort($value, SORT_STRING);

        return (object) array_map(self::sorted(...), $value);
    }
}
