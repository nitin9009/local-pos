<?php

declare(strict_types=1);

namespace App\Sync\Push;

use App\Audit\Actor;
use App\Audit\AuditLogger;
use App\Devices\DeviceKey;
use App\Devices\DeviceRefused;
use App\Models\Device;
use App\Models\Membership;
use App\Models\SyncBatch;
use App\Models\SyncEntry;
use App\Models\SyncHeldEntry;
use App\Models\Tenant;
use App\Notices\Notices;
use App\Shifts\DeviceShiftSettling;
use App\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Database\DatabaseManager;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * What a counter pushes (ADR 0039): signed batches of entries, each with
 * its UUID (the idempotency key) and its place in the device's sequence.
 *
 *  - The signature covers the whole body: tenant, device, every sequence
 *    number and every entry's content. A forged or altered batch is
 *    refused.
 *  - An entry already received, resent unchanged, gets the same answer.
 *    One resent with other content under the same sequence number or ID
 *    refuses the batch: the device is marked as needing attention (a
 *    forged batch, or a PC restored from a backup), audited, and the
 *    Admins are told. Recovery is revoke and hand over.
 *  - A jump in the sequence is accepted, audited and told; the entries
 *    skipped are accepted if they arrive later.
 *  - Each new entry is applied in its own transaction: stored as
 *    received, then by kind (a bill numbered and posted or waiting, a PIN
 *    event audited, a customer created or linked). What can't be applied
 *    is held in the quarantine, never refused, so the outbox drains.
 *  - Every answer to a device that proved its key carries
 *    accepted_through: where the server has all its entries. A counter
 *    that has sent beyond it resends from the next one (§11).
 *  - A revoked device has no token: it proves itself by the batch
 *    signature against its stored key, for 90 days after the revoke if it
 *    was ever approved. Everything new it sends is held for an Admin.
 */
final readonly class SyncPush
{
    public const VIA_TOKEN = 'token';

    public const VIA_SIGNATURE = 'signature';

    /** How long after its revoke a device may still push what it printed. */
    public const REVOKED_DAYS = 90;

    public function __construct(
        private TenantContext $tenants,
        private DatabaseManager $db,
        private ReceivedBills $bills,
        private PinEvents $pins,
        private CounterBillEvents $billEvents,
        private CounterCustomers $customers,
        private DeviceShiftEntries $shifts,
        private DeviceShiftSettling $settling,
        private AuditLogger $audit,
        private Notices $notices,
        private AcceptedThrough $accepted,
    ) {}

    /**
     * A batch from an approved device, authenticated by its token.
     *
     * @return array{accepted_through: int, results: list<array{id: string, seq: int, result: string, reason: string|null}>, server_time: string}
     *
     * @throws DeviceRefused|PushRefused
     */
    public function viaToken(Device $device, string $body, string $signature): array
    {
        if (! self::verifies($device, $body, $signature)) {
            throw DeviceRefused::batch();
        }

        return $this->answering($device, function () use ($device, $body, $signature): array {
            $batch = PushBatch::parse($body, self::maxEntries());

            if ($batch->tenantId !== $device->tenant_id || $batch->deviceId !== $device->id) {
                throw PushRefused::malformed((string) __('The batch names another device than the token’s.'));
            }

            return $this->process($device, $batch, $body, $signature, self::VIA_TOKEN);
        });
    }

    /**
     * A batch from a revoked device, which has no token: proven only by its
     * signature. Until it is, every refusal is the same.
     *
     * @return array{accepted_through: int, results: list<array{id: string, seq: int, result: string, reason: string|null}>, server_time: string}
     *
     * @throws DeviceRefused|PushRefused
     */
    public function viaSignature(string $body, string $signature): array
    {
        $claimant = PushBatch::claimant($body) ?? throw DeviceRefused::batch();
        $tenant = Tenant::query()->find($claimant['tenant_id']);

        if (! $tenant instanceof Tenant || $tenant->status !== Tenant::STATUS_ACTIVE) {
            throw DeviceRefused::batch();
        }

        return $this->tenants->run($tenant, function () use ($claimant, $body, $signature): array {
            $device = Device::query()->with('counter.branch')->find($claimant['device_id']);

            if ($device === null
                || $device->status !== Device::STATUS_REVOKED
                || $device->approved_at === null
                || $device->revoked_at === null
                || $device->revoked_at->lt(CarbonImmutable::now()->subDays(self::REVOKED_DAYS))
                || ! self::verifies($device, $body, $signature)) {
                throw DeviceRefused::batch();
            }

            return $this->answering($device, fn (): array => $this->process($device, PushBatch::parse($body, self::maxEntries()), $body, $signature, self::VIA_SIGNATURE));
        });
    }

    /**
     * A refusal to a device that proved its key says where its entries
     * are complete, as an answer does.
     *
     * @param  Closure(): array{accepted_through: int, results: list<array{id: string, seq: int, result: string, reason: string|null}>, server_time: string}  $push
     * @return array{accepted_through: int, results: list<array{id: string, seq: int, result: string, reason: string|null}>, server_time: string}
     *
     * @throws PushRefused
     */
    private function answering(Device $device, Closure $push): array
    {
        try {
            return $push();
        } catch (PushRefused $refused) {
            throw $refused->withAcceptedThrough($this->accepted->settle($device));
        }
    }

    public static function maxEntries(): int
    {
        return max(1, (int) config('sync.push_max_entries', 200));
    }

    /**
     * @return array{accepted_through: int, results: list<array{id: string, seq: int, result: string, reason: string|null}>, server_time: string}
     *
     * @throws PushRefused
     */
    private function process(Device $device, PushBatch $batch, string $body, string $signature, string $via): array
    {
        $device->loadMissing('counter.branch');
        $revoked = $via === self::VIA_SIGNATURE;
        $receivedAt = CarbonImmutable::now();

        OutboxReports::record($device, OutboxReports::PUSH, $batch->outboxCount, $batch->outboxOldestAt);

        $ids = array_map(fn (PushEntry $entry): string => $entry->id, $batch->entries);
        $seqs = array_map(fn (PushEntry $entry): int => $entry->seq, $batch->entries);

        // Two queries for the whole batch: what was received before.
        $stored = SyncEntry::query()
            ->where(fn ($query) => $query->whereIn('id', $ids)->orWhere(fn ($query) => $query->where('device_id', $device->id)->whereIn('seq', $seqs)))
            ->get(['id', 'device_id', 'seq', 'payload_sha256']);
        $held = SyncHeldEntry::query()
            ->where('device_id', $device->id)
            ->where(fn ($query) => $query->whereIn('entry_id', $ids)->orWhereIn('seq', $seqs))
            ->get(['entry_id', 'seq', 'payload_sha256', 'reason']);

        $results = [];
        $new = [];
        $conflicts = [];

        foreach ($batch->entries as $entry) {
            $heldOne = $held->first(fn (SyncHeldEntry $row): bool => $row->entry_id === $entry->id);

            if ($heldOne instanceof SyncHeldEntry) {
                if ($heldOne->seq === $entry->seq && hash_equals($heldOne->payload_sha256, $entry->sha256)) {
                    $results[$entry->seq] = self::answer($entry, $heldOne->reason);
                } elseif ($revoked) {
                    // Held already, and can be held only once: the batch
                    // is refused, as an approved device's would be.
                    throw PushRefused::conflict($entry->seq);
                } else {
                    $conflicts[] = $entry;
                }

                continue;
            }

            // A revoked device reusing, under another ID, a sequence number
            // already held.
            if ($revoked && $held->contains(fn (SyncHeldEntry $row): bool => $row->seq === $entry->seq)) {
                throw PushRefused::conflict($entry->seq);
            }

            $bySeq = $stored->first(fn (SyncEntry $row): bool => $row->device_id === $device->id && $row->seq === $entry->seq);
            $byId = $stored->first(fn (SyncEntry $row): bool => $row->id === $entry->id);

            if ($bySeq === null && $byId === null) {
                $new[] = $entry;
            } elseif ($bySeq !== null && $bySeq === $byId && hash_equals($bySeq->payload_sha256, $entry->sha256)) {
                $results[$entry->seq] = self::answer($entry, null);
            } else {
                $conflicts[] = $entry;
            }
        }

        if ($conflicts !== [] && ! $revoked) {
            $this->needsAttention($device, $conflicts[0]->seq);

            throw PushRefused::conflict($conflicts[0]->seq);
        }

        $toStore = [...$new, ...$conflicts];
        usort($toStore, fn (PushEntry $a, PushEntry $b): int => $a->seq <=> $b->seq);

        if ($toStore !== []) {
            $batchRow = $this->db->connection()->transaction(fn (): SyncBatch => $this->storeBatch($device, $batch, $body, $signature, $via));
            $results += $revoked
                ? $this->holdAll($device, $batchRow, $toStore, $conflicts)
                : $this->applyAll($device, $batchRow, $new, $receivedAt);
            $this->tellHeld($device, $results, $toStore, $revoked);
        }

        ksort($results);
        // A close, or the last bill of a closed shift, may have arrived (S7b-3a).
        $this->settling->settleReady($device->id);

        return [
            'accepted_through' => $this->accepted->settle($device),
            'results' => array_values($results),
            'server_time' => $receivedAt->toIso8601String(),
        ];
    }

    /**
     * @param  list<PushEntry>  $entries
     * @return array<int, array{id: string, seq: int, result: string, reason: string|null}>
     */
    private function applyAll(Device $device, SyncBatch $batch, array $entries, CarbonImmutable $receivedAt): array
    {
        $memberships = $this->memberships($entries);
        $last = (int) ($device->sync_last_seq ?? 0);
        $ahead = array_values(array_filter($entries, fn (PushEntry $entry): bool => $entry->seq > $last));
        $results = [];

        foreach ($entries as $entry) {
            $results[$entry->seq] = $this->db->connection()->transaction(fn (): array => $this->apply($device, $batch, $entry, $memberships, $receivedAt));
        }

        if ($ahead !== [] && $ahead[0]->seq > $last + 1) {
            $this->db->connection()->transaction(function () use ($device, $last, $ahead): void {
                $this->audit->record('device.sequence_jumped', $device, null, null, [
                    'from_seq' => $last,
                    'seq' => $ahead[0]->seq,
                    'skipped' => $ahead[0]->seq - $last - 1,
                ], Actor::device($device->id));
                $this->notices->toAdmins(Notices::SYNC_SEQUENCE_JUMPED, [
                    'counter' => $device->counter?->name,
                    'device' => $device->name,
                    'skipped' => $ahead[0]->seq - $last - 1,
                ]);
            });
        }

        return $results;
    }

    /**
     * One entry, in its own transaction, with the device's row locked so
     * two pushes from one device take turns.
     *
     * @param  array<string, Membership>  $memberships
     * @return array{id: string, seq: int, result: string, reason: string|null}
     *
     * @throws PushRefused
     */
    private function apply(Device $device, SyncBatch $batch, PushEntry $pushed, array $memberships, CarbonImmutable $receivedAt): array
    {
        $last = Device::query()->whereKey($device->id)->lockForUpdate()->value('sync_last_seq');

        // Another push from this device may have stored it meanwhile.
        $same = SyncEntry::query()
            ->where(fn ($query) => $query->whereKey($pushed->id)->orWhere(fn ($query) => $query->where('device_id', $device->id)->where('seq', $pushed->seq)))
            ->first(['id', 'device_id', 'seq', 'payload_sha256']);

        if ($same !== null) {
            if ($same->id !== $pushed->id || $same->device_id !== $device->id || ! hash_equals($same->payload_sha256, $pushed->sha256)) {
                throw PushRefused::conflict($pushed->seq);
            }

            $reason = SyncHeldEntry::query()->where('device_id', $device->id)->where('entry_id', $pushed->id)->value('reason');

            return self::answer($pushed, is_string($reason) ? $reason : null);
        }

        $entry = new SyncEntry;
        $entry->forceFill([
            'id' => $pushed->id,
            'device_id' => $device->id,
            'batch_id' => $batch->id,
            'seq' => $pushed->seq,
            'kind' => $pushed->kind,
            'payload' => $pushed->canonical,
            'payload_sha256' => $pushed->sha256,
            'device_time' => PushBatch::stored($pushed->deviceTime),
        ])->save();

        $outcome = match ($pushed->kind) {
            PushEntry::SALES_INVOICE, PushEntry::BILL_OF_SUPPLY, PushEntry::CREDIT_NOTE => $this->bills->receive($device, $entry, $pushed),
            PushEntry::PIN_EVENT => $this->pins->record($device, $entry, $pushed, $memberships, $receivedAt),
            PushEntry::BILL_REPRINTED => $this->billEvents->reprinted($device, $entry, $pushed, $memberships, $receivedAt),
            PushEntry::BILL_DISCARDED => $this->billEvents->discarded($device, $entry, $pushed, $memberships, $receivedAt),
            PushEntry::CREDIT_NOTE_REPRINTED => $this->billEvents->noteReprinted($device, $entry, $pushed, $memberships, $receivedAt),
            PushEntry::CUSTOMER => $this->customers->apply($device, $entry, $pushed),
            PushEntry::SHIFT_OPEN, PushEntry::SHIFT_HANDOVER, PushEntry::CASH_MOVE, PushEntry::BILL_CLEARED, PushEntry::SHIFT_CLOSE => $this->shifts->apply($device, $entry, $pushed),
            default => EntryOutcome::held(SyncHeldEntry::UNKNOWN_KIND, (string) __('The server doesn’t know entries of kind “:kind” yet.', ['kind' => $pushed->kind])),
        };

        if ($outcome->result === EntryOutcome::HELD) {
            $this->hold($device, $batch, $pushed, (string) $outcome->reason, $outcome->detail, $entry->id, $outcome->conflictId);
        }

        Device::query()->whereKey($device->id)->toBase()->update(['sync_last_seq' => max((int) $last, $pushed->seq)]);

        return self::answer($pushed, $outcome->reason);
    }

    /**
     * A revoked device's entries: all held for an Admin. One that reuses a
     * sequence number already received is held as such.
     *
     * @param  list<PushEntry>  $entries
     * @param  list<PushEntry>  $conflicts
     * @return array<int, array{id: string, seq: int, result: string, reason: string|null}>
     */
    private function holdAll(Device $device, SyncBatch $batch, array $entries, array $conflicts): array
    {
        $results = [];

        foreach ($entries as $entry) {
            $reason = in_array($entry, $conflicts, true) ? SyncHeldEntry::SEQUENCE_CONFLICT : SyncHeldEntry::DEVICE_REVOKED;
            $this->db->connection()->transaction(fn () => $this->hold($device, $batch, $entry, $reason, null, null, null));
            $results[$entry->seq] = self::answer($entry, $reason);
        }

        return $results;
    }

    private function hold(Device $device, SyncBatch $batch, PushEntry $entry, string $reason, ?string $detail, ?string $syncEntryId, ?string $conflictId): SyncHeldEntry
    {
        $held = new SyncHeldEntry;
        $held->forceFill([
            'device_id' => $device->id,
            'batch_id' => $batch->id,
            'entry_id' => $entry->id,
            'seq' => $entry->seq,
            'kind' => $entry->kind,
            'payload' => $entry->canonical,
            'payload_sha256' => $entry->sha256,
            'device_time' => PushBatch::stored($entry->deviceTime),
            'reason' => $reason,
            'detail' => $detail,
            'sync_entry_id' => $syncEntryId,
            'conflict_id' => $conflictId,
        ])->save();

        return $held;
    }

    private function storeBatch(Device $device, PushBatch $batch, string $body, string $signature, string $via): SyncBatch
    {
        $first = $batch->entries[0];
        $row = new SyncBatch;
        $row->forceFill([
            'device_id' => $device->id,
            'via' => $via,
            'body' => $body,
            'signature' => $signature,
            'first_seq' => $first->seq,
            'last_seq' => $first->seq + count($batch->entries) - 1,
            'entry_count' => count($batch->entries),
        ])->save();

        return $row;
    }

    /**
     * Marks the device once, audits and tells the Admins; later batches
     * that conflict are refused without telling them again.
     */
    private function needsAttention(Device $device, int $seq): void
    {
        $this->db->connection()->transaction(function () use ($device, $seq): void {
            $fresh = Device::query()->whereKey($device->id)->lockForUpdate()->first(['id', 'attention_reason', 'sync_last_seq']);

            if ($fresh === null || $fresh->attention_reason !== null) {
                return;
            }

            Device::query()->whereKey($device->id)->toBase()->update([
                'attention_reason' => Device::ATTENTION_SEQUENCE_CONFLICT,
                'attention_at' => CarbonImmutable::now(),
            ]);

            $this->audit->record('device.sequence_conflict', $device, null, ['attention_reason' => Device::ATTENTION_SEQUENCE_CONFLICT], [
                'seq' => $seq,
                'last_seq' => $fresh->sync_last_seq,
            ], Actor::device($device->id));

            $this->notices->toAdmins(Notices::SYNC_SEQUENCE_CONFLICT, [
                'counter' => $device->counter?->name,
                'device' => $device->name,
                'seq' => $seq,
            ]);
        });
    }

    /**
     * One notice a batch for what it put in the quarantine. Numbers
     * record() quarantined have told the Admins already.
     *
     * @param  array<int, array{id: string, seq: int, result: string, reason: string|null}>  $results
     * @param  list<PushEntry>  $entries  those stored now
     */
    private function tellHeld(Device $device, array $results, array $entries, bool $revoked): void
    {
        $count = 0;

        foreach ($entries as $entry) {
            $reason = $results[$entry->seq]['reason'] ?? null;

            if ($reason !== null && $reason !== SyncHeldEntry::NUMBER_QUARANTINED) {
                $count++;
            }
        }

        if ($count > 0) {
            $this->notices->toAdmins(Notices::SYNC_HELD, [
                'counter' => $device->counter?->name,
                'device' => $device->name,
                'count' => $count,
                'revoked' => $revoked,
            ]);
        }
    }

    /**
     * The memberships the batch's PIN events, reprints and discards name,
     * in one query.
     *
     * @param  list<PushEntry>  $entries
     * @return array<string, Membership>
     */
    private function memberships(array $entries): array
    {
        $ids = [];

        foreach ($entries as $entry) {
            $id = $entry->data['membership_id'] ?? null;

            if (in_array($entry->kind, PushEntry::NAME_MEMBERSHIPS, true) && is_string($id) && Str::isUuid($id)) {
                $ids[] = strtolower($id);
            }
        }

        return $ids === [] ? [] : Membership::query()->whereIn('id', array_unique($ids))->get()->keyBy('id')->all();
    }

    /**
     * @return array{id: string, seq: int, result: string, reason: string|null}
     */
    private static function answer(PushEntry $entry, ?string $heldReason): array
    {
        return [
            'id' => $entry->id,
            'seq' => $entry->seq,
            'result' => $heldReason === null ? EntryOutcome::STORED : EntryOutcome::HELD,
            'reason' => $heldReason,
        ];
    }

    private static function verifies(Device $device, string $body, string $signature): bool
    {
        try {
            return DeviceKey::fromSpki($device->public_key)->verifies(PushBatch::message($body), $signature);
        } catch (InvalidArgumentException) {
            return false;
        }
    }
}
