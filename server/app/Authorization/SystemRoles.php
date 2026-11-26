<?php

declare(strict_types=1);

namespace App\Authorization;

use App\Audit\Actor;
use App\Audit\AuditLogger;
use App\Models\Role;
use App\Tenancy\TenantContext;
use LogicException;

/**
 * Installs the system roles in the current tenant (ADR 0004). Idempotent:
 *  - a missing system role is created with its defaults from config;
 *  - an existing one keeps whatever the tenant's Admin has changed;
 *  - the Admin role gains any tenant permission it lacks, because it always
 *    holds them all.
 *
 * Called by TenantService::create and, for every tenant, by permissions:sync.
 * The permission catalogue must already be synced (foreign key).
 */
final class SystemRoles
{
    public function __construct(
        private readonly PermissionCatalogue $catalogue,
        private readonly AuditLogger $audit,
        private readonly TenantContext $tenants,
    ) {}

    /**
     * @return array{created: int, granted: int} roles created, and permissions added to the Admin role
     */
    public function install(?Actor $actor = null): array
    {
        if ($this->tenants->id() === null) {
            throw new LogicException('System roles are installed inside a tenant context (TenantContext::run).');
        }

        $actor ??= Actor::system();
        $existing = Role::query()->whereNotNull('system_key')->with('permissions')->get()->keyBy('system_key');
        $created = 0;
        $granted = 0;

        foreach ($this->catalogue->systemRoles() as $systemKey => $definition) {
            $role = $existing->get($systemKey);
            $permissions = $this->catalogue->systemRolePermissions($systemKey);

            if (! $role instanceof Role) {
                $role = new Role([
                    'name' => $definition['name'],
                    'level' => $definition['level'],
                    'scope_type' => $definition['scope_type'],
                    'requires_two_factor' => $definition['requires_two_factor'],
                    'limits' => $this->catalogue->validLimits($definition['limits']),
                ]);
                $role->system_key = $systemKey;
                $role->save();

                $this->grant($role, $permissions);
                $created++;

                $this->audit->record('role.created', $role, null, [
                    'name' => $role->name,
                    'system_key' => $systemKey,
                    'level' => $role->level,
                    'scope_type' => $role->scope_type,
                    'requires_two_factor' => $role->requires_two_factor,
                    'limits' => $role->limits,
                    'permissions' => $permissions,
                ], null, $actor);

                continue;
            }

            if ($role->isAdmin()) {
                $missing = array_values(array_diff($permissions, $role->permissionKeys()));

                if ($missing !== []) {
                    $this->grant($role, $missing);
                    $granted += count($missing);
                    $this->audit->record('role.permissions_granted', $role, null, ['permissions' => $missing], null, $actor);
                }
            }
        }

        return ['created' => $created, 'granted' => $granted];
    }

    /**
     * @param  list<string>  $permissions
     */
    private function grant(Role $role, array $permissions): void
    {
        RolePermissions::insert($role, $permissions);
    }
}
