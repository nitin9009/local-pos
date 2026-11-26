<?php

declare(strict_types=1);

use App\Audit\Actor;
use App\Audit\AuditChain;
use App\Audit\AuditLogger;
use App\Audit\PlatformAuditLogger;
use App\Models\Company;
use App\Models\Tenant;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/*
 * The audit log on PostgreSQL 10.23 as the runtime role (ADR 0006, ADR 0015).
 */

beforeEach(function () {
    $this->tenantA = Tenant::factory()->create();
    $this->tenantB = Tenant::factory()->create();
    $this->audit = app(AuditLogger::class);
});

it('chains entries per tenant: seq 1, 2, 3 and each linked to the one before', function () {
    $records = $this->tenantA->run(function () {
        $company = Company::factory()->create();

        return [
            $this->audit->record('company.created', $company, null, ['name' => $company->name]),
            $this->audit->record('company.renamed', $company, ['name' => 'Old'], ['name' => 'New']),
            $this->audit->record('company.archived', $company),
        ];
    });

    expect(array_map(fn ($r) => $r->seq, $records))->toBe([1, 2, 3]);

    $this->tenantA->run(function () use ($records) {
        $rows = DB::select('SELECT seq, prev_hash, hash FROM public.audit_log ORDER BY seq');

        expect($rows[0]->prev_hash)->toBe(str_repeat('0', 64))
            ->and($rows[1]->prev_hash)->toBe($rows[0]->hash)
            ->and($rows[2]->prev_hash)->toBe($rows[1]->hash)
            ->and($rows[2]->hash)->toBe($records[2]->hash);

        $result = AuditChain::forTenant($this->tenantA->id)->verify(DB::connection());
        expect($result->intact)->toBeTrue()->and($result->entries)->toBe(3);
    });
});

it('keeps each tenant\'s chain separate and private', function () {
    $this->tenantA->run(fn () => $this->audit->record('a.one'));
    $this->tenantA->run(fn () => $this->audit->record('a.two'));
    $first = $this->tenantB->run(fn () => $this->audit->record('b.one'));

    expect($first->seq)->toBe(1);

    $this->tenantB->run(function () {
        expect(DB::select('SELECT action FROM public.audit_log ORDER BY seq'))
            ->toHaveCount(1)
            ->and(DB::selectOne('SELECT action FROM public.audit_log')->action)->toBe('b.one');
    });

    expect(DB::select('SELECT 1 FROM public.audit_log'))->toBe([]);
});

it('refuses to write a tenant entry without a tenant context', function () {
    expect(fn () => $this->audit->record('orphan.event'))->toThrow(LogicException::class);
});

it('records who acted and the context', function () {
    $userId = (string) Str::uuid7();
    $deviceId = (string) Str::uuid7();

    $this->tenantA->run(fn () => $this->audit->record(
        'bill.voided',
        context: ['reason' => 'Wrong item', 'request_id' => 'req-1'],
        actor: Actor::user($userId, $deviceId),
    ));

    $this->tenantA->run(function () use ($userId, $deviceId) {
        $row = DB::selectOne('SELECT actor_type, actor_id, device_id, context FROM public.audit_log');

        expect($row->actor_type)->toBe('user')
            ->and($row->actor_id)->toBe($userId)
            ->and($row->device_id)->toBe($deviceId)
            ->and(json_decode($row->context, true))->toEqual(['reason' => 'Wrong item', 'request_id' => 'req-1']);
    });
});

it('records only what changed on a model', function () {
    $this->tenantA->run(function () {
        $company = Company::factory()->create(['name' => 'Before', 'state_code' => '27']);
        $company->update(['name' => 'After']);

        $this->audit->recordChange('company.updated', $company);

        $row = DB::selectOne('SELECT subject_type, subject_id, old_values, new_values FROM public.audit_log');
        expect($row->subject_type)->toBe('company')
            ->and($row->subject_id)->toBe($company->id)
            ->and(json_decode($row->old_values, true))->toHaveKey('name', 'Before')
            ->and(json_decode($row->new_values, true))->toHaveKey('name', 'After')
            ->and(json_decode($row->new_values, true))->not->toHaveKey('state_code');
    });
});

it('verifies values that jsonb reorders or reformats', function () {
    $this->tenantA->run(function () {
        $this->audit->record('rates.changed', new: [
            'zeta' => ['b' => 2, 'a' => 1],
            'alpha' => 0.1,
            'rate' => 18.0,
            'at' => now(),
        ]);

        expect(AuditChain::forTenant($this->tenantA->id)->verify(DB::connection())->intact)->toBeTrue();
    });
});

it('chains platform entries in their own log', function () {
    $platform = app(PlatformAuditLogger::class);

    $first = $platform->record('platform.test', Actor::system());
    $second = $platform->record('platform.test', Actor::system());

    // Other entries may already exist (CI writes some before the tests run).
    expect($second->seq)->toBe($first->seq + 1)
        ->and(AuditChain::platform()->verify(DB::connection())->intact)->toBeTrue();
});

it('does not let the runtime role change or remove audit entries', function (string $statement) {
    $this->tenantA->run(fn () => $this->audit->record('kept'));
    app(PlatformAuditLogger::class)->record('kept', Actor::system());

    $this->tenantA->run(function () use ($statement) {
        expectSqlState('42501', fn () => DB::statement($statement));
    });
})->with([
    'update' => "UPDATE public.audit_log SET action = 'forged'",
    'delete' => 'DELETE FROM public.audit_log',
    'truncate' => 'TRUNCATE public.audit_log',
    'update platform' => "UPDATE public.platform_audit_log SET action = 'forged'",
    'delete platform' => 'DELETE FROM public.platform_audit_log',
    'truncate platform' => 'TRUNCATE public.platform_audit_log',
]);

it('stops even the owner from changing or removing audit entries', function (string $statement) {
    $owner = DB::connection('pgsql_owner');
    $owner->beginTransaction();

    try {
        $tenantId = (string) Str::uuid7();
        $owner->insert(
            "INSERT INTO public.tenants (id, name, status, created_at, updated_at) VALUES (?, 'Owner probe', 'active', now(), now())",
            [$tenantId],
        );
        $owner->select("SELECT pg_catalog.set_config('app.tenant_id', ?, true)", [$tenantId]);
        $owner->insert(
            "INSERT INTO public.audit_log (id, tenant_id, seq, occurred_at, actor_type, action, prev_hash, hash)
             VALUES (?, ?, 1, now(), 'system', 'probe', ?, ?)",
            [(string) Str::uuid7(), $tenantId, str_repeat('0', 64), str_repeat('1', 64)],
        );

        expectSqlState('42501', fn () => $owner->statement($statement), $owner);
    } finally {
        $owner->rollBack();
    }
})->with([
    'update' => "UPDATE public.audit_log SET action = 'forged'",
    'delete' => 'DELETE FROM public.audit_log',
    'truncate' => 'TRUNCATE public.audit_log',
]);
