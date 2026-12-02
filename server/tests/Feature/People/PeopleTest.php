<?php

declare(strict_types=1);

use App\Models\Branch;
use App\Models\Company;
use App\Models\Membership;
use App\Models\MembershipRole;
use App\Models\Role;
use App\Models\User;
use App\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;

/*
 * The People page (ADR 0018): list, give and remove roles, remove and
 * restore access. Every change goes through MembershipService; refusals
 * come back as translated reasons.
 */

beforeEach(function () {
    $this->tenant = tenantWithRoles('People shop');
    $this->context = app(TenantContext::class);

    [$this->company, $this->branch] = $this->context->run($this->tenant, function () {
        $company = Company::factory()->create();

        return [$company, Branch::factory()->create(['company_id' => $company->id])];
    });

    $this->owner = User::factory()->withTwoFactor()->create(['name' => 'Asha Owner']);
    $this->admin = User::factory()->withTwoFactor()->create(['name' => 'Bina Admin']);
    $this->manager = User::factory()->create(['name' => 'Chetan Manager']);

    $this->context->run($this->tenant, function () {
        giveRole($this->owner, 'admin', owner: true);
        giveRole($this->admin, 'admin');
        $this->managerMembership = giveRole($this->manager, 'manager', $this->branch);
        $this->managerRole = Role::query()->where('system_key', 'manager')->firstOrFail();
        $this->inventoryRole = Role::query()->where('system_key', 'inventory')->firstOrFail();
    });
});

it('lists people with their roles and what you may change, in a fixed number of queries', function () {
    $this->context->run($this->tenant, function () {
        foreach (range(1, 8) as $i) {
            giveRole(User::factory()->create(['name' => "Zed Staff {$i}"]), 'inventory', $this->branch);
        }
    });

    // 25, plus PIN rows, counters and role permissions for cashiers (ADR 0023).
    // +1 for the notices bell on every tenant page (ADR 0023 amendment).
    $response = assertMaxQueries(29, fn () => $this->actingAs($this->admin)->get(route('people.index')));

    $response->assertOk()->assertInertia(fn (Assert $page) => $page
        ->component('people/index')
        ->has('members', 11)
        ->where('members.0.name', 'Asha Owner')
        ->where('members.0.is_owner', true)
        ->where('members.0.can_manage', false)
        ->where('members.1.is_you', true)
        ->where('members.1.can_manage', false)
        ->where('members.2.roles.0.where', $this->branch->name)
        ->where('members.2.can_manage', true));
});

it('gives and removes a role, and records both', function () {
    $this->actingAs($this->admin)
        ->post(route('people.roles.assign', $this->managerMembership->id), ['role_id' => $this->inventoryRole->id, 'branch_id' => $this->branch->id])
        ->assertSessionHasNoErrors();

    $assignment = $this->context->run($this->tenant, fn () => MembershipRole::query()
        ->where('membership_id', $this->managerMembership->id)->where('role_id', $this->inventoryRole->id)->sole());

    $this->actingAs($this->admin)
        ->post(route('people.roles.remove', ['membership' => $this->managerMembership->id, 'assignment' => $assignment->id]))
        ->assertSessionHasNoErrors();

    $this->context->run($this->tenant, function () {
        expect(MembershipRole::query()->where('role_id', $this->inventoryRole->id)->where('membership_id', $this->managerMembership->id)->exists())->toBeFalse()
            ->and(DB::table('audit_log')->whereIn('action', ['membership.role_assigned', 'membership.role_removed'])->where('subject_id', $this->managerMembership->id)->count())->toBe(2);
    });
});

it('removes and restores access with a reason', function () {
    $this->actingAs($this->admin)
        ->post(route('people.deactivate', $this->managerMembership->id), ['reason' => 'Left the shop'])
        ->assertSessionHasNoErrors();
    expect($this->context->run($this->tenant, fn () => $this->managerMembership->fresh()?->status))->toBe(Membership::STATUS_DEACTIVATED);

    $this->actingAs($this->admin)->post(route('people.reactivate', $this->managerMembership->id), [])->assertSessionHasErrors('reason');

    $this->actingAs($this->admin)
        ->post(route('people.reactivate', $this->managerMembership->id), ['reason' => 'Came back'])
        ->assertSessionHasNoErrors();
    expect($this->context->run($this->tenant, fn () => $this->managerMembership->fresh()?->status))->toBe(Membership::STATUS_ACTIVE);
});

it('explains a refusal in the user\'s language', function () {
    $adminMembership = $this->context->run($this->tenant, fn () => Membership::query()->where('user_id', $this->owner->id)->sole());

    // An Admin can't change the owner.
    $this->actingAs($this->admin)
        ->post(route('people.deactivate', $adminMembership->id), ['reason' => 'x'])
        ->assertSessionHasErrors('people');
    expect(sessionError('people'))->toBe('Only a Super Admin can change the business owner.');

    $this->admin->forceFill(['locale' => 'hi'])->save();
    $this->actingAs($this->admin)
        ->post(route('people.deactivate', $adminMembership->id), ['reason' => 'x'])
        ->assertSessionHasErrors('people');
    expect(sessionError('people'))->toMatch('/\p{Devanagari}/u');
});

it('needs users.view to see people and users.manage to change them', function () {
    $inventory = User::factory()->create();
    $membership = $this->context->run($this->tenant, fn () => giveRole($inventory, 'inventory', $this->branch));

    $this->actingAs($inventory)->get(route('people.index'))->assertForbidden();
    $this->actingAs($this->manager)->get(route('people.index'))->assertOk();
    $this->actingAs($this->manager)->post(route('people.deactivate', $membership->id), ['reason' => 'x'])->assertForbidden();
});

it('keeps people in their own business', function () {
    $other = tenantWithRoles('Other shop');
    $stranger = $this->context->run($other, fn () => giveRole(User::factory()->create(), 'inventory'));

    $this->actingAs($this->admin)->post(route('people.deactivate', $stranger->id), ['reason' => 'x'])->assertNotFound();
});
