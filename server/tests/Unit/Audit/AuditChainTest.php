<?php

declare(strict_types=1);

use App\Audit\AuditChain;
use App\Audit\AuditHasher;

/*
 * The chain rules on their own (ADR 0015), without a database. Rows look
 * like rows read back from PostgreSQL: jsonb columns are JSON strings and
 * timestamps use PostgreSQL's text format.
 */

const SCOPE = '01a20df4-ed68-7326-98e5-829caa0a9ca6';

/** @return list<array<string, mixed>> */
function auditRows(int $count, string $scope = SCOPE): array
{
    $rows = [];
    $previous = AuditHasher::GENESIS;

    for ($seq = 1; $seq <= $count; $seq++) {
        $row = [
            'seq' => $seq,
            'occurred_at' => sprintf('2026-11-25 10:00:%02d.123456+00', $seq),
            'actor_type' => 'system',
            'actor_id' => null,
            'device_id' => null,
            'action' => 'test.event',
            'subject_type' => 'company',
            'subject_id' => '01a20df4-ed68-7326-98e5-829caa0a9ca7',
            'old_values' => null,
            'new_values' => AuditHasher::encode(['n' => $seq, 'nested' => ['b' => 2, 'a' => 1]]),
            'context' => null,
            'prev_hash' => $previous,
        ];
        $row['hash'] = AuditHasher::hash([...$row, 'scope' => $scope, 'new_values' => AuditHasher::decode($row['new_values'])]);
        $previous = $row['hash'];
        $rows[] = $row;
    }

    return $rows;
}

it('accepts an intact chain', function () {
    $result = AuditChain::verifyRows(SCOPE, auditRows(5));

    expect($result->intact)->toBeTrue()
        ->and($result->entries)->toBe(5)
        ->and($result->lastHash)->toMatch('/^[0-9a-f]{64}$/');
});

it('accepts an empty chain', function () {
    expect(AuditChain::verifyRows(SCOPE, [])->intact)->toBeTrue();
});

it('detects a changed entry', function () {
    $rows = auditRows(4);
    $rows[2]['new_values'] = AuditHasher::encode(['n' => 999, 'nested' => ['a' => 1, 'b' => 2]]);

    $result = AuditChain::verifyRows(SCOPE, $rows);

    expect($result->intact)->toBeFalse()
        ->and($result->brokenAtSeq)->toBe(3)
        ->and($result->problem)->toContain('changed')
        ->and($result->entries)->toBe(2);
});

it('detects a changed actor or time', function (string $column, mixed $value) {
    $rows = auditRows(3);
    $rows[1][$column] = $value;

    expect(AuditChain::verifyRows(SCOPE, $rows)->brokenAtSeq)->toBe(2);
})->with([
    'actor' => ['actor_type', 'user'],
    'time' => ['occurred_at', '2026-11-25 11:00:02.123456+00'],
    'action' => ['action', 'test.other'],
]);

it('detects a removed entry', function () {
    $rows = auditRows(5);
    unset($rows[2]);

    $result = AuditChain::verifyRows(SCOPE, array_values($rows));

    expect($result->intact)->toBeFalse()
        ->and($result->brokenAtSeq)->toBe(3)
        ->and($result->problem)->toContain('missing or out of order');
});

it('detects entries in the wrong order', function () {
    $rows = auditRows(4);
    [$rows[1], $rows[2]] = [$rows[2], $rows[1]];

    expect(AuditChain::verifyRows(SCOPE, $rows)->brokenAtSeq)->toBe(2);
});

it('detects a relinked chain', function () {
    $rows = auditRows(3);
    $rows[2]['prev_hash'] = str_repeat('a', 64);

    $result = AuditChain::verifyRows(SCOPE, $rows);

    expect($result->brokenAtSeq)->toBe(3)
        ->and($result->problem)->toContain('prev_hash');
});

it('rejects one tenant\'s entries presented as another tenant\'s chain', function () {
    $result = AuditChain::verifyRows('01a20df4-ed68-7326-98e5-829caa0a0000', auditRows(2));

    expect($result->intact)->toBeFalse()
        ->and($result->brokenAtSeq)->toBe(1);
});

it('hashes the same however jsonb orders the keys', function () {
    $rows = auditRows(2);
    // jsonb returns object keys in its own order, not insertion order.
    $rows[1]['new_values'] = '{"nested": {"b": 2, "a": 1}, "n": 2}';

    expect(AuditChain::verifyRows(SCOPE, $rows)->intact)->toBeTrue();
});

it('stores floats, dates and enums in a form that survives jsonb', function () {
    $encoded = AuditHasher::encode([
        'rate' => 1.50,
        'negative_zero' => -0.0,
        'when' => new DateTimeImmutable('2026-11-25 15:30:00.5', new DateTimeZone('Asia/Kolkata')),
        'list' => [3, 1, 2],
    ]);

    expect($encoded)->toBe('{"list":[3,1,2],"negative_zero":"0","rate":"1.5","when":"2026-11-25T10:00:00.500000Z"}');
});
