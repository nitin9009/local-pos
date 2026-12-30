<?php

declare(strict_types=1);

namespace App\Sync\Push;

use App\Audit\Actor;
use App\Audit\AuditLogger;
use App\Models\Device;
use App\Models\Membership;
use App\Models\SyncEntry;
use App\Models\SyncHeldEntry;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;

/**
 * What a counter app records about its bills besides the bills themselves
 * (ADR 0039 §6 amendment of 29 Dec 2026, A6-0): a reprint (ADR 0047 §14)
 * and a held bill discarded (ADR 0047 §12), and from A7-1c a credit note's
 * reprint (ADR 0039 §13, ADR 0047 §18). Stored as received, like every
 * entry, and audited with the device as actor, the cashier as subject, the
 * counter's own time (marked as device time, never trusted) and the time
 * the server received it. Never a bill's lines, its customer or its
 * contents: a reprint names the bill or note by its UUID, a discard only
 * by its line count and total.
 */
final readonly class CounterBillEvents
{
    public const REPRINTED = 'counter_bill.reprinted';

    public const DISCARDED = 'counter_bill.held_discarded';

    public const NOTE_REPRINTED = 'counter_credit_note.reprinted';

    /** The formats a counter prints. */
    public const FORMATS = ['receipt', 'A4', 'A5'];

    /** A printer's name as Windows gives it, at most. */
    private const PRINTER_LENGTH = 255;

    public function __construct(private AuditLogger $audit) {}

    /**
     * @param  array<string, Membership>  $memberships  those the batch names, by ID
     */
    public function reprinted(Device $device, SyncEntry $entry, PushEntry $pushed, array $memberships, CarbonImmutable $receivedAt): EntryOutcome
    {
        $billId = $pushed->data['bill_id'] ?? null;

        if (! is_string($billId) || ! Str::isUuid($billId)) {
            return self::invalid((string) __('A reprint names its bill by UUID.'));
        }

        return $this->reprint(self::REPRINTED, 'bill_id', $billId, $device, $entry, $pushed, $memberships, $receivedAt);
    }

    /**
     * A credit note reprinted at the counter app (A7-1c): read as a bill's
     * reprint is, naming the note by its UUID.
     *
     * @param  array<string, Membership>  $memberships  those the batch names, by ID
     */
    public function noteReprinted(Device $device, SyncEntry $entry, PushEntry $pushed, array $memberships, CarbonImmutable $receivedAt): EntryOutcome
    {
        $noteId = $pushed->data['credit_note_id'] ?? null;

        if (! is_string($noteId) || ! Str::isUuid($noteId)) {
            return self::invalid((string) __('A credit note’s reprint names the note by UUID.'));
        }

        return $this->reprint(self::NOTE_REPRINTED, 'credit_note_id', $noteId, $device, $entry, $pushed, $memberships, $receivedAt);
    }

    /**
     * @param  array<string, Membership>  $memberships
     */
    private function reprint(string $action, string $key, string $documentId, Device $device, SyncEntry $entry, PushEntry $pushed, array $memberships, CarbonImmutable $receivedAt): EntryOutcome
    {
        $data = $pushed->data;
        $format = $data['format'] ?? null;
        $printNumber = $data['print_number'] ?? null;
        $printer = $data['printer'] ?? null;
        $nothingCameOut = $data['nothing_came_out'] ?? false;

        if (! is_string($format) || ! in_array($format, self::FORMATS, true)) {
            return self::invalid((string) __('A reprint is a receipt, an A4 copy or an A5 copy.'));
        }

        if (! is_int($printNumber) || $printNumber < 2) {
            return self::invalid((string) __('A reprint’s print number is 2 or more.'));
        }

        if ($printer !== null && (! is_string($printer) || mb_strlen($printer) > self::PRINTER_LENGTH)) {
            return self::invalid((string) __('A reprint’s printer is a name of up to 255 characters.'));
        }

        if (! is_bool($nothingCameOut)) {
            return self::invalid((string) __('A reprint says whether nothing came out of the last print, as true or false.'));
        }

        return $this->record($action, $device, $entry, $pushed, $memberships, $receivedAt, [
            $key => strtolower($documentId),
            'format' => $format,
            'print_number' => $printNumber,
            'printer' => $printer,
            'nothing_came_out' => $nothingCameOut,
        ]);
    }

    /**
     * @param  array<string, Membership>  $memberships  those the batch names, by ID
     */
    public function discarded(Device $device, SyncEntry $entry, PushEntry $pushed, array $memberships, CarbonImmutable $receivedAt): EntryOutcome
    {
        $data = $pushed->data;
        $heldId = $data['held_bill_id'] ?? null;
        $lineCount = $data['line_count'] ?? null;
        $total = $data['total_paise'] ?? null;

        if (! is_string($heldId) || ! Str::isUuid($heldId)) {
            return self::invalid((string) __('A discarded bill names the held bill by UUID.'));
        }

        if (! is_int($lineCount) || $lineCount < 0) {
            return self::invalid((string) __('A discarded bill’s line count is a whole number, 0 or more.'));
        }

        if ($total !== null && ! is_int($total)) {
            return self::invalid((string) __('A discarded bill’s total is in whole paise, or empty.'));
        }

        return $this->record(self::DISCARDED, $device, $entry, $pushed, $memberships, $receivedAt, [
            'held_bill_id' => strtolower($heldId),
            'line_count' => $lineCount,
            'total_paise' => $total,
        ]);
    }

    /**
     * @param  array<string, Membership>  $memberships
     * @param  array<string, mixed>  $details
     */
    private function record(string $action, Device $device, SyncEntry $entry, PushEntry $pushed, array $memberships, CarbonImmutable $receivedAt, array $details): EntryOutcome
    {
        $membershipId = $pushed->data['membership_id'] ?? null;

        if (! is_string($membershipId) || ! Str::isUuid($membershipId)) {
            return self::invalid((string) __('The entry names the cashier’s membership by UUID.'));
        }

        if ($pushed->deviceTime === null) {
            return self::invalid((string) __('The entry needs the counter’s time.'));
        }

        $membership = $memberships[strtolower($membershipId)] ?? null;

        $this->audit->record($action, $membership ?? $device, null, null, [
            'entry_id' => $entry->id,
            'seq' => $entry->seq,
            'device_time' => $pushed->deviceTime->toIso8601String(),
            'received_at' => $receivedAt->toIso8601String(),
            'membership_id' => strtolower($membershipId),
            'counter_id' => $device->counter_id,
            ...$details,
        ], Actor::device($device->id));

        return EntryOutcome::stored();
    }

    private static function invalid(string $detail): EntryOutcome
    {
        return EntryOutcome::held(SyncHeldEntry::INVALID_ENTRY, $detail);
    }
}
