<?php

declare(strict_types=1);

use App\Authorization\RoleService;
use App\Devices\DeviceEnrolments;
use App\Models\Branch;
use App\Models\Company;
use App\Models\Counter;
use App\Models\Device;
use App\Models\DeviceToken;
use App\Models\Role;
use App\Models\User;
use App\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Support\DeviceKeyPair;

/*
 * The Devices page (ADR 0022): counters, sign-up codes shown once, and
 * approving, rejecting and revoking devices. Every change needs
 * devices.manage at the branch concerned and is audited.
 */

beforeEach(function () {
    $this->tenant = tenantWithRoles('Counter shop');
    $this->context = app(TenantContext::class);
    $this->admin = User::factory()->withTwoFactor()->create(['name' => 'Asha Admin']);

    [$this->branch, $this->otherBranch] = $this->context->run($this->tenant, function () {
        giveRole($this->admin, 'admin', owner: true);
        $company = Company::factory()->create();

        return [
            Branch::factory()->create(['company_id' => $company->id, 'name' => 'Main Road']),
            Branch::factory()->create(['company_id' => $company->id, 'name' => 'Station Road']),
        ];
    });
});

function addCounter(User $user, Branch $branch, string $name = 'Counter 1'): Counter
{
    test()->actingAs($user)->post(route('devices.counters.store'), ['branch_id' => $branch->id, 'name' => $name])->assertSessionHasNoErrors();

    return app(TenantContext::class)->run(test()->tenant, fn () => Counter::query()->where('branch_id', $branch->id)->where('name', $name)->whereNull('archived_at')->sole());
}

/**
 * A pending device on $counter: [device ID, key pair].
 *
 * @return array{string, DeviceKeyPair}
 */
function pendingDevice(User $admin, Counter $counter): array
{
    test()->actingAs($admin)->post(route('devices.codes.store', $counter->id))->assertSessionHasNoErrors();
    $code = (string) data_get(session('inertia.flash_data'), 'enrolment.code');

    $pair = DeviceKeyPair::generate();
    $deviceId = (string) Str::uuid7();
    test()->postJson(route('api.v1.devices.enrol'), ['code' => $code, 'public_key' => $pair->spki, 'device_id' => $deviceId, 'name' => 'Front PC'])->assertCreated();

    return [$deviceId, $pair];
}

function storedDevice(string $id): Device
{
    return app(TenantContext::class)->run(test()->tenant, fn () => Device::query()->findOrFail($id));
}

/** @return list<string> */
function deviceAuditActions(): array
{
    return app(TenantContext::class)->run(test()->tenant, fn () => DB::table('audit_log')->orderBy('seq')->pluck('action')->all());
}

it('lists branches, counters and devices in a fixed number of queries, without a pending device\'s key code', function () {
    $counter = addCounter($this->admin, $this->branch);
    addCounter($this->admin, $this->otherBranch, 'Counter A');
    [$pendingId] = pendingDevice($this->admin, $counter);
    foreach (range(1, 4) as $i) {
        pendingDevice($this->admin, $counter);
    }

    // +1 for the notices bell on every tenant page (ADR 0023 amendment).
    $response = assertMaxQueries(26, fn () => $this->actingAs($this->admin)->get(route('devices.index')));

    $response->assertOk()->assertInertia(fn (Assert $page) => $page
        ->component('devices/index')
        ->has('branches', 2)
        ->where('branches.0.name', 'Main Road')
        ->has('counters', 2)
        ->has('devices', 5)
        ->where('devices', fn ($devices) => collect($devices)->every(fn ($device) => $device['fingerprint'] === null))
        ->where('devices', fn ($devices) => collect($devices)->contains('id', $pendingId))
        ->where('confirmLength', 4));
});

it('adds, renames and archives counters, and records each change', function () {
    $counter = addCounter($this->admin, $this->branch);

    $this->actingAs($this->admin)->post(route('devices.counters.store'), ['branch_id' => $this->branch->id, 'name' => 'counter 1'])
        ->assertSessionHasErrors('devices');
    expect(sessionError('devices'))->toBe('This branch already has a counter with that name.');

    $this->actingAs($this->admin)->put(route('devices.counters.rename', $counter->id), ['name' => 'Billing 1'])->assertSessionHasNoErrors();
    $this->actingAs($this->admin)->post(route('devices.counters.archive', $counter->id))->assertSessionHasNoErrors();

    expect(deviceAuditActions())->toContain('counter.created', 'counter.renamed', 'counter.archived');

    // An archived counter's name is free again.
    addCounter($this->admin, $this->branch, 'Billing 1');
});

it('won\'t archive a counter while a device on it is waiting or approved', function () {
    $counter = addCounter($this->admin, $this->branch);
    pendingDevice($this->admin, $counter);

    $this->actingAs($this->admin)->post(route('devices.counters.archive', $counter->id))->assertSessionHasErrors('devices');
    expect(sessionError('devices'))->toBe('Revoke or reject this counter’s devices first.');
});

it('shows a sign-up code once, stores only its hash and records that one was made', function () {
    $counter = addCounter($this->admin, $this->branch);

    $this->actingAs($this->admin)->post(route('devices.codes.store', $counter->id))->assertSessionHasNoErrors();
    $code = (string) data_get(session('inertia.flash_data'), 'enrolment.code');

    expect($code)->toMatch('/^[A-HJKMNP-Z2-9]{4}-[A-HJKMNP-Z2-9]{4}$/');

    // Stored as an HMAC, found only through the owner's function (ADR 0022 amendment).
    $stored = DB::selectOne('SELECT counter_id FROM public.platform_device_enrolment(?)', [DeviceEnrolments::hash(DeviceEnrolments::normalize($code))]);
    expect($stored?->counter_id)->toBe($counter->id)
        ->and(DB::selectOne('SELECT * FROM public.platform_device_enrolment(?)', [hash('sha256', DeviceEnrolments::normalize($code))]))->toBeNull();

    $this->context->run($this->tenant, function () use ($code) {
        $entry = DB::table('audit_log')->where('action', 'device.enrolment_created')->sole();
        expect((string) $entry->new_values)->not->toContain(DeviceEnrolments::normalize($code))
            ->and((string) $entry->context)->not->toContain(DeviceEnrolments::normalize($code));
    });

    // On the next page only.
    expect($this->actingAs($this->admin)->get(route('devices.index'))->getContent())->toContain($code)
        ->and($this->actingAs($this->admin)->get(route('devices.index'))->getContent())->not->toContain($code);
});

it('approves a device only with the start of the key code shown on the PC', function () {
    $counter = addCounter($this->admin, $this->branch);
    [$deviceId, $pair] = pendingDevice($this->admin, $counter);
    $wrong = substr($pair->fingerprint(), 0, 3).($pair->fingerprint()[3] === 'A' ? 'B' : 'A');

    $this->actingAs($this->admin)->post(route('devices.approve', $deviceId), ['fingerprint_start' => $wrong])->assertSessionHasErrors('devices');
    expect(storedDevice($deviceId)->status)->toBe(Device::STATUS_PENDING);

    $this->actingAs($this->admin)->post(route('devices.approve', $deviceId), ['fingerprint_start' => strtolower(substr($pair->fingerprint(), 0, 4))])
        ->assertSessionHasNoErrors();

    $device = storedDevice($deviceId);
    expect($device->status)->toBe(Device::STATUS_ACTIVE)
        ->and($device->approved_by)->toBe($this->admin->id)
        ->and(deviceAuditActions())->toContain('device.approved');

    $this->actingAs($this->admin)->get(route('devices.index'))->assertInertia(fn (Assert $page) => $page
        ->where('devices.0.status', 'active')
        ->where('devices.0.fingerprint', implode('-', str_split($pair->fingerprint(), 4)))
        ->where('devices.0.approved_by', 'Asha Admin'));
});

it('rejects a pending device with a reason', function () {
    $counter = addCounter($this->admin, $this->branch);
    [$deviceId] = pendingDevice($this->admin, $counter);

    $this->actingAs($this->admin)->post(route('devices.reject', $deviceId), ['reason' => ''])->assertSessionHasErrors('reason');
    $this->actingAs($this->admin)->post(route('devices.reject', $deviceId), ['reason' => 'Not our PC'])->assertSessionHasNoErrors();

    expect(storedDevice($deviceId)->status)->toBe(Device::STATUS_REJECTED)
        ->and(storedDevice($deviceId)->rejection_reason)->toBe('Not our PC')
        ->and(deviceAuditActions())->toContain('device.rejected');

    // A rejected device can't be approved after all.
    $this->actingAs($this->admin)->post(route('devices.approve', $deviceId), ['fingerprint_start' => 'AAAA'])->assertSessionHasErrors('devices');
});

it('revokes an approved device and deletes its tokens in the same step', function () {
    $counter = addCounter($this->admin, $this->branch);
    [$deviceId, $pair] = pendingDevice($this->admin, $counter);
    $this->actingAs($this->admin)->post(route('devices.approve', $deviceId), ['fingerprint_start' => substr($pair->fingerprint(), 0, 4)]);
    storedDevice($deviceId)->tokens()->create([
        'name' => 'counter', 'token' => hash('sha256', 'x'), 'abilities' => ['device'], 'expires_at' => now()->addHour(), 'device_tenant_id' => $this->tenant->id,
    ]);

    $this->actingAs($this->admin)->post(route('devices.revoke', $deviceId), ['reason' => 'Lost'])->assertSessionHasNoErrors();

    expect(storedDevice($deviceId)->status)->toBe(Device::STATUS_REVOKED)
        ->and(DeviceToken::query()->where('tokenable_id', $deviceId)->count())->toBe(0);

    $entry = $this->context->run($this->tenant, fn () => DB::table('audit_log')->where('action', 'device.revoked')->sole());
    expect(json_decode((string) $entry->context, true))->toMatchArray(['reason' => 'Lost', 'tokens_deleted' => 1]);
});

it('keeps the page and every change to people who hold devices.manage', function () {
    $manager = User::factory()->create();
    $this->context->run($this->tenant, fn () => giveRole($manager, 'manager', $this->branch));
    $counter = addCounter($this->admin, $this->branch);

    $this->actingAs($manager)->get(route('devices.index'))->assertForbidden();
    $this->actingAs($manager)->post(route('devices.codes.store', $counter->id))->assertForbidden();
    $this->actingAs($manager)->get(route('dashboard'))->assertInertia(fn (Assert $page) => $page
        ->where('navigation', fn ($items) => ! collect($items)->contains('href', '/devices')));
    $this->actingAs($this->admin)->get(route('dashboard'))->assertInertia(fn (Assert $page) => $page
        ->where('navigation', fn ($items) => collect($items)->contains('href', '/devices')));
});

it('limits someone with devices.manage at one branch to that branch', function () {
    $mainCounter = addCounter($this->admin, $this->branch);
    $stationCounter = addCounter($this->admin, $this->otherBranch, 'Counter A');
    [$stationDevice, $pair] = pendingDevice($this->admin, $stationCounter);

    $supervisor = User::factory()->create();
    $this->context->run($this->tenant, function () use ($supervisor) {
        $role = app(RoleService::class)->create($this->admin, 'Counter supervisor', 3, Role::SCOPE_BRANCH, ['devices.manage'], roleLimits());
        giveRole($supervisor, $role->refresh(), $this->branch);
    });

    $this->actingAs($supervisor)->get(route('devices.index'))->assertOk()->assertInertia(fn (Assert $page) => $page
        ->has('branches', 1)
        ->where('branches.0.id', $this->branch->id)
        ->has('counters', 1)
        ->where('counters.0.id', $mainCounter->id)
        ->has('devices', 0));

    $this->actingAs($supervisor)->post(route('devices.approve', $stationDevice), ['fingerprint_start' => substr($pair->fingerprint(), 0, 4)])
        ->assertSessionHasErrors('devices');
    expect(sessionError('devices'))->toBe('You need the permission “Register and revoke counters and devices” at this branch.')
        ->and(storedDevice($stationDevice)->status)->toBe(Device::STATUS_PENDING);

    $this->actingAs($supervisor)->post(route('devices.counters.store'), ['branch_id' => $this->otherBranch->id, 'name' => 'Sneaky'])
        ->assertSessionHasErrors('devices');
});

it('can\'t reach another business\'s devices', function () {
    $counter = addCounter($this->admin, $this->branch);
    [$deviceId] = pendingDevice($this->admin, $counter);

    $outsider = User::factory()->withTwoFactor()->create();
    $this->context->run(tenantWithRoles('Other shop'), fn () => giveRole($outsider, 'admin', owner: true));

    // A fresh session: the admin's chosen business must not carry over.
    $this->flushSession();

    $this->actingAs($outsider)->post(route('devices.revoke', $deviceId), ['reason' => 'x'])->assertNotFound();
    $this->actingAs($outsider)->post(route('devices.codes.store', $counter->id))->assertNotFound();
});
