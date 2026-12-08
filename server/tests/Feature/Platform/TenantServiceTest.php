<?php

declare(strict_types=1);

use App\Audit\Actor;
use App\Audit\AuditChain;
use App\Masters\DefaultMasters;
use App\Models\Tenant;
use App\Platform\Tenants\TenantService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/*
 * Tenants are created and changed only through TenantService and the two
 * database functions; every change is audited (ADR 0015).
 */

beforeEach(function () {
    $this->service = app(TenantService::class);
    $this->superAdmin = Actor::user((string) Str::uuid7());
});

it('creates an active tenant and records it in both audit chains', function () {
    $tenant = $this->service->create('  Sharma Kirana  ', $this->superAdmin, ['request_id' => 'req-7']);

    expect($tenant->name)->toBe('Sharma Kirana')
        ->and($tenant->status)->toBe(Tenant::STATUS_ACTIVE)
        ->and(Tenant::query()->findOrFail($tenant->id)->name)->toBe('Sharma Kirana');

    $platform = DB::selectOne("SELECT actor_type, actor_id, subject_type, subject_id, new_values FROM public.platform_audit_log WHERE action = 'tenant.created' AND subject_id = ?", [$tenant->id]);
    expect($platform->subject_type)->toBe('tenant')
        ->and($platform->subject_id)->toBe($tenant->id)
        ->and($platform->actor_id)->toBe($this->superAdmin->id)
        ->and(json_decode($platform->new_values, true))->toEqual(['name' => 'Sharma Kirana', 'status' => 'active']);

    $tenant->run(function () use ($tenant) {
        $first = DB::selectOne('SELECT seq, action, subject_type, subject_id FROM public.audit_log ORDER BY seq LIMIT 1');
        expect($first->seq)->toBe(1)
            ->and($first->action)->toBe('tenant.created')
            ->and($first->subject_type)->toBe('tenant')
            ->and($first->subject_id)->toBe($tenant->id)
            ->and(AuditChain::forTenant($tenant->id)->verify(DB::connection())->intact)->toBeTrue();
    });

    expect(AuditChain::platform()->verify(DB::connection())->intact)->toBeTrue();
});

it('suspends, reactivates and renames with the old and new values and a reason', function () {
    $tenant = $this->service->create('Old Name', $this->superAdmin);

    $this->service->suspend($tenant, $this->superAdmin, 'Unpaid invoice');
    expect($tenant->fresh()?->status)->toBe(Tenant::STATUS_SUSPENDED);

    $this->service->reactivate($tenant, $this->superAdmin, 'Paid');
    $this->service->rename($tenant, 'New Name', $this->superAdmin);

    $actions = array_map(fn ($r) => $r->action, DB::select('SELECT action FROM public.platform_audit_log WHERE subject_id = ? ORDER BY seq', [$tenant->id]));
    expect($actions)->toBe(['tenant.created', 'tenant.suspended', 'tenant.reactivated', 'tenant.renamed']);

    $suspended = DB::selectOne("SELECT old_values, new_values, context FROM public.platform_audit_log WHERE action = 'tenant.suspended' AND subject_id = ?", [$tenant->id]);
    expect(json_decode($suspended->old_values, true))->toEqual(['status' => 'active'])
        ->and(json_decode($suspended->new_values, true))->toEqual(['status' => 'suspended'])
        ->and(json_decode($suspended->context, true))->toEqual(['reason' => 'Unpaid invoice']);

    $tenant->run(function () {
        // tenant.created, five system roles (role.created), the default
        // units, conversions and tax rates (ADR 0026), then the three changes.
        $defaults = count(DefaultMasters::UNITS) + count(DefaultMasters::CONVERSIONS) + count(DefaultMasters::TAX_RATES);
        expect(DB::selectOne('SELECT max(seq) AS n FROM public.audit_log')->n)->toBe(9 + $defaults);
    });
});

it('requires a name and a reason', function () {
    expect(fn () => $this->service->create('   ', $this->superAdmin))->toThrow(InvalidArgumentException::class);

    $tenant = $this->service->create('Shop', $this->superAdmin);
    expect(fn () => $this->service->suspend($tenant, $this->superAdmin, ' '))->toThrow(InvalidArgumentException::class);
});

it('keeps extra tenant attributes in the data column through the database functions', function () {
    $tenant = Tenant::query()->create(['name' => 'With data', 'plan' => 'starter']);

    expect(Tenant::query()->findOrFail($tenant->id)->getAttribute('plan'))->toBe('starter');

    $tenant->setAttribute('plan', 'growth');
    $tenant->save();
    expect(Tenant::query()->findOrFail($tenant->id)->getAttribute('plan'))->toBe('growth');
});

it('never deletes a tenant or changes its ID', function () {
    $tenant = Tenant::factory()->create();

    expect(fn () => $tenant->delete())->toThrow(LogicException::class, 'never deleted');

    $tenant->id = (string) Str::uuid7();
    expect(fn () => $tenant->save())->toThrow(LogicException::class);
});

it('does not let the runtime role write tenants directly', function (string $statement) {
    $tenant = Tenant::factory()->create();

    expectSqlState('42501', fn () => DB::statement(str_replace(':id', $tenant->id, $statement)));
})->with([
    'insert' => "INSERT INTO public.tenants (id, name, status, created_at, updated_at) VALUES ('01a20df4-ed68-7326-98e5-829caa0a0001', 'Direct', 'active', now(), now())",
    'update' => "UPDATE public.tenants SET status = 'suspended' WHERE id = ':id'",
    'delete' => "DELETE FROM public.tenants WHERE id = ':id'",
    'truncate' => 'TRUNCATE public.tenants',
]);
