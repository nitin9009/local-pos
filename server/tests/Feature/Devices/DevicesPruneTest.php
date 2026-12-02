<?php

declare(strict_types=1);

use App\Devices\CounterService;
use App\Devices\DeviceEnrolments;
use App\Models\Branch;
use App\Models\Company;
use App\Models\DeviceEnrolment;
use App\Models\User;
use App\Tenancy\TenantContext;

/*
 * devices:prune (ADR 0022): deletes sign-up codes and device tokens that
 * expired more than a day ago, and nothing else.
 */

it('deletes sign-up codes that expired more than a day ago, and keeps the rest', function () {
    $tenant = tenantWithRoles('Prune shop');
    $admin = User::factory()->withTwoFactor()->create();

    app(TenantContext::class)->run($tenant, function () use ($admin) {
        giveRole($admin, 'admin', owner: true);
        $branch = Branch::factory()->create(['company_id' => Company::factory()->create()->id]);
        $counter = app(CounterService::class)->create($admin, $branch, 'Counter 1');

        app(DeviceEnrolments::class)->createCode($admin, $counter->load('branch'));
        $this->travel(2)->days();
        app(DeviceEnrolments::class)->createCode($admin, $counter);
    });

    $this->artisan('devices:prune')
        ->expectsOutputToContain('1 expired sign-up code(s)')
        ->assertSuccessful();

    expect(DeviceEnrolment::query()->where('enrolment_tenant_id', $tenant->id)->count())->toBe(1);
});
