<?php

declare(strict_types=1);

namespace App\Sync\Push;

use App\Models\CounterCustomerLink;
use App\Models\Device;
use App\Models\Party;
use App\Models\SyncEntry;
use App\Models\SyncHeldEntry;
use App\Notices\Notices;
use App\Parties\PartyService;
use App\Support\FieldErrors;
use Illuminate\Database\DatabaseManager;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * Customers a counter added at billing (ADR 0039). The counter's own ID is
 * the idempotency key, kept in counter_customer_links:
 *
 *  - a GSTIN already on file: the existing party, linked;
 *  - otherwise created through PartyService with the counter's ID; if
 *    another party has the same phone, it is linked as a possible
 *    duplicate and the Admins are told (the bill isn't held);
 *  - a customer PartyService refuses is held for review. Its bill still
 *    goes through, and posts without a customer if it is B2C (S3).
 */
final readonly class CounterCustomers
{
    public function __construct(
        private PartyService $parties,
        private Notices $notices,
        private DatabaseManager $db,
    ) {}

    public function apply(Device $device, SyncEntry $entry, PushEntry $pushed): EntryOutcome
    {
        $data = $pushed->data;
        $id = $data['id'] ?? null;
        $name = $data['name'] ?? null;

        if (! is_string($id) || ! Str::isUuid($id) || ! is_string($name)) {
            return EntryOutcome::held(SyncHeldEntry::INVALID_ENTRY, (string) __('A customer needs a UUID as its ID, and a name.'));
        }

        foreach (['phone', 'gstin', 'state_code', 'registration_type'] as $field) {
            if (isset($data[$field]) && ! is_string($data[$field])) {
                return EntryOutcome::held(SyncHeldEntry::INVALID_ENTRY, (string) __('A customer’s phone, GSTIN, state and registration are text.'));
            }
        }

        $id = strtolower($id);

        if (CounterCustomerLink::query()->where('counter_customer_id', $id)->exists()) {
            return EntryOutcome::stored();
        }

        $gstin = strtoupper((string) preg_replace('/\s+/', '', (string) ($data['gstin'] ?? '')));
        $gstin = $gstin === '' ? null : $gstin;

        if ($gstin !== null) {
            $holder = Party::query()->where('gstin', $gstin)->whereNull('archived_at')->value('id');

            if (is_string($holder)) {
                $this->link($device, $entry, $id, $holder, CounterCustomerLink::GSTIN, null);

                return EntryOutcome::stored();
            }
        }

        $type = $data['registration_type'] ?? null;
        $type = is_string($type) && in_array($type, Party::REGISTRATION_TYPES, true) ? $type : ($gstin === null ? 'consumer' : 'regular');

        try {
            $party = $this->db->connection()->transaction(fn (): Party => $this->parties->createForCounter($device, $id, [
                'name' => $name,
                'registration_type' => $type,
                'gstin' => $gstin,
                'state_code' => isset($data['state_code']) ? (string) $data['state_code'] : null,
                'phone' => isset($data['phone']) ? (string) $data['phone'] : null,
            ]));
        } catch (InvalidArgumentException $e) {
            return EntryOutcome::held(SyncHeldEntry::CUSTOMER_REFUSED, $e instanceof FieldErrors ? implode(' ', $e->errors) : $e->getMessage());
        }

        $duplicate = $party->phone === null ? null : Party::query()
            ->where('phone', $party->phone)
            ->whereKeyNot($party->id)
            ->whereNull('archived_at')
            ->value('id');

        $this->link($device, $entry, $id, $party->id, is_string($duplicate) ? CounterCustomerLink::PHONE : CounterCustomerLink::CREATED, is_string($duplicate) ? $duplicate : null);

        if (is_string($duplicate)) {
            // Names and counts only: a customer's name and phone are personal.
            $this->notices->toAdmins(Notices::PARTIES_POSSIBLE_DUPLICATE, [
                'counter' => $device->counter?->name,
                'device' => $device->name,
            ]);
        }

        return EntryOutcome::stored();
    }

    private function link(Device $device, SyncEntry $entry, string $counterId, string $partyId, string $match, ?string $duplicateOf): void
    {
        $link = new CounterCustomerLink;
        $link->forceFill([
            'counter_customer_id' => $counterId,
            'party_id' => $partyId,
            'device_id' => $device->id,
            'sync_entry_id' => $entry->id,
            'match' => $match,
            'duplicate_of_party_id' => $duplicateOf,
        ])->save();
    }
}
