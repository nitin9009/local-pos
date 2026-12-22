<?php

declare(strict_types=1);

namespace App\Sync\Push;

use Carbon\CarbonImmutable;
use DateTimeImmutable;
use Illuminate\Support\Str;
use JsonException;

/**
 * A batch a counter pushes (ADR 0039), checked for shape only:
 *
 *     {"v": 1, "tenant_id": "…", "device_id": "…",
 *      "outbox": {"count": 3, "oldest_at": "2027-01-04T10:15:00+05:30"},
 *      "entries": [{"id": "…", "seq": 41, "kind": "sales_invoice",
 *                   "at": "2027-01-04T10:15:00+05:30", "data": {…}}, …]}
 *
 * The device signs "local-pos/sync-batch/v1\n" followed by the body as
 * sent (message()), so the signature covers the tenant, the device, every
 * sequence number and every entry's full content. Entries come in their
 * sequence, without gaps inside a batch.
 */
final readonly class PushBatch
{
    public const VERSION = 1;

    public const SIGNED_PREFIX = "local-pos/sync-batch/v1\n";

    /**
     * @param  list<PushEntry>  $entries
     */
    private function __construct(
        public string $tenantId,
        public string $deviceId,
        public array $entries,
        public ?int $outboxCount,
        public ?CarbonImmutable $outboxOldestAt,
    ) {}

    public static function message(string $body): string
    {
        return self::SIGNED_PREFIX.$body;
    }

    /**
     * The tenant and device a body names, before anything is proven; null
     * if it doesn't name them.
     *
     * @return array{tenant_id: string, device_id: string}|null
     */
    public static function claimant(string $body): ?array
    {
        try {
            $decoded = json_decode($body, true, 32, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return null;
        }

        if (! is_array($decoded) || ! is_string($decoded['tenant_id'] ?? null) || ! is_string($decoded['device_id'] ?? null)
            || ! Str::isUuid($decoded['tenant_id']) || ! Str::isUuid($decoded['device_id'])) {
            return null;
        }

        return ['tenant_id' => strtolower($decoded['tenant_id']), 'device_id' => strtolower($decoded['device_id'])];
    }

    /**
     * @throws PushRefused
     */
    public static function parse(string $body, int $maxEntries): self
    {
        try {
            $decoded = json_decode($body, true, 32, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw PushRefused::malformed((string) __('The batch isn’t valid JSON.'));
        }

        if (! is_array($decoded) || ($decoded['v'] ?? null) !== self::VERSION) {
            throw PushRefused::malformed((string) __('The batch must be version :version.', ['version' => self::VERSION]));
        }

        $claimant = self::claimant($body) ?? throw PushRefused::malformed((string) __('The batch must name its business and device.'));
        $entries = $decoded['entries'] ?? null;

        if (! is_array($entries) || ! array_is_list($entries) || $entries === [] || count($entries) > $maxEntries) {
            throw PushRefused::malformed((string) __('A batch carries from 1 to :max entries.', ['max' => $maxEntries]));
        }

        $parsed = [];
        $ids = [];

        foreach ($entries as $index => $entry) {
            $parsed[] = $one = self::entry($entry, $index);

            if ($index > 0 && $one->seq !== $parsed[$index - 1]->seq + 1) {
                throw PushRefused::malformed((string) __('Entries in a batch follow each other in sequence: entry :seq comes after :previous.', ['seq' => $one->seq, 'previous' => $parsed[$index - 1]->seq]));
            }

            if (isset($ids[$one->id])) {
                throw PushRefused::malformed((string) __('Each entry in a batch has its own ID.'));
            }

            $ids[$one->id] = true;
        }

        $outbox = $decoded['outbox'] ?? null;
        $count = is_array($outbox) ? ($outbox['count'] ?? null) : null;
        $oldest = is_array($outbox) ? ($outbox['oldest_at'] ?? null) : null;

        if ($outbox !== null && (! is_array($outbox) || ! is_int($count) || $count < 0 || $count > 1_000_000 || ($oldest !== null && self::time($oldest) === null))) {
            throw PushRefused::malformed((string) __('The outbox report needs a count and the time of the oldest unsent bill.'));
        }

        return new self($claimant['tenant_id'], $claimant['device_id'], $parsed, $count, $oldest === null ? null : self::time($oldest));
    }

    /**
     * An ISO 8601 time with its offset, as a counter sends it; null if it
     * isn't one.
     */
    public static function time(mixed $value): ?CarbonImmutable
    {
        if (! is_string($value) || strlen($value) > 40) {
            return null;
        }

        foreach (['Y-m-d\TH:i:sP', 'Y-m-d\TH:i:s.vP', 'Y-m-d\TH:i:s.uP'] as $format) {
            $parsed = DateTimeImmutable::createFromFormat('!'.$format, $value);

            if ($parsed !== false && DateTimeImmutable::getLastErrors() === false) {
                return CarbonImmutable::instance($parsed);
            }
        }

        return null;
    }

    /**
     * A device's time as the database stores it: in the application's time
     * zone, because a timestamp is written without its offset. The audit
     * keeps the device's own offset; this is only for columns.
     */
    public static function stored(?CarbonImmutable $time): ?CarbonImmutable
    {
        return $time?->setTimezone(date_default_timezone_get());
    }

    /**
     * @throws PushRefused
     */
    private static function entry(mixed $entry, int $index): PushEntry
    {
        $where = ['position' => $index + 1];

        if (! is_array($entry) || array_is_list($entry)) {
            throw PushRefused::malformed((string) __('Entry :position isn’t an object.', $where));
        }

        $id = $entry['id'] ?? null;
        $seq = $entry['seq'] ?? null;
        $kind = $entry['kind'] ?? null;
        $data = $entry['data'] ?? null;
        $at = $entry['at'] ?? null;

        if (! is_string($id) || ! Str::isUuid($id)) {
            throw PushRefused::malformed((string) __('Entry :position needs a UUID as its ID.', $where));
        }

        if (! is_int($seq) || $seq < 1) {
            throw PushRefused::malformed((string) __('Entry :position needs a sequence number of 1 or more.', $where));
        }

        if (! is_string($kind) || preg_match('/^[a-z_]{1,30}$/', $kind) !== 1) {
            throw PushRefused::malformed((string) __('Entry :position needs a kind.', $where));
        }

        if (! is_array($data)) {
            throw PushRefused::malformed((string) __('Entry :position needs its data.', $where));
        }

        $time = $at === null ? null : self::time($at);

        if ($at !== null && $time === null) {
            throw PushRefused::malformed((string) __('Entry :position has a time that isn’t ISO 8601 with its offset.', $where));
        }

        try {
            $canonical = CanonicalJson::encode($entry);
        } catch (JsonException) {
            throw PushRefused::malformed((string) __('Entry :position can’t be read.', $where));
        }

        return new PushEntry(strtolower($id), $seq, $kind, $time, $data, $canonical, hash('sha256', $canonical));
    }
}
