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
 * day ago. Sign-up codes are kept for the record (ADR 0022 amendment).
 */

it('deletes only tokens past the cutoff, and never sign-up codes', function () {
    $tenant = tenantWithRoles('Prune shop');
    $admin = User::factory()->withTwoFactor()->create();

    $device = app(TenantContext::class)->run($tenant, function () use ($admin) {
        giveRole($admin, 'admin', owner: true);
        $branch = Branch::factory()->create(['company_id' => Company::factory()->create()->id]);
        $counter = app(CounterService::class)->create($admin, $branch, 'Counter 1');
        app(DeviceEnrolments::class)->createCode($admin, $counter->load('branch'));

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

        return $device;
    });

    $token = fn (int $hoursAgo) => $device->tokens()->create([
        'name' => 'counter',
        'token' => hash('sha256', Str::random(40)),
        'abilities' => ['device'],
        'expires_at' => now()->subHours($hoursAgo),
        'device_tenant_id' => $tenant->id,
    ]);
    $old = $token(25);
    $recent = $token(2);
    $codes = DB::table('device_enrolments')->where('enrolment_tenant_id', $tenant->id)->count();

    $this->artisan('devices:prune')->expectsOutputToContain('Deleted 1 expired device token(s).')->assertSuccessful();

    expect($codes)->toBe(1)
        ->and(DeviceToken::query()->find($old->id))->toBeNull()
        ->and(DeviceToken::query()->find($recent->id))->not->toBeNull()
        ->and(DB::table('device_enrolments')->where('enrolment_tenant_id', $tenant->id)->count())->toBe($codes);
});
