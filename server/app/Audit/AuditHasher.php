<?php

declare(strict_types=1);

namespace App\Audit;

use BackedEnum;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use JsonSerializable;
use Stringable;
use UnitEnum;

/**
 * Canonical form and SHA-256 hash of an audit entry (ADR 0015).
 *
 * The hash must come out the same when an entry is read back from jsonb,
 * which reorders object keys and can't keep PHP float formatting. So values
 * are normalised before they are stored, and again before they are hashed:
 * object keys sorted, floats as strings, dates as UTC ISO 8601 with
 * microseconds, enums as their values.
 */
final class AuditHasher
{
    /** prev_hash of the first entry in every chain. */
    public const GENESIS = '0000000000000000000000000000000000000000000000000000000000000000';

    private const JSON_FLAGS = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR;

    /**
     * @param  array<string, mixed>  $entry  scope, seq, occurred_at, actor_type, actor_id, device_id,
     *                                       action, subject_type, subject_id, old_values, new_values,
     *                                       context, prev_hash
     */
    public static function hash(array $entry): string
    {
        $fields = [
            'scope' => $entry['scope'] ?? null,
            'seq' => (int) ($entry['seq'] ?? 0),
            'occurred_at' => self::timestamp($entry['occurred_at'] ?? null),
            'actor_type' => $entry['actor_type'] ?? null,
            'actor_id' => $entry['actor_id'] ?? null,
            'device_id' => $entry['device_id'] ?? null,
            'action' => $entry['action'] ?? null,
            'subject_type' => $entry['subject_type'] ?? null,
            'subject_id' => $entry['subject_id'] ?? null,
            'old_values' => self::normalize($entry['old_values'] ?? null),
            'new_values' => self::normalize($entry['new_values'] ?? null),
            'context' => self::normalize($entry['context'] ?? null),
            'prev_hash' => $entry['prev_hash'] ?? null,
        ];

        return hash('sha256', json_encode($fields, self::JSON_FLAGS));
    }

    /**
     * Stored form of old_values, new_values and context: normalised JSON, or
     * null for nothing.
     *
     * @param  array<array-key, mixed>|null  $values
     */
    public static function encode(?array $values): ?string
    {
        $normalized = self::normalize($values);

        return $normalized === null ? null : json_encode($normalized, self::JSON_FLAGS);
    }

    /**
     * Decodes a jsonb column read back from the database.
     *
     * @return array<array-key, mixed>|null
     */
    public static function decode(mixed $json): ?array
    {
        if ($json === null || $json === '') {
            return null;
        }

        $decoded = is_string($json) ? json_decode($json, true, 512, JSON_THROW_ON_ERROR) : $json;

        return is_array($decoded) ? $decoded : null;
    }

    /**
     * A timestamp as UTC ISO 8601 with microseconds, the form that is hashed.
     */
    public static function timestamp(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }

        $time = $value instanceof DateTimeInterface
            ? CarbonImmutable::instance($value)
            : CarbonImmutable::parse((string) $value);

        return $time->utc()->format('Y-m-d\TH:i:s.u\Z');
    }

    /**
     * @return array<array-key, mixed>|null
     */
    private static function normalize(mixed $values): ?array
    {
        if ($values === null) {
            return null;
        }

        $normalized = self::value($values);

        return is_array($normalized) ? $normalized : ['value' => $normalized];
    }

    private static function value(mixed $value): mixed
    {
        return match (true) {
            $value === null, is_bool($value), is_int($value), is_string($value) => $value,
            // jsonb can't keep PHP's float formatting; money is integer paise (TDR-4).
            is_float($value) => self::floatString($value),
            $value instanceof DateTimeInterface => self::timestamp($value),
            $value instanceof BackedEnum => $value->value,
            $value instanceof UnitEnum => $value->name,
            $value instanceof JsonSerializable => self::value($value->jsonSerialize()),
            $value instanceof Stringable => (string) $value,
            is_array($value) => self::array($value),
            default => get_debug_type($value),
        };
    }

    /**
     * @param  array<array-key, mixed>  $values
     * @return array<array-key, mixed>
     */
    private static function array(array $values): array
    {
        $out = [];
        foreach ($values as $key => $item) {
            $out[$key] = self::value($item);
        }

        if (! array_is_list($out)) {
            ksort($out, SORT_STRING);
        }

        return $out;
    }

    private static function floatString(float $value): string
    {
        $text = rtrim(rtrim(sprintf('%.10F', $value), '0'), '.');

        return $text === '-0' ? '0' : $text;
    }
}
