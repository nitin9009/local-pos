<?php

declare(strict_types=1);

use App\Authorization\RoleService;
use App\Models\Branch;
use App\Models\Company;
use App\Models\Role;
use App\Models\RolePermission;
use App\Models\User;
use App\Tenancy\TenantContext;
use Illuminate\Support\Facades\Schema;
use Inertia\Testing\AssertableInertia as Assert;

/*
 * The role editor (ADR 0018): roles below your level, permissions you hold
 * for the whole business, limits no wider than yours; never the Admin
 * role. Limits arrive as whole numbers (basis points, paise).
 */

function limitsPayload(array $overrides = []): array
{
    return [
        'max_discount_basis_points' => 500,
        'bill_edit_window_minutes' => 15,
        'max_return_paise' => 50_000,
        'see_cost_and_margin' => false,
        ...$overrides,
    ];
}

beforeEach(function () {
    $this->tenant = tenantWithRoles('Editor shop');
    $this->context = app(TenantContext::class);
    $this->admin = User::factory()->withTwoFactor()->create();

    $this->context->run($this->tenant, function () {
        giveRole($this->admin, 'admin');
        $company = Company::factory()->create();
        $this->branch = Branch::factory()->create(['company_id' => $company->id]);
        $this->managerRole = Role::query()->where('system_key', 'manager')->with('permissions')->firstOrFail();
        $this->adminRole = Role::query()->where('system_key', 'admin')->firstOrFail();
    });
});

it('keeps no two-factor flag on roles: two-factor is each user’s choice (ADR 0027)', function () {
    expect(Schema::hasColumn('roles', 'requires_two_factor'))->toBeFalse();
});

it('creates a custom role with whole-number limits', function () {
    $this->actingAs($this->admin)
        ->post(route('roles.store'), [
            'name' => 'Stock helper',
            'level' => 4,
            'scope_type' => 'branch',
            'permissions' => ['stock.view', 'items.view'],
            'limits' => limitsPayload(['max_discount_basis_points' => 1250]),
        ])
        ->assertSessionHasNoErrors()
        ->assertRedirect(route('roles.index'));

    $this->context->run($this->tenant, function () {
        $role = Role::query()->where('name', 'Stock helper')->with('permissions')->sole();
        expect($role->level)->toBe(4)
            ->and($role->permissionKeys())->toEqualCanonicalizing(['stock.view', 'items.view'])
            ->and($role->limits['max_discount_basis_points'])->toBe(1250)
            ->and($role->limits['max_return_paise'])->toBe(50_000);
    });
});

it('changes a system role below the editor, but never the Admin role', function () {
    $this->actingAs($this->admin)
        ->put(route('roles.update', $this->managerRole->id), [
            'permissions' => [...$this->managerRole->permissionKeys(), 'items.manage'],
            'limits' => limitsPayload(),
        ])
        ->assertSessionHasNoErrors();

    expect($this->context->run($this->tenant, fn () => Role::query()->with('permissions')->findOrFail($this->managerRole->id)->permissionKeys()))->toContain('items.manage');

    $this->actingAs($this->admin)
        ->put(route('roles.update', $this->adminRole->id), ['permissions' => [], 'limits' => limitsPayload()])
        ->assertSessionHasErrors('role');
    expect(sessionError('role'))->toBe('The Admin role always holds every permission and can\'t be changed.');

    $this->actingAs($this->admin)->get(route('roles.edit', $this->adminRole->id))
        ->assertInertia(fn (Assert $page) => $page->where('role.kind', 'locked'));
});

it('marks permissions the editor can\'t give, and refuses them with the reason', function () {
    // A tenant-wide custom role holder with roles.manage but no items.manage.
    $editor = User::factory()->create();
    $this->context->run($this->tenant, function () use ($editor) {
        $role = app(RoleService::class)->create($this->admin, 'Role keeper', 3, Role::SCOPE_COMPANY, ['roles.view', 'stock.view'], roleLimits());
        // Tenant-wide for the test, so roles.manage counts for the whole business.
        RolePermission::query()->create(['role_id' => $role->id, 'permission_key' => 'roles.manage']);
        giveRole($editor, $role->refresh());
    });

    $this->actingAs($editor)->get(route('roles.create'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('groups', fn ($groups) => collect($groups)->flatMap(fn ($group) => $group['permissions'])->firstWhere('key', 'items.manage')['grantable'] === false
                && collect($groups)->flatMap(fn ($group) => $group['permissions'])->firstWhere('key', 'stock.view')['grantable'] === true));

    $this->actingAs($editor)
        ->post(route('roles.store'), [
            'name' => 'Too much',
            'level' => 4,
            'scope_type' => 'branch',
            'permissions' => ['items.manage'],
            'limits' => roleLimits(),
        ])
        ->assertSessionHasErrors('role');
    expect(sessionError('role'))->toContain('Add and change items, variants and barcodes');
});

it('refuses limits wider than the editor\'s own', function () {
    $editor = User::factory()->create();
    $this->context->run($this->tenant, function () use ($editor) {
        $role = app(RoleService::class)->create($this->admin, 'Careful', 3, Role::SCOPE_COMPANY, ['stock.view'], roleLimits(['max_discount_basis_points' => 500]));
        RolePermission::query()->create(['role_id' => $role->id, 'permission_key' => 'roles.manage']);
        giveRole($editor, $role->refresh());
    });

    $this->actingAs($editor)
        ->post(route('roles.store'), [
            'name' => 'Generous',
            'level' => 4,
            'scope_type' => 'branch',
            'permissions' => ['stock.view'],
            'limits' => limitsPayload(['max_discount_basis_points' => 2000]),
        ])
        ->assertSessionHasErrors('role');
    expect(sessionError('role'))->toContain('Maximum discount');
});

it('rejects limits that aren\'t whole numbers', function () {
    $this->actingAs($this->admin)
        ->post(route('roles.store'), [
            'name' => 'Floaty',
            'level' => 4,
            'scope_type' => 'branch',
            'permissions' => [],
            'limits' => limitsPayload(['max_return_paise' => '12.5']),
        ])
        ->assertSessionHasErrors('limits.max_return_paise');
});

it('archives a custom role with a reason, but not a system role', function () {
    $role = $this->context->run($this->tenant, fn () => app(RoleService::class)->create($this->admin, 'Seasonal', 4, Role::SCOPE_BRANCH, ['stock.view'], roleLimits()));

    $this->actingAs($this->admin)->post(route('roles.archive', $role->id), ['reason' => 'Season over'])->assertSessionHasNoErrors();
    expect($this->context->run($this->tenant, fn () => $role->fresh()?->archived_at))->not->toBeNull();

    $this->actingAs($this->admin)->post(route('roles.archive', $this->managerRole->id), ['reason' => 'x'])->assertSessionHasErrors('role');
});

it('needs roles.manage, and lists who may edit what', function () {
    $manager = User::factory()->create();
    $this->context->run($this->tenant, fn () => giveRole($manager, 'manager', $this->branch));

    $this->actingAs($manager)->get(route('roles.create'))->assertForbidden();
    $this->actingAs($manager)->get(route('roles.index'))->assertInertia(fn (Assert $page) => $page->where('canCreate', false));

    $this->actingAs($this->admin)->get(route('roles.index'))->assertInertia(fn (Assert $page) => $page
        ->where('canCreate', true)
        ->where('roles.0.kind', 'locked')
        ->where('roles.0.can_edit', false)
        ->where('roles.1.can_edit', true));
});

it('never offers or gives what only Admins may hold', function () {
    $offered = fn (Assert $page) => $page->where('groups', fn ($groups) => collect($groups)
        ->flatMap(fn ($group) => $group['permissions'])->pluck('key')->doesntContain('financial_years.lock'));

    $this->actingAs($this->admin)->get(route('roles.create'))->assertOk()->assertInertia($offered);
    $this->actingAs($this->admin)->get(route('roles.edit', $this->managerRole->id))->assertOk()->assertInertia($offered);

    $this->actingAs($this->admin)
        ->post(route('roles.store'), [
            'name' => 'Locker',
            'level' => 3,
            'scope_type' => 'company',
            'permissions' => ['accounts.view', 'financial_years.lock'],
            'limits' => limitsPayload(),
        ])
        ->assertSessionHasErrors('role');
    expect(sessionError('role'))->toBe('Only Admins can have the permission “Lock and unlock the books”.');
});
