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
use App\Models\DeviceBillHold;
use App\Models\DeviceBillHoldDecision;
use App\Models\User;
use App\Shifts\DeviceShiftSettling;
use App\Support\FieldErrors;
use App\Support\Rupees;
use Closure;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\QueryException;
use InvalidArgumentException;

/**
 * A counter's bills the poster held (ADR 0044): stored and numbered, not
 * posted. Only an Admin (devices.handover at the device's branch, like the
 * quarantine) answers one, audited with the device as subject:
 *
 *  - accept: posted as printed. Printed figures that don't add up go in
 *    with the gap to Round-off, flagged figures_differ; a gap above ₹1
 *    needs a reason. A bill that still can't post (the item still
 *    missing, no year yet) is refused with the reason, and stays held.
 *  - reject: with a reason. Its number stays recorded, as printed and
 *    issued (Rule 46 never frees it); the rejection is what marks it
 *    cancelled, for GSTR-1 Table 13 (DocumentNumbering::cancel() is for
 *    numbers never recorded, the quarantine's).
 *
 * A decision is final: its unique key settles a race, never a row lock.
 */
final readonly class DeviceBillHolds
{
    public const REASON_MAX = 500;

    public function __construct(
        private DeviceShiftSettling $settling,
        private CounterHandovers $handovers,
        private PermissionCatalogue $catalogue,
        private DeviceBillPoster $poster,
        private AuditLogger $audit,
        private DatabaseManager $db,
    ) {}

    public function canDecide(User $user, Device $device): bool
    {
        return $this->handovers->canRecord($user, $device->branch);
    }

    /**
     * @throws AuthorizationException|FieldErrors|InvalidArgumentException with translated reasons
     */
    public function accept(User $actor, DeviceBillHold $hold, ?string $reason): BillPosting
    {
        $bill = DeviceBill::query()->findOrFail($hold->device_bill_id);
        $device = $this->deviceOf($bill);
        $this->assertCanDecide($actor, $device);
        $reason = self::reason($reason);

        $refusal = self::acceptRefusal($hold->reason);

        if ($refusal !== null) {
            throw FieldErrors::of('hold', $refusal);
        }

        return $this->deciding(function () use ($actor, $hold, $bill, $device, $reason): BillPosting {
            $this->assertUndecided($hold);

            try {
                $prepared = $this->poster->prepareAccepted($bill);
            } catch (InvalidArgumentException $e) {
                throw FieldErrors::of('hold', $e->getMessage());
            }

            if ($prepared->acceptedGapPaise > DeviceBillPoster::REASON_ABOVE_PAISE && $reason === null) {
                throw FieldErrors::of('reason', (string) __('The printed figures are ₹:gap from adding up. Give a reason to accept them; it is recorded in the audit log.', [
                    'gap' => Rupees::fromPaise($prepared->acceptedGapPaise),
                ]));
            }

            $this->decide($hold, $actor, DeviceBillHoldDecision::ACCEPTED, $reason);

            try {
                $posting = $this->poster->postPrepared($bill, $prepared);
            } catch (FieldErrors $e) {
                throw FieldErrors::of('hold', $e->getMessage());
            }

            $this->audit->record('sync.bill_accepted', $device, null, [
                'reason' => $reason,
                'gap_paise' => $prepared->acceptedGapPaise,
            ], [
                ...(RequestContext::fromRequest(request()) ?? []),
                'hold_id' => $hold->id,
                'device_bill_id' => $bill->id,
                'doc_type' => $bill->doc_type,
                'number' => $bill->number,
                'held_reason' => $hold->reason,
                'voucher_id' => $posting->voucherId,
            ], Actor::user($actor->id));

            return $posting;
        });
    }

    /**
     * Why a hold of this reason can only be rejected, or null when
     * accepting it may post it. The Devices page offers Accept only then.
     */
    public static function acceptRefusal(string $reason): ?string
    {
        return match ($reason) {
            DeviceBillHold::OLD_FORMAT => (string) __('This bill was sent before the bill format was fixed: it has no lines to post. Reject it, with the reason.'),
            DeviceBillHold::BILL_REJECTED => (string) __('Its bill was rejected, so this credit note can only be rejected too. Reject it, with the reason.'),
            // Posted notes stay in the books: nothing brings more of the bill back.
            DeviceBillHold::RETURN_EXCEEDS_SALE => (string) __('Accepting can’t post it: the bill’s credit notes in the books already return what is left of it. Reject it, with the reason.'),
            default => null,
        };
    }

    /**
     * @throws AuthorizationException|FieldErrors|InvalidArgumentException with translated reasons
     */
    public function reject(User $actor, DeviceBillHold $hold, string $reason): DeviceBillHoldDecision
    {
        $bill = DeviceBill::query()->findOrFail($hold->device_bill_id);
        $device = $this->deviceOf($bill);
        $this->assertCanDecide($actor, $device);
        $reason = self::reason($reason) ?? throw FieldErrors::of('reason', (string) __('Give a reason; it is recorded in the audit log.'));

        return $this->deciding(function () use ($actor, $hold, $bill, $device, $reason): DeviceBillHoldDecision {
            $this->assertUndecided($hold);
            $decision = $this->decide($hold, $actor, DeviceBillHoldDecision::REJECTED, $reason);

            $this->audit->record('sync.bill_rejected', $device, null, [
                'reason' => $reason,
            ], [
                ...(RequestContext::fromRequest(request()) ?? []),
                'hold_id' => $hold->id,
                'device_bill_id' => $bill->id,
                'doc_type' => $bill->doc_type,
                'number' => $bill->number,
                'held_reason' => $hold->reason,
            ], Actor::user($actor->id));

            return $decision;
        });
    }

    private static function reason(?string $reason): ?string
    {
        $reason = trim((string) $reason);

        if (mb_strlen($reason) > self::REASON_MAX) {
            throw FieldErrors::of('reason', (string) __('A reason is at most :count characters.', ['count' => self::REASON_MAX]));
        }

        return $reason === '' ? null : $reason;
    }

    private function decide(DeviceBillHold $hold, User $actor, string $decision, ?string $reason): DeviceBillHoldDecision
    {
        $row = new DeviceBillHoldDecision;
        $row->forceFill([
            'tenant_id' => $hold->tenant_id,
            'hold_id' => $hold->id,
            'decision' => $decision,
            'reason' => $reason,
            'decided_by' => $actor->id,
        ])->save();

        return $row;
    }

    private function deviceOf(DeviceBill $bill): Device
    {
        return Device::query()->with(['branch', 'counter.branch'])->findOrFail($bill->device_id);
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

    private function assertUndecided(DeviceBillHold $hold): void
    {
        if (DeviceBillHoldDecision::query()->where('hold_id', $hold->id)->exists()) {
            throw new InvalidArgumentException((string) __('This bill was already decided.'));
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
                throw new InvalidArgumentException((string) __('This bill was already decided.'));
            }

            throw $e;
        }

        // The decision may free a device shift's close to settle (S7b-3a).
        $this->settling->settleReady();

        return $decided;
    }
}
