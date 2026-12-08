<?php

declare(strict_types=1);

use App\Audit\Actor;
use App\Audit\AuditLogger;
use App\Authorization\RolePermissions;
use App\Authorization\RoleService;
use App\Authorization\TenantAccess;
use App\Models\Company;
use App\Models\Role;
use App\Models\RolePermission;
use App\Models\User;
use App\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

/*
 * A manage key includes its view key (ADR 0026 amendment): the check treats
 * X.manage as granting X.view, the role editor stores both, and a migration
 * gave existing roles the view keys they lacked, audited as the system.
 */

beforeEach(function () {
    $this->tenant = tenantWithRoles('Manage and view shop');
    $this->context = app(TenantContext::class);
    $this->admin = User::factory()->withTwoFactor()->create();

    $this->context->run($this->tenant, fn () => giveRole($this->admin, 'admin', owner: true));
});

/** A role written directly, past RoleService, as older roles may be. */
function roleHolding(string $name, array $permissions): Role
{
    $role = Role::query()->create(['name' => $name, 'level' => 3, 'scope_type' => Role::SCOPE_COMPANY, 'limits' => roleLimits()]);
    RolePermissions::insert($role, $permissions);

    return $role->load('permissions');
}

it('treats a manage key as including its view key, in the same scope', function () {
    $user = User::factory()->create();

    $this->context->run($this->tenant, function () use ($user) {
        $mine = Company::factory()->create();
        $other = Company::factory()->create();
        giveRole($user, roleHolding('Tax keeper', ['taxes.manage']), $mine);

        $gate = Gate::forUser($user);

        expect($gate->allows('taxes.view', [$mine]))->toBeTrue()
            ->and($gate->allows('taxes.manage', [$mine]))->toBeTrue()
            ->and($gate->allows('taxes.view'))->toBeTrue()
            ->and($gate->allows('taxes.view', [$other]))->toBeFalse()
            ->and($gate->allows('units.view', [$mine]))->toBeFalse()
            // A view key never includes the manage key.
            ->and(app(TenantAccess::class)->allows($user, 'units.manage', $mine))->toBeFalse();
    });
});

it('stores the view key with the manage key when a role is made or changed', function () {
    $this->context->run($this->tenant, function () {
        $roles = app(RoleService::class);

        $role = $roles->create($this->admin, 'Tax desk', 3, Role::SCOPE_COMPANY, ['taxes.manage', 'stock.view'], roleLimits());
        expect($role->load('permissions')->permissionKeys())->toEqualCanonicalizing(['taxes.manage', 'taxes.view', 'stock.view']);

        $role = $roles->update($this->admin, $role, ['units.manage'], roleLimits());
        expect($role->load('permissions')->permissionKeys())->toEqualCanonicalizing(['units.manage', 'units.view']);
    });
});

it('gave existing roles their view keys, once, audited as the system', function () {
    $roles = $this->context->run($this->tenant, function () {
        $byKey = fn (string $key): Role => Role::query()->where('system_key', $key)->sole();
        [$manager, $accountant, $inventory] = [$byKey('manager'), $byKey('accountant'), $byKey('inventory')];

        // As these roles were before PR-11a's keys reached them.
        RolePermission::query()->whereIn('role_id', [$manager->id, $accountant->id, $inventory->id])
            ->whereIn('permission_key', ['taxes.view', 'units.view'])->delete();

        // The business edited its Accountant role: it keeps its shape, and
        // gains only what its manage keys include.
        app(AuditLogger::class)->record('role.updated', $accountant, null, ['permissions' => []], null, Actor::user($this->admin->id));

        return [
            'manager' => $manager,
            'accountant' => $accountant,
            'inventory' => $inventory,
            'custom' => roleHolding('Old tax keeper', ['taxes.manage', 'items.manage']),
        ];
    });

    $migration = require database_path('migrations/2026_12_12_100000_grant_view_with_manage.php');
    $migration->up();

    $this->context->run($this->tenant, function () use ($roles, $migration) {
        $keys = fn (Role $role): array => $role->fresh(['permissions'])?->permissionKeys() ?? [];

        expect($keys($roles['manager']))->toContain('taxes.view', 'units.view')
            ->and($keys($roles['accountant']))->toContain('taxes.view')
            ->and($keys($roles['accountant']))->not->toContain('units.view')
            ->and($keys($roles['inventory']))->toContain('taxes.view', 'units.view')
            ->and($keys($roles['custom']))->toEqualCanonicalizing(['taxes.manage', 'taxes.view', 'items.manage', 'items.view']);

        $granted = fn () => DB::table('audit_log')->where('action', 'role.permissions_granted')
            ->whereIn('subject_id', array_map(fn (Role $role): string => $role->id, $roles))
            ->get();

        $entries = $granted();
        $byRole = $entries->keyBy('subject_id');

        expect($entries)->toHaveCount(4)
            ->and($entries->pluck('actor_type')->unique()->all())->toBe(['system'])
            ->and(json_decode((string) $byRole[$roles['accountant']->id]->new_values, true))->toEqual(['permissions' => ['taxes.view']])
            ->and(json_decode((string) $byRole[$roles['custom']->id]->new_values, true)['permissions'])->toEqualCanonicalizing(['taxes.view', 'items.view']);

        // A second run finds nothing to add.
        $migration->up();
        expect($granted())->toHaveCount(4);
    });
});
