<?php

declare(strict_types=1);

use App\Models\Company;
use App\Models\Tenant;
use App\Tenancy\TenantContext;
use App\Tenancy\TenantSession;
use Illuminate\Support\Facades\DB;
use Tests\Fixtures\RecordTenantJob;

/*
 * A job queued in a tenant context runs as that tenant in the worker, and the
 * worker returns to no tenant afterwards (QueueTenancyBootstrapper, ADR 0014).
 * Uses the real database queue and an in-process `queue:work --once`.
 */

it('runs a queued job as the tenant that queued it, then ends the context', function () {
    RecordTenantJob::reset();

    $tenantA = Tenant::factory()->create();
    $tenantB = Tenant::factory()->create();
    $tenantA->run(fn () => Company::factory()->count(2)->create());
    $tenantB->run(fn () => Company::factory()->create());

    // A block body, not an arrow function: a pending dispatch is queued when it
    // is destroyed, and an arrow function would return it past the end of run().
    $tenantA->run(function (): void {
        RecordTenantJob::dispatch()->onConnection('database');
    });

    expect(app(TenantContext::class)->isInitialized())->toBeFalse();

    $this->artisan('queue:work', ['connection' => 'database', '--once' => true, '--stop-when-empty' => true])
        ->assertSuccessful();

    expect(RecordTenantJob::$applicationTenant)->toBe($tenantA->id)
        ->and(RecordTenantJob::$databaseTenant)->toBe($tenantA->id)
        ->and(RecordTenantJob::$companiesVisible)->toBe(2)
        ->and(app(TenantContext::class)->isInitialized())->toBeFalse()
        ->and(TenantSession::current(DB::connection()))->toBeNull();
});

it('runs a job queued without a tenant with no tenant', function () {
    RecordTenantJob::reset();

    $tenant = Tenant::factory()->create();
    $tenant->run(fn () => Company::factory()->create());

    RecordTenantJob::dispatch()->onConnection('database');

    $this->artisan('queue:work', ['connection' => 'database', '--once' => true, '--stop-when-empty' => true])
        ->assertSuccessful();

    expect(RecordTenantJob::$applicationTenant)->toBeNull()
        ->and(RecordTenantJob::$databaseTenant)->toBeNull()
        ->and(RecordTenantJob::$companiesVisible)->toBe(0);
});
