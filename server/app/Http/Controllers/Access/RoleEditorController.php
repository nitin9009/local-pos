<?php

declare(strict_types=1);

namespace App\Http\Controllers\Access;

use App\Authorization\PermissionCatalogue;
use App\Authorization\RoleService;
use App\Authorization\TenantAccess;
use App\Http\Controllers\Controller;
use App\Models\Role;
use App\Models\User;
use Closure;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use InvalidArgumentException;

/**
 * The role editor (ADR 0004, ADR 0018). Behind `tenant` and
 * can:roles.manage; RoleService then applies the hierarchy: roles below
 * your level only, permissions you hold for the whole business, limits no
 * wider than yours. The Admin role is never editable.
 *
 * Limits travel as whole numbers: discount in basis points, the return
 * limit in paise (no floats, CLAUDE.md).
 */
final class RoleEditorController extends Controller
{
    public function __construct(
        private readonly RoleService $roles,
        private readonly PermissionCatalogue $catalogue,
        private readonly TenantAccess $access,
    ) {}

    public function create(#[CurrentUser] User $user): Response
    {
        return $this->page($user, null);
    }

    public function edit(#[CurrentUser] User $user, string $role): Response
    {
        return $this->page($user, Role::query()->with('permissions')->whereNull('archived_at')->findOrFail($role));
    }

    public function store(Request $request, #[CurrentUser] User $user): RedirectResponse
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:100'],
            'level' => ['required', 'integer', Rule::in([3, 4])],
            'scope_type' => ['required', 'string', Rule::in([Role::SCOPE_COMPANY, Role::SCOPE_BRANCH])],
            ...$this->permissionAndLimitRules(),
        ]);

        return $this->attempt(fn () => $this->roles->create(
            $user,
            (string) $validated['name'],
            (int) $validated['level'],
            (string) $validated['scope_type'],
            $this->permissions($validated),
            $this->limits($validated),
        ), __('Role created.'));
    }

    public function update(Request $request, #[CurrentUser] User $user, string $role): RedirectResponse
    {
        $validated = $request->validate($this->permissionAndLimitRules());
        $found = Role::query()->with('permissions')->findOrFail($role);

        return $this->attempt(
            fn () => $this->roles->update($user, $found, $this->permissions($validated), $this->limits($validated)),
            __('Role saved.'),
        );
    }

    public function archive(Request $request, #[CurrentUser] User $user, string $role): RedirectResponse
    {
        $reason = (string) $request->validate(['reason' => ['required', 'string', 'max:500']])['reason'];
        $found = Role::query()->with('permissions')->findOrFail($role);

        return $this->attempt(fn () => $this->roles->archive($user, $found, $reason), __('Role archived.'));
    }

    private function page(User $user, ?Role $role): Response
    {
        $groups = [];
        foreach ($this->catalogue->tenantPermissions() as $key => $description) {
            // Not on offer to any other role (ADR 0031).
            if ($this->catalogue->isAdminOnly($key) && $role?->isAdmin() !== true) {
                continue;
            }

            $group = explode('.', $key)[0];
            $groups[$group][] = [
                'key' => $key,
                'description' => (string) __($description),
                // Only permissions you hold for the whole business can be given (ADR 0004).
                'grantable' => $this->holdsTenantWide($user, $key),
            ];
        }

        $limits = [];
        foreach ($this->catalogue->limitDefinitions() as $name => $definition) {
            $limits[$name] = ['label' => (string) __($definition['label']), 'type' => $definition['type']];
        }

        return Inertia::render('roles/edit', [
            'role' => $role === null ? null : [
                'id' => $role->id,
                'name' => $role->isSystem() ? (string) __($role->name) : $role->name,
                'kind' => $role->isAdmin() ? 'locked' : ($role->isSystem() ? 'system' : 'custom'),
                'level' => $role->level,
                'scope_type' => $role->scope_type,
                'permissions' => array_values(array_filter($role->permissionKeys(), fn (string $key): bool => $role->isAdmin() || ! $this->catalogue->isAdminOnly($key))),
                'limits' => $role->limits,
            ],
            'groups' => array_map(fn (string $group, array $permissions): array => ['group' => $this->catalogue->groupLabel($group), 'permissions' => $permissions], array_keys($groups), $groups),
            'limits' => $limits,
            // The most generous limits you can give: your own.
            'ceiling' => $this->access->limits($user),
        ]);
    }

    /**
     * @return array<string, list<mixed>>
     */
    private function permissionAndLimitRules(): array
    {
        return [
            'permissions' => ['present', 'array'],
            'permissions.*' => ['string', Rule::in($this->catalogue->tenantKeys())],
            'limits' => ['required', 'array'],
            'limits.max_discount_basis_points' => ['required', 'integer', 'min:0', 'max:10000'],
            'limits.bill_edit_window_minutes' => ['required', 'integer', 'min:0', 'max:525600'],
            'limits.max_return_paise' => ['required', 'integer', 'min:0', 'max:9000000000000'],
            'limits.see_cost_and_margin' => ['required', 'boolean'],
        ];
    }

    /**
     * @param  array<array-key, mixed>  $validated
     * @return list<string>
     */
    private function permissions(array $validated): array
    {
        $keys = is_array($validated['permissions'] ?? null) ? $validated['permissions'] : [];

        return array_values(array_unique(array_map('strval', $keys)));
    }

    /**
     * @param  array<array-key, mixed>  $validated
     * @return array<string, int|bool>
     */
    private function limits(array $validated): array
    {
        /** @var array<string, mixed> $limits */
        $limits = is_array($validated['limits'] ?? null) ? $validated['limits'] : [];

        return [
            'max_discount_basis_points' => (int) ($limits['max_discount_basis_points'] ?? 0),
            'bill_edit_window_minutes' => (int) ($limits['bill_edit_window_minutes'] ?? 0),
            'max_return_paise' => (int) ($limits['max_return_paise'] ?? 0),
            'see_cost_and_margin' => (bool) ($limits['see_cost_and_margin'] ?? false),
        ];
    }

    private function holdsTenantWide(User $user, string $permission): bool
    {
        foreach ($this->access->assignmentsHolding($user, $permission) as $assignment) {
            if ($assignment->isTenantWide()) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  Closure(): mixed  $change
     */
    private function attempt(Closure $change, string $done): RedirectResponse
    {
        try {
            $change();
        } catch (AuthorizationException|InvalidArgumentException $e) {
            return back()->withErrors(['role' => $e->getMessage()])->withInput();
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => $done]);

        return redirect()->route('roles.index');
    }
}
