<?php

declare(strict_types=1);

use App\Audit\Actor;
use App\Authorization\MembershipService;
use App\Models\Company;
use App\Models\Membership;
use App\Models\Tenant;
use App\Models\User;
use App\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;

/*
 * A business may require two-factor sign-in of its Admins and Accountants
 * (ADR 0027 amendment). Off by default; never shuts out the owner who turns
 * it on. Owners and Admins without it see a dismissible suggestion, and the
 * Super Admin's Tenants page shows whether each owner uses it.
 */

beforeEach(function () {
    $this->tenant = tenantWithRoles('Two-factor shop');
    $this->context = app(TenantContext::class);
});

/** Turns the business setting on or off as $actor, through the Settings page. */
function requireTwoFactor(User $actor, bool $on = true): void
{
    test()->actingAs($actor)
        ->put(route('business-settings.update'), ['key' => 'security.require_two_factor', 'level' => 'tenant', 'value' => $on])
        ->assertSessionHasNoErrors();
}

function confirmTwoFactor(User $user): void
{
    $user->forceFill(['two_factor_secret' => encrypt('secret'), 'two_factor_confirmed_at' => now()])->save();
}

it('is off by default: Admins and Accountants choose', function () {
    $admin = User::factory()->create();
    $this->context->run($this->tenant, fn () => giveRole($admin, 'admin'));

    $this->actingAs($admin)->get(route('dashboard'))->assertOk();
});

it('sends the business\'s Admins and Accountants to set it up once it is on, and nobody else', function () {
    $owner = User::factory()->withTwoFactor()->create();
    $admin = User::factory()->create();
    $accountant = User::factory()->create();
    $cashier = User::factory()->create();
    $this->context->run($this->tenant, function () use ($owner, $admin, $accountant, $cashier) {
        giveRole($owner, 'admin', owner: true);
        giveRole($admin, 'admin');
        giveRole($accountant, 'accountant', Company::factory()->create());
        giveRole($cashier, 'cashier');
    });

    requireTwoFactor($owner);

    foreach ([$admin, $accountant] as $user) {
        $this->actingAs($user)->get(route('dashboard'))
            ->assertRedirect(route('security.edit'))
            ->assertSessionHas('status', 'Your business requires two-factor sign-in for Admins and Accountants. Set it up to continue.');
    }
    // A Cashier lands on the web counter (ADR 0035 §8), which doesn't ask.
    $this->actingAs($cashier)->get(route('dashboard'))->assertRedirect(route('counter.show'));
    $this->actingAs($cashier)->get(route('counter.show'))->assertOk();

    // Once set up, it can't be turned off while the business requires it.
    confirmTwoFactor($admin);
    $this->actingAs($admin)->withSession(['auth.password_confirmed_at' => time()])
        ->get(route('security.edit'))
        ->assertInertia(fn (Assert $page) => $page
            ->where('mustKeepTwoFactor', true)
            ->where('keepTwoFactorReason', 'Your business requires two-factor sign-in for Admins and Accountants, so it stays on.'));
    $this->actingAs($admin)->withSession(['auth.password_confirmed_at' => time()])
        ->from(route('security.edit'))
        ->delete(route('two-factor.disable'))
        ->assertSessionHasErrors('two_factor');
    expect($admin->fresh()?->hasConfirmedTwoFactor())->toBeTrue();

    // Off again: back to each user's choice.
    requireTwoFactor($owner, false);
    $this->actingAs($accountant)->get(route('dashboard'))->assertOk();
});

it('never shuts out the owner who turns it on, and binds them once theirs is set up', function () {
    $owner = User::factory()->create();
    $this->context->run($this->tenant, fn () => giveRole($owner, 'admin', owner: true));

    requireTwoFactor($owner);

    $this->actingAs($owner)->get(route('dashboard'))->assertOk();
    $this->actingAs($owner)->withSession(['auth.password_confirmed_at' => time()])
        ->get(route('security.edit'))
        ->assertInertia(fn (Assert $page) => $page->where('mustKeepTwoFactor', false));

    confirmTwoFactor($owner);

    $this->actingAs($owner)->withSession(['auth.password_confirmed_at' => time()])
        ->from(route('security.edit'))
        ->delete(route('two-factor.disable'))
        ->assertSessionHasErrors('two_factor');
    expect($owner->fresh()?->hasConfirmedTwoFactor())->toBeTrue();
});

it('is set only for the whole business, by someone with settings.manage there, and audited', function () {
    $owner = User::factory()->withTwoFactor()->create();
    $manager = User::factory()->create();
    $company = $this->context->run($this->tenant, function () use ($owner, $manager): Company {
        giveRole($owner, 'admin', owner: true);
        $company = Company::factory()->create();
        giveRole($manager, 'manager', $company);

        return $company;
    });

    $this->actingAs($owner)
        ->put(route('business-settings.update'), ['key' => 'security.require_two_factor', 'level' => 'company:'.$company->id, 'value' => true])
        ->assertSessionHasErrors('settings');
    $this->actingAs($manager)
        ->put(route('business-settings.update'), ['key' => 'security.require_two_factor', 'level' => 'tenant', 'value' => true])
        ->assertForbidden();

    requireTwoFactor($owner);

    $this->context->run($this->tenant, function () {
        $changes = DB::table('audit_log')->where('action', 'setting.changed')->pluck('new_values')
            ->map(fn (mixed $values): mixed => json_decode((string) $values, true));
        // jsonb reorders keys: compare by key, not position.
        $entry = $changes->first(fn (mixed $values): bool => is_array($values) && ($values['key'] ?? null) === 'security.require_two_factor');
        expect($entry)->toBeArray()->toMatchArray(['key' => 'security.require_two_factor', 'scope_type' => 'tenant', 'scope_id' => null, 'value' => true]);
    });
});

it('suggests two-factor sign-in to owners and Admins without it, for 30 days after a dismissal', function () {
    $owner = User::factory()->create();
    $withIt = User::factory()->withTwoFactor()->create();
    $cashier = User::factory()->create();
    $this->context->run($this->tenant, function () use ($owner, $withIt, $cashier) {
        giveRole($owner, 'admin', owner: true);
        giveRole($withIt, 'admin');
        giveRole($cashier, 'cashier');
    });

    // A fresh session each time: the travel below would end an old one (ADR 0017).
    $prompt = function (User $user, string $page = 'dashboard'): mixed {
        $this->flushSession();

        return $this->actingAs($user)->get(route($page))->viewData('page')['props']['twoFactorPrompt'];
    };

    // A Cashier lands on the web counter (ADR 0035 §8).
    expect($prompt($owner))->toBeTrue()
        ->and($prompt($withIt))->toBeFalse()
        ->and($prompt($cashier, 'counter.show'))->toBeFalse();

    $this->flushSession();
    $this->actingAs($owner)->post(route('two-factor-prompt.dismiss'))->assertRedirect();
    expect($prompt($owner))->toBeFalse();

    $this->travel(29)->days();
    expect($prompt($owner))->toBeFalse();

    $this->travel(2)->days();
    expect($prompt($owner))->toBeTrue();
});

it('shows the Super Admin whether each owner uses two-factor sign-in, without reading the business', function () {
    $superAdmin = User::factory()->superAdmin()->withTwoFactor()->create();
    $owner = User::factory()->create();
    $this->context->run($this->tenant, fn () => app(MembershipService::class)->establishOwner($owner, Actor::system()));
    $noOwner = tenantWithRoles('No owner yet');

    $ownerTwoFactor = function (Tenant $tenant) use ($superAdmin): mixed {
        $tenants = $this->actingAs($superAdmin)->get(route('platform.tenants.index'))->viewData('page')['props']['tenants'];

        $row = collect($tenants)->firstWhere('id', $tenant->id);

        return is_array($row) && array_key_exists('owner_two_factor', $row) ? $row['owner_two_factor'] : 'missing';
    };

    expect($ownerTwoFactor($this->tenant))->toBeFalse()
        ->and($ownerTwoFactor($noOwner))->toBeNull();

    confirmTwoFactor($owner);
    expect($ownerTwoFactor($this->tenant))->toBeTrue();

    // A transfer moves it to the new owner.
    $next = User::factory()->withTwoFactor()->create();
    $this->context->run($this->tenant, function () use ($next, $superAdmin) {
        $membership = giveRole($next, 'admin');
        app(MembershipService::class)->transferOwnership($superAdmin, $membership, 'Business sold');
    });
    expect(Tenant::query()->findOrFail($this->tenant->id)->getAttribute('owner_user_id'))->toBe($next->id)
        ->and(DB::table('platform_audit_log')->where('action', 'tenant.owner_recorded')->where('subject_id', $this->tenant->id)->count())->toBe(2);
});

it('notes the owner of an older business on the next permissions:sync', function () {
    $owner = User::factory()->create();
    // Set up directly, as before this change: no owner noted on the tenant.
    $this->context->run($this->tenant, fn () => giveRole($owner, 'admin', owner: true));
    expect(Tenant::query()->findOrFail($this->tenant->id)->getAttribute('owner_user_id'))->toBeNull();

    $this->artisan('permissions:sync')->assertSuccessful();
    $this->artisan('permissions:sync')->assertSuccessful();

    expect(Tenant::query()->findOrFail($this->tenant->id)->getAttribute('owner_user_id'))->toBe($owner->id)
        ->and(DB::table('platform_audit_log')->where('action', 'tenant.owner_recorded')->where('subject_id', $this->tenant->id)->count())->toBe(1)
        ->and($this->context->run($this->tenant, fn () => Membership::query()->where('is_owner', true)->count()))->toBe(1);
});
