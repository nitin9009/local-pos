<?php

declare(strict_types=1);

namespace App\Authorization;

use App\Audit\Actor;
use App\Audit\AuditLogger;
use App\Audit\RequestContext;
use App\Models\Role;
use App\Models\User;
use Illuminate\Database\DatabaseManager;
use InvalidArgumentException;

/**
 * The one path for creating and changing roles in the current tenant
 * (ADR 0004, ADR 0018). Every change goes through Hierarchy and is written
 * to the tenant's audit chain in the same transaction.
 *
 * Custom roles have level 3 or 4 and apply to a company or a branch. System
 * roles keep their name, level, scope and two-factor rule; an Admin may
 * change their permissions and limits, except the Admin role's own.
 */
final class RoleService
{
    public function __construct(
        private readonly DatabaseManager $db,
        private readonly Hierarchy $hierarchy,
        private readonly PermissionCatalogue $catalogue,
        private readonly TenantAccess $access,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * @param  list<string>  $permissions
     * @param  array<array-key, mixed>  $limits
     */
    public function create(
        User $actor,
        string $name,
        int $level,
        string $scopeType,
        array $permissions,
        array $limits,
    ): Role {
        $name = $this->validName($name);
        // A manage key includes its view key; stored too, so the role reads true (ADR 0026 amendment).
        $permissions = $this->catalogue->withIncluded(array_values(array_unique($permissions)));
        $limits = $this->catalogue->validLimits($limits);

        if (! in_array($level, [3, 4], true)) {
            throw new InvalidArgumentException((string) __('A custom role has level 3 or 4.'));
        }

        if (! in_array($scopeType, [Role::SCOPE_COMPANY, Role::SCOPE_BRANCH], true)) {
            throw new InvalidArgumentException((string) __('A custom role applies to a company or a branch.'));
        }

        $this->hierarchy->assertCanShapeRole($actor, $level, $permissions, $limits);

        return $this->db->connection()->transaction(function () use ($actor, $name, $level, $scopeType, $permissions, $limits): Role {
            // Roles don't require two-factor sign-in (ADR 0027).
            $role = Role::query()->create([
                'name' => $name,
                'level' => $level,
                'scope_type' => $scopeType,
                'limits' => $limits,
            ]);
            RolePermissions::insert($role, $permissions);

            $this->audit->record('role.created', $role, null, [
                'name' => $name,
                'level' => $level,
                'scope_type' => $scopeType,
                'limits' => $limits,
                'permissions' => $permissions,
            ], RequestContext::fromRequest(request()), Actor::user($actor->id));

            $this->access->forget();

            return $role;
        });
    }

    /**
     * Replaces a role's permissions and limits.
     *
     * @param  list<string>  $permissions
     * @param  array<array-key, mixed>  $limits
     */
    public function update(User $actor, Role $role, array $permissions, array $limits): Role
    {
        // A manage key includes its view key; stored too, so the role reads true (ADR 0026 amendment).
        $permissions = $this->catalogue->withIncluded(array_values(array_unique($permissions)));
        $limits = $this->catalogue->validLimits($limits);

        if ($role->isArchived()) {
            throw new InvalidArgumentException((string) __('Restore an archived role before changing it.'));
        }

        $this->hierarchy->assertCanShapeRole($actor, $role->level, $permissions, $limits, $role);

        return $this->db->connection()->transaction(function () use ($actor, $role, $permissions, $limits): Role {
            $role = Role::query()->with('permissions')->lockForUpdate()->findOrFail($role->id);
            $current = $role->permissionKeys();
            $added = array_values(array_diff($permissions, $current));
            $removed = array_values(array_diff($current, $permissions));
            $oldLimits = $role->limits;

            RolePermissions::insert($role, $added);
            RolePermissions::remove($role, $removed);
            $role->limits = $limits;
            $role->save();

            $this->audit->record(
                'role.updated',
                $role,
                ['permissions' => $removed, 'limits' => $oldLimits],
                ['permissions' => $added, 'limits' => $limits],
                RequestContext::fromRequest(request()),
                Actor::user($actor->id),
            );

            $this->access->forget();

            return $role;
        });
    }

    public function archive(User $actor, Role $role, string $reason): Role
    {
        if ($role->isSystem()) {
            throw new InvalidArgumentException((string) __('System roles can\'t be archived.'));
        }

        $this->hierarchy->assertCanShapeRole($actor, $role->level, [], $this->catalogue->mostGenerous([]), $role);

        return $this->db->connection()->transaction(function () use ($actor, $role, $reason): Role {
            $role->archived_at = now();
            $role->save();

            $this->audit->record('role.archived', $role, null, null, [
                ...(RequestContext::fromRequest(request()) ?? []),
                'reason' => $this->validReason($reason),
            ], Actor::user($actor->id));

            $this->access->forget();

            return $role;
        });
    }

    private function validName(string $name): string
    {
        $name = trim($name);

        if ($name === '' || mb_strlen($name) > 100) {
            throw new InvalidArgumentException((string) __('A role name must be 1 to 100 characters.'));
        }

        return $name;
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
