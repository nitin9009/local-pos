<?php

declare(strict_types=1);

namespace App\Authorization;

use App\Models\Branch;
use App\Models\Company;
use App\Models\Counter;
use App\Models\Membership;
use App\Models\MembershipRole;
use App\Models\User;
use App\Tenancy\TenantContext;
use Illuminate\Database\Eloquent\Model;

/**
 * What a user may do in the current tenant (ADR 0004, ADR 0018).
 *
 * Bound as a scoped instance: it lives for one request or job, and its
 * memo is keyed by tenant and user, so switching tenants never reuses
 * another tenant's answer. Services that change roles call forget().
 *
 * A permission is held through an active role assignment. Where the
 * assignment applies depends on its scope:
 *  - tenant-wide: everywhere in the tenant;
 *  - a company: that company, its branches and their counters;
 *  - a branch: that branch and its counters;
 *  - a counter (ADR 0023): that counter only, never its whole branch.
 * Checked against no target, the question is "anywhere?", which is only
 * enough for showing a page; queries behind it must still be limited to
 * the scopes the user holds.
 */
final class TenantAccess
{
    /** Level of a member with no roles: below everyone, managed by anyone allowed to manage users. */
    public const UNASSIGNED_LEVEL = 5;

    /** @var array<string, Membership|null> */
    private array $memberships = [];

    public function __construct(
        private readonly TenantContext $tenants,
        private readonly PermissionCatalogue $catalogue,
    ) {}

    /**
     * The user's membership in the current tenant, with its roles, or null
     * when there is no tenant, no membership, or it isn't active. Also null
     * for a deactivated user.
     */
    public function membership(User $user): ?Membership
    {
        $tenantId = $this->tenants->id();

        if ($tenantId === null || ! $user->isActive()) {
            return null;
        }

        $key = $tenantId.'|'.$user->id;

        if (! array_key_exists($key, $this->memberships)) {
            $membership = $this->load($user->id);
            $this->memberships[$key] = $membership !== null && $membership->isActive() ? $membership : null;
        }

        return $this->memberships[$key];
    }

    /**
     * Loads any membership of $userId in the current tenant, active or not,
     * with what access checks need: 5 queries, whatever the number of roles.
     */
    public function load(string $userId): ?Membership
    {
        return Membership::query()
            ->where('user_id', $userId)
            ->with(['assignments.role.permissions', 'assignments.branch', 'assignments.counter'])
            ->first();
    }

    /**
     * One membership of the current tenant by its ID, with its user and
     * what access checks need, active or not. Null when it isn't there.
     */
    public function loadMembership(string $membershipId): ?Membership
    {
        return Membership::query()
            ->whereKey($membershipId)
            ->with(['user:id,name,deactivated_at', 'assignments.role.permissions', 'assignments.branch', 'assignments.counter'])
            ->first();
    }

    public function forget(): void
    {
        $this->memberships = [];
    }

    public function allows(User $user, string $permission, mixed $target = null): bool
    {
        return $this->membershipAllows($this->membership($user), $permission, $target);
    }

    /**
     * What allows() answers for a membership already loaded with its
     * assignments' roles and permissions: no query (the counter's pull
     * checks each cashier this way, A8-0).
     */
    public function membershipAllows(?Membership $membership, string $permission, mixed $target = null): bool
    {
        if (! $this->catalogue->isTenant($permission)) {
            return false;
        }

        foreach (self::activeAssignmentsOf($membership) as $assignment) {
            if ($this->grants($assignment, $permission) && $this->covers($assignment, $target)) {
                return true;
            }
        }

        return false;
    }

    /**
     * The user's level in the current tenant: their highest role (lowest
     * number), or null when they have no active membership.
     */
    public function level(User $user): ?int
    {
        $membership = $this->membership($user);

        return $membership === null ? null : self::levelOf($membership);
    }

    public function isOwner(User $user): bool
    {
        return $this->membership($user)?->is_owner === true;
    }

    /**
     * The most generous limits across the user's roles that apply to $target.
     *
     * @return array<string, int|bool>
     */
    public function limits(User $user, mixed $target = null): array
    {
        $sets = [];
        foreach (self::activeAssignmentsOf($this->membership($user)) as $assignment) {
            if ($this->covers($assignment, $target)) {
                $sets[] = $assignment->role->limits;
            }
        }

        return $this->catalogue->mostGenerous($sets);
    }

    /**
     * Assignments through which $user holds $permission, for hierarchy checks.
     *
     * @return list<MembershipRole>
     */
    public function assignmentsHolding(User $user, string $permission): array
    {
        return array_values(array_filter(
            self::activeAssignmentsOf($this->membership($user)),
            fn (MembershipRole $assignment): bool => $this->grants($assignment, $permission),
        ));
    }

    /**
     * Whether the assignment's role holds $permission: directly, or as the
     * view key its manage key includes (ADR 0026 amendment).
     */
    private function grants(MembershipRole $assignment, string $permission): bool
    {
        // Whatever a role stores (ADR 0031).
        if ($this->catalogue->isAdminOnly($permission) && ! $assignment->role->isAdmin()) {
            return false;
        }

        $held = $assignment->role->permissionKeys();

        if (in_array($permission, $held, true)) {
            return true;
        }

        $manage = $this->catalogue->includedBy($permission);

        return $manage !== null && in_array($manage, $held, true);
    }

    /**
     * @return list<MembershipRole>
     */
    public static function activeAssignmentsOf(?Membership $membership): array
    {
        if ($membership === null || ! $membership->isActive()) {
            return [];
        }

        return array_values($membership->assignments
            ->filter(fn (MembershipRole $assignment): bool => ! $assignment->role->isArchived())
            ->all());
    }

    public static function levelOf(Membership $membership): int
    {
        $levels = $membership->assignments
            ->filter(fn (MembershipRole $assignment): bool => ! $assignment->role->isArchived())
            ->map(fn (MembershipRole $assignment): int => $assignment->role->level)
            ->all();

        return $levels === [] ? self::UNASSIGNED_LEVEL : min($levels);
    }

    /**
     * Whether an assignment applies to $target: null (anywhere), a Company, a
     * Branch, a Counter, or any tenant model with company_id, branch_id or
     * counter_id columns (a device, for example).
     */
    public function covers(MembershipRole $assignment, mixed $target): bool
    {
        if ($target === null || $assignment->isTenantWide()) {
            return true;
        }

        if ($target instanceof MembershipRole) {
            return $this->coversAssignment($assignment, $target);
        }

        [$companyId, $branchId, $counterId] = match (true) {
            $target instanceof Company => [$target->id, null, null],
            $target instanceof Branch => [$target->company_id, $target->id, null],
            $target instanceof Counter => [$target->branch->company_id, $target->branch_id, $target->id],
            $target instanceof Model => [self::attribute($target, 'company_id'), self::attribute($target, 'branch_id'), self::attribute($target, 'counter_id')],
            default => [null, null, null],
        };

        if ($assignment->counter_id !== null) {
            return $counterId !== null && $assignment->counter_id === $counterId;
        }

        if ($assignment->branch_id !== null) {
            return $branchId !== null && $assignment->branch_id === $branchId;
        }

        return $companyId !== null && $assignment->company_id === $companyId;
    }

    /**
     * Whether $holder's scope contains all of $other's scope.
     */
    public function coversAssignment(MembershipRole $holder, MembershipRole $other): bool
    {
        if ($holder->isTenantWide()) {
            return true;
        }

        if ($other->isTenantWide()) {
            return false;
        }

        if ($holder->counter_id !== null) {
            return $other->counter_id === $holder->counter_id;
        }

        if ($holder->branch_id !== null) {
            return $other->branch_id === $holder->branch_id;
        }

        return $other->companyScopeId() === $holder->company_id;
    }

    private static function attribute(Model $model, string $name): ?string
    {
        $value = $model->getAttribute($name);

        return is_string($value) ? $value : null;
    }
}
