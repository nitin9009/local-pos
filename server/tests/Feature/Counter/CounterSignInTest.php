<?php

declare(strict_types=1);

use App\Authorization\MembershipService;
use App\Devices\CounterService;
use App\Devices\DeviceService;
use App\Models\Branch;
use App\Models\CashierPin;
use App\Models\Company;
use App\Models\Counter;
use App\Models\CounterSession;
use App\Models\Device;
use App\Models\Membership;
use App\Models\MembershipRole;
use App\Models\Notice;
use App\Models\Role;
use App\Models\User;
use App\Notices\Notices;
use App\Pins\CashierPins;
use App\Tenancy\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;

/*
 * Cashier PIN sign-in and counter sessions (ADR 0023): only on an approved
 * device of a counter where the cashier's role applies; the same answer
 * for every refusal before the PIN matches; escalating locks; a device
 * pause; sessions bound to the device, idle and 12-hour limits, and only
 * counter permissions.
 */

beforeEach(function () {
    $this->tenant = tenantWithRoles('Till shop');
    $this->context = app(TenantContext::class);
    $this->admin = User::factory()->withTwoFactor()->create();
    $this->cashierUser = User::factory()->create(['name' => 'Chhaya Cashier']);

    $this->context->run($this->tenant, function () {
        giveRole($this->admin, 'admin', owner: true);
        $company = Company::factory()->create();
        $this->branch = Branch::factory()->create(['company_id' => $company->id, 'code' => '739204']);
        $this->otherBranch = Branch::factory()->create(['company_id' => $company->id]);

        $counters = app(CounterService::class);
        $this->counter = $counters->create($this->admin, $this->branch, 'Counter 1')->load('branch');
        $this->otherCounter = $counters->create($this->admin, $this->branch, 'Counter 2')->load('branch');
        $this->farCounter = $counters->create($this->admin, $this->otherBranch, 'Counter A')->load('branch');

        $this->cashier = cashierAt($this->admin, $this->cashierUser, $this->counter);
        $this->tempPin = app(CashierPins::class)->issueTemporary($this->admin, $this->cashier);
    });

    [$this->device, $this->token] = approvedCounterDevice($this->tenant, $this->counter);
});

/** Gives $user the Cashier role at a counter or a whole branch. */
function cashierAt(User $admin, User $user, Counter|Branch $scope, string $role = 'cashier'): Membership
{
    $membership = Membership::query()->firstOrCreate(['user_id' => $user->id]);
    $found = Role::query()->with('permissions')->where('system_key', $role)->firstOrFail();

    app(MembershipService::class)->assignRole($admin, $membership, $found, $scope);

    return $membership->refresh();
}

/**
 * @return TestResponse<JsonResponse>
 */
function pinSignIn(string $token, string $membershipId, string $pin): TestResponse
{
    return test()->postJson(route('api.v1.counter.sessions.store'), ['membership_id' => $membershipId, 'pin' => $pin], ['Authorization' => "Bearer {$token}"]);
}

/** @return array<string, string> */
function counterHeaders(string $token, string $session): array
{
    return ['Authorization' => "Bearer {$token}", 'X-Counter-Session' => $session];
}

function storedPin(string $membershipId): CashierPin
{
    return app(TenantContext::class)->run(test()->tenant, fn () => CashierPin::query()->where('membership_id', $membershipId)->sole());
}

function storedSession(string $token): CounterSession
{
    return app(TenantContext::class)->run(test()->tenant, fn () => CounterSession::query()->findOrFail(explode('|', $token, 2)[0]));
}

/** A PIN that passes the rules and isn't $avoid. */
function otherPin(string $avoid): string
{
    return $avoid === '284917' ? '993406' : '284917';
}

it('lists who may sign in at this counter, by name', function () {
    $this->context->run($this->tenant, function () {
        cashierAt($this->admin, User::factory()->create(['name' => 'Bina Branch']), $this->branch);
        cashierAt($this->admin, User::factory()->create(['name' => 'Farah Far']), $this->farCounter);
        cashierAt($this->admin, User::factory()->create(['name' => 'Dev Other']), $this->otherCounter);
        giveRole(User::factory()->create(['name' => 'Indu Inventory']), 'inventory', $this->branch);
    });

    $cashiers = collect($this->getJson(route('api.v1.counter.cashiers'), ['Authorization' => "Bearer {$this->token}"])->assertOk()->json('cashiers'))->keyBy('name');

    // Only explicit counter roles: the Admin holds every permission, but has no Cashier role here.
    expect($cashiers->keys()->all())->toContain('Bina Branch', 'Chhaya Cashier')
        ->not->toContain('Farah Far', 'Dev Other', 'Indu Inventory', $this->admin->name)
        ->and($cashiers['Bina Branch']['has_pin'])->toBeFalse()
        ->and($cashiers['Chhaya Cashier']['has_pin'])->toBeTrue()
        ->and($cashiers['Chhaya Cashier']['pin_version'])->toBe(1)
        ->and($cashiers['Chhaya Cashier']['membership_id'])->toBe($this->cashier->id);
});

it('needs a device token that may sign cashiers in', function () {
    [, $token] = approvedCounterDevice($this->tenant, $this->counter, ['device']);

    $this->getJson(route('api.v1.counter.cashiers'), ['Authorization' => "Bearer {$token}"])->assertForbidden();
    pinSignIn($token, $this->cashier->id, $this->tempPin)->assertForbidden();
});

it('signs a cashier in with a temporary PIN that must be changed before anything else', function () {
    Route::middleware(['device:pin-login', 'counter.session'])->get('api/v1/test-selling', fn () => response()->json(['ok' => true]));

    $signedIn = pinSignIn($this->token, $this->cashier->id, $this->tempPin)
        ->assertCreated()
        ->assertJsonPath('session.name', 'Chhaya Cashier')
        ->assertJsonPath('session.must_change', true)
        ->assertJsonPath('session.idle_seconds', 300)
        ->assertJsonPath('permissions', []);
    $headers = counterHeaders($this->token, (string) $signedIn->json('token'));

    $this->getJson(route('api.v1.counter.session.show'), $headers)->assertOk();
    $this->getJson('api/v1/test-selling', $headers)->assertForbidden()->assertJsonPath('status', 'pin_change_required');

    $change = fn (string $current, string $new) => $this->putJson(route('api.v1.counter.pin.update'), ['current_pin' => $current, 'new_pin' => $new], $headers);
    $new = otherPin($this->tempPin);

    $change(otherPin($new), $new)->assertStatus(422)->assertJsonValidationErrors(['new_pin' => 'Your current PIN is wrong.']);
    $change($this->tempPin, '150885')->assertStatus(422)->assertJsonValidationErrors(['new_pin' => 'A PIN can’t be a date, such as a birthday.']);
    $change($this->tempPin, '739204')->assertStatus(422)->assertJsonValidationErrors(['new_pin' => 'A PIN can’t be the code of your branch or counter.']);
    $change($this->tempPin, $this->tempPin)->assertStatus(422)->assertJsonValidationErrors(['new_pin' => 'Choose a PIN you haven’t used for your last 3 PINs.']);
    $change($this->tempPin, $new)->assertOk();

    $this->getJson('api/v1/test-selling', $headers)->assertOk();
    $this->getJson(route('api.v1.counter.session.show'), $headers)
        ->assertJsonPath('session.must_change', false)
        ->assertJsonPath('permissions', ['sales.bill', 'sales.return', 'shifts.own'])
        ->assertJsonPath('limits.max_discount_basis_points', 500);

    $pin = storedPin($this->cashier->id);
    expect($pin->must_change)->toBeFalse()
        ->and($pin->pin_version)->toBe(2)
        ->and($pin->temporary_expires_at)->toBeNull()
        ->and($pin->previous_pins)->toHaveCount(1)
        ->and($pin->pin_hash)->not->toContain($new);
});

it('gives the same answer for every refusal before the PIN matches', function () {
    $this->context->run($this->tenant, function () {
        $this->elsewhere = cashierAt($this->admin, User::factory()->create(), $this->otherCounter);
        $this->elsewherePin = app(CashierPins::class)->issueTemporary($this->admin, $this->elsewhere);
        $this->gone = cashierAt($this->admin, User::factory()->create(), $this->counter);
        $this->gonePin = app(CashierPins::class)->issueTemporary($this->admin, $this->gone);
        app(MembershipService::class)->deactivate($this->admin, $this->gone, 'Left');
        $this->noPin = cashierAt($this->admin, User::factory()->create(), $this->counter);
    });

    $answers = [
        pinSignIn($this->token, (string) Str::uuid7(), '284917')->assertStatus(422)->json(),
        pinSignIn($this->token, 'not-a-uuid', '284917')->assertStatus(422)->json(),
        pinSignIn($this->token, $this->cashier->id, otherPin($this->tempPin))->assertStatus(422)->json(),
        pinSignIn($this->token, $this->elsewhere->id, $this->elsewherePin)->assertStatus(422)->json(),
        pinSignIn($this->token, $this->gone->id, $this->gonePin)->assertStatus(422)->json(),
        pinSignIn($this->token, $this->noPin->id, '284917')->assertStatus(422)->json(),
    ];

    expect(array_unique(array_map('json_encode', $answers)))->toHaveCount(1)
        ->and($answers[0]['status'])->toBe('failed');
});

it('locks a cashier after 5 wrong PINs, doubling each time, until an Admin unlocks it', function () {
    $wrong = otherPin($this->tempPin);

    foreach (range(1, 5) as $attempt) {
        pinSignIn($this->token, $this->cashier->id, $wrong)->assertStatus(422);
    }

    pinSignIn($this->token, $this->cashier->id, $this->tempPin)->assertStatus(423)->assertJsonPath('status', 'locked');
    $pin = storedPin($this->cashier->id);
    expect($pin->lock_level)->toBe(1)
        ->and(now()->diffInMinutes($pin->locked_until))->toEqualWithDelta(5, 0.1);

    $this->travel(6)->minutes();
    foreach (range(1, 5) as $attempt) {
        pinSignIn($this->token, $this->cashier->id, $wrong)->assertStatus(422);
    }

    $pin = storedPin($this->cashier->id);
    expect($pin->lock_level)->toBe(2)
        ->and(now()->diffInMinutes($pin->locked_until))->toEqualWithDelta(10, 0.1);

    $this->context->run($this->tenant, function () {
        expect(DB::table('audit_log')->where('action', 'cashier.pin_locked')->count())->toBe(2);
        app(CashierPins::class)->unlock($this->admin, $this->cashier);
        expect(DB::table('audit_log')->where('action', 'cashier.pin_unlocked')->count())->toBe(1);
    });

    // The 10 failures also paused this device: clear that to see the unlock work.
    RateLimiter::clear('counter-pin-device:'.$this->device->id);
    pinSignIn($this->token, $this->cashier->id, $this->tempPin)->assertCreated();
    expect(storedPin($this->cashier->id)->lock_level)->toBe(0);
});

it('caps the lock at an hour', function () {
    $this->context->run($this->tenant, fn () => CashierPin::query()->where('membership_id', $this->cashier->id)->update(['lock_level' => 6]));

    foreach (range(1, 5) as $attempt) {
        pinSignIn($this->token, $this->cashier->id, otherPin($this->tempPin));
    }

    expect(now()->diffInMinutes(storedPin($this->cashier->id)->locked_until))->toEqualWithDelta(60, 0.1);
});

it('pauses PIN entry on a device after 10 failed sign-ins, for any cashier', function () {
    foreach (range(1, 10) as $attempt) {
        pinSignIn($this->token, (string) Str::uuid7(), '284917')->assertStatus(422);
    }

    pinSignIn($this->token, $this->cashier->id, $this->tempPin)
        ->assertStatus(429)
        ->assertJsonPath('status', 'paused')
        ->assertHeader('Retry-After');

    $this->context->run($this->tenant, fn () => expect(DB::table('audit_log')->where('action', 'device.pin_entry_paused')->count())->toBe(1));

    // Another device, even on the same counter, isn't affected.
    [, $otherToken] = approvedCounterDevice($this->tenant, $this->counter);
    pinSignIn($otherToken, $this->cashier->id, $this->tempPin)->assertCreated();
});

it('refuses a temporary PIN 24 hours after it was issued', function () {
    $this->travel(25)->hours();

    pinSignIn($this->token, $this->cashier->id, $this->tempPin)->assertStatus(422)->assertJsonPath('status', 'temporary_expired');
    pinSignIn($this->token, $this->cashier->id, otherPin($this->tempPin))->assertStatus(422)->assertJsonPath('status', 'failed');
});

it('ends a session after 5 idle minutes, and keeps it while it is used', function () {
    $session = (string) pinSignIn($this->token, $this->cashier->id, $this->tempPin)->json('token');
    $headers = counterHeaders($this->token, $session);

    $this->travel(4)->minutes();
    $this->getJson(route('api.v1.counter.session.show'), $headers)->assertOk();
    $this->travel(4)->minutes();
    $this->getJson(route('api.v1.counter.session.show'), $headers)->assertOk();

    $this->travel(6)->minutes();
    $this->getJson(route('api.v1.counter.session.show'), $headers)->assertUnauthorized()->assertJsonPath('status', 'session');
    expect(storedSession($session)->end_reason)->toBe(CounterSession::END_IDLE);
});

it('ends a session at its 12-hour limit', function () {
    $session = (string) pinSignIn($this->token, $this->cashier->id, $this->tempPin)->json('token');
    $this->context->run($this->tenant, fn () => CounterSession::query()->whereKey(explode('|', $session)[0])->update(['expires_at' => now()->subMinute()]));

    $this->getJson(route('api.v1.counter.session.show'), counterHeaders($this->token, $session))->assertUnauthorized();
    expect(storedSession($session)->end_reason)->toBe(CounterSession::END_EXPIRED);
});

it('keeps a session to the device it was opened on', function () {
    $session = (string) pinSignIn($this->token, $this->cashier->id, $this->tempPin)->json('token');
    [, $otherToken] = approvedCounterDevice($this->tenant, $this->counter);

    $this->getJson(route('api.v1.counter.session.show'), counterHeaders($otherToken, $session))->assertUnauthorized();
    $this->getJson(route('api.v1.counter.session.show'), counterHeaders($this->token, explode('|', $session)[0].'|wrong'))->assertUnauthorized();
    $this->getJson(route('api.v1.counter.session.show'), counterHeaders($this->token, $session))->assertOk();
});

it('ends sessions when the role, the PIN or the device goes', function () {
    $headers = fn () => counterHeaders($this->token, (string) pinSignIn($this->token, $this->cashier->id, $this->tempPin)->assertCreated()->json('token'));

    // Role removed: refused at the next request.
    $first = $headers();
    $this->context->run($this->tenant, fn () => app(MembershipService::class)->removeRole(
        $this->admin,
        MembershipRole::query()->where('membership_id', $this->cashier->id)->sole(),
    ));
    $this->getJson(route('api.v1.counter.session.show'), $first)->assertUnauthorized();
    expect(storedSession($first['X-Counter-Session'])->end_reason)->toBe(CounterSession::END_ACCESS_REMOVED);
    $this->context->run($this->tenant, fn () => $this->cashier = cashierAt($this->admin, $this->cashierUser, $this->counter));

    // PIN reset: ended at once.
    $second = $headers();
    $this->context->run($this->tenant, fn () => $this->tempPin = app(CashierPins::class)->issueTemporary($this->admin, $this->cashier));
    expect(storedSession($second['X-Counter-Session'])->end_reason)->toBe(CounterSession::END_PIN_RESET);

    // Device revoked: ended in the same transaction.
    $third = $headers();
    $this->context->run($this->tenant, fn () => app(DeviceService::class)->revoke($this->admin, Device::query()->with(['branch', 'counter'])->findOrFail($this->device->id), 'Stolen'));
    expect(storedSession($third['X-Counter-Session'])->end_reason)->toBe(CounterSession::END_DEVICE_REVOKED);
    $this->getJson(route('api.v1.counter.session.show'), $third)->assertUnauthorized();
});

it('signs out', function () {
    $session = (string) pinSignIn($this->token, $this->cashier->id, $this->tempPin)->json('token');
    $headers = counterHeaders($this->token, $session);

    $this->deleteJson(route('api.v1.counter.sessions.destroy'), [], $headers)->assertOk();
    $this->getJson(route('api.v1.counter.session.show'), $headers)->assertUnauthorized();
    expect(storedSession($session)->end_reason)->toBe(CounterSession::END_SIGNED_OUT);
});

it('keeps a Manager off the counter until given a Cashier role there', function () {
    $manager = User::factory()->create(['name' => 'Mohan Manager']);
    $membership = $this->context->run($this->tenant, fn () => giveRole($manager, 'manager', $this->branch));

    $names = collect($this->getJson(route('api.v1.counter.cashiers'), ['Authorization' => "Bearer {$this->token}"])->json('cashiers'))->pluck('name');
    expect($names)->not->toContain('Mohan Manager');

    // No counter role, so no PIN either.
    $this->context->run($this->tenant, fn () => expect(fn () => app(CashierPins::class)->issueTemporary($this->admin, $membership))
        ->toThrow(InvalidArgumentException::class, 'Only an active person with a counter role can have a PIN.'));
});

it('gives a Manager who is also a Cashier there every counter permission, and nothing more', function () {
    $manager = User::factory()->create();
    $pin = $this->context->run($this->tenant, function () use ($manager) {
        $membership = giveRole($manager, 'manager', $this->branch);
        $membership = cashierAt($this->admin, $manager, $this->branch);

        return [$membership, app(CashierPins::class)->issueTemporary($this->admin, $membership)];
    });

    $session = (string) pinSignIn($this->token, $pin[0]->id, $pin[1])->assertCreated()->json('token');
    $headers = counterHeaders($this->token, $session);
    $new = otherPin($pin[1]);
    $this->putJson(route('api.v1.counter.pin.update'), ['current_pin' => $pin[1], 'new_pin' => $new], $headers)->assertOk();

    $this->getJson(route('api.v1.counter.session.show'), $headers)
        ->assertJsonPath('permissions', ['sales.bill', 'sales.return', 'sales.void', 'sales.approve', 'shifts.own', 'shifts.approve']);
});

it('moves a PIN to the current pepper at the next successful sign-in', function () {
    expect(storedPin($this->cashier->id)->pepper_version)->toBe(1);

    config(['pins.peppers.2' => base64_encode(random_bytes(32)), 'pins.pepper_version' => 2]);

    pinSignIn($this->token, $this->cashier->id, $this->tempPin)->assertCreated();
    expect(storedPin($this->cashier->id)->pepper_version)->toBe(2);

    pinSignIn($this->token, $this->cashier->id, $this->tempPin)->assertCreated();
});

it('records sign-ins and lock events in the business\'s audit chain, never the PIN', function () {
    pinSignIn($this->token, $this->cashier->id, $this->tempPin)->assertCreated();

    $this->context->run($this->tenant, function () {
        $entry = DB::table('audit_log')->where('action', 'counter_session.started')->sole();

        expect($entry->actor_type)->toBe('user')
            ->and($entry->actor_id)->toBe($this->cashierUser->id)
            ->and($entry->device_id)->toBe($this->device->id)
            ->and(DB::table('audit_log')->whereRaw('coalesce(new_values::text, \'\') || coalesce(context::text, \'\') || coalesce(old_values::text, \'\') LIKE ?', ["%{$this->tempPin}%"])->exists())->toBeFalse();
    });
});

it('alerts the business Admins on a cashier\'s 3rd lock in 24 hours, once', function () {
    $wrong = otherPin($this->tempPin);
    $lockOnce = function () use ($wrong): void {
        foreach (range(1, 5) as $attempt) {
            pinSignIn($this->token, $this->cashier->id, $wrong)->assertStatus(422);
        }
    };
    $alerts = fn (): int => $this->context->run($this->tenant, fn () => DB::table('audit_log')->where('action', 'cashier.pin_lockout_alert')->count());

    $lockOnce();                       // lock 1: 5 minutes
    $this->travel(6)->minutes();
    $lockOnce();                       // lock 2: 10 minutes; the device is paused too
    expect($alerts())->toBe(0);

    $this->travel(16)->minutes();      // both lock and pause are over
    $lockOnce();                       // lock 3: the alert

    expect($alerts())->toBe(1);
    $this->context->run($this->tenant, function () {
        $notices = Notice::query()->where('kind', Notices::CASHIER_LOCKOUTS)->get();
        $admin = Membership::query()->where('user_id', $this->admin->id)->sole();

        expect($notices)->toHaveCount(1)
            ->and($notices->first()?->membership_id)->toBe($admin->id)
            ->and($notices->first()?->data)->toMatchArray(['name' => 'Chhaya Cashier', 'locks' => 3, 'membership_id' => $this->cashier->id]);
    });

    $this->travel(61)->minutes();
    $lockOnce();                       // lock 4, same 24 hours: no second alert
    expect($alerts())->toBe(1);
});
