<?php

declare(strict_types=1);

use App\Authorization\TenantAccess;
use App\Models\Branch;
use App\Models\Company;
use App\Models\Membership;
use App\Models\Role;
use App\Models\User;
use App\Tenancy\TenantContext;
use Illuminate\Support\Facades\Gate;

/*
 * Permissions come from roles held in the current tenant, limited to where
 * each role assignment applies (ADR 0004, ADR 0018).
 */

beforeEach(function () {
    $this->tenant = tenantWithRoles();
    $this->context = app(TenantContext::class);
    $this->context->initialize($this->tenant);
    $this->access = app(TenantAccess::class);

    $this->company = Company::factory()->create();
    $this->otherCompany = Company::factory()->create();
    $this->branch = Branch::factory()->create(['company_id' => $this->company->id]);
    $this->otherBranch = Branch::factory()->create(['company_id' => $this->company->id]);
});

afterEach(function () {
    $this->context->end();
});

it('installs the five system roles when a tenant is created', function () {
    $roles = Role::query()->orderBy('level')->orderBy('system_key')->get(['system_key', 'level', 'scope_type', 'requires_two_factor']);

    expect($roles->map(fn (Role $r) => [$r->system_key, $r->level, $r->scope_type, $r->requires_two_factor])->all())->toBe([
        ['admin', 2, 'tenant', true],
        ['accountant', 3, 'company', true],
        ['inventory', 3, 'branch', false],
        ['manager', 3, 'branch', false],
        ['cashier', 4, 'counter', false],
    ]);

    $admin = Role::query()->where('system_key', 'admin')->with('permissions')->firstOrFail();
    expect($admin->permissionKeys())->toEqualCanonicalizing(array_keys(config('permissions.tenant')));
});

it('gives an Admin every tenant permission, everywhere, through the gate', function () {
    $admin = User::factory()->create();
    giveRole($admin, 'admin');

    foreach (array_keys(config('permissions.tenant')) as $permission) {
        expect(Gate::forUser($admin)->allows($permission))->toBeTrue($permission)
            ->and(Gate::forUser($admin)->allows($permission, $this->otherBranch))->toBeTrue($permission);
    }
});

it('limits a branch role to its branch', function () {
    $manager = User::factory()->create();
    giveRole($manager, 'manager', $this->branch);

    expect(Gate::forUser($manager)->allows('stock.adjust', $this->branch))->toBeTrue()
        ->and(Gate::forUser($manager)->allows('stock.adjust', $this->otherBranch))->toBeFalse()
        // A branch role doesn't reach the company above it.
        ->and(Gate::forUser($manager)->allows('companies.view', $this->company))->toBeFalse()
        // Held somewhere: enough to show a page, never to read a row.
        ->and(Gate::forUser($manager)->allows('stock.adjust'))->toBeTrue()
        ->and(Gate::forUser($manager)->allows('accounts.view'))->toBeFalse();
});

it('extends a company role to the company\'s branches and nowhere else', function () {
    $accountant = User::factory()->create();
    giveRole($accountant, 'accountant', $this->company);

    $foreignBranch = Branch::factory()->create(['company_id' => $this->otherCompany->id]);

    expect(Gate::forUser($accountant)->allows('vouchers.post', $this->company))->toBeTrue()
        ->and(Gate::forUser($accountant)->allows('vouchers.post', $this->branch))->toBeTrue()
        ->and(Gate::forUser($accountant)->allows('vouchers.post', $this->otherCompany))->toBeFalse()
        ->and(Gate::forUser($accountant)->allows('vouchers.post', $foreignBranch))->toBeFalse();
});

it('gives nothing in another tenant', function () {
    $admin = User::factory()->create();
    giveRole($admin, 'admin');

    $other = tenantWithRoles();

    $this->context->run($other, function () use ($admin) {
        expect(Gate::forUser($admin)->allows('users.manage'))->toBeFalse()
            ->and($this->access->membership($admin))->toBeNull();
    });

    expect(Gate::forUser($admin)->allows('users.manage'))->toBeTrue();
});

it('gives nothing outside a tenant', function () {
    $admin = User::factory()->create();
    giveRole($admin, 'admin');

    $this->context->end();

    expect(Gate::forUser($admin)->allows('users.manage'))->toBeFalse();
});

it('gives nothing to a deactivated membership or a deactivated user', function () {
    $admin = User::factory()->create();
    $membership = giveRole($admin, 'admin');

    $membership->status = Membership::STATUS_DEACTIVATED;
    $membership->save();
    $this->access->forget();
    expect(Gate::forUser($admin)->allows('users.manage'))->toBeFalse();

    $membership->status = Membership::STATUS_ACTIVE;
    $membership->save();
    $this->access->forget();
    $admin->forceFill(['deactivated_at' => now()]);
    expect(Gate::forUser($admin)->allows('users.manage'))->toBeFalse();
});

it('ignores an archived role', function () {
    $user = User::factory()->create();
    giveRole($user, 'manager', $this->branch);

    Role::query()->where('system_key', 'manager')->update(['archived_at' => now()]);
    $this->access->forget();

    expect(Gate::forUser($user)->allows('stock.adjust', $this->branch))->toBeFalse();
});

it('stops honouring a permission the moment it leaves the catalogue', function () {
    $admin = User::factory()->create();
    giveRole($admin, 'admin');

    $tenant = config('permissions.tenant');
    unset($tenant['stock.adjust']);
    config()->set('permissions.tenant', $tenant);

    expect(Gate::forUser($admin)->allows('stock.adjust'))->toBeFalse()
        ->and(Gate::forUser($admin)->allows('stock.view'))->toBeTrue();
});

it('answers platform permissions by active Super Admin status only', function () {
    $superAdmin = User::factory()->superAdmin()->create();
    $admin = User::factory()->create();
    giveRole($admin, 'admin');

    expect(Gate::forUser($superAdmin)->allows('platform.tenants.manage'))->toBeTrue()
        ->and(Gate::forUser($admin)->allows('platform.tenants.manage'))->toBeFalse()
        // Super Admins hold no tenant permission by status: only through support access (PR-09).
        ->and(Gate::forUser($superAdmin)->allows('users.manage'))->toBeFalse();

    $superAdmin->forceFill(['deactivated_at' => now()]);
    expect(Gate::forUser($superAdmin)->allows('platform.tenants.manage'))->toBeFalse();
});

it('leaves abilities outside the catalogue to policies', function () {
    $admin = User::factory()->create();
    giveRole($admin, 'admin');

    expect(Gate::forUser($admin)->allows('not.a.permission'))->toBeFalse();
});

it('uses the most generous limits of the roles that apply there', function () {
    $user = User::factory()->create();
    giveRole($user, 'manager', $this->branch);
    giveRole($user, 'inventory', $this->otherBranch);

    expect($this->access->limits($user, $this->branch))->toBe([
        'max_discount_basis_points' => 2000,
        'bill_edit_window_minutes' => 1440,
        'max_return_paise' => 5_000_000,
        'see_cost_and_margin' => true,
    ])->and($this->access->limits($user, $this->otherBranch))->toBe([
        'max_discount_basis_points' => 0,
        'bill_edit_window_minutes' => 0,
        'max_return_paise' => 0,
        'see_cost_and_margin' => true,
    ])->and($this->access->limits(User::factory()->create()))->toBe(roleLimits());
});

it('requires two-factor sign-in where a role in the current tenant needs it', function () {
    $accountant = User::factory()->create();
    giveRole($accountant, 'accountant', $this->company);
    $manager = User::factory()->create();
    giveRole($manager, 'manager', $this->branch);

    expect($accountant->mustUseTwoFactor())->toBeTrue()
        ->and($manager->mustUseTwoFactor())->toBeFalse();

    $this->context->end();
    expect($accountant->mustUseTwoFactor())->toBeFalse();
});

it('loads a member\'s access in a fixed number of queries, however many checks', function () {
    $user = User::factory()->create();
    giveRole($user, 'manager', $this->branch);
    giveRole($user, 'inventory', $this->otherBranch);
    $this->access->forget();

    assertMaxQueries(5, function () use ($user) {
        foreach (array_keys(config('permissions.tenant')) as $permission) {
            Gate::forUser($user)->allows($permission, $this->branch);
            Gate::forUser($user)->allows($permission, $this->otherBranch);
        }
        $this->access->limits($user, $this->branch);
        $this->access->level($user);
    });
});
