<?php

declare(strict_types=1);

use App\Authorization\RoleService;
use App\Devices\CounterService;
use App\Models\Branch;
use App\Models\CashierPin;
use App\Models\Company;
use App\Models\CounterSession;
use App\Models\Membership;
use App\Models\MembershipRole;
use App\Models\Role;
use App\Models\User;
use App\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;

/*
 * Cashiers on the People page (ADR 0023): the Cashier role at a branch or
 * one counter; Set, Reset and Unlock PIN; "Reset all PINs" with a password
 * confirmation. Temporary PINs are shown once and never stored or audited.
 */

beforeEach(function () {
    $this->tenant = tenantWithRoles('Pin shop');
    $this->context = app(TenantContext::class);
    $this->admin = User::factory()->withTwoFactor()->create(['name' => 'Asha Admin']);
    $this->cashierUser = User::factory()->create(['name' => 'Chhaya Cashier']);

    $this->context->run($this->tenant, function () {
        giveRole($this->admin, 'admin', owner: true);
        $company = Company::factory()->create();
        $this->branch = Branch::factory()->create(['company_id' => $company->id, 'name' => 'Main Road']);
        $this->counter = app(CounterService::class)->create($this->admin, $this->branch, 'Counter 1');
        $this->cashierRole = Role::query()->where('system_key', 'cashier')->firstOrFail();
        $this->cashier = Membership::query()->create(['user_id' => $this->cashierUser->id]);
    });
});

/** @return list<array{name: string, pin: string}> */
function flashedPins(): array
{
    return (array) data_get(session('inertia.flash_data'), 'temporaryPins', []);
}

function pinRow(string $membershipId): ?CashierPin
{
    return app(TenantContext::class)->run(test()->tenant, fn () => CashierPin::query()->where('membership_id', $membershipId)->first());
}

function giveCashierAtCounter(): void
{
    test()->actingAs(test()->admin)->post(route('people.roles.assign', test()->cashier->id), [
        'role_id' => test()->cashierRole->id,
        'branch_id' => test()->branch->id,
        'counter_id' => test()->counter->id,
    ])->assertSessionHasNoErrors();
}

it('gives the Cashier role at one counter, keeping its branch', function () {
    giveCashierAtCounter();

    $assignment = $this->context->run($this->tenant, fn () => MembershipRole::query()->where('membership_id', $this->cashier->id)->sole());
    expect($assignment->counter_id)->toBe($this->counter->id)
        ->and($assignment->branch_id)->toBe($this->branch->id);

    $this->actingAs($this->admin)->get(route('people.index'))->assertInertia(fn (Assert $page) => $page
        ->where('members', fn ($members) => collect($members)->firstWhere('name', 'Chhaya Cashier')['roles'][0]['where'] === 'Counter 1 at Main Road')
        ->where('members', fn ($members) => collect($members)->firstWhere('name', 'Chhaya Cashier')['pin']['state'] === 'none')
        // Only explicit counter roles have a PIN: not the Admin.
        ->where('members', fn ($members) => collect($members)->firstWhere('name', 'Asha Admin')['pin'] === null)
        ->has('counters', 1)
        ->where('canResetAllPins', true));
});

it('gives the Cashier role only at a branch or a counter', function () {
    $this->actingAs($this->admin)->post(route('people.roles.assign', $this->cashier->id), [
        'role_id' => $this->cashierRole->id,
        'company_id' => $this->branch->company_id,
    ])->assertSessionHasErrors('people');

    expect(sessionError('people'))->toBe('Choose the branch, or the counter, the Cashier role applies to.');
});

it('sets and resets a PIN, showing it once and storing only its hash', function () {
    giveCashierAtCounter();

    $this->actingAs($this->admin)->post(route('people.pin.issue', $this->cashier->id))->assertSessionHasNoErrors();
    $first = flashedPins();
    expect($first)->toHaveCount(1)
        ->and($first[0]['name'])->toBe('Chhaya Cashier')
        ->and($first[0]['pin'])->toMatch('/^\d{6}$/');

    $pin = pinRow($this->cashier->id);
    expect($pin?->must_change)->toBeTrue()
        ->and($pin?->pin_hash)->not->toContain($first[0]['pin'])
        ->and($pin?->temporary_expires_at?->diffInHours(now(), true))->toEqualWithDelta(24, 0.1);

    $this->actingAs($this->admin)->post(route('people.pin.issue', $this->cashier->id))->assertSessionHasNoErrors();
    expect(pinRow($this->cashier->id)?->pin_version)->toBe(2)
        ->and(pinRow($this->cashier->id)?->previous_pins)->toHaveCount(1);

    $this->context->run($this->tenant, function () use ($first) {
        expect(DB::table('audit_log')->whereIn('action', ['cashier.pin_set', 'cashier.pin_reset'])->orderBy('seq')->pluck('action')->all())
            ->toBe(['cashier.pin_set', 'cashier.pin_reset'])
            ->and(DB::table('audit_log')->whereRaw('coalesce(new_values::text, \'\') || coalesce(context::text, \'\') LIKE ?', ['%'.$first[0]['pin'].'%'])->exists())->toBeFalse();
    });
});

it('gives PINs only to people with a counter role, and only to those you manage', function () {
    $inventory = User::factory()->create();
    $manager = User::factory()->create();
    $inventoryMembership = $this->context->run($this->tenant, function () use ($inventory, $manager) {
        giveRole($manager, 'manager', $this->branch);

        return giveRole($inventory, 'inventory', $this->branch);
    });
    giveCashierAtCounter();

    $this->actingAs($this->admin)->post(route('people.pin.issue', $inventoryMembership->id))->assertSessionHasErrors('people');
    expect(sessionError('people'))->toBe('Only an active person with a counter role can have a PIN.');

    // A Manager has users.view, not users.manage.
    $this->actingAs($manager)->post(route('people.pin.issue', $this->cashier->id))->assertForbidden();
});

it('unlocks a locked PIN and records it', function () {
    giveCashierAtCounter();
    $this->actingAs($this->admin)->post(route('people.pin.issue', $this->cashier->id));
    $this->context->run($this->tenant, fn () => CashierPin::query()->where('membership_id', $this->cashier->id)->update(['lock_level' => 2, 'locked_until' => now()->addMinutes(10)]));

    $this->actingAs($this->admin)->get(route('people.index'))->assertInertia(fn (Assert $page) => $page
        ->where('members', fn ($members) => collect($members)->firstWhere('name', 'Chhaya Cashier')['pin']['state'] === 'locked'));

    $this->actingAs($this->admin)->post(route('people.pin.unlock', $this->cashier->id))->assertSessionHasNoErrors();

    expect(pinRow($this->cashier->id)?->lock_level)->toBe(0)
        ->and(pinRow($this->cashier->id)?->locked_until)->toBeNull();
    $this->context->run($this->tenant, fn () => expect(DB::table('audit_log')->where('action', 'cashier.pin_unlocked')->count())->toBe(1));
});

it('resets all PINs after a password confirmation, ending every counter session', function () {
    giveCashierAtCounter();
    $second = User::factory()->create(['name' => 'Bina Biller']);
    $this->context->run($this->tenant, fn () => giveRole($second, $this->cashierRole, $this->branch));
    [$device] = approvedCounterDevice($this->tenant, $this->counter);
    $this->context->run($this->tenant, fn () => (new CounterSession)->forceFill([
        'device_id' => $device->id, 'membership_id' => $this->cashier->id, 'token_hash' => hash('sha256', 'x'),
        'started_at' => now(), 'last_activity_at' => now(), 'expires_at' => now()->addHours(12),
    ])->save());

    // Without a recent password confirmation: ask for it first.
    $this->actingAs($this->admin)->post(route('people.pins.reset-all'), ['reason' => 'Pepper lost'])
        ->assertRedirect(route('password.confirm'));
    expect(flashedPins())->toBe([]);

    $this->actingAs($this->admin)->withSession(['auth.password_confirmed_at' => time()])
        ->post(route('people.pins.reset-all'), ['reason' => 'Pepper lost'])
        ->assertSessionHasNoErrors();

    $pins = flashedPins();
    // Sorted by name; the owner Admin isn't someone the Admin manages.
    expect(array_column($pins, 'name'))->toBe(['Bina Biller', 'Chhaya Cashier'])
        ->and(array_column($pins, 'pin'))->each->toMatch('/^\d{6}$/');

    $this->context->run($this->tenant, function () {
        expect(CounterSession::query()->whereNull('ended_at')->count())->toBe(0);

        $entry = DB::table('audit_log')->where('action', 'cashier.pins_reset_all')->sole();
        expect(json_decode((string) $entry->context, true)['reason'])->toBe('Pepper lost')
            ->and(json_decode((string) $entry->new_values, true))->toMatchArray(['cashiers' => 2, 'sessions_ended' => 1]);
    });

    // The page shows the list once, with the note to destroy it.
    $html = (string) $this->actingAs($this->admin)->get(route('people.index'))->getContent();
    expect($html)->toContain($pins[0]['pin']);
    expect((string) $this->actingAs($this->admin)->get(route('people.index'))->getContent())->not->toContain($pins[0]['pin']);
});

it('keeps "Reset all PINs" to people who manage users for the whole business', function () {
    $supervisor = User::factory()->create();
    $this->context->run($this->tenant, function () use ($supervisor) {
        $role = app(RoleService::class)->create($this->admin, 'Branch people', 3, Role::SCOPE_BRANCH, ['users.view', 'users.manage'], roleLimits());
        giveRole($supervisor, $role->refresh(), $this->branch);
    });

    $this->actingAs($supervisor)->withSession(['auth.password_confirmed_at' => time()])
        ->post(route('people.pins.reset-all'), ['reason' => 'x'])
        ->assertSessionHasErrors('people');
    expect(sessionError('people'))->toBe('Only someone who manages people for the whole business can reset all PINs.');

    $this->actingAs($supervisor)->get(route('people.index'))->assertInertia(fn (Assert $page) => $page->where('canResetAllPins', false));
});
