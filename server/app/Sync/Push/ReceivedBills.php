<?php

declare(strict_types=1);

namespace App\Sync\Push;

use App\Models\Device;
use App\Models\DeviceBill;
use App\Models\DocumentNumberConflict;
use App\Models\SalesCreditNote;
use App\Models\SalesInvoice;
use App\Models\SyncEntry;
use App\Models\SyncHeldEntry;
use App\Settings\DocumentNumbering;
use App\Settings\RecordedNumber;
use Illuminate\Database\DatabaseManager;
use InvalidArgumentException;
use LogicException;

/**
 * Bills and credit notes a counter printed (ADR 0039). One transaction
 * per bill: the entry is stored as received, its number recorded with
 * DocumentNumbering::record(), and the bill saved as a DeviceBill; then,
 * in a savepoint, the BillPoster posts it (S3) or leaves it waiting.
 *
 * A bill is never refused: one whose number record() refuses or
 * quarantines goes whole to the quarantine, and is acknowledged.
 *
 * An exchange is one entry (ADR 0044 amendment): its credit note and the
 * new bill it settles. Both numbers are recorded in one savepoint; if the
 * new bill's can't be, neither is, and the entry goes to the quarantine.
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

        if ($bill->exchange !== null && $pushed->kind !== PushEntry::CREDIT_NOTE) {
            return EntryOutcome::held(SyncHeldEntry::INVALID_ENTRY, (string) __('Only a credit note settles an exchange’s new bill.'));
        }

        if (self::received($bill)) {
            return EntryOutcome::held(SyncHeldEntry::DUPLICATE_BILL, (string) __('This bill was already received in another entry.'));
        }

        $exchangeNumber = null;

        try {
            // A savepoint: a refusal leaves nothing of the attempt behind,
            // and an exchange's two numbers are recorded together or not at all.
            [$recorded, $exchangeNumber] = $this->db->connection()->transaction(function () use ($device, $pushed, $bill): array {
                $recorded = $this->numbering->record($device, $pushed->kind, $bill->id, $bill->date, $bill->number, $bill->prefix, $bill->runningNumber);

                if ($recorded->status === RecordedNumber::QUARANTINED || $bill->exchange === null) {
                    return [$recorded, null];
                }

                $new = $bill->exchange;
                $exchange = $this->numbering->record($device, (string) $bill->exchangeType, $new->id, $new->date, $new->number, $new->prefix, $new->runningNumber);

                if ($exchange->status === RecordedNumber::QUARANTINED) {
                    throw new InvalidArgumentException($exchange->reason === DocumentNumberConflict::AFTER_HANDOVER
                        ? (string) __('The exchange’s new bill :number comes after the last number recorded for the PC it replaced.', ['number' => $new->number])
                        : (string) __('Another bill already has the number of the exchange’s new bill, :number.', ['number' => $new->number]));
                }

                return [$recorded, $exchange];
            });
        } catch (InvalidArgumentException $e) {
            return EntryOutcome::held(SyncHeldEntry::NUMBER_REFUSED, $e->getMessage());
        }

        if ($recorded->status === RecordedNumber::QUARANTINED) {
            return EntryOutcome::held(SyncHeldEntry::NUMBER_QUARANTINED, $recorded->reason === DocumentNumberConflict::AFTER_HANDOVER
                ? (string) __('The PC was replaced, and this number comes after the last one recorded for it.')
                : (string) __('Another bill already has this number.'), $recorded->id);
        }

        $this->store($device, $pushed->kind, $bill, $recorded->id, $recorded->number, $entry->id, null, $exchangeNumber);

        return EntryOutcome::stored();
    }

    /**
     * Whether the bill, or an exchange's new bill, is on the server already:
     * received, or saved by any counter.
     */
    public static function received(BillData $bill): bool
    {
        $ids = array_values(array_filter([$bill->id, $bill->exchange?->id]));

        return DeviceBill::query()->whereIn('id', $ids)->exists()
            || DeviceBill::query()->whereIn('exchange_bill_id', $ids)->exists()
            || SalesInvoice::query()->whereIn('id', $ids)->exists()
            || SalesCreditNote::query()->whereIn('id', $ids)->exists();
    }

    /**
     * Saves a numbered bill, then lets the poster post it, in a savepoint.
     * An exchange's new bill must have its number recorded already.
     */
    public function store(Device $device, string $docType, BillData $bill, string $documentNumberId, string $number, ?string $syncEntryId, ?string $heldEntryId, ?RecordedNumber $exchangeNumber = null): DeviceBill
    {
        if (($bill->exchange === null) !== ($exchangeNumber === null)) {
            throw new LogicException('An exchange is stored with its new bill’s number recorded.');
        }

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
            'invoice_id' => $docType === PushEntry::CREDIT_NOTE ? $bill->invoiceId : null,
            'exchange_bill_id' => $bill->exchange?->id,
            'sync_entry_id' => $syncEntryId,
            'held_entry_id' => $heldEntryId,
            'shift_id' => $bill->shiftId,
        ])->save();

        $this->db->connection()->transaction(fn (): BillPosting => $this->poster->post($saved));

        return $saved;
    }
}
