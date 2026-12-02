<?php

declare(strict_types=1);

use App\Devices\CounterService;
use App\Devices\DeviceEnrolments;
use App\Models\Branch;
use App\Models\Company;
use App\Models\Device;
use App\Models\DeviceToken;
use App\Models\User;
use App\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/*
 * devices:prune (ADR 0022): deletes device tokens that expired more than a
 * day ago. Sign-up codes are kept for the record: the runtime user can't
 * read, change or delete them, only create them (ADR 0022 amendment).
 */

beforeEach(function () {
    $this->tenant = tenantWithRoles('Prune shop');
    $admin = User::factory()->withTwoFactor()->create();

    [$this->device, $this->code] = app(TenantContext::class)->run($this->tenant, function () use ($admin) {
        giveRole($admin, 'admin', owner: true);
        $branch = Branch::factory()->create(['company_id' => Company::factory()->create()->id]);
        $counter = app(CounterService::class)->create($admin, $branch, 'Counter 1');
        $code = app(DeviceEnrolments::class)->createCode($admin, $counter->load('branch'))['code'];

        $device = new Device;
        $device->forceFill([
            'branch_id' => $branch->id,
            'counter_id' => $counter->id,
            'kind' => Device::KIND_COUNTER,
            'name' => 'PC',
            'public_key' => 'x',
            'key_fingerprint' => Str::upper(Str::random(16)),
            'status' => Device::STATUS_ACTIVE,
        ])->save();

        return [$device, $code];
    });
});

it('deletes only tokens past the cutoff, and never sign-up codes', function () {
    $token = fn (int $hoursAgo) => $this->device->tokens()->create([
        'name' => 'counter',
        'token' => hash('sha256', Str::random(40)),
        'abilities' => ['device'],
        'expires_at' => now()->subHours($hoursAgo),
        'device_tenant_id' => $this->tenant->id,
    ]);
    $old = $token(25);
    $recent = $token(2);

    $this->artisan('devices:prune')->expectsOutputToContain('Deleted 1 expired device token(s).')->assertSuccessful();

    expect(DeviceToken::query()->find($old->id))->toBeNull()
        ->and(DeviceToken::query()->find($recent->id))->not->toBeNull()
        ->and(DB::selectOne('SELECT * FROM public.platform_device_enrolment(?)', [DeviceEnrolments::hash(DeviceEnrolments::normalize($this->code))]))->not->toBeNull();
});

it('lets the runtime user only create sign-up codes, never read, change or delete them', function () {
    expectSqlState('42501', fn () => DB::select('SELECT code_hash FROM public.device_enrolments'));
    expectSqlState('42501', fn () => DB::update('UPDATE public.device_enrolments SET used_at = now()'));
    expectSqlState('42501', fn () => DB::delete('DELETE FROM public.device_enrolments'));
});
