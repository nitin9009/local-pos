<?php

declare(strict_types=1);

use App\Models\Branch;
use App\Models\Company;
use App\Models\FinancialYear;
use App\Models\Tenant;
use App\Tenancy\TenantContext;
use App\Tenancy\TenantSession;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/*
 * Cross-tenant isolation (ADR 0006, ADR 0014), checked against PostgreSQL
 * 10.23 as the runtime role. Most checks use raw SQL, so they prove the
 * database's row-level security on its own, not Eloquent's tenant scope.
 */

beforeEach(function () {
    $this->tenantA = Tenant::factory()->create(['name' => 'Tenant A']);
    $this->tenantB = Tenant::factory()->create(['name' => 'Tenant B']);

    $this->companyA = $this->tenantA->run(fn () => Company::factory()->withGstin('27AAAAA1111A1Z1')->create(['name' => 'A Traders']));
    $this->companyB = $this->tenantB->run(fn () => Company::factory()->withGstin('27BBBBB2222B1Z2')->create(['name' => 'B Stores']));
});

/** @return list<string> */
function visibleCompanyIds(): array
{
    return array_map(fn (object $row): string => (string) $row->id, DB::select('SELECT id FROM public.companies ORDER BY name'));
}

function insertCompanyRow(string $tenantId, string $name = 'Injected'): void
{
    DB::insert(
        'INSERT INTO public.companies (id, tenant_id, name, state_code, created_at, updated_at) VALUES (?, ?, ?, ?, now(), now())',
        [(string) Str::uuid7(), $tenantId, $name, '27'],
    );
}

it('shows each tenant only its own rows', function () {
    $this->tenantA->run(function () {
        expect(visibleCompanyIds())->toBe([$this->companyA->id])
            ->and(Company::withoutGlobalScopes()->pluck('id')->all())->toBe([$this->companyA->id]);
    });

    $this->tenantB->run(function () {
        expect(visibleCompanyIds())->toBe([$this->companyB->id]);
    });
});

it('shows no rows and accepts no writes outside a tenant context', function () {
    expect(app(TenantContext::class)->isInitialized())->toBeFalse()
        ->and(TenantSession::current(DB::connection()))->toBeNull()
        ->and(visibleCompanyIds())->toBe([])
        ->and(Company::count())->toBe(0);

    expectSqlState('42501', fn () => insertCompanyRow($this->tenantA->id));
});

it('rejects rows written for another tenant', function () {
    $this->tenantA->run(function () {
        expectSqlState('42501', fn () => insertCompanyRow($this->tenantB->id));

        expectSqlState('42501', fn () => Company::query()->create(['name' => 'Smuggled', 'state_code' => '27'])
            ->forceFill(['tenant_id' => $this->tenantB->id])->save());
    });
});

it('rejects moving a row to another tenant', function () {
    $this->tenantA->run(function () {
        expectSqlState('42501', fn () => DB::update(
            'UPDATE public.companies SET tenant_id = ? WHERE id = ?',
            [$this->tenantB->id, $this->companyA->id],
        ));
    });
});

it('cannot change or delete another tenant\'s rows', function () {
    $this->tenantA->run(function () {
        expect(DB::update('UPDATE public.companies SET name = ? WHERE id = ?', ['Hacked', $this->companyB->id]))->toBe(0)
            ->and(DB::delete('DELETE FROM public.companies WHERE id = ?', [$this->companyB->id]))->toBe(0);
    });

    $this->tenantB->run(function () {
        expect(Company::query()->findOrFail($this->companyB->id)->name)->toBe('B Stores');
    });
});

it('rejects references to another tenant\'s rows', function () {
    $this->tenantA->run(function () {
        // Foreign keys are checked without row-level security, so only the
        // composite (tenant_id, company_id) key stops this.
        expectSqlState('23503', fn () => Branch::factory()->create(['company_id' => $this->companyB->id]));
        expectSqlState('23503', fn () => FinancialYear::factory()->create(['company_id' => $this->companyB->id]));

        $branch = Branch::factory()->create(['company_id' => $this->companyA->id]);
        expect($branch->company->is($this->companyA))->toBeTrue();
    });
});

it('keeps unique values unique per tenant, never across tenants', function () {
    // Another tenant may hold the same GSTIN; a cross-tenant unique key would
    // reveal that it exists.
    $this->tenantB->run(function () {
        expect(Company::factory()->withGstin('27AAAAA1111A1Z1')->create()->exists)->toBeTrue();
    });

    $this->tenantA->run(function () {
        expectSqlState('23505', fn () => Company::factory()->withGstin('27AAAAA1111A1Z1')->create());
    });
});

it('binds the table owner too, because row-level security is forced', function () {
    $owner = DB::connection('pgsql_owner');
    $owner->beginTransaction();

    try {
        $tenantId = (string) Str::uuid7();
        $owner->insert(
            'INSERT INTO public.tenants (id, name, status, created_at, updated_at) VALUES (?, ?, ?, now(), now())',
            [$tenantId, 'Owner probe', 'active'],
        );

        expectSqlState('42501', fn () => $owner->insert(
            'INSERT INTO public.companies (id, tenant_id, name, state_code, created_at, updated_at) VALUES (?, ?, ?, ?, now(), now())',
            [(string) Str::uuid7(), $tenantId, 'Owner without tenant', '27'],
        ), $owner);
    } finally {
        $owner->rollBack();
    }
});

it('does not let the runtime role switch row-level security off', function (string $statement) {
    expectSqlState('42501', fn () => DB::statement($statement));
})->with([
    'disable' => 'ALTER TABLE public.companies DISABLE ROW LEVEL SECURITY',
    'unforce' => 'ALTER TABLE public.companies NO FORCE ROW LEVEL SECURITY',
    'drop policy' => 'DROP POLICY tenant_isolation ON public.companies',
    'add policy' => 'CREATE POLICY open_door ON public.companies USING (true)',
]);

it('restores the previous context even when the work throws', function () {
    expect(fn () => $this->tenantA->run(fn () => throw new RuntimeException('boom')))
        ->toThrow(RuntimeException::class, 'boom');

    expect(app(TenantContext::class)->isInitialized())->toBeFalse()
        ->and(TenantSession::current(DB::connection()))->toBeNull();

    $this->tenantA->run(function () {
        expect(fn () => $this->tenantB->run(fn () => throw new RuntimeException('nested')))
            ->toThrow(RuntimeException::class, 'nested');

        expect(app(TenantContext::class)->id())->toBe($this->tenantA->id)
            ->and(TenantSession::current(DB::connection()))->toBe($this->tenantA->id)
            ->and(visibleCompanyIds())->toBe([$this->companyA->id]);
    });
});

it('gives a connection opened inside a tenant context that tenant', function () {
    config(['database.connections.pgsql_probe' => config('database.connections.pgsql')]);

    try {
        $this->tenantA->run(function () {
            expect(TenantSession::current(DB::connection('pgsql_probe')))->toBe($this->tenantA->id);
        });
    } finally {
        DB::purge('pgsql_probe');
    }
});

it('refuses a tenant setting that is not a UUID', function () {
    expect(fn () => TenantSession::apply(DB::connection(), "x' OR true --"))
        ->toThrow(InvalidArgumentException::class);
});

it('accepts only 1 April to 31 March financial years', function () {
    $this->tenantA->run(function () {
        $year = FinancialYear::factory()->create(['company_id' => $this->companyA->id]);
        expect($year->label())->toBe('26-27');

        expectSqlState('23514', fn () => FinancialYear::factory()->create([
            'company_id' => $this->companyA->id,
            'starts_on' => '2027-01-01',
            'ends_on' => '2027-12-31',
        ]));
        expectSqlState('23505', fn () => FinancialYear::factory()->create(['company_id' => $this->companyA->id]));
    });
});

it('rejects a GSTIN in the wrong format or for another state', function (string $gstin) {
    $this->tenantA->run(function () use ($gstin) {
        expectSqlState('23514', fn () => Company::factory()->create(['state_code' => '27', 'gstin' => $gstin]));
    });
})->with([
    'too short' => '27AAAAA1111A1Z',
    'lower case' => '27aaaaa1111a1z1',
    'other state' => '07AAAAA1111A1Z1',
]);
