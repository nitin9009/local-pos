<?php

declare(strict_types=1);

namespace App\Http\Controllers\Access;

use App\Authorization\PermissionCatalogue;
use App\Authorization\TenantAccess;
use App\Http\Controllers\Controller;
use App\Models\Membership;
use App\Models\Role;
use App\Models\User;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Database\Eloquent\Builder;
use Inertia\Inertia;
use Inertia\Response;

/**
 * The tenant's roles. Behind `tenant` and `can:roles.view`. Roles apply
 * across the tenant, so anyone who may view roles sees them all; who may
 * edit which is flagged for the page (the role editor checks again). Two
 * queries whatever the number of roles.
 */
final class RoleIndexController extends Controller
{
    public function __invoke(PermissionCatalogue $catalogue, #[CurrentUser] User $user, TenantAccess $access): Response
    {
        // Shaping roles needs roles.manage for the whole business (ADR 0018);
        // only roles below your level can be changed, never the Admin role.
        $canManage = false;
        foreach ($access->assignmentsHolding($user, 'roles.manage') as $assignment) {
            $canManage = $canManage || $assignment->isTenantWide();
        }
        $level = $access->level($user) ?? TenantAccess::UNASSIGNED_LEVEL;

        $roles = Role::query()
            ->whereNull('archived_at')
            ->with('permissions')
            ->withCount(['assignments as members_count' => fn (Builder $query) => $query->whereHas(
                'membership',
                fn (Builder $membership) => $membership->where('status', Membership::STATUS_ACTIVE),
            )])
            ->orderBy('level')
            ->orderBy('name')
            ->get();

        $descriptions = $catalogue->tenantPermissions();

        return Inertia::render('roles/index', [
            'roles' => $roles->map(fn (Role $role): array => [
                'id' => $role->id,
                'name' => $role->isSystem() ? __($role->name) : $role->name,
                'level' => $role->level,
                'scope_type' => $role->scope_type,
                'requires_two_factor' => $role->requires_two_factor,
                // The Admin role always holds everything and can't be edited (ADR 0018).
                'kind' => $role->isAdmin() ? 'locked' : ($role->isSystem() ? 'system' : 'custom'),
                'members_count' => (int) $role->getAttribute('members_count'),
                'can_edit' => $canManage && ! $role->isAdmin() && $role->level > $level,
                'limits' => $role->limits,
                'permissions' => array_map(
                    fn (string $key): array => ['key' => $key, 'description' => (string) __($descriptions[$key] ?? $key)],
                    array_values(array_filter($role->permissionKeys(), fn (string $key): bool => $catalogue->isTenant($key))),
                ),
            ])->values()->all(),
            'canCreate' => $canManage && $level < 4,
        ]);
    }
}
