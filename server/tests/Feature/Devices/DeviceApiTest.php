<?php

declare(strict_types=1);

use App\Audit\Actor;
use App\Devices\CounterService;
use App\Devices\DeviceEnrolments;
use App\Devices\DeviceService;
use App\Devices\DeviceTokens;
use App\Models\Branch;
use App\Models\Company;
use App\Models\Counter;
use App\Models\Device;
use App\Models\DeviceToken;
use App\Models\Tenant;
use App\Models\User;
use App\Platform\Tenants\TenantService;
use App\Tenancy\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Support\DeviceKeyPair;

/*
 * The device API (ADR 0022): sign-up with a one-time code, tokens by
 * signing a challenge with the device's key, revocation, and refusals that
 * reveal nothing before the device has proved its key.
 */

beforeEach(function () {
    $this->tenant = tenantWithRoles('Device shop');
    $this->context = app(TenantContext::class);
    $this->admin = User::factory()->withTwoFactor()->create();

    [$this->branch, $this->counter] = $this->context->run($this->tenant, function () {
        giveRole($this->admin, 'admin', owner: true);
        $branch = Branch::factory()->create(['company_id' => Company::factory()->create()->id]);

        return [$branch, app(CounterService::class)->create($this->admin, $branch, 'Counter 1')];
    });
});

function signUpCode(Tenant $tenant, User $admin, Counter $counter): string
{
    return app(TenantContext::class)->run($tenant, fn () => app(DeviceEnrolments::class)->createCode($admin, $counter)['code']);
}

/**
 * A code that expired a minute ago by the database's clock, which is what
 * the owner functions check: made in the past, because time travel moves
 * only PHP's clock.
 */
function expiredSignUpCode(Tenant $tenant, User $admin, Counter $counter): string
{
    test()->travel(-(DeviceEnrolments::CODE_MINUTES + 1))->minutes();

    try {
        return signUpCode($tenant, $admin, $counter);
    } finally {
        test()->travelBack();
    }
}

/**
 * @return TestResponse<JsonResponse>
 */
function enrolDevice(string $code, DeviceKeyPair $pair, ?string $deviceId = null): TestResponse
{
    return test()->postJson(route('api.v1.devices.enrol'), [
        'code' => $code,
        'public_key' => $pair->spki,
        'device_id' => $deviceId ?? (string) Str::uuid7(),
        'name' => 'Front PC',
        'app_version' => '0.1.0',
    ]);
}

/**
 * Challenge, sign, token: what the counter does each hour.
 *
 * @return TestResponse<JsonResponse>
 */
function requestToken(string $tenantId, string $deviceId, DeviceKeyPair $pair): TestResponse
{
    $nonce = (string) test()->postJson(route('api.v1.devices.challenge'), ['tenant_id' => $tenantId, 'device_id' => $deviceId])
        ->assertOk()
        ->json('nonce');

    return test()->postJson(route('api.v1.devices.token'), [
        'tenant_id' => $tenantId,
        'device_id' => $deviceId,
        'nonce' => $nonce,
        'signature' => $pair->sign(DeviceTokens::message($tenantId, $deviceId, $nonce)),
    ]);
}

/**
 * A device signed up and approved: [device ID, key pair].
 *
 * @return array{string, DeviceKeyPair}
 */
function approvedDevice(Tenant $tenant, User $admin, Counter $counter): array
{
    $pair = DeviceKeyPair::generate();
    $deviceId = (string) enrolDevice(signUpCode($tenant, $admin, $counter), $pair)->assertCreated()->json('device_id');

    app(TenantContext::class)->run($tenant, function () use ($admin, $deviceId, $pair) {
        $device = Device::query()->with(['branch', 'counter'])->findOrFail($deviceId);
        app(DeviceService::class)->approve($admin, $device, substr($pair->fingerprint(), 0, 4));
    });

    return [$deviceId, $pair];
}

function deviceRow(Tenant $tenant, string $deviceId): Device
{
    return app(TenantContext::class)->run($tenant, fn () => Device::query()->findOrFail($deviceId));
}

it('signs a device up as pending with a one-time code, kept only as a hash', function () {
    $code = signUpCode($this->tenant, $this->admin, $this->counter);
    $pair = DeviceKeyPair::generate();
    $deviceId = (string) Str::uuid7();

    enrolDevice(strtolower(str_replace('-', ' ', $code)), $pair, $deviceId)
        ->assertCreated()
        ->assertExactJson([
            'tenant_id' => $this->tenant->id,
            'device_id' => $deviceId,
            'fingerprint' => implode('-', str_split($pair->fingerprint(), 4)),
            'status' => 'pending',
        ]);

    $device = deviceRow($this->tenant, $deviceId);
    expect($device->status)->toBe(Device::STATUS_PENDING)
        ->and($device->counter_id)->toBe($this->counter->id)
        ->and($device->branch_id)->toBe($this->branch->id)
        ->and($device->key_fingerprint)->toBe($pair->fingerprint());

    $normalized = DeviceEnrolments::normalize($code);
    $enrolment = DB::table('device_enrolments')->where('enrolment_tenant_id', $this->tenant->id)->sole();
    expect($enrolment->code_hash)->toBe(DeviceEnrolments::hash($normalized))
        ->and($enrolment->code_hash)->not->toBe(hash('sha256', $normalized))
        ->and($enrolment->used_at)->not->toBeNull()
        ->and($enrolment->device_id)->toBe($deviceId);

    $this->context->run($this->tenant, function () use ($deviceId, $normalized) {
        $entry = DB::table('audit_log')->where('action', 'device.enrolled')->sole();
        expect($entry->actor_type)->toBe('device')
            ->and($entry->device_id)->toBe($deviceId)
            ->and(DB::table('audit_log')->whereRaw('new_values::text LIKE ?', ["%{$normalized}%"])->exists())->toBeFalse();
    });
});

it('refuses a used, expired or wrong code with the same answer', function () {
    $code = signUpCode($this->tenant, $this->admin, $this->counter);
    enrolDevice($code, DeviceKeyPair::generate())->assertCreated();

    $expired = expiredSignUpCode($this->tenant, $this->admin, $this->counter);

    $answers = [
        enrolDevice($code, DeviceKeyPair::generate())->assertStatus(422)->json(),
        enrolDevice($expired, DeviceKeyPair::generate())->assertStatus(422)->json(),
        enrolDevice('ZZZZ-ZZZZ', DeviceKeyPair::generate())->assertStatus(422)->json(),
    ];

    expect($answers[0])->toBe($answers[1])->toBe($answers[2])
        ->and($answers[0]['status'])->toBe('invalid');
});

it('refuses a code for a counter archived since', function () {
    $code = signUpCode($this->tenant, $this->admin, $this->counter);
    $this->context->run($this->tenant, fn () => app(CounterService::class)->archive($this->admin, $this->counter->refresh()->load('branch')));

    enrolDevice($code, DeviceKeyPair::generate())->assertStatus(422)->assertJsonPath('status', 'invalid');
});

it('accepts only ECDSA P-256 public keys', function () {
    $code = signUpCode($this->tenant, $this->admin, $this->counter);

    enrolDevice($code, DeviceKeyPair::generate('secp384r1'))->assertStatus(422)->assertJsonValidationErrors('public_key');

    // The code is still unused: a bad key never reaches it.
    enrolDevice($code, DeviceKeyPair::generate())->assertCreated();
});

it('gives an approved device an hour-long token for a signed challenge, stored as a hash', function () {
    [$deviceId, $pair] = approvedDevice($this->tenant, $this->admin, $this->counter);

    $response = requestToken($this->tenant->id, $deviceId, $pair)->assertOk()
        ->assertJsonPath('device.id', $deviceId)
        ->assertJsonPath('device.counter.name', 'Counter 1')
        ->assertJsonPath('device.branch.id', $this->branch->id);

    $token = (string) $response->json('token');
    [$id, $secret] = explode('|', $token, 2);

    expect($secret)->toStartWith('lpd_')
        ->and(DeviceToken::query()->findOrFail($id)->token)->toBe(hash('sha256', $secret))
        ->and(DeviceToken::query()->findOrFail($id)->device_tenant_id)->toBe($this->tenant->id)
        ->and(now()->diffInMinutes($response->json('expires_at')))->toEqualWithDelta(60, 1)
        ->and(now()->diffInDays($response->json('offline_until')))->toEqualWithDelta(7, 0.01);

    $this->getJson(route('api.v1.device.show'), ['Authorization' => "Bearer {$token}"])
        ->assertOk()
        ->assertJsonPath('device.id', $deviceId)
        ->assertJsonPath('device.status', 'active');
});

it('tells a pending device its status only after it proves its key', function () {
    $pair = DeviceKeyPair::generate();
    $deviceId = (string) enrolDevice(signUpCode($this->tenant, $this->admin, $this->counter), $pair)->json('device_id');

    requestToken($this->tenant->id, $deviceId, $pair)->assertForbidden()->assertJsonPath('status', 'pending');
    requestToken($this->tenant->id, $deviceId, DeviceKeyPair::generate())->assertStatus(422)->assertJsonPath('status', 'invalid');

    expect(DeviceToken::query()->where('tokenable_id', $deviceId)->exists())->toBeFalse();
});

it('uses each challenge once, and only within a minute', function () {
    [$deviceId, $pair] = approvedDevice($this->tenant, $this->admin, $this->counter);
    $tenantId = $this->tenant->id;

    $challenge = fn (): string => (string) $this->postJson(route('api.v1.devices.challenge'), ['tenant_id' => $tenantId, 'device_id' => $deviceId])->json('nonce');
    $token = fn (string $nonce, ?string $signature = null) => $this->postJson(route('api.v1.devices.token'), [
        'tenant_id' => $tenantId,
        'device_id' => $deviceId,
        'nonce' => $nonce,
        'signature' => $signature ?? $pair->sign(DeviceTokens::message($tenantId, $deviceId, $nonce)),
    ]);

    // Used once.
    $nonce = $challenge();
    $token($nonce)->assertOk();
    $token($nonce)->assertStatus(422);

    $this->travel(61)->seconds(); // stay under the per-device rate limit

    // A wrong signature uses the challenge up too.
    $nonce = $challenge();
    $token($nonce, DeviceKeyPair::generate()->sign(DeviceTokens::message($tenantId, $deviceId, $nonce)))->assertStatus(422);
    $token($nonce)->assertStatus(422);

    $this->travel(61)->seconds(); // stay under the per-device rate limit

    // A newer challenge replaces the older one.
    $older = $challenge();
    $challenge();
    $token($older)->assertStatus(422);

    $this->travel(61)->seconds(); // stay under the per-device rate limit

    // Expired.
    $nonce = $challenge();
    $this->travel(DeviceTokens::NONCE_SECONDS + 1)->seconds();
    $token($nonce)->assertStatus(422);
});

it('binds the signature to the tenant and the device', function () {
    [$deviceId, $pair] = approvedDevice($this->tenant, $this->admin, $this->counter);
    $nonce = (string) $this->postJson(route('api.v1.devices.challenge'), ['tenant_id' => $this->tenant->id, 'device_id' => $deviceId])->json('nonce');

    $this->postJson(route('api.v1.devices.token'), [
        'tenant_id' => $this->tenant->id,
        'device_id' => $deviceId,
        'nonce' => $nonce,
        'signature' => $pair->sign(DeviceTokens::message($this->tenant->id, (string) Str::uuid7(), $nonce)),
    ])->assertStatus(422);
});

it('says nothing about devices that don\'t exist', function () {
    [$deviceId, $pair] = approvedDevice($this->tenant, $this->admin, $this->counter);
    $unknown = (string) Str::uuid7();

    $real = $this->postJson(route('api.v1.devices.challenge'), ['tenant_id' => $this->tenant->id, 'device_id' => $deviceId])->assertOk();
    $fake = $this->postJson(route('api.v1.devices.challenge'), ['tenant_id' => $this->tenant->id, 'device_id' => $unknown])->assertOk();
    expect(array_keys($fake->json()))->toBe(array_keys($real->json()));

    $badSignature = $this->postJson(route('api.v1.devices.token'), [
        'tenant_id' => $this->tenant->id, 'device_id' => $deviceId, 'nonce' => $real->json('nonce'), 'signature' => DeviceKeyPair::generate()->sign('x'),
    ])->assertStatus(422)->json();
    $unknownDevice = requestToken($this->tenant->id, $unknown, $pair)->assertStatus(422)->json();
    $unknownTenant = requestToken((string) Str::uuid7(), $deviceId, $pair)->assertStatus(422)->json();

    expect($unknownDevice)->toBe($badSignature)->toBe($unknownTenant);
});

it('revokes a device at once: its token stops working and it gets no new one', function () {
    [$deviceId, $pair] = approvedDevice($this->tenant, $this->admin, $this->counter);
    $token = (string) requestToken($this->tenant->id, $deviceId, $pair)->json('token');

    $this->context->run($this->tenant, fn () => app(DeviceService::class)->revoke(
        $this->admin,
        Device::query()->with(['branch', 'counter'])->findOrFail($deviceId),
        'Stolen from the shop',
    ));

    $this->getJson(route('api.v1.device.show'), ['Authorization' => "Bearer {$token}"])
        ->assertUnauthorized()
        ->assertHeader('WWW-Authenticate', 'Bearer');
    requestToken($this->tenant->id, $deviceId, $pair)->assertForbidden()->assertJsonPath('status', 'revoked');

    expect(DeviceToken::query()->where('tokenable_id', $deviceId)->exists())->toBeFalse();
});

it('refuses an expired, malformed or missing token', function () {
    [$deviceId, $pair] = approvedDevice($this->tenant, $this->admin, $this->counter);
    $token = (string) requestToken($this->tenant->id, $deviceId, $pair)->json('token');
    [$id] = explode('|', $token, 2);

    foreach (['', 'nonsense', 'not-a-uuid|secret', "{$id}|wrong-secret", "{$id}|"] as $bad) {
        $this->getJson(route('api.v1.device.show'), ['Authorization' => "Bearer {$bad}"])->assertUnauthorized();
    }

    $this->travel(DeviceTokens::TOKEN_MINUTES + 1)->minutes();
    $this->getJson(route('api.v1.device.show'), ['Authorization' => "Bearer {$token}"])->assertUnauthorized();
});

it('requires the route\'s ability on the token', function () {
    [$deviceId] = approvedDevice($this->tenant, $this->admin, $this->counter);
    $device = deviceRow($this->tenant, $deviceId);

    $secret = 'lpd_'.Str::random(40);
    $token = $device->tokens()->create([
        'name' => 'counter',
        'token' => hash('sha256', $secret),
        'abilities' => [],
        'expires_at' => now()->addHour(),
        'device_tenant_id' => $this->tenant->id,
    ]);

    $this->getJson(route('api.v1.device.show'), ['Authorization' => "Bearer {$token->id}|{$secret}"])->assertForbidden();
});

it('writes last seen at most every 5 minutes, in a few queries per request', function () {
    [$deviceId, $pair] = approvedDevice($this->tenant, $this->admin, $this->counter);
    $headers = ['Authorization' => 'Bearer '.requestToken($this->tenant->id, $deviceId, $pair)->json('token')];
    $first = deviceRow($this->tenant, $deviceId)->last_seen_at;

    $this->travel(2)->minutes();
    assertMaxQueries(10, fn () => $this->getJson(route('api.v1.device.show'), $headers)->assertOk());
    expect(deviceRow($this->tenant, $deviceId)->last_seen_at?->equalTo($first))->toBeTrue();

    $this->travel(4)->minutes();
    $this->getJson(route('api.v1.device.show'), $headers)->assertOk();
    expect(deviceRow($this->tenant, $deviceId)->last_seen_at?->greaterThan($first))->toBeTrue();
});

it('stops devices of a suspended business', function () {
    [$deviceId, $pair] = approvedDevice($this->tenant, $this->admin, $this->counter);
    $token = (string) requestToken($this->tenant->id, $deviceId, $pair)->json('token');

    app(TenantService::class)->suspend($this->tenant, Actor::system(), 'Unpaid');

    $this->getJson(route('api.v1.device.show'), ['Authorization' => "Bearer {$token}"])->assertUnauthorized();
    requestToken($this->tenant->id, $deviceId, $pair)->assertForbidden()->assertJsonPath('status', 'tenant_inactive');
});

it('keeps each business\'s devices to itself', function () {
    [$deviceId] = approvedDevice($this->tenant, $this->admin, $this->counter);
    $other = tenantWithRoles('Other shop');

    expect($this->context->run($other, fn () => Device::query()->find($deviceId)))->toBeNull()
        ->and($this->context->run($other, fn () => Counter::query()->find($this->counter->id)))->toBeNull();
});

it('slows down guessing of sign-up codes', function () {
    foreach (range(1, 10) as $attempt) {
        enrolDevice('AAAA-AAAA', DeviceKeyPair::generate())->assertStatus(422);
    }

    enrolDevice('AAAA-AAAA', DeviceKeyPair::generate())->assertStatus(429);
});

it('finds and uses up codes only through the owner\'s functions', function () {
    $code = DeviceEnrolments::normalize(signUpCode($this->tenant, $this->admin, $this->counter));
    $find = fn (string $hash): ?object => DB::selectOne('SELECT enrolment_id, tenant_id, counter_id FROM public.platform_device_enrolment(?)', [$hash]);

    $found = $find(DeviceEnrolments::hash($code));
    expect($found)->not->toBeNull()
        ->and($found->tenant_id)->toBe($this->tenant->id)
        ->and($found->counter_id)->toBe($this->counter->id)
        ->and($find(hash('sha256', $code)))->toBeNull();

    $deviceId = (string) enrolDevice($code, DeviceKeyPair::generate())->assertCreated()->json('device_id');

    // Used: no longer found, and can't be claimed again.
    expect($find(DeviceEnrolments::hash($code)))->toBeNull()
        ->and(DB::selectOne('SELECT public.platform_claim_device_enrolment(?, ?) AS claimed', [$found->enrolment_id, $deviceId])->claimed)->toBeFalse();

    // Expired: not found either.
    $expired = DeviceEnrolments::normalize(expiredSignUpCode($this->tenant, $this->admin, $this->counter));
    expect($find(DeviceEnrolments::hash($expired)))->toBeNull();
});
