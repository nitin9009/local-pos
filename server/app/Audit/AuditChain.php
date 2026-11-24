<?php

declare(strict_types=1);

namespace App\Audit;

use Carbon\CarbonImmutable;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * One hash chain: a tenant's audit_log entries, or the platform_audit_log
 * (ADR 0015). Application code uses AuditLogger or PlatformAuditLogger.
 */
final class AuditChain
{
    /** First key of the advisory lock that serialises appends to a chain. */
    private const LOCK_CLASS = 7213;

    private function __construct(
        private readonly string $table,
        private readonly ?string $tenantId,
    ) {}

    public static function forTenant(string $tenantId): self
    {
        if (! Str::isUuid($tenantId)) {
            throw new InvalidArgumentException('A tenant ID must be a UUID.');
        }

        return new self('audit_log', $tenantId);
    }

    public static function platform(): self
    {
        return new self('platform_audit_log', null);
    }

    /** The value hashed as the entry's scope: the tenant ID, or "platform". */
    public function scope(): string
    {
        return $this->tenantId ?? 'platform';
    }

    /**
     * Appends one entry. Runs in a transaction (a savepoint when one is
     * already open) and holds an advisory lock on this chain until it
     * commits, so concurrent appends get consecutive seq numbers. The unique
     * (tenant_id, seq) key is the backstop.
     *
     * @param  array<array-key, mixed>|null  $old
     * @param  array<array-key, mixed>|null  $new
     * @param  array<array-key, mixed>|null  $context
     */
    public function append(
        ConnectionInterface $db,
        Actor $actor,
        string $action,
        ?string $subjectType = null,
        ?string $subjectId = null,
        ?array $old = null,
        ?array $new = null,
        ?array $context = null,
    ): AuditRecord {
        if ($subjectId !== null && ! Str::isUuid($subjectId)) {
            throw new InvalidArgumentException('A subject ID must be a UUID.');
        }

        return $db->transaction(function () use ($db, $actor, $action, $subjectType, $subjectId, $old, $new, $context): AuditRecord {
            $db->select('SELECT pg_catalog.pg_advisory_xact_lock(?, pg_catalog.hashtext(?))', [self::LOCK_CLASS, $this->scope()]);

            $lastRow = $this->tenantId === null
                ? $db->selectOne("SELECT seq, hash FROM public.{$this->table} ORDER BY seq DESC LIMIT 1")
                : $db->selectOne("SELECT seq, hash FROM public.{$this->table} WHERE tenant_id = ? ORDER BY seq DESC LIMIT 1", [$this->tenantId]);
            $last = is_object($lastRow) ? (array) $lastRow : [];
            $hasPrevious = isset($last['seq'], $last['hash']);

            $entry = [
                'scope' => $this->scope(),
                'seq' => $hasPrevious ? ((int) $last['seq']) + 1 : 1,
                'occurred_at' => AuditHasher::timestamp(CarbonImmutable::now()),
                'actor_type' => $actor->type,
                'actor_id' => $actor->id,
                'device_id' => $actor->deviceId,
                'action' => $action,
                'subject_type' => $subjectType,
                'subject_id' => $subjectId,
                'old_values' => AuditHasher::decode(AuditHasher::encode($old)),
                'new_values' => AuditHasher::decode(AuditHasher::encode($new)),
                'context' => AuditHasher::decode(AuditHasher::encode($context)),
                'prev_hash' => $hasPrevious ? (string) $last['hash'] : AuditHasher::GENESIS,
            ];
            $hash = AuditHasher::hash($entry);
            $id = (string) Str::uuid7();

            $columns = ['id', 'seq', 'occurred_at', 'actor_type', 'actor_id', 'device_id', 'action',
                'subject_type', 'subject_id', 'old_values', 'new_values', 'context', 'prev_hash', 'hash'];
            $values = [$id, $entry['seq'], $entry['occurred_at'], $actor->type, $actor->id, $actor->deviceId, $action,
                $subjectType, $subjectId, AuditHasher::encode($old), AuditHasher::encode($new),
                AuditHasher::encode($context), $entry['prev_hash'], $hash];

            if ($this->tenantId !== null) {
                array_splice($columns, 1, 0, ['tenant_id']);
                array_splice($values, 1, 0, [$this->tenantId]);
            }

            $placeholders = implode(', ', array_fill(0, count($columns), '?'));
            $db->insert('INSERT INTO public.'.$this->table.' ('.implode(', ', $columns).') VALUES ('.$placeholders.')', $values);

            return new AuditRecord($id, (int) $entry['seq'], $hash);
        });
    }

    /**
     * Checks the whole chain in seq order. For a tenant chain, run inside that
     * tenant's context: row-level security hides every other tenant's rows.
     */
    public function verify(ConnectionInterface $db): ChainVerification
    {
        $rows = $this->tenantId === null
            ? $db->cursor("SELECT * FROM public.{$this->table} ORDER BY seq")
            : $db->cursor("SELECT * FROM public.{$this->table} WHERE tenant_id = ? ORDER BY seq", [$this->tenantId]);

        return self::verifyRows($this->scope(), $rows);
    }

    /**
     * The chain rules, independent of the database:
     *  - seq runs 1, 2, 3, ... with no gaps (nothing removed or reordered);
     *  - each prev_hash is the previous entry's hash (GENESIS for the first);
     *  - each hash matches the entry's own content (nothing changed).
     *
     * @param  iterable<object|array<string, mixed>>  $rows  in seq order
     */
    public static function verifyRows(string $scope, iterable $rows): ChainVerification
    {
        $expectedSeq = 1;
        $previousHash = AuditHasher::GENESIS;
        $count = 0;

        foreach ($rows as $row) {
            $row = (array) $row;
            $seq = (int) ($row['seq'] ?? 0);

            if ($seq !== $expectedSeq) {
                return ChainVerification::broken($count, $count > 0 ? $previousHash : null, $expectedSeq,
                    "expected seq {$expectedSeq}, found {$seq}: an entry is missing or out of order");
            }

            if (($row['prev_hash'] ?? null) !== $previousHash) {
                return ChainVerification::broken($count, $count > 0 ? $previousHash : null, $seq,
                    'prev_hash does not match the previous entry');
            }

            $recomputed = AuditHasher::hash([
                ...$row,
                'scope' => $scope,
                'old_values' => AuditHasher::decode($row['old_values'] ?? null),
                'new_values' => AuditHasher::decode($row['new_values'] ?? null),
                'context' => AuditHasher::decode($row['context'] ?? null),
            ]);

            if (! hash_equals((string) ($row['hash'] ?? ''), $recomputed)) {
                return ChainVerification::broken($count, $count > 0 ? $previousHash : null, $seq,
                    'the entry was changed after it was written');
            }

            $previousHash = $recomputed;
            $expectedSeq++;
            $count++;
        }

        return ChainVerification::intact($count, $count > 0 ? $previousHash : null);
    }
}
