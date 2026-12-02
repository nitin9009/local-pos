<?php

declare(strict_types=1);

use App\Authorization\TenantAccess;
use App\Devices\CounterService;
use App\Models\Branch;
use App\Models\Company;
use App\Models\MembershipRole;
use App\Models\User;
use App\Tenancy\TenantContext;

/*
 * Counter scopes (ADR 0023 §1): a counter assignment applies to that
 * counter only, never its whole branch; branch and company assignments
 * cover their counters. The database keeps a counter's branch honest.
 */

beforeEach(function () {
    $this->tenant = tenantWithRoles('Scope shop');
    $this->context = app(TenantContext::class);
    $this->context->initialize($this->tenant);

    $admin = User::factory()->withTwoFactor()->create();
    giveRole($admin, 'admin', owner: true);

    $this->company = Company::factory()->create();
    $this->otherCompany = Company::factory()->create();
    $this->branch = Branch::factory()->create(['company_id' => $this->company->id]);
    $this->otherBranch = Branch::factory()->create(['company_id' => $this->otherCompany->id]);

    $counters = app(CounterService::class);
    $this->counter = $counters->create($admin, $this->branch, 'Counter 1')->load('branch');
    $this->sibling = $counters->create($admin, $this->branch, 'Counter 2')->load('branch');
    $this->far = $counters->create($admin, $this->otherBranch, 'Counter A')->load('branch');

    $this->access = app(TenantAccess::class);
});

afterEach(fn () => $this->context->end());

function scoped(array $columns): MembershipRole
{
    return new MembershipRole($columns);
}

it('covers only its own counter with a counter assignment', function () {
    $atCounter = scoped(['branch_id' => $this->branch->id, 'counter_id' => $this->counter->id]);

    expect($this->access->covers($atCounter, $this->counter))->toBeTrue()
        ->and($this->access->covers($atCounter, $this->sibling))->toBeFalse()
        ->and($this->access->covers($atCounter, $this->branch))->toBeFalse()
        ->and($this->access->covers($atCounter, $this->company))->toBeFalse();
});

it('covers counters through their branch and company', function () {
    $atBranch = scoped(['branch_id' => $this->branch->id]);
    $atCompany = scoped(['company_id' => $this->company->id]);

    expect($this->access->covers($atBranch, $this->counter))->toBeTrue()
        ->and($this->access->covers($atBranch, $this->far))->toBeFalse()
        ->and($this->access->covers($atCompany, $this->counter))->toBeTrue()
        ->and($this->access->covers($atCompany, $this->far))->toBeFalse();
});

it('treats a branch scope as containing its counters, and a counter scope as containing only itself', function () {
    $atBranch = scoped(['branch_id' => $this->branch->id]);
    $atCounter = scoped(['branch_id' => $this->branch->id, 'counter_id' => $this->counter->id]);
    $atSibling = scoped(['branch_id' => $this->branch->id, 'counter_id' => $this->sibling->id]);

    expect($this->access->coversAssignment($atBranch, $atCounter))->toBeTrue()
        ->and($this->access->coversAssignment($atCounter, $atCounter))->toBeTrue()
        ->and($this->access->coversAssignment($atCounter, $atSibling))->toBeFalse()
        ->and($this->access->coversAssignment($atCounter, $atBranch))->toBeFalse();
});

it('refuses a counter paired with another branch, or without a branch', function () {
    $membershipId = giveRole(User::factory()->create(), 'inventory', $this->branch)->id;
    $roleId = (string) MembershipRole::query()->where('membership_id', $membershipId)->value('role_id');

    expectSqlState('23503', fn () => MembershipRole::query()->create([
        'membership_id' => $membershipId, 'role_id' => $roleId, 'branch_id' => $this->otherBranch->id, 'counter_id' => $this->counter->id,
    ]));
    expectSqlState('23514', fn () => MembershipRole::query()->create([
        'membership_id' => $membershipId, 'role_id' => $roleId, 'counter_id' => $this->counter->id,
    ]));
});
