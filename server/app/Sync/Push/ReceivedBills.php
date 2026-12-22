<?php

declare(strict_types=1);

namespace App\Sync\Push;

use App\Models\Device;
use App\Models\DeviceBill;
use App\Models\DocumentNumberConflict;
use App\Models\SyncEntry;
use App\Models\SyncHeldEntry;
use App\Settings\DocumentNumbering;
use App\Settings\RecordedNumber;
use Illuminate\Database\DatabaseManager;
use InvalidArgumentException;

/**
 * Bills and credit notes a counter printed (ADR 0039). One transaction
 * per bill: the entry is stored as received, its number recorded with
 * DocumentNumbering::record(), and the bill saved as a DeviceBill; then,
 * in a savepoint, the BillPoster posts it (S3) or leaves it waiting.
 *
 * A bill is never refused: one whose number record() refuses or
 * quarantines goes whole to the quarantine, and is acknowledged.
 */
final readonly class ReceivedBills
{
    public function __construct(
        private DocumentNumbering $numbering,
        private BillPoster $poster,
        private DatabaseManager $db,
    ) {}

    /**
     * A bill from an approved device, in its sequence. Call inside the
     * transaction that stored $entry.
     */
    public function receive(Device $device, SyncEntry $entry, PushEntry $pushed): EntryOutcome
    {
        try {
            $bill = BillData::from($pushed->data);
        } catch (InvalidArgumentException $e) {
            return EntryOutcome::held(SyncHeldEntry::INVALID_ENTRY, $e->getMessage());
        }

        if ($device->counter === null) {
            return EntryOutcome::held(SyncHeldEntry::INVALID_ENTRY, (string) __('Only a counter’s device sends bills.'));
        }

        if (DeviceBill::query()->whereKey($bill->id)->exists()) {
            return EntryOutcome::held(SyncHeldEntry::DUPLICATE_BILL, (string) __('This bill was already received in another entry.'));
        }

        try {
            // A savepoint: a refusal leaves nothing of the attempt behind.
            $recorded = $this->db->connection()->transaction(fn (): RecordedNumber => $this->numbering->record(
                $device, $pushed->kind, $bill->id, $bill->date, $bill->number, $bill->prefix, $bill->runningNumber,
            ));
        } catch (InvalidArgumentException $e) {
            return EntryOutcome::held(SyncHeldEntry::NUMBER_REFUSED, $e->getMessage());
        }

        if ($recorded->status === RecordedNumber::QUARANTINED) {
            return EntryOutcome::held(SyncHeldEntry::NUMBER_QUARANTINED, $recorded->reason === DocumentNumberConflict::AFTER_HANDOVER
                ? (string) __('The PC was replaced, and this number comes after the last one recorded for it.')
                : (string) __('Another bill already has this number.'), $recorded->id);
        }

        $this->store($device, $pushed->kind, $bill, $recorded->id, $recorded->number, $entry->id, null);

        return EntryOutcome::stored();
    }

    /**
     * Saves a numbered bill, then lets the poster post it, in a savepoint.
     */
    public function store(Device $device, string $docType, BillData $bill, string $documentNumberId, string $number, ?string $syncEntryId, ?string $heldEntryId): DeviceBill
    {
        $counter = $device->counter ?? throw new InvalidArgumentException((string) __('Only a counter’s device sends bills.'));
        $saved = new DeviceBill;
        $saved->forceFill([
            'id' => $bill->id,
            'device_id' => $device->id,
            'counter_id' => $counter->id,
            'company_id' => $counter->branch->company_id,
            'doc_type' => $docType,
            'number' => $number,
            'document_date' => $bill->date->toDateString(),
            'document_number_id' => $documentNumberId,
            'sync_entry_id' => $syncEntryId,
            'held_entry_id' => $heldEntryId,
        ])->save();

        $this->db->connection()->transaction(fn (): BillPosting => $this->poster->post($saved));

        return $saved;
    }
}
