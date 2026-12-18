<?php

declare(strict_types=1);

namespace App\Authorization;

use App\Models\Branch;
use App\Models\Company;
use App\Models\Counter;
use App\Models\Membership;
use App\Models\MembershipRole;
use App\Models\Role;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;

/**
 * The hierarchy rules (ADR 0004, ADR 0018), enforced on the server for
 * every change to members and roles:
 *
 *  1. You manage only people and roles at a level below your own (a lower
 *     level number is more senior). The tenant owner alone may also manage
 *     other Admins. Nobody inside the tenant manages the owner.
 *  2. You grant only permissions you hold, over the scope you grant them,
 *     and limits no more generous than your own.
 *  3. You never change your own roles or status.
 *  4. The Admin role always holds every tenant permission; nobody edits it.
 *
 * Each check throws AuthorizationException (HTTP 403) with the reason.
 */
final class Hierarchy
{
    public function __construct(
        private readonly TenantAccess $access,
        private readonly PermissionCatalogue $catalogue,
    ) {}

    /**
     * May $actor deactivate, reactivate or change the roles of $target?
     */
    public function assertCanManageMember(User $actor, Membership $target): void
    {
        $this->assertManages($actor, $target, assigning: false);
    }

    /**
     * When assigning, a member with no roles yet may be given one by anyone
     * who manages users where the new role will apply; that scope is
     * checked by assertCanAssign. Otherwise managing someone with no roles
     * takes users.manage for the whole business.
     */
    private function assertManages(User $actor, Membership $target, bool $assigning): void
    {
        $actorMembership = $this->activeMembership($actor);

        if ($target->user_id === $actor->id) {
            $this->deny(__('You can\'t change your own membership or roles.'));
        }

        if ($target->is_owner) {
            $this->deny(__('Only a Super Admin can change the business owner.'));
        }

        $current = TenantAccess::activeAssignmentsOf($target);

        if (! $assigning || $current !== []) {
            $this->assertManagesScope($actor, 'users.manage', $current);
        }

        $this->assertOutranks($actorMembership, TenantAccess::levelOf($target), __('You can\'t manage this person: they are at your level or above.'));
    }

    /**
     * May $actor give $role to $target, for $scope?
     */
    public function assertCanAssign(User $actor, Membership $target, Role $role, Company|Branch|Counter|null $scope): void
    {
        $this->assertManages($actor, $target, assigning: true);

        if ($role->isArchived()) {
            $this->deny(__('This role is archived.'));
        }

        $actorMembership = $this->activeMembership($actor);
        $this->assertOutranks($actorMembership, $role->level, __('You can\'t give the :role role: it is at your level or above.', ['role' => $this->roleName($role)]));

        $assignment = new MembershipRole(MembershipService::scopeColumns($scope));
        if ($scope instanceof Branch) {
            $assignment->setRelation('branch', $scope);
        }
        if ($scope instanceof Counter) {
            $assignment->setRelation('branch', $scope->branch);
            $assignment->setRelation('counter', $scope);
        }

        $this->assertManagesScope($actor, 'users.manage', [$assignment]);

        foreach ($role->permissionKeys() as $permission) {
            if (! $this->catalogue->isTenant($permission)) {
                continue;
            }

            if (! $this->holdsOver($actor, $permission, $assignment)) {
                $this->deny(__('You can\'t give the permission “:permission”: you don\'t have it there yourself.', ['permission' => $this->permissionName($permission)]));
            }
        }

        $this->assertLimitsWithin($actor, $role->limits, $scope);
    }

    /**
     * May $actor create a role, or change one, at $level with these
     * permissions and limits? Roles apply across the tenant, so this needs
     * roles.manage, and the permissions, tenant-wide.
     *
     * @param  list<string>  $permissions
     * @param  array<string, int|bool>  $limits
     */
    public function assertCanShapeRole(User $actor, int $level, array $permissions, array $limits, ?Role $existing = null): void
    {
        $actorMembership = $this->activeMembership($actor);

        if ($existing?->isAdmin() === true) {
            $this->deny(__('The Admin role always holds every permission and can\'t be changed.'));
        }

        if (! $this->holdsTenantWide($actor, 'roles.manage')) {
            $this->deny(__('You need the permission “:permission” for the whole business to change roles.', ['permission' => $this->permissionName('roles.manage')]));
        }

        $this->assertOutranksStrictly($actorMembership, $level, __('You can\'t make a role at level :level: it is at your level or above.', ['level' => $level]));

        if ($existing !== null) {
            $this->assertOutranksStrictly($actorMembership, $existing->level, __('You can\'t change the :role role: it is at your level or above.', ['role' => $this->roleName($existing)]));
        }

        foreach ($permissions as $permission) {
            if (! $this->catalogue->isTenant($permission)) {
                $this->deny(__('That is not a permission a business role can have.'));
            }

            if ($this->catalogue->isAdminOnly($permission)) {
                $this->deny(__('Only Admins can have the permission “:permission”.', ['permission' => $this->permissionName($permission)]));
            }

            if (! $this->holdsTenantWide($actor, $permission)) {
                $this->deny(__('You can\'t give the permission “:permission”: you don\'t have it for the whole business.', ['permission' => $this->permissionName($permission)]));
            }
        }

        $this->assertLimitsWithin($actor, $limits, null);
    }

    /**
     * @param  array<string, int|bool>  $limits
     */
    private function assertLimitsWithin(User $actor, array $limits, Company|Branch|Counter|null $scope): void
    {
        $exceeding = $this->catalogue->exceeding($limits, $this->access->limits($actor, $scope));

        if ($exceeding !== []) {
            $this->deny(__('You can\'t give limits more generous than your own: :limits.', ['limits' => implode(', ', array_map(fn (string $limit): string => $this->catalogue->limitLabel($limit), $exceeding))]));
        }
    }

    /**
     * Every one of $assignments must lie inside the scope where $actor holds $permission.
     *
     * @param  list<MembershipRole>  $assignments
     */
    private function assertManagesScope(User $actor, string $permission, array $assignments): void
    {
        $holding = $this->access->assignmentsHolding($actor, $permission);

        if ($holding === []) {
            $this->deny(__('You need the permission “:permission” to do this.', ['permission' => $this->permissionName($permission)]));
        }

        // A member with no roles yet belongs to no scope: only tenant-wide holders manage them.
        if ($assignments === [] && ! $this->holdsTenantWide($actor, $permission)) {
            $this->deny(__('You need the permission “:permission” for the whole business to manage someone with no roles yet.', ['permission' => $this->permissionName($permission)]));
        }

        foreach ($assignments as $assignment) {
            if (! $this->holdsOver($actor, $permission, $assignment)) {
                $this->deny(__('You need the permission “:permission” wherever this person\'s roles apply.', ['permission' => $this->permissionName($permission)]));
            }
        }
    }

    private function holdsOver(User $actor, string $permission, MembershipRole $assignment): bool
    {
        foreach ($this->access->assignmentsHolding($actor, $permission) as $holder) {
            if ($this->access->coversAssignment($holder, $assignment)) {
                return true;
            }
        }

        return false;
    }

    private function holdsTenantWide(User $actor, string $permission): bool
    {
        foreach ($this->access->assignmentsHolding($actor, $permission) as $holder) {
            if ($holder->isTenantWide()) {
                return true;
            }
        }

        return false;
    }

    /**
     * $level must be below the actor's, except that the owner may manage level 2.
     */
    private function assertOutranks(Membership $actor, int $level, string $refusal): void
    {
        $actorLevel = TenantAccess::levelOf($actor);

        if ($actorLevel < $level) {
            return;
        }

        if ($actor->is_owner && $level === 2) {
            return;
        }

        $this->deny($refusal);
    }

    /**
     * $level must be strictly below the actor's: owners get no exception for roles.
     */
    private function assertOutranksStrictly(Membership $actor, int $level, string $refusal): void
    {
        if (TenantAccess::levelOf($actor) >= $level) {
            $this->deny($refusal);
        }
    }

    private function activeMembership(User $actor): Membership
    {
        return $this->access->membership($actor)
            ?? $this->deny(__('You are not an active member of this business.'));
    }

    /**
     * Refusals are shown to the user, so they are already translated (ADR 0019).
     */
    private function deny(string $reason): never
    {
        throw new AuthorizationException($reason);
    }

    private function permissionName(string $permission): string
    {
        return (string) __($this->catalogue->tenantPermissions()[$permission] ?? $permission);
    }

    private function roleName(Role $role): string
    {
        return $role->isSystem() ? (string) __($role->name) : $role->name;
    }
}
