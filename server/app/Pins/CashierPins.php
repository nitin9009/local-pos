<?php

declare(strict_types=1);

namespace App\Pins;

use App\Audit\Actor;
use App\Audit\AuditLogger;
use App\Audit\RequestContext;
use App\Authorization\Hierarchy;
use App\Authorization\TenantAccess;
use App\Counter\CounterAccess;
use App\Models\Branch;
use App\Models\CashierPin;
use App\Models\CounterSession;
use App\Models\Membership;
use App\Models\MembershipRole;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\DatabaseManager;
use InvalidArgumentException;

/**
 * Sets, resets, unlocks and changes cashier PINs (ADR 0023 §5). Admins act
 * through the People page with users.manage and the hierarchy; cashiers
 * change their own PIN at the counter. Every change is audited, never with
 * a PIN in it.
 */
final readonly class CashierPins
{
    /** How many earlier PINs a new one may not repeat. */
    public const REMEMBERED = 3;

    public function __construct(
        private PinHasher $hasher,
        private Hierarchy $hierarchy,
        private TenantAccess $access,
        private CounterAccess $counterAccess,
        private AuditLogger $audit,
        private DatabaseManager $db,
    ) {}

    /**
     * A new temporary PIN for $target, returned once. Valid for 24 hours,
     * must be changed at first use; clears any lock and ends the cashier's
     * open counter sessions.
     *
     * @throws AuthorizationException|InvalidArgumentException with a translated reason
     */
    public function issueTemporary(User $actor, Membership $target): string
    {
        $target = $this->fresh($target);
        $this->hierarchy->assertCanManageMember($actor, $target);
        $this->assertCashier($target);

        return $this->db->connection()->transaction(function () use ($actor, $target): string {
            [$pin, $created] = $this->setTemporary($actor, $target);

            $this->audit->record($created ? 'cashier.pin_set' : 'cashier.pin_reset', $target, null, null, [
                ...(RequestContext::fromRequest(request()) ?? []),
                'temporary' => true,
            ], Actor::user($actor->id));

            return $pin;
        });
    }

    /**
     * "Reset all PINs" (ADR 0023 §5): every cashier $actor may manage gets a
     * temporary PIN, every lock is cleared and every counter session in the
     * business ends. For a lost pepper, or the end of a rotation. Needs
     * users.manage for the whole business.
     *
     * @return list<array{name: string, pin: string}> sorted by name
     *
     * @throws AuthorizationException|InvalidArgumentException with a translated reason
     */
    public function resetAll(User $actor, string $reason): array
    {
        $reason = $this->validReason($reason);

        $tenantWide = array_filter(
            $this->access->assignmentsHolding($actor, 'users.manage'),
            fn (MembershipRole $assignment): bool => $assignment->isTenantWide(),
        );

        if ($tenantWide === []) {
            throw new AuthorizationException((string) __('Only someone who manages people for the whole business can reset all PINs.'));
        }

        $cashiers = Membership::query()
            ->where('status', Membership::STATUS_ACTIVE)
            ->with(['user:id,name,deactivated_at', 'assignments.role.permissions', 'assignments.branch', 'assignments.counter'])
            ->get()
            ->filter(fn (Membership $membership): bool => $this->counterAccess->isCashier($membership) && $this->manages($actor, $membership));

        return $this->db->connection()->transaction(function () use ($actor, $reason, $cashiers): array {
            $issued = [];

            foreach ($cashiers as $membership) {
                [$pin] = $this->setTemporary($actor, $membership, endSessions: false);
                $this->audit->record('cashier.pin_reset', $membership, null, null, ['temporary' => true, 'reset_all' => true], Actor::user($actor->id));
                $issued[] = ['name' => $membership->user->name ?? '', 'pin' => $pin];
            }

            $ended = CounterSession::query()->whereNull('ended_at')->update([
                'ended_at' => now(),
                'end_reason' => CounterSession::END_PIN_RESET,
                'updated_at' => now(),
            ]);

            $this->audit->record('cashier.pins_reset_all', null, null, ['cashiers' => count($issued), 'sessions_ended' => $ended], [
                ...(RequestContext::fromRequest(request()) ?? []),
                'reason' => $reason,
            ], Actor::user($actor->id));

            usort($issued, fn (array $a, array $b): int => strcasecmp($a['name'], $b['name']));

            return $issued;
        });
    }

    /**
     * Clears a cashier's lock and lock level at once (ADR 0023 §4).
     *
     * @throws AuthorizationException|InvalidArgumentException with a translated reason
     */
    public function unlock(User $actor, Membership $target): void
    {
        $target = $this->fresh($target);
        $this->hierarchy->assertCanManageMember($actor, $target);

        $pin = CashierPin::query()->where('membership_id', $target->id)->first();

        if ($pin === null || ($pin->locked_until === null && $pin->lock_level === 0 && $pin->failed_in_row === 0)) {
            throw new InvalidArgumentException((string) __('This PIN isn’t locked.'));
        }

        $this->db->connection()->transaction(function () use ($actor, $target, $pin): void {
            $old = ['lock_level' => $pin->lock_level, 'locked_until' => $pin->locked_until?->toIso8601String()];
            $pin->forceFill(['failed_in_row' => 0, 'lock_level' => 0, 'locked_until' => null])->save();

            $this->audit->record('cashier.pin_unlocked', $target, $old, null, RequestContext::fromRequest(request()), Actor::user($actor->id));
        });
    }

    /**
     * The cashier's own change at the counter: the current PIN, then a new
     * one that passes the policy and isn't one of the last 3.
     *
     * @param  list<string>  $reservedCodes
     *
     * @throws InvalidArgumentException with a translated reason
     */
    public function change(Membership $membership, CounterSession $session, string $current, string $new, array $reservedCodes): CashierPin
    {
        $pin = CashierPin::query()->where('membership_id', $membership->id)->firstOrFail();

        if (! $this->hasher->check($membership->id, $current, $pin->pin_hash, $pin->pepper_version)) {
            throw new InvalidArgumentException((string) __('Your current PIN is wrong.'));
        }

        PinPolicy::assertAcceptable($new, $reservedCodes);
        $this->assertNotRecent($membership->id, $pin, $new);

        return $this->db->connection()->transaction(function () use ($membership, $session, $pin, $new): CashierPin {
            $hashed = $this->hasher->make($membership->id, $new);

            $pin->forceFill([
                'previous_pins' => $this->remember($pin),
                'pin_hash' => $hashed['hash'],
                'pepper_version' => $hashed['version'],
                'pin_version' => $pin->pin_version + 1,
                'must_change' => false,
                'temporary_expires_at' => null,
                'set_by' => $membership->user_id,
                'set_at' => now(),
            ])->save();

            $session->forceFill(['must_change' => false])->save();

            $this->audit->record('cashier.pin_changed', $membership, null, ['pin_version' => $pin->pin_version], RequestContext::fromRequest(request()), Actor::user($membership->user_id, $session->device_id));

            return $pin;
        });
    }

    /**
     * Sets a temporary PIN; returns it and whether the PIN row is new.
     *
     * @return array{string, bool}
     */
    private function setTemporary(User $actor, Membership $target, bool $endSessions = true): array
    {
        $pin = CashierPin::query()->where('membership_id', $target->id)->lockForUpdate()->first();
        $created = $pin === null;
        $pin ??= new CashierPin;

        $branches = Branch::query()->get(['id', 'tenant_id', 'company_id', 'code']);
        $reserved = $this->counterAccess->reservedCodes($target, $branches);

        do {
            $temporary = PinPolicy::generate($reserved);
        } while (! $created && $this->isRecent($target->id, $pin, $temporary));

        $hashed = $this->hasher->make($target->id, $temporary);

        $pin->forceFill([
            'membership_id' => $target->id,
            'previous_pins' => $created ? [] : $this->remember($pin),
            'pin_hash' => $hashed['hash'],
            'pepper_version' => $hashed['version'],
            'pin_version' => $created ? 1 : $pin->pin_version + 1,
            'must_change' => true,
            'temporary_expires_at' => CarbonImmutable::now()->addHours((int) config('pins.temporary_hours', 24)),
            'set_by' => $actor->id,
            'set_at' => now(),
            'failed_in_row' => 0,
            'lock_level' => 0,
            'locked_until' => null,
        ])->save();

        if ($endSessions) {
            CounterSession::query()->where('membership_id', $target->id)->whereNull('ended_at')->update([
                'ended_at' => now(),
                'end_reason' => CounterSession::END_PIN_RESET,
                'updated_at' => now(),
            ]);
        }

        return [$temporary, $created];
    }

    /**
     * The current hash first, then the earlier ones, at most REMEMBERED.
     *
     * @return list<array{hash: string, pepper_version: int}>
     */
    private function remember(CashierPin $pin): array
    {
        return array_slice([
            ['hash' => $pin->pin_hash, 'pepper_version' => $pin->pepper_version],
            ...$pin->previous_pins,
        ], 0, self::REMEMBERED);
    }

    private function isRecent(string $membershipId, CashierPin $pin, string $candidate): bool
    {
        foreach ($this->remember($pin) as $old) {
            if ($this->hasher->check($membershipId, $candidate, $old['hash'], $old['pepper_version'])) {
                return true;
            }
        }

        return false;
    }

    private function assertNotRecent(string $membershipId, CashierPin $pin, string $candidate): void
    {
        if ($this->isRecent($membershipId, $pin, $candidate)) {
            throw new InvalidArgumentException((string) __('Choose a PIN you haven’t used for your last 3 PINs.'));
        }
    }

    private function assertCashier(Membership $target): void
    {
        if (! $target->isActive() || ! $this->counterAccess->isCashier($target)) {
            throw new InvalidArgumentException((string) __('Only an active person with a counter role can have a PIN.'));
        }
    }

    private function manages(User $actor, Membership $membership): bool
    {
        try {
            $this->hierarchy->assertCanManageMember($actor, $membership);

            return true;
        } catch (AuthorizationException) {
            return false;
        }
    }

    private function fresh(Membership $membership): Membership
    {
        return $this->access->load($membership->user_id)
            ?? throw new InvalidArgumentException((string) __('This membership no longer exists.'));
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
