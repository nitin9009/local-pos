<?php

declare(strict_types=1);

use App\Audit\Actor;
use App\Audit\AuditChain;
use App\Authorization\MembershipService;
use App\Authorization\RoleService;
use App\Authorization\TenantAccess;
use App\Models\Branch;
use App\Models\Company;
use App\Models\Membership;
use App\Models\Role;
use App\Models\User;
use App\Tenancy\TenantContext;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

/*
 * The hierarchy matrix (ADR 0004): you manage only lower levels, grant only
 * what you hold, where you hold it, and limits no wider than your own. The
 * owner alone manages other Admins; nobody in the tenant manages the owner.
 */

beforeEach(function () {
    $this->tenant = tenantWithRoles();
    $this->context = app(TenantContext::class);
    $this->context->initialize($this->tenant);

    $this->members = app(MembershipService::class);
    $this->roles = app(RoleService::class);

    $this->company = Company::factory()->create();
    $this->branch = Branch::factory()->create(['company_id' => $this->company->id]);
    $this->otherBranch = Branch::factory()->create(['company_id' => $this->company->id]);

    $this->owner = User::factory()->create();
    $this->ownerMembership = $this->members->establishOwner($this->owner, Actor::system());

    $this->admin = User::factory()->create();
    $this->adminMembership = giveRole($this->admin, 'admin');
    $this->admin2 = User::factory()->create();
    $this->admin2Membership = giveRole($this->admin2, 'admin');

    $this->manager = User::factory()->create();
    $this->managerMembership = giveRole($this->manager, 'manager', $this->branch);
    $this->inventory = User::factory()->create();
    $this->inventoryMembership = giveRole($this->inventory, 'inventory', $this->branch);

    // A level-4 branch role, so there is someone below the Managers.
    $this->helperRole = $this->roles->create($this->admin, 'Stock helper', 4, Role::SCOPE_BRANCH, ['stock.view'], roleLimits());
    $this->helper = User::factory()->create();
    $this->helperMembership = giveRole($this->helper, $this->helperRole, $this->branch);
    $this->farHelper = User::factory()->create();
    $this->farHelperMembership = giveRole($this->farHelper, $this->helperRole, $this->otherBranch);

    // ADR 0004 §5: an Admin can let a Manager manage users in their branch.
    $this->userManagerRole = $this->roles->create($this->admin, 'Branch user manager', 3, Role::SCOPE_BRANCH, ['users.view', 'users.manage'], roleLimits());
});

afterEach(function () {
    $this->context->end();
});

function hierarchyDenied(Closure $action, string $because): void
{
    expect($action)->toThrow(AuthorizationException::class, $because);
}

it('lets an Admin manage lower levels', function () {
    $this->members->deactivate($this->admin, $this->managerMembership, 'Left the company');
    expect($this->managerMembership->fresh()?->status)->toBe(Membership::STATUS_DEACTIVATED);

    $this->members->reactivate($this->admin, $this->managerMembership, 'Came back');
    expect($this->managerMembership->fresh()?->status)->toBe(Membership::STATUS_ACTIVE);
});

it('stops an Admin managing another Admin, and anyone managing themselves', function () {
    hierarchyDenied(fn () => $this->members->deactivate($this->admin, $this->admin2Membership, 'x'), 'at your level or above');
    hierarchyDenied(fn () => $this->members->deactivate($this->admin, $this->adminMembership, 'x'), 'your own');
    hierarchyDenied(fn () => $this->members->assignRole($this->admin, $this->adminMembership, $this->helperRole, $this->branch), 'your own');
});

it('lets only the owner manage Admins, and nobody in the tenant manage the owner', function () {
    $this->members->deactivate($this->owner, $this->admin2Membership, 'Sold their share');
    expect($this->admin2Membership->fresh()?->status)->toBe(Membership::STATUS_DEACTIVATED);

    $newcomer = User::factory()->create();
    $membership = $this->members->addMember($this->owner, $newcomer);
    $this->members->assignRole($this->owner, $membership, Role::query()->where('system_key', 'admin')->firstOrFail());
    expect(app(TenantAccess::class)->level($newcomer))->toBe(2);

    hierarchyDenied(fn () => $this->members->assignRole($this->admin, $this->managerMembership, Role::query()->where('system_key', 'admin')->firstOrFail()), 'at your level or above');
    hierarchyDenied(fn () => $this->members->deactivate($this->admin, $this->ownerMembership, 'x'), 'Only a Super Admin');
    hierarchyDenied(fn () => $this->members->deactivate($this->owner, $this->ownerMembership, 'x'), 'your own');

    $ownerAdminRole = $this->ownerMembership->assignments()->firstOrFail();
    hierarchyDenied(fn () => $this->members->removeRole($this->admin, $ownerAdminRole), 'Only a Super Admin');
});

it('stops a Manager without users.manage from managing anyone', function () {
    hierarchyDenied(fn () => $this->members->deactivate($this->manager, $this->helperMembership, 'x'), 'Invite, deactivate and assign roles');
});

it('limits a branch user manager to lower levels in their own branch', function () {
    giveRole($this->manager, $this->userManagerRole, $this->branch);

    $this->members->deactivate($this->manager, $this->helperMembership, 'Seasonal staff');
    expect($this->helperMembership->fresh()?->status)->toBe(Membership::STATUS_DEACTIVATED);

    hierarchyDenied(fn () => $this->members->deactivate($this->manager, $this->farHelperMembership, 'x'), 'wherever this person');
    hierarchyDenied(fn () => $this->members->deactivate($this->manager, $this->inventoryMembership, 'x'), 'at your level or above');
    // Someone with no roles yet belongs to no branch: tenant-wide managers only.
    hierarchyDenied(fn () => $this->members->addMember($this->manager, User::factory()->create()), 'whole business');
});

it('grants only permissions the granter holds, where they hold them', function () {
    giveRole($this->manager, $this->userManagerRole, $this->branch);
    $newcomer = User::factory()->create();
    $membership = $this->members->addMember($this->admin, $newcomer);

    // stock.view: the Manager holds it in this branch.
    $this->members->assignRole($this->manager, $membership, $this->helperRole, $this->branch);

    // ...but not in the other branch.
    $second = $this->members->addMember($this->admin, User::factory()->create());
    hierarchyDenied(fn () => $this->members->assignRole($this->manager, $second, $this->helperRole, $this->otherBranch), 'Invite, deactivate and assign roles');

    // items.manage: the Manager doesn't hold it at all.
    $itemsRole = $this->roles->create($this->admin, 'Item clerk', 4, Role::SCOPE_BRANCH, ['items.manage'], roleLimits());
    $third = User::factory()->create();
    $thirdMembership = giveRole($third, $this->helperRole, $this->branch);
    hierarchyDenied(fn () => $this->members->assignRole($this->manager, $thirdMembership, $itemsRole, $this->branch), 'Add and change items');
});

it('grants no limit more generous than the granter\'s own', function () {
    giveRole($this->manager, $this->userManagerRole, $this->branch);
    $generous = $this->roles->create($this->admin, 'Discount desk', 4, Role::SCOPE_BRANCH, ['stock.view'], roleLimits(['max_discount_basis_points' => 3000]));

    // The Manager's ceiling is 20%; this role allows 30%.
    hierarchyDenied(fn () => $this->members->assignRole($this->manager, $this->helperMembership, $generous, $this->branch), 'Maximum discount');

    // The Admin's ceiling is 100%.
    $this->members->assignRole($this->admin, $this->helperMembership, $generous, $this->branch);
    expect(app(TenantAccess::class)->limits($this->helper, $this->branch)['max_discount_basis_points'])->toBe(3000);
});

it('assigns a role only at the scope its type requires', function () {
    $newcomer = $this->members->addMember($this->admin, User::factory()->create());
    $manager = Role::query()->where('system_key', 'manager')->firstOrFail();
    $cashier = Role::query()->where('system_key', 'cashier')->firstOrFail();

    expect(fn () => $this->members->assignRole($this->admin, $newcomer, $manager))->toThrow(InvalidArgumentException::class, 'Choose the branch')
        ->and(fn () => $this->members->assignRole($this->admin, $newcomer, $manager, $this->company))->toThrow(InvalidArgumentException::class, 'Choose the branch')
        // A Cashier goes at a branch or one counter (ADR 0023), never a whole company.
        ->and(fn () => $this->members->assignRole($this->admin, $newcomer, $cashier, $this->company))->toThrow(InvalidArgumentException::class, 'Choose the branch, or the counter');
});

it('shapes roles only below the actor, from permissions the actor holds tenant-wide', function () {
    $role = $this->roles->create($this->admin, 'Auditor', 3, Role::SCOPE_COMPANY, ['reports.accounts', 'audit.view'], roleLimits());
    expect($role->level)->toBe(3);

    expect(fn () => $this->roles->create($this->admin, 'Co-admin', 2, Role::SCOPE_COMPANY, [], roleLimits()))
        ->toThrow(InvalidArgumentException::class, 'level 3 or 4');

    hierarchyDenied(fn () => $this->roles->update($this->admin, Role::query()->where('system_key', 'admin')->firstOrFail(), [], roleLimits()), 'Admin role');
    hierarchyDenied(fn () => $this->roles->update($this->owner, Role::query()->where('system_key', 'admin')->firstOrFail(), [], roleLimits()), 'Admin role');
    hierarchyDenied(fn () => $this->roles->create($this->manager, 'Mine', 4, Role::SCOPE_BRANCH, ['stock.view'], roleLimits()), 'Create and change roles');
    hierarchyDenied(fn () => $this->roles->create($this->admin, 'Platform', 3, Role::SCOPE_BRANCH, ['platform.tenants.manage'], roleLimits()), 'not a permission a business role can have');
});

it('lets an Admin change a system role below them, and audits it', function () {
    $manager = Role::query()->where('system_key', 'manager')->with('permissions')->firstOrFail();
    $permissions = [...array_diff($manager->permissionKeys(), ['sales.void']), 'items.manage'];

    $this->roles->update($this->admin, $manager, array_values($permissions), roleLimits(['max_discount_basis_points' => 1500]));

    $fresh = Role::query()->with('permissions')->findOrFail($manager->id);
    expect($fresh->permissionKeys())->toContain('items.manage')->not->toContain('sales.void')
        ->and($fresh->limits['max_discount_basis_points'])->toBe(1500)
        ->and(Gate::forUser($this->manager)->allows('items.manage', $this->branch))->toBeTrue();

    $entry = DB::selectOne("SELECT actor_id, old_values, new_values FROM public.audit_log WHERE action = 'role.updated' AND subject_id = ? ORDER BY seq DESC LIMIT 1", [$manager->id]);
    expect($entry->actor_id)->toBe($this->admin->id)
        ->and(json_decode($entry->old_values, true)['permissions'])->toBe(['sales.void'])
        ->and(json_decode($entry->new_values, true)['permissions'])->toBe(['items.manage']);
});

it('records every membership change in the tenant audit chain', function () {
    $this->members->deactivate($this->admin, $this->managerMembership, 'Left');

    $entry = DB::selectOne("SELECT actor_type, actor_id, old_values, new_values, context FROM public.audit_log WHERE action = 'membership.deactivated' AND subject_id = ?", [$this->managerMembership->id]);
    expect($entry->actor_type)->toBe('user')
        ->and($entry->actor_id)->toBe($this->admin->id)
        ->and(json_decode($entry->old_values, true))->toEqual(['status' => 'active'])
        ->and(json_decode($entry->new_values, true))->toEqual(['status' => 'deactivated'])
        ->and(json_decode($entry->context, true)['reason'])->toBe('Left')
        ->and(AuditChain::forTenant($this->tenant->id)->verify(DB::connection())->intact)->toBeTrue();
});

it('moves ownership only through an active Super Admin, with a reason', function () {
    hierarchyDenied(fn () => $this->members->transferOwnership($this->owner, $this->adminMembership, 'x'), 'Super Admin');

    $superAdmin = User::factory()->superAdmin()->create();
    expect(fn () => $this->members->transferOwnership($superAdmin, $this->managerMembership, 'x'))
        ->toThrow(InvalidArgumentException::class, 'active Admin');

    $this->members->transferOwnership($superAdmin, $this->adminMembership, 'Business sold');

    expect($this->adminMembership->fresh()?->is_owner)->toBeTrue()
        ->and($this->ownerMembership->fresh()?->is_owner)->toBeFalse();

    $entry = DB::selectOne("SELECT actor_type, actor_id, context FROM public.audit_log WHERE action = 'membership.ownership_transferred' ORDER BY seq DESC LIMIT 1");
    expect($entry->actor_type)->toBe('support')
        ->and($entry->actor_id)->toBe($superAdmin->id)
        ->and(json_decode($entry->context, true)['reason'])->toBe('Business sold');
});

it('allows only one owner per tenant', function () {
    expect(fn () => $this->members->establishOwner(User::factory()->create(), Actor::system()))
        ->toThrow(LogicException::class, 'already has an owner');

    expectSqlState('23505', function () {
        $membership = $this->adminMembership->fresh();
        $membership->is_owner = true;
        $membership->save();
    });
});

it('never deletes roles or memberships, in code or in the database', function () {
    expect(fn () => $this->helperRole->delete())->toThrow(LogicException::class, 'archived')
        ->and(fn () => $this->helperMembership->delete())->toThrow(LogicException::class, 'deactivated');

    expectSqlState('42501', fn () => DB::delete('DELETE FROM public.roles WHERE id = ?', [$this->helperRole->id]));
    expectSqlState('42501', fn () => DB::delete('DELETE FROM public.memberships WHERE id = ?', [$this->helperMembership->id]));
});
