<?php

declare(strict_types=1);

namespace App\Sync;

/**
 * Where a counter's pulls have got to, carried in its cursor (ADR 0038).
 *
 *  - base: what the last finished pull covered: the highest sync_seq it
 *    sent and the snapshot it began with. Null for a full pull.
 *  - pull: the snapshot this pull began with; null between pulls, so the
 *    next request begins a new pull (cashiers and settings first).
 *  - table, after: the next table to read, and the sync_seq already read
 *    in it; max: the highest sync_seq this pull has sent.
 */
final readonly class SyncPosition
{
    public const SNAPSHOT = '/^\d{1,20}:\d{1,20}:(\d{1,20}(,\d{1,20})*)?$/';

    public function __construct(
        public string $deviceId,
        public string $tenantId,
        public string $epoch,
        public ?int $baseSeq,
        public ?string $baseSnapshot,
        public ?string $pullSnapshot = null,
        public int $table = 0,
        public int $after = 0,
        public int $max = 0,
    ) {}

    public static function start(string $deviceId, string $tenantId, string $epoch): self
    {
        return new self($deviceId, $tenantId, $epoch, null, null);
    }

    public function isFull(): bool
    {
        return $this->baseSnapshot === null;
    }

    public function isBetweenPulls(): bool
    {
        return $this->pullSnapshot === null;
    }

    /** A new pull begins at this snapshot. */
    public function begin(string $snapshot): self
    {
        return new self($this->deviceId, $this->tenantId, $this->epoch, $this->baseSeq, $this->baseSnapshot, $snapshot, 0, 0, $this->baseSeq ?? 0);
    }

    public function at(int $table, int $after, int $max): self
    {
        return new self($this->deviceId, $this->tenantId, $this->epoch, $this->baseSeq, $this->baseSnapshot, $this->pullSnapshot, $table, $after, $max);
    }

    /** The pull is over: the next one starts from what it sent and its snapshot. */
    public function finish(): self
    {
        return new self($this->deviceId, $this->tenantId, $this->epoch, max($this->max, $this->baseSeq ?? 0), $this->pullSnapshot);
    }

    public static function xmin(string $snapshot): int
    {
        return (int) explode(':', $snapshot, 2)[0];
    }

    /**
     * @return array<string, int|string|null>
     */
    public function toArray(): array
    {
        return [
            'v' => SyncCursors::VERSION,
            'd' => $this->deviceId,
            't' => $this->tenantId,
            'e' => $this->epoch,
            'bs' => $this->baseSeq,
            'bx' => $this->baseSnapshot,
            'px' => $this->pullSnapshot,
            'i' => $this->table,
            'a' => $this->after,
            'm' => $this->max,
        ];
    }

    /**
     * Null unless every field is there and well formed.
     *
     * @param  array<mixed>  $data
     */
    public static function fromArray(array $data): ?self
    {
        foreach (['v', 'd', 't', 'e', 'bs', 'bx', 'px', 'i', 'a', 'm'] as $key) {
            if (! array_key_exists($key, $data)) {
                return null;
            }
        }

        $strings = fn (string $key): bool => is_string($data[$key] ?? null);
        $ints = fn (string $key): bool => is_int($data[$key] ?? null) && $data[$key] >= 0;
        $snapshot = fn (string $key): bool => ($data[$key] ?? null) === null || (is_string($data[$key]) && preg_match(self::SNAPSHOT, $data[$key]) === 1);

        if (($data['v'] ?? null) !== SyncCursors::VERSION
            || ! $strings('d') || ! $strings('t') || ! $strings('e')
            || ! ($data['bs'] === null || $ints('bs'))
            || ! $snapshot('bx') || ! $snapshot('px')
            || ($data['bs'] === null) !== ($data['bx'] === null)
            || ! $ints('i') || ! $ints('a') || ! $ints('m')
            || $data['i'] > count(SyncTables::PAYLOAD)) {
            return null;
        }

        return new self(
            (string) $data['d'],
            (string) $data['t'],
            (string) $data['e'],
            $data['bs'] === null ? null : (int) $data['bs'],
            $data['bx'] === null ? null : (string) $data['bx'],
            $data['px'] === null ? null : (string) $data['px'],
            (int) $data['i'],
            (int) $data['a'],
            (int) $data['m'],
        );
    }
}
