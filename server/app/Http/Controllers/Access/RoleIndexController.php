<?php

declare(strict_types=1);

namespace App\Http\Controllers\Access;

use App\Authorization\PermissionCatalogue;
use App\Http\Controllers\Controller;
use App\Models\Membership;
use App\Models\Role;
use Illuminate\Database\Eloquent\Builder;
use Inertia\Inertia;
use Inertia\Response;

/**
 * The tenant's roles, read-only (PR-08; editing comes with PR-07b). Behind
 * `tenant` and `can:roles.view`. Roles apply across the tenant, so anyone
 * who may view roles sees them all. Two queries whatever the number of
 * roles.
 */
final class RoleIndexController extends Controller
{
    public function __invoke(PermissionCatalogue $catalogue): Response
    {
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
                'limits' => $role->limits,
                'permissions' => array_map(
                    fn (string $key): array => ['key' => $key, 'description' => (string) __($descriptions[$key] ?? $key)],
                    array_values(array_filter($role->permissionKeys(), fn (string $key): bool => $catalogue->isTenant($key))),
                ),
            ])->values()->all(),
        ]);
    }
}
