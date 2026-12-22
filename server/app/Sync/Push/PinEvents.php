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
 * PIN events a counter recorded offline (ADR 0023 §6, ADR 0039): wrong
 * PINs, locks, and offline sessions started and ended. Audited with the
 * device as actor, its sequence number, the counter's own time (marked as
 * device time, never trusted) and the time the server received it. A PIN
 * is never sent, logged or audited.
 */
final readonly class PinEvents
{
    /** The event a counter sends => the audit action. */
    public const ACTIONS = [
        'failed' => 'cashier.pin_failed_offline',
        'locked' => 'cashier.pin_locked_offline',
        'session_started' => 'counter_session.started_offline',
        'session_ended' => 'counter_session.ended_offline',
    ];

    public function __construct(private AuditLogger $audit) {}

    /**
     * @param  array<string, Membership>  $memberships  those the batch names, by ID
     */
    public function record(Device $device, SyncEntry $entry, PushEntry $pushed, array $memberships, CarbonImmutable $receivedAt): EntryOutcome
    {
        $event = $pushed->data['event'] ?? null;
        $membershipId = $pushed->data['membership_id'] ?? null;
        $sessionId = $pushed->data['session_id'] ?? null;

        if (! is_string($event) || ! isset(self::ACTIONS[$event])) {
            return EntryOutcome::held(SyncHeldEntry::INVALID_ENTRY, (string) __('A PIN event is one of: failed, locked, session_started, session_ended.'));
        }

        if (! is_string($membershipId) || ! Str::isUuid($membershipId) || ($sessionId !== null && (! is_string($sessionId) || ! Str::isUuid($sessionId)))) {
            return EntryOutcome::held(SyncHeldEntry::INVALID_ENTRY, (string) __('A PIN event names the cashier’s membership, and its session by UUID.'));
        }

        if ($pushed->deviceTime === null) {
            return EntryOutcome::held(SyncHeldEntry::INVALID_ENTRY, (string) __('A PIN event needs the counter’s time.'));
        }

        $membership = $memberships[strtolower($membershipId)] ?? null;

        $this->audit->record(self::ACTIONS[$event], $membership ?? $device, null, null, [
            'entry_id' => $entry->id,
            'seq' => $entry->seq,
            'device_time' => $pushed->deviceTime->toIso8601String(),
            'received_at' => $receivedAt->toIso8601String(),
            'membership_id' => strtolower($membershipId),
            'session_id' => $sessionId,
            'counter_id' => $device->counter_id,
            'offline' => true,
        ], Actor::device($device->id));

        return EntryOutcome::stored();
    }
}
