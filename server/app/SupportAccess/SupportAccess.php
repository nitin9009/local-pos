<?php

declare(strict_types=1);

namespace App\SupportAccess;

use App\Audit\Actor;
use App\Audit\AuditLogger;
use App\Audit\PlatformAuditLogger;
use App\Audit\RequestContext;
use App\Authorization\TenantAccess;
use App\Models\SupportElevation;
use App\Models\SupportSession;
use App\Models\Tenant;
use App\Models\User;
use App\Notices\Notices;
use App\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\Request;
use InvalidArgumentException;
use LogicException;

/**
 * Super Admin support access (ADR 0024). The one way support sessions and
 * write elevations are requested, approved, denied, entered, used and
 * ended. Everything is audited in the business's own chain, and the
 * lifecycle in the platform chain too; the owner is told in the app.
 *
 * Methods that act inside a business expect its tenant context to be set,
 * except request(), which sets it.
 */
final readonly class SupportAccess
{
    public const MIN_REASON = 20;

    public const MAX_REASON = 500;

    public function __construct(
        private TenantContext $tenants,
        private TenantAccess $access,
        private SupportPermissions $permissions,
        private AuditLogger $audit,
        private PlatformAuditLogger $platformAudit,
        private Notices $notices,
        private DatabaseManager $db,
    ) {}

    /**
     * A Super Admin asks to read $tenant for $minutes.
     *
     * @throws AuthorizationException|InvalidArgumentException with a translated reason
     */
    public function request(User $superAdmin, Tenant $tenant, string $reason, int $minutes): SupportSession
    {
        $this->assertSuperAdmin($superAdmin);
        $reason = self::validReason($reason);
        $minutes = self::validMinutes($minutes, 'read_minutes');

        if ($tenant->status !== Tenant::STATUS_ACTIVE) {
            throw new InvalidArgumentException((string) __('This business is not active.'));
        }

        return $this->tenants->run($tenant, fn (): SupportSession => $this->db->connection()->transaction(function () use ($superAdmin, $tenant, $reason, $minutes): SupportSession {
            $this->assertRequestLimits();

            $now = CarbonImmutable::now();
            $session = new SupportSession;
            $session->forceFill([
                'requested_by' => $superAdmin->id,
                'reason' => $reason,
                'minutes' => $minutes,
                'status' => SupportSession::STATUS_REQUESTED,
                'requested_at' => $now,
                'request_expires_at' => $now->addHours((int) config('support.request_hours', 24)),
            ])->save();

            $this->audit->record('support.requested', $session, null, ['reason' => $reason, 'minutes' => $minutes], RequestContext::fromRequest(request()), Actor::support($superAdmin->id));
            $this->platform('support.requested', $superAdmin, $tenant, ['session_id' => $session->id, 'minutes' => $minutes, 'reason' => $reason, 'request_expires_at' => $session->request_expires_at->toIso8601String()]);
            $this->notices->toOwner(Notices::SUPPORT_REQUESTED, ['name' => $superAdmin->name, 'minutes' => $minutes, 'reason' => $reason]);

            return $session;
        }));
    }

    /**
     * The owner approves. The window starts now.
     *
     * @throws AuthorizationException|InvalidArgumentException with a translated reason
     */
    public function approve(User $owner, SupportSession $session): SupportSession
    {
        $this->assertOwnerDeciding($owner, $session->requested_by);

        if (! $session->isPending()) {
            throw new InvalidArgumentException((string) __('This request is no longer waiting for approval.'));
        }

        return $this->db->connection()->transaction(function () use ($owner, $session): SupportSession {
            $now = CarbonImmutable::now();
            $session->forceFill([
                'status' => SupportSession::STATUS_APPROVED,
                'approved_by' => $owner->id,
                'approved_at' => $now,
                'access_until' => $now->addMinutes($session->minutes),
            ])->save();

            $this->audit->record('support.approved', $session, null, ['access_until' => $session->access_until?->toIso8601String()], RequestContext::fromRequest(request()), Actor::user($owner->id));
            $this->platform('support.approved', $owner, null, ['session_id' => $session->id, 'access_until' => $session->access_until?->toIso8601String()]);

            return $session;
        });
    }

    /**
     * @throws AuthorizationException|InvalidArgumentException with a translated reason
     */
    public function deny(User $owner, SupportSession $session, string $reason): SupportSession
    {
        $this->assertOwnerDeciding($owner, $session->requested_by);
        $reason = self::validReason($reason, minimum: 1);

        if (! $session->isPending()) {
            throw new InvalidArgumentException((string) __('This request is no longer waiting for approval.'));
        }

        return $this->db->connection()->transaction(function () use ($owner, $session, $reason): SupportSession {
            $session->forceFill([
                'status' => SupportSession::STATUS_DENIED,
                'denied_by' => $owner->id,
                'denied_at' => now(),
                'denial_reason' => $reason,
            ])->save();

            $this->audit->record('support.denied', $session, null, null, [...(RequestContext::fromRequest(request()) ?? []), 'reason' => $reason], Actor::user($owner->id));
            $this->platform('support.denied', $owner, null, ['session_id' => $session->id]);

            return $session;
        });
    }

    /**
     * Ends a session, and its write access, now. By the Super Admin it
     * belongs to, or by someone in the business with support.view (the
     * route checks that): ending only takes access away.
     *
     * @throws InvalidArgumentException with a translated reason
     */
    public function end(User $actor, SupportSession $session, ?string $reason = null): SupportSession
    {
        if (! $session->isPending() && ! $session->isOpen()) {
            throw new InvalidArgumentException((string) __('This support session has already ended.'));
        }

        $bySupport = $actor->id === $session->requested_by;

        return $this->db->connection()->transaction(function () use ($actor, $session, $reason, $bySupport): SupportSession {
            $this->close($session, SupportSession::STATUS_ENDED, $actor->id, $reason);
            $this->endElevations($session, $actor->id);

            $this->audit->record('support.ended', $session, null, null, [...(RequestContext::fromRequest(request()) ?? []), 'reason' => $reason], $bySupport ? Actor::support($actor->id) : Actor::user($actor->id));
            $this->platform('support.ended', $actor, null, ['session_id' => $session->id]);
            $this->notices->toOwner(Notices::SUPPORT_ENDED, ['name' => $session->requester->name ?? '', 'how' => 'ended']);

            return $session;
        });
    }

    /**
     * The session $superAdmin may be in now, with its current elevations,
     * or null. Run inside the session's business.
     *
     * @return array{SupportSession, list<SupportElevation>}|null
     */
    public function current(User $superAdmin, string $sessionId): ?array
    {
        if (! $superAdmin->is_super_admin || ! $superAdmin->isActive()) {
            return null;
        }

        $session = SupportSession::query()->with('requester:id,name')->find($sessionId);

        if ($session === null || $session->requested_by !== $superAdmin->id || ! $session->isOpen()) {
            return null;
        }

        $elevations = array_values(SupportElevation::query()
            ->where('support_session_id', $session->id)
            ->where('status', SupportSession::STATUS_APPROVED)
            ->where('access_until', '>', now())
            ->get()
            ->all());

        return [$session, $elevations];
    }

    /**
     * The Super Admin enters the business: recorded and told to the owner.
     *
     * @throws AuthorizationException|InvalidArgumentException with a translated reason
     */
    public function enter(User $superAdmin, SupportSession $session): void
    {
        if ($session->requested_by !== $superAdmin->id || ! $session->isOpen()) {
            throw new InvalidArgumentException((string) __('This support session isn’t open.'));
        }

        $this->db->connection()->transaction(function () use ($superAdmin, $session): void {
            $session->forceFill(['last_entered_at' => now()])->save();

            $this->audit->record('support.entered', $session, null, null, RequestContext::fromRequest(request()), Actor::support($superAdmin->id));
            $this->platform('support.entered', $superAdmin, null, ['session_id' => $session->id]);
            $this->notices->toOwner(Notices::SUPPORT_ENTERED, ['name' => $superAdmin->name]);
        });
    }

    /**
     * One request in support mode, recorded before it is handled.
     */
    public function recordAccess(SupportSession $session, Request $request): void
    {
        $this->audit->record('support.access', $session, null, null, [
            'method' => $request->method(),
            'route' => $request->route()?->getName(),
            'partial' => $request->headers->has('X-Inertia-Partial-Data'),
        ], Actor::support($session->requested_by));
    }

    /**
     * A request refused in support mode (403): the route, the method and
     * the first permission the Gate refused. Never the request's body.
     */
    public function recordDenied(SupportSession $session, Request $request, ?string $permission): void
    {
        $this->audit->record('support.denied', $session, null, null, [
            'method' => $request->method(),
            'route' => $request->route()?->getName(),
            'permission' => $permission,
        ], Actor::support($session->requested_by));
    }

    /**
     * Why $superAdmin can no longer be in this session, in a sentence they
     * can read. Run inside the session's business.
     */
    public function whyClosed(User $superAdmin, string $sessionId, ?Tenant $tenant): string
    {
        if ($tenant === null || $tenant->status !== Tenant::STATUS_ACTIVE) {
            return (string) __('That business is no longer active, so support access has ended.');
        }

        $session = SupportSession::query()->with(['requester:id,name', 'ender:id,name'])->find($sessionId);

        if ($session === null || $session->requested_by !== $superAdmin->id) {
            return (string) __('Support access to that business has ended.');
        }

        return $this->endNote($session, $superAdmin) ?? (string) __('Support access to that business has ended.');
    }

    /**
     * Who ended a session, or why it ran out, as $viewer reads it; null
     * while it is still pending or open. The same words as the message the
     * Super Admin sees when support mode ends. Expects requester and ender
     * loaded (no query here).
     */
    public function endNote(SupportSession $session, User $viewer): ?string
    {
        if ($session->status === SupportSession::STATUS_ENDED) {
            if ($session->ended_by !== null && $session->ended_by === $viewer->id) {
                return (string) __('You ended this support session.');
            }

            if ($session->ended_by === $session->requested_by) {
                return (string) __(':name ended this support session.', ['name' => $session->requester->name ?? '']);
            }

            $name = $session->ender?->name;

            return $name !== null
                ? (string) __(':name at the business ended this support session.', ['name' => $name])
                : (string) __('The business ended this support session.');
        }

        if ($session->isPending() || $session->isOpen()
            || in_array($session->status, [SupportSession::STATUS_DENIED], true)) {
            return null;
        }

        // Expired, whether or not support:expire has marked it yet.
        return $session->approved_at === null
            ? (string) __('No one answered the request in time.')
            : (string) __('This support session’s time ran out.');
    }

    /**
     * The first write under each current elevation: recorded, told to the owner.
     *
     * @param  list<SupportElevation>  $elevations
     */
    public function markFirstUse(SupportSession $session, array $elevations): void
    {
        foreach ($elevations as $elevation) {
            if ($elevation->first_used_at !== null) {
                continue;
            }

            $this->db->connection()->transaction(function () use ($session, $elevation): void {
                $elevation->forceFill(['first_used_at' => now()])->save();

                $this->audit->record('support.elevation_used', $elevation, null, null, null, Actor::support($session->requested_by));
                $this->notices->toOwner(Notices::SUPPORT_ELEVATION_USED, ['name' => $session->requester->name ?? '']);
            });
        }
    }

    /**
     * The Super Admin asks for write access within an open session.
     *
     * @param  list<string>  $permissions
     *
     * @throws AuthorizationException|InvalidArgumentException with a translated reason
     */
    public function requestElevation(User $superAdmin, SupportSession $session, array $permissions, string $reason, int $minutes): SupportElevation
    {
        if ($session->requested_by !== $superAdmin->id || ! $session->isOpen()) {
            throw new InvalidArgumentException((string) __('This support session isn’t open.'));
        }

        $reason = self::validReason($reason);
        $minutes = self::validMinutes($minutes, 'write_minutes');
        $permissions = array_values(array_unique($permissions));
        $allowed = $this->permissions->writable();

        if ($permissions === [] || array_diff($permissions, $allowed) !== []) {
            throw new InvalidArgumentException((string) __('Choose write permissions from the support list.'));
        }

        $open = SupportElevation::query()
            ->where('support_session_id', $session->id)
            ->whereIn('status', [SupportSession::STATUS_REQUESTED, SupportSession::STATUS_APPROVED])
            ->get()
            ->contains(fn (SupportElevation $elevation): bool => $elevation->isPending() || $elevation->isOpen());

        if ($open) {
            throw new InvalidArgumentException((string) __('Write access is already requested or open for this session.'));
        }

        return $this->db->connection()->transaction(function () use ($superAdmin, $session, $permissions, $reason, $minutes): SupportElevation {
            $now = CarbonImmutable::now();
            $until = $session->access_until ?? $now;
            $expires = $now->addHours((int) config('support.request_hours', 24));

            $elevation = new SupportElevation;
            $elevation->forceFill([
                'support_session_id' => $session->id,
                'permissions' => $permissions,
                'reason' => $reason,
                'minutes' => $minutes,
                'status' => SupportSession::STATUS_REQUESTED,
                'requested_at' => $now,
                'request_expires_at' => $expires->lessThan($until) ? $expires : $until,
            ])->save();

            $this->audit->record('support.elevation_requested', $elevation, null, ['permissions' => $permissions, 'minutes' => $minutes, 'reason' => $reason], RequestContext::fromRequest(request()), Actor::support($superAdmin->id));
            $this->notices->toOwner(Notices::SUPPORT_ELEVATION_REQUESTED, ['name' => $superAdmin->name, 'minutes' => $minutes, 'reason' => $reason]);

            return $elevation;
        });
    }

    /**
     * @throws AuthorizationException|InvalidArgumentException with a translated reason
     */
    public function approveElevation(User $owner, SupportElevation $elevation): SupportElevation
    {
        $session = $elevation->session;
        $this->assertOwnerDeciding($owner, $session->requested_by);

        if (! $elevation->isPending() || ! $session->isOpen()) {
            throw new InvalidArgumentException((string) __('This request is no longer waiting for approval.'));
        }

        // The allowlist may have shrunk since the request.
        if (array_diff($elevation->permissions, $this->permissions->writable()) !== []) {
            throw new InvalidArgumentException((string) __('Choose write permissions from the support list.'));
        }

        return $this->db->connection()->transaction(function () use ($owner, $elevation, $session): SupportElevation {
            $now = CarbonImmutable::now();
            $until = $now->addMinutes($elevation->minutes);
            $sessionUntil = $session->access_until ?? $now;

            $elevation->forceFill([
                'status' => SupportSession::STATUS_APPROVED,
                'approved_by' => $owner->id,
                'approved_at' => $now,
                'access_until' => $until->lessThan($sessionUntil) ? $until : $sessionUntil,
            ])->save();

            $this->audit->record('support.elevation_approved', $elevation, null, ['permissions' => $elevation->permissions, 'access_until' => $elevation->access_until?->toIso8601String()], RequestContext::fromRequest(request()), Actor::user($owner->id));
            $this->platform('support.elevation_approved', $owner, null, ['session_id' => $session->id, 'elevation_id' => $elevation->id]);
            $this->notices->toOwner(Notices::SUPPORT_ELEVATION_APPROVED, ['name' => $session->requester->name ?? '']);

            return $elevation;
        });
    }

    /**
     * @throws AuthorizationException|InvalidArgumentException with a translated reason
     */
    public function denyElevation(User $owner, SupportElevation $elevation, string $reason): SupportElevation
    {
        $this->assertOwnerDeciding($owner, $elevation->session->requested_by);
        $reason = self::validReason($reason, minimum: 1);

        if (! $elevation->isPending()) {
            throw new InvalidArgumentException((string) __('This request is no longer waiting for approval.'));
        }

        return $this->db->connection()->transaction(function () use ($owner, $elevation, $reason): SupportElevation {
            $elevation->forceFill([
                'status' => SupportSession::STATUS_DENIED,
                'denied_by' => $owner->id,
                'denied_at' => now(),
                'denial_reason' => $reason,
            ])->save();

            $this->audit->record('support.elevation_denied', $elevation, null, null, [...(RequestContext::fromRequest(request()) ?? []), 'reason' => $reason], Actor::user($owner->id));

            return $elevation;
        });
    }

    /**
     * Ends write access now; the session itself continues, read-only.
     *
     * @throws InvalidArgumentException with a translated reason
     */
    public function endElevation(User $actor, SupportElevation $elevation): SupportElevation
    {
        if (! $elevation->isPending() && ! $elevation->isOpen()) {
            throw new InvalidArgumentException((string) __('This write access has already ended.'));
        }

        return $this->db->connection()->transaction(function () use ($actor, $elevation): SupportElevation {
            $elevation->forceFill(['status' => SupportSession::STATUS_ENDED, 'ended_by' => $actor->id, 'ended_at' => now()])->save();

            $bySupport = $actor->id === $elevation->session->requested_by;
            $this->audit->record('support.elevation_ended', $elevation, null, null, RequestContext::fromRequest(request()), $bySupport ? Actor::support($actor->id) : Actor::user($actor->id));

            return $elevation;
        });
    }

    /**
     * Marks every request, session and elevation of the current business
     * whose time is up (support:expire). Each is audited; the owner is told
     * when a session that was approved ends.
     *
     * @return int how many were marked
     */
    public function expireDue(): int
    {
        $marked = 0;

        foreach (SupportSession::query()->with('requester:id,name')->whereIn('status', [SupportSession::STATUS_REQUESTED, SupportSession::STATUS_APPROVED])->get() as $session) {
            if ($session->isPending() || $session->isOpen()) {
                continue;
            }

            $wasApproved = $session->status === SupportSession::STATUS_APPROVED;

            $this->db->connection()->transaction(function () use ($session, $wasApproved): void {
                $this->close($session, SupportSession::STATUS_EXPIRED, null, null);
                $this->endElevations($session, null);
                $this->audit->record('support.expired', $session, null, null, null, Actor::system());
                $this->platform('support.expired', null, null, ['session_id' => $session->id]);

                if ($wasApproved) {
                    $this->notices->toOwner(Notices::SUPPORT_ENDED, ['name' => $session->requester->name ?? '', 'how' => 'expired']);
                }
            });
            $marked++;
        }

        foreach (SupportElevation::query()->whereIn('status', [SupportSession::STATUS_REQUESTED, SupportSession::STATUS_APPROVED])->get() as $elevation) {
            if ($elevation->isPending() || $elevation->isOpen()) {
                continue;
            }

            $this->db->connection()->transaction(function () use ($elevation): void {
                $elevation->forceFill(['status' => SupportSession::STATUS_EXPIRED, 'ended_at' => now()])->save();
                $this->audit->record('support.elevation_expired', $elevation, null, null, null, Actor::system());
            });
            $marked++;
        }

        return $marked;
    }

    /**
     * Pages viewed, changes made and requests refused in a session, from its
     * audit trail.
     *
     * @return array{pages: int, changes: int, denied: int}
     */
    public function summary(SupportSession $session): array
    {
        $trail = $this->trailQuery($session);

        $pages = (clone $trail)->where('action', 'support.access')
            ->whereRaw("coalesce((context->>'partial')::boolean, false) = false")
            ->count();
        $changes = (clone $trail)->where('action', 'not like', 'support.%')->count();
        $denied = (clone $trail)->where('action', 'support.denied')->count();

        return ['pages' => $pages, 'changes' => $changes, 'denied' => $denied];
    }

    /**
     * The session's trail: entries by this Super Admin in support mode,
     * within the session's time (ADR 0024 §5). Equality and a time range,
     * served by the audit_log actor index.
     *
     * @return Builder
     */
    public function trailQuery(SupportSession $session)
    {
        $from = $session->approved_at ?? $session->requested_at;
        $to = $session->ended_at ?? $session->access_until ?? CarbonImmutable::now();

        return $this->db->connection()->table('audit_log')
            ->where('actor_type', 'support')
            ->where('actor_id', $session->requested_by)
            ->where('occurred_at', '>=', $from)
            ->where('occurred_at', '<=', $to);
    }

    private function close(SupportSession $session, string $status, ?string $by, ?string $reason): void
    {
        $session->forceFill([
            'status' => $status,
            'ended_by' => $by,
            'ended_at' => now(),
            'end_reason' => $reason,
        ])->save();
    }

    private function endElevations(SupportSession $session, ?string $by): void
    {
        SupportElevation::query()
            ->where('support_session_id', $session->id)
            ->whereIn('status', [SupportSession::STATUS_REQUESTED, SupportSession::STATUS_APPROVED])
            ->update(['status' => SupportSession::STATUS_ENDED, 'ended_by' => $by, 'ended_at' => now(), 'updated_at' => now()]);
    }

    /**
     * One open request per business, and at most max_requests_per_day in any
     * 24 hours (ADR 0024 §2). Counted in the table, not the cache.
     */
    private function assertRequestLimits(): void
    {
        $open = SupportSession::query()
            ->whereIn('status', [SupportSession::STATUS_REQUESTED, SupportSession::STATUS_APPROVED])
            ->get()
            ->contains(fn (SupportSession $session): bool => $session->isPending() || $session->isOpen());

        if ($open) {
            throw new InvalidArgumentException((string) __('This business already has a support request or session open.'));
        }

        $recent = SupportSession::query()->where('requested_at', '>', now()->subDay())->count();

        if ($recent >= (int) config('support.max_requests_per_day', 3)) {
            throw new InvalidArgumentException((string) __('This business has had too many support requests in the last 24 hours. Try again later.'));
        }
    }

    /**
     * Only the owner decides, and never on their own request.
     *
     * @throws AuthorizationException
     */
    private function assertOwnerDeciding(User $owner, string $requestedBy): void
    {
        if (! $this->access->isOwner($owner)) {
            throw new AuthorizationException((string) __('Only the business owner can approve or deny support access.'));
        }

        if ($owner->id === $requestedBy) {
            throw new AuthorizationException((string) __('You can’t decide on your own support request.'));
        }
    }

    private function assertSuperAdmin(User $user): void
    {
        if (! $user->is_super_admin || ! $user->isActive()) {
            throw new AuthorizationException((string) __('Only a Super Admin can request support access.'));
        }
    }

    /**
     * The lifecycle in the platform chain too: the Tenants list reads each
     * business's support status from there, never from the business.
     *
     * @param  array<string, mixed>  $context
     */
    private function platform(string $action, ?User $actor, ?Tenant $tenant, array $context): void
    {
        $tenantId = $tenant !== null ? $tenant->id : ($this->tenants->id() ?? throw new LogicException('Support access needs a business.'));
        $who = match (true) {
            $actor === null => Actor::system(),
            $actor->is_super_admin => Actor::support($actor->id),
            default => Actor::user($actor->id),
        };

        $this->platformAudit->record($action, $who, 'tenant', $tenantId, null, null, $context);
    }

    private static function validReason(string $reason, int $minimum = self::MIN_REASON): string
    {
        $reason = trim($reason);
        $length = mb_strlen($reason);

        if ($length < $minimum || $length > self::MAX_REASON) {
            throw new InvalidArgumentException($minimum > 1
                ? (string) __('Give a reason of 20 to 500 characters; the owner sees it.')
                : (string) __('Give a reason; it is recorded in the audit log.'));
        }

        return $reason;
    }

    private static function validMinutes(int $minutes, string $setting): int
    {
        $max = (int) config("support.{$setting}.max");

        if ($minutes < 15 || $minutes > $max) {
            throw new InvalidArgumentException((string) __('Choose between 15 and :max minutes.', ['max' => $max]));
        }

        return $minutes;
    }
}
