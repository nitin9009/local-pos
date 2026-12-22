<?php

declare(strict_types=1);

namespace App\Devices;

use App\Audit\Actor;
use App\Audit\AuditLogger;
use App\Audit\RequestContext;
use App\Counter\CounterSessions;
use App\Models\Counter;
use App\Models\CounterSession;
use App\Models\Device;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\DatabaseManager;
use InvalidArgumentException;

/**
 * Approves, rejects and revokes devices (ADR 0022). Each needs
 * devices.manage at the device's branch and is audited.
 */
final readonly class DeviceService
{
    /** Characters of the fingerprint the approver types from the device's screen. */
    public const CONFIRM_LENGTH = 4;

    public function __construct(
        private DeviceAuthorization $authorization,
        private AuditLogger $audit,
        private DatabaseManager $db,
    ) {}

    /**
     * Approving needs the first characters of the fingerprint the device
     * shows, typed in: proof that the approver looked at the device that
     * holds the key, not just at the list.
     *
     * @throws AuthorizationException|InvalidArgumentException with a translated reason
     */
    public function approve(User $actor, Device $device, string $fingerprintStart): Device
    {
        $this->authorization->assertCanManage($actor, $device->branch);

        if (! $device->isPending()) {
            throw new InvalidArgumentException((string) __('Only a device waiting for approval can be approved.'));
        }

        $typed = DeviceEnrolments::normalize($fingerprintStart);

        if (strlen($typed) !== self::CONFIRM_LENGTH || ! hash_equals(substr($device->key_fingerprint, 0, self::CONFIRM_LENGTH), $typed)) {
            throw new InvalidArgumentException((string) __('Those characters don’t match this device’s key. Check the code shown on the device.'));
        }

        if ($device->counter !== null && $device->counter->isArchived()) {
            throw new InvalidArgumentException((string) __('This counter is archived.'));
        }

        // A web counter's numbers come from the server: never a device's too.
        if ($device->counter !== null && $device->counter->isWeb()) {
            throw new InvalidArgumentException((string) __('This is a web counter: it bills in the browser at /counter, without a PC to sign up. For the counter app, create a counter of that kind.'));
        }

        return $this->db->connection()->transaction(function () use ($actor, $device): Device {
            if ($device->counter !== null) {
                $this->assertCounterFree($device->counter, $device);
            }

            $device->forceFill([
                'status' => Device::STATUS_ACTIVE,
                'approved_at' => now(),
                'approved_by' => $actor->id,
            ])->save();

            $this->audit->record('device.approved', $device, ['status' => Device::STATUS_PENDING], ['status' => Device::STATUS_ACTIVE], [
                ...(RequestContext::fromRequest(request()) ?? []),
                'key_fingerprint' => $device->key_fingerprint,
            ], Actor::user($actor->id));

            return $device;
        });
    }

    /**
     * @throws AuthorizationException|InvalidArgumentException with a translated reason
     */
    public function reject(User $actor, Device $device, string $reason): Device
    {
        $this->authorization->assertCanManage($actor, $device->branch);
        $reason = $this->validReason($reason);

        if (! $device->isPending()) {
            throw new InvalidArgumentException((string) __('Only a device waiting for approval can be rejected.'));
        }

        return $this->db->connection()->transaction(function () use ($actor, $device, $reason): Device {
            $device->forceFill([
                'status' => Device::STATUS_REJECTED,
                'rejected_at' => now(),
                'rejected_by' => $actor->id,
                'rejection_reason' => $reason,
                'nonce_hash' => null,
                'nonce_expires_at' => null,
            ])->save();

            $this->audit->record('device.rejected', $device, ['status' => Device::STATUS_PENDING], ['status' => Device::STATUS_REJECTED], [
                ...(RequestContext::fromRequest(request()) ?? []),
                'reason' => $reason,
            ], Actor::user($actor->id));

            return $device;
        });
    }

    /**
     * Ends an approved device at once: its tokens are deleted and its counter
     * sessions ended in the same transaction, so its next request is
     * refused. It can't be approved again; it signs up again with a new key.
     *
     * @throws AuthorizationException|InvalidArgumentException with a translated reason
     */
    public function revoke(User $actor, Device $device, string $reason): Device
    {
        $this->authorization->assertCanManage($actor, $device->branch);
        $reason = $this->validReason($reason);

        if (! $device->isActive()) {
            throw new InvalidArgumentException((string) __('Only an approved device can be revoked.'));
        }

        return $this->db->connection()->transaction(function () use ($actor, $device, $reason): Device {
            $device->forceFill([
                'status' => Device::STATUS_REVOKED,
                'revoked_at' => now(),
                'revoked_by' => $actor->id,
                'revocation_reason' => $reason,
                'nonce_hash' => null,
                'nonce_expires_at' => null,
            ])->save();

            $tokens = $device->tokens()->delete();
            $sessions = CounterSessions::endForDevice($device, CounterSession::END_DEVICE_REVOKED);

            $this->audit->record('device.revoked', $device, ['status' => Device::STATUS_ACTIVE], ['status' => Device::STATUS_REVOKED], [
                ...(RequestContext::fromRequest(request()) ?? []),
                'reason' => $reason,
                'tokens_deleted' => $tokens,
                'counter_sessions_ended' => $sessions,
            ], Actor::user($actor->id));

            return $device;
        });
    }

    /**
     * A counter has one approved device at a time, because its device
     * numbers its bills (ADR 0037): two PCs offline on one counter would
     * print the same numbers. A replacement is approved only after the old
     * device is revoked and an Admin has recorded its last numbers. The
     * counter's row is locked, so two approvals can't both pass.
     *
     * @throws InvalidArgumentException with a translated reason
     */
    private function assertCounterFree(Counter $counter, Device $device): void
    {
        Counter::query()->whereKey($counter->id)->lockForUpdate()->first();

        $active = Device::query()
            ->where('counter_id', $counter->id)
            ->where('status', Device::STATUS_ACTIVE)
            ->whereKeyNot($device->id)
            ->first();

        if ($active !== null) {
            throw new InvalidArgumentException((string) __('Counter :counter already has an approved device, :device. A counter has one device at a time: revoke :device first, then record its last numbers.', [
                'counter' => $counter->name,
                'device' => $active->name,
            ]));
        }

        $replaced = CounterHandovers::awaitingFor($counter);

        if ($replaced !== null) {
            throw new InvalidArgumentException((string) __('Record the last numbers :device printed before approving its replacement.', ['device' => $replaced->name]));
        }
    }

    private function validReason(string $reason): string
    {
        $reason = trim($reason);

        if ($reason === '' || mb_strlen($reason) > 500) {
            throw new InvalidArgumentException((string) __('Give a reason; it is recorded in the audit log.'));
        }

        return $reason;
    }
}
