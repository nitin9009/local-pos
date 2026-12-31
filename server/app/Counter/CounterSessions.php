<?php

declare(strict_types=1);

namespace App\Counter;

use App\Audit\Actor;
use App\Audit\AuditLogger;
use App\Audit\RequestContext;
use App\Authorization\TenantAccess;
use App\Models\CashierPin;
use App\Models\Counter;
use App\Models\CounterSession;
use App\Models\Device;
use App\Models\Membership;
use App\Notices\Notices;
use App\Pins\PinHasher;
use Carbon\CarbonImmutable;
use Illuminate\Cache\RateLimiter;
use Illuminate\Database\DatabaseManager;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use LogicException;

/**
 * PIN sign-in and counter sessions (ADR 0023 §3, §4).
 *
 * A cashier signs in on an approved device of a counter where one of their
 * roles applies. The session belongs to that device, carries only counter
 * permissions, ends after 5 idle minutes or 12 hours, and is checked again
 * on every request. Wrong PINs lock the cashier (5 in a row: 5 minutes,
 * doubling up to an hour) and pause the device (10 in 15 minutes).
 */
final readonly class CounterSessions
{
    /** last_activity_at is written at most this often. */
    public const TOUCH_SECONDS = 30;

    /** This many locks for one cashier within 24 hours alert the business's Admins. */
    public const ALERT_LOCKOUTS = 3;

    public function __construct(
        private TenantAccess $access,
        private CounterAccess $counterAccess,
        private PinHasher $hasher,
        private RateLimiter $limiter,
        private AuditLogger $audit,
        private DatabaseManager $db,
        private Notices $notices,
    ) {}

    /**
     * Who may sign in at the device's counter, by name.
     *
     * With $withRights, as the pull sends them (A7-0): each also with the
     * counter permissions and limits their roles give them there, as a
     * sign-in would, so a counter offline holds a cashier to today's rights
     * and return limit, not to those of their last online sign-in. The
     * sign-in list, before any PIN, never carries them.
     *
     * @return list<array{membership_id: string, name: string, has_pin: bool, pin_version: int|null, permissions?: list<string>, limits?: array<string, int|bool>}>
     */
    public function cashiersFor(Device $device, bool $withRights = false): array
    {
        $counter = $this->counterOf($device);

        $members = Membership::query()
            ->where('status', Membership::STATUS_ACTIVE)
            ->with(['user:id,name,deactivated_at', 'assignments.role.permissions', 'assignments.branch', 'assignments.counter'])
            ->get()
            ->filter(fn (Membership $membership): bool => ($membership->user?->isActive() ?? false)
                && $this->counterAccess->mayUse($membership, $counter));

        $pins = CashierPin::query()->whereIn('membership_id', $members->modelKeys())->get(['membership_id', 'pin_version'])->keyBy('membership_id');

        return array_values($members
            ->sortBy(fn (Membership $membership): string => mb_strtolower($membership->user->name ?? ''))
            ->map(fn (Membership $membership): array => [
                'membership_id' => $membership->id,
                'name' => $membership->user->name ?? '',
                'has_pin' => $pins->has($membership->id),
                'pin_version' => $pins->get($membership->id)?->pin_version,
                ...($withRights ? [
                    'permissions' => $this->counterAccess->permissionsAt($membership, $counter),
                    'limits' => $this->counterAccess->limitsAt($membership, $counter),
                    // The pay-outs the app may offer them (A8-0).
                    'pay_outs' => $this->counterAccess->payOutRightsAt($membership, $counter),
                ] : []),
            ])->values()->all());
    }

    /**
     * Signs a cashier in; returns the session token once.
     *
     * @return array{token: string, session: CounterSession, permissions: list<string>, limits: array<string, int|bool>}
     *
     * @throws CounterRefused
     */
    public function signIn(Device $device, string $membershipId, string $pin, ?string $ip): array
    {
        $deviceKey = 'counter-pin-device:'.$device->id;
        $maxFailures = (int) config('pins.device_failures', 10);

        if ($this->limiter->tooManyAttempts($deviceKey, $maxFailures)) {
            throw CounterRefused::paused($this->limiter->availableIn($deviceKey));
        }

        $counter = $this->counterOf($device);
        $membership = Str::isUuid($membershipId) ? $this->access->loadMembership($membershipId) : null;
        $eligible = $membership !== null
            && $membership->isActive()
            && ($membership->user?->isActive() ?? false)
            && $this->counterAccess->mayUse($membership, $counter);
        $row = $eligible ? CashierPin::query()->where('membership_id', $membershipId)->first() : null;

        if ($row !== null && $row->isLocked()) {
            throw CounterRefused::locked((int) now()->diffInSeconds($row->locked_until, true));
        }

        $matches = $row !== null
            ? $this->hasher->check($membershipId, $pin, $row->pin_hash, $row->pepper_version)
            : $this->refuseInConstantTime();

        if (! $matches || $row === null) {
            $this->recordFailure($device, $deviceKey, $row, $membership);

            throw CounterRefused::failed();
        }

        if ($row->isTemporaryExpired()) {
            throw CounterRefused::temporaryExpired();
        }

        return $this->db->connection()->transaction(fn (): array => $this->open($device, $counter, $membership, $row, $pin, $ip));
    }

    /**
     * The open session named by the X-Counter-Session header, for this
     * device, after the idle, absolute and access checks. A failed check
     * ends the session with its reason.
     *
     * @throws CounterRefused
     */
    public function authenticate(Device $device, string $header): CounterSession
    {
        [$id, $secret] = array_pad(explode('|', $header, 2), 2, '');

        if (! Str::isUuid($id) || $secret === '') {
            throw CounterRefused::session();
        }

        $session = CounterSession::query()->find($id);

        if ($session === null || $session->device_id !== $device->id || ! $session->isOpen() || ! hash_equals($session->token_hash, hash('sha256', $secret))) {
            throw CounterRefused::session();
        }

        $now = CarbonImmutable::now();
        $idleLimit = $session->last_activity_at->addMinutes((int) config('pins.idle_minutes', 5));

        $ending = match (true) {
            $now->greaterThan($idleLimit) => CounterSession::END_IDLE,
            $now->greaterThan($session->expires_at) => CounterSession::END_EXPIRED,
            default => null,
        };

        $membership = $ending === null ? $this->access->loadMembership($session->membership_id) : null;

        if ($ending === null && ($membership === null || ! $membership->isActive() || ! ($membership->user?->isActive() ?? false)
            || ! $this->counterAccess->mayUse($membership, $this->counterOf($device)))) {
            $ending = CounterSession::END_ACCESS_REMOVED;
        }

        if ($ending !== null) {
            $this->end($session, $ending);

            throw CounterRefused::session();
        }

        if ($session->last_activity_at->diffInSeconds($now, true) >= self::TOUCH_SECONDS) {
            CounterSession::query()->whereKey($session->id)->toBase()->update(['last_activity_at' => $now]);
        }

        $session->setRelation('membership', $membership);

        return $session;
    }

    public function end(CounterSession $session, string $reason): void
    {
        if (! $session->isOpen()) {
            return;
        }

        $this->db->connection()->transaction(function () use ($session, $reason): void {
            $session->forceFill(['ended_at' => now(), 'end_reason' => $reason])->save();

            $this->audit->record('counter_session.ended', $session, null, ['reason' => $reason], null, Actor::device($session->device_id));
        });
    }

    /**
     * Ends every open session on $device, for a revoke (ADR 0022 §5).
     */
    public static function endForDevice(Device $device, string $reason): int
    {
        return CounterSession::query()->where('device_id', $device->id)->whereNull('ended_at')->update([
            'ended_at' => now(),
            'end_reason' => $reason,
            'updated_at' => now(),
        ]);
    }

    /**
     * @return list<string>
     */
    public function permissions(CounterSession $session, Device $device): array
    {
        return $this->counterAccess->permissionsAt($session->membership, $this->counterOf($device));
    }

    /**
     * @return array<string, int|bool>
     */
    public function limits(CounterSession $session, Device $device): array
    {
        return $this->counterAccess->limitsAt($session->membership, $this->counterOf($device));
    }

    /**
     * @return array{token: string, session: CounterSession, permissions: list<string>, limits: array<string, int|bool>}
     */
    private function open(Device $device, Counter $counter, Membership $membership, CashierPin $row, string $pin, ?string $ip): array
    {
        $changes = ['failed_in_row' => 0, 'lock_level' => 0, 'locked_until' => null];

        // Moved to the current pepper at the first successful sign-in (ADR 0023 §2).
        if ($this->hasher->needsRehash($row->pepper_version)) {
            $hashed = $this->hasher->make($membership->id, $pin);
            $changes += ['pin_hash' => $hashed['hash'], 'pepper_version' => $hashed['version']];
        }

        $row->forceFill($changes)->save();

        $secret = Str::random(48);
        $now = CarbonImmutable::now();

        $session = new CounterSession;
        $session->forceFill([
            'device_id' => $device->id,
            'membership_id' => $membership->id,
            'token_hash' => hash('sha256', $secret),
            'must_change' => $row->must_change,
            'started_at' => $now,
            'last_activity_at' => $now,
            'expires_at' => $now->addHours((int) config('pins.absolute_hours', 12)),
        ])->save();
        $session->setRelation('membership', $membership);

        $this->audit->record('counter_session.started', $session, null, [
            'membership_id' => $membership->id,
            'counter_id' => $counter->id,
            'must_change' => $row->must_change,
        ], [...(RequestContext::fromRequest(request()) ?? []), 'ip' => $ip], Actor::user($membership->user_id, $device->id));

        return [
            'token' => $session->id.'|'.$secret,
            'session' => $session,
            'permissions' => $this->counterAccess->permissionsAt($membership, $counter),
            'limits' => $this->counterAccess->limitsAt($membership, $counter),
        ];
    }

    /**
     * Counts a failure: on the device always; on the cashier's PIN row when
     * there is one (5 in a row lock it, doubling per repeat up to an hour).
     */
    private function recordFailure(Device $device, string $deviceKey, ?CashierPin $row, ?Membership $membership): void
    {
        $pauseSeconds = 60 * (int) config('pins.pause_minutes', 15);
        $attempts = $this->limiter->hit($deviceKey, $pauseSeconds);

        if ($attempts === (int) config('pins.device_failures', 10)) {
            $this->audit->record('device.pin_entry_paused', $device, null, ['minutes' => intdiv($pauseSeconds, 60)], null, Actor::device($device->id));
        }

        Log::info('Counter PIN sign-in failed', ['device_id' => $device->id, 'known_cashier' => $row !== null]);

        if ($row === null || $membership === null) {
            return;
        }

        $this->db->connection()->transaction(function () use ($device, $row, $membership): void {
            $locked = CashierPin::query()->whereKey($row->id)->lockForUpdate()->firstOrFail();
            $failed = $locked->failed_in_row + 1;

            if ($failed < (int) config('pins.lock_after', 5)) {
                $locked->forceFill(['failed_in_row' => $failed])->save();

                return;
            }

            $minutes = min(
                (int) config('pins.lock_minutes', 5) * (2 ** $locked->lock_level),
                (int) config('pins.max_lock_minutes', 60),
            );

            $locked->forceFill([
                'failed_in_row' => 0,
                'lock_level' => $locked->lock_level + 1,
                'locked_until' => now()->addMinutes($minutes),
            ])->save();

            $this->audit->record('cashier.pin_locked', $membership, null, [
                'lock_level' => $locked->lock_level,
                'minutes' => $minutes,
            ], null, Actor::device($device->id));

            $this->alertOnRepeatedLocks($membership, $device);
        });
    }

    /**
     * The 3rd lock of one cashier within 24 hours notifies every Admin of the
     * business in-app and is audited; at most once per cashier per 24 hours
     * (ADR 0023 amendment). Counted from the audit chain by subject and time,
     * which the audit_log subject index serves.
     */
    private function alertOnRepeatedLocks(Membership $membership, Device $device): void
    {
        $since = now()->subDay();
        $recent = fn (string $action) => $this->db->connection()->table('audit_log')
            ->where('subject_id', $membership->id)
            ->where('occurred_at', '>=', $since)
            ->where('action', $action);

        $locks = $recent('cashier.pin_locked')->count();

        if ($locks < self::ALERT_LOCKOUTS || $recent('cashier.pin_lockout_alert')->exists()) {
            return;
        }

        $notified = $this->notices->toAdmins(Notices::CASHIER_LOCKOUTS, [
            'membership_id' => $membership->id,
            'name' => $membership->user->name ?? '',
            'locks' => $locks,
        ]);

        $this->audit->record('cashier.pin_lockout_alert', $membership, null, [
            'locks' => $locks,
            'admins_notified' => $notified,
        ], null, Actor::device($device->id));
    }

    /** No PIN to compare: spend the same time as a wrong one, then refuse. */
    private function refuseInConstantTime(): bool
    {
        $this->hasher->spendTime();

        return false;
    }

    private function counterOf(Device $device): Counter
    {
        $device->loadMissing('counter.branch');

        return $device->counter ?? throw new LogicException('PIN sign-in needs a counter device.');
    }
}
