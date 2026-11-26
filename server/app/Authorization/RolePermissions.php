<?php

declare(strict_types=1);

namespace App\Authorization;

use App\Models\Role;
use App\Models\RolePermission;
use Illuminate\Support\Str;

/**
 * Grants and removes a role's permissions in one statement each: every
 * query from India to the US East database costs latency (ADR 0001).
 */
final class RolePermissions
{
    /**
     * @param  list<string>  $permissions
     */
    public static function insert(Role $role, array $permissions): void
    {
        if ($permissions === []) {
            return;
        }

        $now = now();

        RolePermission::query()->insert(array_map(fn (string $permission): array => [
            'id' => (string) Str::uuid7(),
            'tenant_id' => $role->tenant_id,
            'role_id' => $role->id,
            'permission_key' => $permission,
            'created_at' => $now,
            'updated_at' => $now,
        ], array_values(array_unique($permissions))));

        $role->unsetRelation('permissions');
    }

    /**
     * @param  list<string>  $permissions
     */
    public static function remove(Role $role, array $permissions): void
    {
        if ($permissions === []) {
            return;
        }

        RolePermission::query()->where('role_id', $role->id)->whereIn('permission_key', $permissions)->delete();

        $role->unsetRelation('permissions');
    }
}
