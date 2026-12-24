<?php

declare(strict_types=1);

namespace App\Sync\Push;

use App\Audit\Actor;
use App\Audit\AuditLogger;
use App\Audit\RequestContext;
use App\Authorization\PermissionCatalogue;
use App\Devices\CounterHandovers;
use App\Models\Device;
use App\Models\DeviceBill;
use App\Models\SyncHeldDecision;
use App\Models\SyncHeldEntry;
use App\Models\User;
use App\Settings\DocumentNumbering;
use App\Settings\RecordedNumber;
use App\Shifts\DeviceShiftSettling;
use App\Support\FieldErrors;
use Closure;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\QueryException;
use InvalidArgumentException;
use JsonException;

/**
 * An Admin's answer to the quarantine (ADR 0039). Both need
 * devices.handover at the device's branch (Admin only), are final, and
 * are audited.
 *
 *  - Accept (a bill or credit note): its number is recorded, the one it
 *    printed or a corrected one (DocumentNumbering::recordCorrected()),
 *    and the bill is saved and posted like any other.
 *  - Reject (anything): kept with the reason. A rejected bill's number is
 *    marked cancelled where it is the device's to give (GSTR-1 Table 13).
 */
final readonly class SyncHeldEntries
{
    public const REASON_MAX = 500;

    public function __construct(
        private DeviceShiftSettling $settling,
        private CounterHandovers $handovers,
        private PermissionCatalogue $catalogue,
        private DocumentNumbering $numbering,
        private ReceivedBills $bills,
        private AuditLogger $audit,
        private DatabaseManager $db,
    ) {}

    public function canDecide(User $user, Device $device): bool
    {
        return $this->handovers->canRecord($user, $device->branch);
    }

    /**
     * The bill or credit note a held entry carries; null for another kind
     * or one that can't be read.
     */
    public static function billOf(SyncHeldEntry $held): ?BillData
    {
        if (! in_array($held->kind, PushEntry::BILLS, true)) {
            return null;
        }

        try {
            $entry = json_decode($held->payload, true, 32, JSON_THROW_ON_ERROR);

            return is_array($entry) && is_array($entry['data'] ?? null) ? BillData::from($entry['data']) : null;
        } catch (JsonException|InvalidArgumentException) {
            return null;
        }
    }

    /**
     * @throws AuthorizationException|FieldErrors|InvalidArgumentException with translated reasons
     */
    public function accept(User $actor, SyncHeldEntry $held, string $number): DeviceBill
    {
        $device = $this->deviceOf($held);
        $this->assertCanDecide($actor, $device);
        $bill = self::billOf($held) ?? throw new InvalidArgumentException((string) __('Only a bill or credit note that can be read is accepted. Reject this entry, with the reason.'));
        $number = strtoupper(trim($number));

        if ($number === '' || strlen($number) > 16) {
            throw FieldErrors::of('number', (string) __('Enter the number to record, up to 16 characters.'));
        }

        return $this->deciding(function () use ($actor, $held, $device, $bill, $number): DeviceBill {
            $this->assertUndecided($held);

            if (ReceivedBills::received($bill)) {
                throw new InvalidArgumentException((string) __('This bill was already received in another entry. Reject this one, with the reason.'));
            }

            try {
                $recorded = $this->db->connection()->transaction(fn (): RecordedNumber => $this->numbering->recordCorrected($device, $held->kind, $bill->id, $bill->date, $number));
            } catch (InvalidArgumentException $e) {
                throw FieldErrors::of('number', $e->getMessage());
            }

            // An exchange's new bill keeps the number it printed (ADR 0044
            // amendment); if that is taken, the exchange can only be rejected.
            $exchange = null;

            if ($bill->exchange !== null) {
                $new = $bill->exchange;

                try {
                    $exchange = $this->db->connection()->transaction(fn (): RecordedNumber => $this->numbering->recordCorrected($device, (string) $bill->exchangeType, $new->id, $new->date, $new->number));
                } catch (InvalidArgumentException $e) {
                    throw FieldErrors::of('number', (string) __('The exchange’s new bill :number can’t be recorded: :reason Reject this exchange, with the reason.', ['number' => $new->number, 'reason' => $e->getMessage()]));
                }
            }

            $this->decide($held, $actor, SyncHeldDecision::ACCEPTED, $number, $recorded->id, null);
            $saved = $this->bills->store($device, $held->kind, $bill, $recorded->id, $number, null, $held->id, $exchange);

            $this->audit->record('sync.held_accepted', $device, null, [
                'number' => $number,
            ], [
                ...(RequestContext::fromRequest(request()) ?? []),
                'held_entry_id' => $held->id,
                'entry_id' => $held->entry_id,
                'doc_type' => $held->kind,
                'printed_number' => $bill->number,
                'held_reason' => $held->reason,
            ], Actor::user($actor->id));

            return $saved;
        });
    }

    /**
     * @throws AuthorizationException|FieldErrors|InvalidArgumentException with translated reasons
     */
    public function reject(User $actor, SyncHeldEntry $held, string $reason): SyncHeldDecision
    {
        $device = $this->deviceOf($held);
        $this->assertCanDecide($actor, $device);
        $reason = trim($reason);

        if ($reason === '' || mb_strlen($reason) > self::REASON_MAX) {
            throw FieldErrors::of('reason', (string) __('Give a reason; it is recorded in the audit log.'));
        }

        $bill = self::billOf($held);

        return $this->deciding(function () use ($actor, $held, $device, $bill, $reason): SyncHeldDecision {
            $this->assertUndecided($held);
            $cancelled = $bill !== null && $this->numbering->cancel($device, $held->kind, $bill->date, $bill->number, $actor->id);

            // An exchange's new bill was printed too: its number is cancelled with it.
            if ($bill?->exchange !== null) {
                $this->numbering->cancel($device, (string) $bill->exchangeType, $bill->exchange->date, $bill->exchange->number, $actor->id);
            }

            $decision = $this->decide($held, $actor, SyncHeldDecision::REJECTED, $bill?->number, null, $reason);

            $this->audit->record('sync.held_rejected', $device, null, [
                'reason' => $reason,
            ], [
                ...(RequestContext::fromRequest(request()) ?? []),
                'held_entry_id' => $held->id,
                'entry_id' => $held->entry_id,
                'kind' => $held->kind,
                'number' => $bill?->number,
                'number_cancelled' => $cancelled,
                'held_reason' => $held->reason,
            ], Actor::user($actor->id));

            return $decision;
        });
    }

    private function decide(SyncHeldEntry $held, User $actor, string $decision, ?string $number, ?string $documentNumberId, ?string $reason): SyncHeldDecision
    {
        $row = new SyncHeldDecision;
        $row->forceFill([
            'held_entry_id' => $held->id,
            'decision' => $decision,
            'number' => $number,
            'document_number_id' => $documentNumberId,
            'reason' => $reason,
            'decided_by' => $actor->id,
        ])->save();

        return $row;
    }

    private function deviceOf(SyncHeldEntry $held): Device
    {
        return Device::query()->with(['branch', 'counter.branch'])->findOrFail($held->device_id);
    }

    /**
     * @throws AuthorizationException
     */
    private function assertCanDecide(User $actor, Device $device): void
    {
        if (! $this->canDecide($actor, $device)) {
            throw new AuthorizationException((string) __('You need the permission “:permission” at this branch.', [
                'permission' => __($this->catalogue->tenantPermissions()[CounterHandovers::PERMISSION] ?? CounterHandovers::PERMISSION),
            ]));
        }
    }

    private function assertUndecided(SyncHeldEntry $held): void
    {
        // The decision's unique key settles a race (deciding() answers it);
        // no row lock, which would need UPDATE on an insert-only table.
        if (SyncHeldDecision::query()->where('held_entry_id', $held->id)->exists()) {
            throw new InvalidArgumentException((string) __('This entry was already decided.'));
        }
    }

    /**
     * @template T
     *
     * @param  Closure(): T  $change
     * @return T
     */
    private function deciding(Closure $change): mixed
    {
        try {
            $decided = $this->db->connection()->transaction($change);
        } catch (QueryException $e) {
            if ((string) $e->getCode() === '23505') {
                throw new InvalidArgumentException((string) __('This entry was already decided.'));
            }

            throw $e;
        }

        // The decision may free a device shift's close to settle (S7b-3a).
        $this->settling->settleReady();

        return $decided;
    }
}
