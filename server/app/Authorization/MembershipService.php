<?php

declare(strict_types=1);

namespace App\Authorization;

use App\Audit\Actor;
use App\Audit\AuditLogger;
use App\Audit\RequestContext;
use App\Models\Branch;
use App\Models\Company;
use App\Models\Counter;
use App\Models\Membership;
use App\Models\MembershipRole;
use App\Models\Role;
use App\Models\Tenant;
use App\Models\User;
use App\Platform\Tenants\TenantService;
use App\Tenancy\TenantContext;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\DatabaseManager;
use InvalidArgumentException;
use LogicException;

/**
 * The one path for changing who belongs to the current tenant and what
 * roles they hold (ADR 0004, ADR 0007, ADR 0018). Every change goes through
 * Hierarchy and is written to the tenant's audit chain in the same
 * transaction. Memberships are deactivated, never deleted.
 *
 * The owner is set when the tenant gets its first Admin, and changes only
 * through a Super Admin (transferOwnership). The owner can't be
 * deactivated, so a tenant always has an active owner.
 */
final class MembershipService
{
    public function __construct(
        private readonly DatabaseManager $db,
        private readonly Hierarchy $hierarchy,
        private readonly TenantAccess $access,
        private readonly AuditLogger $audit,
        private readonly TenantContext $tenants,
        private readonly TenantService $tenantService,
    ) {}

    /**
     * Makes $user the tenant's owner and first Admin. Used once per tenant,
     * by a Super Admin or by accepting the tenant invitation (ADR 0012).
     */
    public function establishOwner(User $user, Actor $actor): Membership
    {
        if (! $user->isActive()) {
            throw new InvalidArgumentException((string) __('A deactivated user can\'t own a business.'));
        }

        return $this->db->connection()->transaction(function () use ($user, $actor): Membership {
            // A concurrent second owner is caught by memberships_tenant_id_owner_unique.
            if (Membership::query()->where('is_owner', true)->lockForUpdate()->first() !== null) {
                throw new LogicException('This tenant already has an owner; a Super Admin can transfer it.');
            }

            $admin = Role::query()->where('system_key', Role::ADMIN)->first()
                ?? throw new LogicException('The Admin role is missing; run php artisan permissions:sync.');

            $membership = Membership::query()->where('user_id', $user->id)->first()
                ?? Membership::query()->create(['user_id' => $user->id]);
            $membership->is_owner = true;
            $membership->status = Membership::STATUS_ACTIVE;
            $membership->deactivated_at = null;
            $membership->save();

            $this->attach($membership, $admin, null);

            $this->audit->record('membership.owner_established', $membership, null, [
                'user_id' => $user->id,
                'role' => $admin->system_key,
            ], RequestContext::fromRequest(request()), $actor);
            $this->recordOwner($user->id, $actor);

            $this->access->forget();

            return $membership;
        });
    }

    /**
     * Adds $user to the tenant with no roles yet. The invitation flow
     * (ADR 0012) calls this; until then, only tenant-wide user managers.
     */
    public function addMember(User $actor, User $user): Membership
    {
        if (! $user->isActive()) {
            throw new InvalidArgumentException((string) __('A deactivated user can\'t join a business.'));
        }

        $existing = Membership::query()->where('user_id', $user->id)->first();
        if ($existing !== null) {
            throw new InvalidArgumentException((string) __('This person already belongs to this business.'));
        }

        // Checked against the new, role-less membership: tenant-wide users.manage.
        $membership = new Membership(['user_id' => $user->id]);
        $membership->setRelation('assignments', MembershipRole::query()->getModel()->newCollection());
        $this->hierarchy->assertCanManageMember($actor, $membership);

        return $this->db->connection()->transaction(function () use ($actor, $membership, $user): Membership {
            $membership->save();

            $this->audit->record('membership.created', $membership, null, ['user_id' => $user->id], RequestContext::fromRequest(request()), Actor::user($actor->id));

            return $membership;
        });
    }

    /**
     * $user joins the current tenant by accepting an invitation (ADR 0020).
     * The inviter's right to give this role here is checked again now, as
     * it may have changed since the invitation was sent. An existing active
     * membership just gains the role; a deactivated one can't be revived
     * this way.
     *
     * @param  array<string, mixed>  $context  invitation ID and inviter, for the audit entry
     */
    public function joinByInvitation(User $user, User $inviter, Role $role, Company|Branch|Counter|null $scope, array $context): Membership
    {
        if (! $user->isActive()) {
            throw new InvalidArgumentException((string) __('A deactivated user can\'t join a business.'));
        }

        $this->assertScopeFits($role, $scope);

        $existing = $this->access->load($user->id);

        if ($existing !== null && ! $existing->isActive()) {
            throw new InvalidArgumentException((string) __('Your membership of this business was deactivated. Ask its Admin to reactivate it.'));
        }

        $target = $existing ?? new Membership(['user_id' => $user->id]);
        if ($existing === null) {
            $target->setRelation('assignments', MembershipRole::query()->getModel()->newCollection());
        }

        $this->hierarchy->assertCanAssign($inviter, $target, $role, $scope);

        return $this->db->connection()->transaction(function () use ($user, $role, $scope, $target, $existing, $context): Membership {
            $actor = Actor::user($user->id);
            $request = [...(RequestContext::fromRequest(request()) ?? []), ...$context];

            if ($existing === null) {
                $target->save();
                $this->audit->record('membership.created', $target, null, ['user_id' => $user->id], $request, $actor);
            }

            $alreadyHeld = $target->assignments->contains(
                fn (MembershipRole $assignment): bool => $assignment->role_id === $role->id
                    && $assignment->company_id === self::scopeColumns($scope)['company_id']
                    && $assignment->branch_id === self::scopeColumns($scope)['branch_id']
                    && $assignment->counter_id === self::scopeColumns($scope)['counter_id'],
            );

            if (! $alreadyHeld) {
                $assignment = $this->attach($target, $role, $scope);
                $this->audit->record('membership.role_assigned', $target, null, [
                    'role_id' => $role->id,
                    'role' => $role->name,
                    'company_id' => $assignment->company_id,
                    'branch_id' => $assignment->branch_id,
                ], $request, $actor);
            }

            $this->access->forget();

            return $target;
        });
    }

    public function assignRole(User $actor, Membership $target, Role $role, Company|Branch|Counter|null $scope = null): MembershipRole
    {
        $target = $this->fresh($target);
        $this->assertScopeFits($role, $scope);
        $this->hierarchy->assertCanAssign($actor, $target, $role, $scope);

        if (! $target->isActive()) {
            throw new InvalidArgumentException((string) __('Reactivate this membership before giving it roles.'));
        }

        return $this->db->connection()->transaction(function () use ($actor, $target, $role, $scope): MembershipRole {
            $assignment = $this->attach($target, $role, $scope);

            $this->audit->record('membership.role_assigned', $target, null, [
                'role_id' => $role->id,
                'role' => $role->name,
                'company_id' => $assignment->company_id,
                'branch_id' => $assignment->branch_id,
                'counter_id' => $assignment->counter_id,
            ], RequestContext::fromRequest(request()), Actor::user($actor->id));

            $this->access->forget();

            return $assignment;
        });
    }

    public function removeRole(User $actor, MembershipRole $assignment): void
    {
        $target = $this->fresh($assignment->membership()->firstOrFail());
        $this->hierarchy->assertCanAssign($actor, $target, $assignment->role()->with('permissions')->firstOrFail(), $this->scopeOf($assignment));

        $this->db->connection()->transaction(function () use ($actor, $target, $assignment): void {
            MembershipRole::query()->whereKey($assignment->id)->delete();

            $this->audit->record('membership.role_removed', $target, [
                'role_id' => $assignment->role_id,
                'company_id' => $assignment->company_id,
                'branch_id' => $assignment->branch_id,
                'counter_id' => $assignment->counter_id,
            ], null, RequestContext::fromRequest(request()), Actor::user($actor->id));

            $this->access->forget();
        });
    }

    public function deactivate(User $actor, Membership $target, string $reason): Membership
    {
        return $this->setStatus($actor, $target, Membership::STATUS_DEACTIVATED, 'membership.deactivated', $reason);
    }

    public function reactivate(User $actor, Membership $target, string $reason): Membership
    {
        return $this->setStatus($actor, $target, Membership::STATUS_ACTIVE, 'membership.reactivated', $reason);
    }

    /**
     * Moves the owner flag to another active Admin. Only a Super Admin may,
     * with a reason (ADR 0004); audited in the tenant's chain.
     */
    public function transferOwnership(User $superAdmin, Membership $to, string $reason): Membership
    {
        if ($superAdmin->is_super_admin !== true || ! $superAdmin->isActive()) {
            throw new AuthorizationException('Only an active Super Admin can transfer tenant ownership.');
        }

        $reason = $this->validReason($reason);

        return $this->db->connection()->transaction(function () use ($superAdmin, $to, $reason): Membership {
            $to = Membership::query()->with('assignments.role')->lockForUpdate()->findOrFail($to->id);

            $isAdmin = collect(TenantAccess::activeAssignmentsOf($to))
                ->contains(fn (MembershipRole $assignment): bool => $assignment->role->isAdmin());

            if (! $isAdmin) {
                throw new InvalidArgumentException((string) __('Ownership can only go to an active Admin.'));
            }

            $from = Membership::query()->where('is_owner', true)->lockForUpdate()->first();

            if ($from?->id === $to->id) {
                return $to;
            }

            if ($from !== null) {
                $from->is_owner = false;
                $from->save();
            }

            $to->is_owner = true;
            $to->save();

            $this->audit->record('membership.ownership_transferred', $to, ['owner_membership_id' => $from?->id], ['owner_membership_id' => $to->id], [
                ...(RequestContext::fromRequest(request()) ?? []),
                'reason' => $reason,
            ], Actor::support($superAdmin->id));
            $this->recordOwner($to->user_id, Actor::support($superAdmin->id));

            $this->access->forget();

            return $to;
        });
    }

    /** The Tenants page's copy of who owns the business (ADR 0027 amendment). */
    private function recordOwner(string $userId, Actor $actor): void
    {
        $tenant = Tenant::query()->find($this->tenants->id())
            ?? throw new LogicException('Ownership changes only inside a tenant.');

        $this->tenantService->recordOwner($tenant, $userId, $actor);
    }

    private function setStatus(User $actor, Membership $target, string $status, string $action, string $reason): Membership
    {
        $reason = $this->validReason($reason);
        $target = $this->fresh($target);

        // The owner is refused here too: Hierarchy never lets anyone in the tenant manage them.
        $this->hierarchy->assertCanManageMember($actor, $target);

        if ($target->status === $status) {
            return $target;
        }

        return $this->db->connection()->transaction(function () use ($actor, $target, $status, $action, $reason): Membership {
            $old = $target->status;
            $target->status = $status;
            $target->deactivated_at = $status === Membership::STATUS_DEACTIVATED ? now() : null;
            $target->save();

            $this->audit->record($action, $target, ['status' => $old], ['status' => $status], [
                ...(RequestContext::fromRequest(request()) ?? []),
                'reason' => $reason,
            ], Actor::user($actor->id));

            $this->access->forget();

            return $target;
        });
    }

    private function attach(Membership $membership, Role $role, Company|Branch|Counter|null $scope): MembershipRole
    {
        return MembershipRole::query()->create([
            'membership_id' => $membership->id,
            'role_id' => $role->id,
            ...self::scopeColumns($scope),
        ]);
    }

    /**
     * The assignment columns for a scope. A counter keeps its branch too
     * (ADR 0023), so branch checks still see where it is.
     *
     * @return array{company_id: string|null, branch_id: string|null, counter_id: string|null}
     */
    public static function scopeColumns(Company|Branch|Counter|null $scope): array
    {
        return [
            'company_id' => $scope instanceof Company ? $scope->id : null,
            'branch_id' => match (true) {
                $scope instanceof Branch => $scope->id,
                $scope instanceof Counter => $scope->branch_id,
                default => null,
            },
            'counter_id' => $scope instanceof Counter ? $scope->id : null,
        ];
    }

    public function assertScopeFits(Role $role, Company|Branch|Counter|null $scope): void
    {
        $fits = match ($role->scope_type) {
            Role::SCOPE_TENANT => $scope === null,
            Role::SCOPE_COMPANY => $scope instanceof Company,
            Role::SCOPE_BRANCH => $scope instanceof Branch,
            // A counter role (Cashier) at one counter, or at every counter of a branch (ADR 0023).
            Role::SCOPE_COUNTER => $scope instanceof Counter || $scope instanceof Branch,
            default => false,
        };

        if ($scope instanceof Counter && $scope->isArchived()) {
            throw new InvalidArgumentException((string) __('This counter is archived.'));
        }

        if (! $fits) {
            $name = ['role' => $role->isSystem() ? (string) __($role->name) : $role->name];

            throw new InvalidArgumentException((string) match ($role->scope_type) {
                Role::SCOPE_TENANT => __('The :role role applies to the whole business, not one company or branch.', $name),
                Role::SCOPE_COMPANY => __('Choose the company the :role role applies to.', $name),
                Role::SCOPE_BRANCH => __('Choose the branch the :role role applies to.', $name),
                default => __('Choose the branch, or the counter, the :role role applies to.', $name),
            });
        }
    }

    private function scopeOf(MembershipRole $assignment): Company|Branch|Counter|null
    {
        return $assignment->counter()->with('branch')->first() ?? $assignment->branch()->first() ?? $assignment->company()->first();
    }

    /**
     * The membership as stored now, with its roles: never trust a stale copy
     * for a hierarchy check.
     */
    private function fresh(Membership $membership): Membership
    {
        return $this->access->load($membership->user_id)
            ?? throw new InvalidArgumentException((string) __('This membership no longer exists.'));
    }

    private function validReason(string $reason): string
    {
        $reason = trim($reason);

        if ($reason === '') {
            throw new InvalidArgumentException((string) __('Give a reason; it is recorded in the audit log.'));
        }

        return $reason;
    }
}
