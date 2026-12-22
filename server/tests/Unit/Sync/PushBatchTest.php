<?php

declare(strict_types=1);

use App\Sync\Push\CanonicalJson;
use App\Sync\Push\PushBatch;

/*
 * A pushed batch (ADR 0039): what the device signs, the one JSON text an
 * entry compares by, and the counter's times.
 */

it('encodes an entry the same whatever order its keys come in', function () {
    $one = ['seq' => 3, 'id' => 'a', 'data' => ['number' => 'F1/2627/00003', 'lines' => [['qty' => '1.000', 'b' => 2]]]];
    $other = ['data' => ['lines' => [['b' => 2, 'qty' => '1.000']], 'number' => 'F1/2627/00003'], 'id' => 'a', 'seq' => 3];

    expect(CanonicalJson::encode($one))->toBe(CanonicalJson::encode($other))
        ->and(CanonicalJson::encode($one))->toBe('{"data":{"lines":[{"b":2,"qty":"1.000"}],"number":"F1/2627/00003"},"id":"a","seq":3}')
        // List order is content: it isn't sorted.
        ->and(CanonicalJson::encode([2, 1]))->not->toBe(CanonicalJson::encode([1, 2]));
});

it('signs the body as sent, behind a versioned prefix', function () {
    expect(PushBatch::message('{"v":1}'))->toBe("local-pos/sync-batch/v1\n{\"v\":1}");
});

it('reads a batch: its claimant, entries in sequence, and the outbox report', function () {
    $body = json_encode([
        'v' => 1,
        'tenant_id' => '0190a1b2-0000-7000-8000-000000000001',
        'device_id' => '0190A1B2-0000-7000-8000-000000000002',
        'outbox' => ['count' => 2, 'oldest_at' => '2026-12-10T10:30:00+05:30'],
        'entries' => [
            ['id' => '0190A1B2-0000-7000-8000-00000000000A', 'seq' => 7, 'kind' => 'pin_event', 'at' => '2026-12-10T11:58:00.123+05:30', 'data' => ['event' => 'failed']],
            ['id' => '0190a1b2-0000-7000-8000-00000000000b', 'seq' => 8, 'kind' => 'customer', 'data' => ['id' => 'x']],
        ],
    ], JSON_THROW_ON_ERROR);

    $batch = PushBatch::parse($body, 200);

    expect(PushBatch::claimant($body))->toBe(['tenant_id' => '0190a1b2-0000-7000-8000-000000000001', 'device_id' => '0190a1b2-0000-7000-8000-000000000002'])
        ->and($batch->entries)->toHaveCount(2)
        ->and($batch->entries[0]->id)->toBe('0190a1b2-0000-7000-8000-00000000000a')
        ->and($batch->entries[0]->deviceTime?->format('Y-m-d H:i:s.v P'))->toBe('2026-12-10 11:58:00.123 +05:30')
        ->and($batch->entries[1]->deviceTime)->toBeNull()
        ->and($batch->entries[1]->sha256)->toBe(hash('sha256', $batch->entries[1]->canonical))
        ->and($batch->outboxCount)->toBe(2)
        ->and($batch->outboxOldestAt?->format('Y-m-d H:i P'))->toBe('2026-12-10 10:30 +05:30');
});

it('reads only ISO 8601 times with their offset', function (mixed $value, ?string $expected) {
    expect(PushBatch::time($value)?->format('Y-m-d H:i:s P'))->toBe($expected);
})->with([
    ['2026-12-10T10:30:00+05:30', '2026-12-10 10:30:00 +05:30'],
    ['2026-12-10T05:00:00Z', '2026-12-10 05:00:00 +00:00'],
    ['2026-12-10 10:30:00', null],
    ['2026-02-30T10:30:00+05:30', null],
    ['yesterday', null],
    [1_765_000_000, null],
    [null, null],
]);

it('names no claimant for a body that doesn\'t', function (string $body) {
    expect(PushBatch::claimant($body))->toBeNull();
})->with([
    'not JSON' => ['{'],
    'no device' => ['{"tenant_id":"0190a1b2-0000-7000-8000-000000000001"}'],
    'not UUIDs' => ['{"tenant_id":"1","device_id":"2"}'],
]);

it('stores a device time in the application time zone, as the same instant', function () {
    $previous = date_default_timezone_get();
    date_default_timezone_set('UTC');

    try {
        $stored = PushBatch::stored(PushBatch::time('2026-12-10T10:30:00+05:30'));

        expect($stored?->format('Y-m-d H:i:s P'))->toBe('2026-12-10 05:00:00 +00:00')
            ->and(PushBatch::stored(null))->toBeNull();
    } finally {
        date_default_timezone_set($previous);
    }
});
