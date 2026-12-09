<?php

declare(strict_types=1);

use App\Models\Company;
use App\Models\TaxRate;
use App\Models\TaxRateVersion;
use App\Models\User;
use App\Tax\TaxRates;
use App\Tax\TaxRateService;
use App\Tenancy\TenantContext;
use App\Tenancy\TenantSession;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;

/*
 * Price slabs on tax rate versions, and extending a rate's history
 * backwards (ADR 0026 amendment of 8 Dec 2026).
 *  - Apparel, per piece: 5% up to ₹1,000 and 12% above until 21 Sep 2025;
 *    5% up to ₹2,500 and 18% above from 22 Sep 2025.
 *  - Footwear, per pair: only the 22 Sep 2025 version is a default. Its
 *    earlier, different limits are left to "Add an earlier rate" or the
 *    Phase 6 import.
 */

beforeEach(function () {
    $this->tenant = tenantWithRoles('Slab shop');
    $this->context = app(TenantContext::class);
    $this->admin = User::factory()->withTwoFactor()->create();
    $this->context->run($this->tenant, fn () => giveRole($this->admin, 'admin', owner: true));
});

function apparelRate(): TaxRate
{
    return TaxRate::query()->where('system_key', 'apparel')->sole();
}

function footwearRate(): TaxRate
{
    return TaxRate::query()->where('system_key', 'footwear')->sole();
}

/**
 * @return list<array{0: string, 1: string, 2: int|null, 3: string|null}>
 */
function versionRows(TaxRate $rate): array
{
    return $rate->versions()->get()->map(fn (TaxRateVersion $v): array => [
        $v->effective_from->toDateString(), $v->rate, $v->slab_threshold_paise, $v->rate_above,
    ])->all();
}

it('installs apparel with both dated slabs, the latest first, per piece', function () {
    $this->context->run($this->tenant, function () {
        $apparel = apparelRate();

        expect($apparel->name)->toBe('Apparel (5% up to ₹2,500 a piece, 18% above)')
            ->and($apparel->slab_unit)->toBe('piece')
            ->and(versionRows($apparel))->toBe([
                ['2017-07-01', '5.0000', 100_000, '12.0000'],
                ['2025-09-22', '5.0000', 250_000, '18.0000'],
            ]);

        // Installed in that order: the 22 Sep 2025 version first, then the older one.
        $created = DB::table('audit_log')->where('subject_id', $apparel->id)->orderBy('seq')->get(['action', 'new_values']);
        expect($created->pluck('action')->all())->toBe(['tax_rate.created', 'tax_rate.history_extended'])
            ->and(json_decode((string) $created[0]->new_values, true)['effective_from'])->toBe('2025-09-22');

        $extended = json_decode((string) $created[1]->new_values, true);
        expect($extended['previous_earliest'])->toBe('2025-09-22')
            ->and($extended['earliest'])->toBe('2017-07-01')
            ->and($extended['slab_threshold_paise'])->toBe(100_000)
            ->and($extended['rate_above'])->toBe('12');
    });
});

it('installs footwear with the 22 Sep 2025 version only, per pair', function () {
    $this->context->run($this->tenant, function () {
        $footwear = footwearRate();

        expect($footwear->name)->toBe('Footwear (5% up to ₹2,500 a pair, 18% above)')
            ->and($footwear->slab_unit)->toBe('pair')
            ->and(versionRows($footwear))->toBe([
                ['2025-09-22', '5.0000', 250_000, '18.0000'],
            ])
            ->and(DB::table('audit_log')->where('subject_id', $footwear->id)->pluck('action')->all())->toBe(['tax_rate.created']);
    });
});

it('applies apparel\'s ₹1,000 slab on 21 Sep 2025 and its ₹2,500 slab from 22 Sep 2025, per piece', function () {
    $this->context->run($this->tenant, function () {
        $rates = app(TaxRates::class);
        $before = $rates->on(apparelRate(), '2025-09-21');
        $after = $rates->on(apparelRate(), '2025-09-22');

        expect($before)->not->toBeNull()
            ->and($after)->not->toBeNull();

        // Up to and including the threshold, the lower rate.
        expect($before?->rateFor(100_000))->toBe('5')
            ->and($before?->rateFor(100_001))->toBe('12')
            ->and($before?->rateFor(250_000))->toBe('12')
            ->and($after?->rateFor(0))->toBe('5')
            ->and($after?->rateFor(100_001))->toBe('5')
            // Exactly ₹2,500 a piece: 5%.
            ->and($after?->rateFor(250_000))->toBe('5')
            ->and($after?->rateFor(250_001))->toBe('18')
            ->and($rates->on(apparelRate(), '2017-06-30'))->toBeNull()
            ->and($rates->on(apparelRate(), '2017-07-01')?->rateFor(100_000))->toBe('5');
    });
});

it('resolves no footwear rate before 22 Sep 2025, and its slab from then, per pair', function () {
    $this->context->run($this->tenant, function () {
        $rates = app(TaxRates::class);
        $from = $rates->on(footwearRate(), '2025-09-22');

        // No version in force: billing refuses such a line (the invoice PR).
        expect($rates->on(footwearRate(), '2025-09-21'))->toBeNull()
            ->and($rates->on(footwearRate(), '2022-01-01'))->toBeNull()
            ->and($from?->rateFor(250_000))->toBe('5')
            ->and($from?->rateFor(250_001))->toBe('18');
    });
});

it('charges the plain rate on a version without a slab, and refuses a negative piece value', function () {
    $this->context->run($this->tenant, function () {
        $gst18 = app(TaxRates::class)->on(TaxRate::query()->where('system_key', 'gst_18')->sole(), '2025-09-22');

        expect($gst18?->hasSlab())->toBeFalse()
            ->and($gst18?->rateFor(10_000_000))->toBe('18')
            ->and(fn () => $gst18?->rateFor(-1))->toThrow(InvalidArgumentException::class);
    });
});

it('extends a rate\'s history backwards through the service, audited with both earliest dates', function () {
    $this->context->run($this->tenant, function () {
        $service = app(TaxRateService::class);
        $rate = $service->create($this->admin, 'Shoes', 'taxable', '5', '2025-09-22', 250_000, '18');

        $version = $service->extendHistory($this->admin, $rate, '5', '2019-01-01', 100_000, '12');

        expect($version->slab_threshold_paise)->toBe(100_000)
            ->and(app(TaxRates::class)->on($rate, '2020-06-01')?->rateFor(150_000))->toBe('12');

        $audit = DB::table('audit_log')->where('action', 'tax_rate.history_extended')->where('subject_id', $rate->id)->sole();
        expect(json_decode((string) $audit->old_values, true))->toBe(['earliest' => '2025-09-22'])
            ->and(json_decode((string) $audit->new_values, true))->toMatchArray([
                'earliest' => '2019-01-01',
                'previous_earliest' => '2025-09-22',
                'version_id' => $version->id,
                'rate' => '5',
            ]);

        // And again, earlier still; never on or after the earliest date.
        $service->extendHistory($this->admin, $rate, '5', '2017-07-01');

        foreach (['2017-07-01', '2018-01-01', '2025-09-22', '2025-10-01'] as $date) {
            expect(fn () => $service->extendHistory($this->admin, $rate, '5', $date))
                ->toThrow(InvalidArgumentException::class, 'An earlier rate must take effect before the earliest date this rate already has.');
        }

        // The earliest date allowed is still 1 Jul 2017.
        $late = $service->create($this->admin, 'Late rate', 'taxable', '12', '2018-01-01');
        expect(fn () => $service->extendHistory($this->admin, $late, '12', '2017-06-30'))
            ->toThrow(InvalidArgumentException::class, 'GST rates start on 1 Jul 2017 or later.');
    });
});

it('reads the earliest version only after locking the rate, as the trigger does', function () {
    $this->context->run($this->tenant, function () {
        $service = app(TaxRateService::class);
        $rate = $service->create($this->admin, 'Bags', 'taxable', '18', '2024-01-01');
        $queries = [];
        DB::listen(function (QueryExecuted $query) use (&$queries): void {
            $queries[] = $query->sql;
        });

        $service->extendHistory($this->admin, $rate, '12', '2020-01-01');

        $lock = collect($queries)->search(fn (string $sql): bool => str_contains($sql, 'from "tax_rates"') && str_contains($sql, 'for update'));
        $earliest = collect($queries)->search(fn (string $sql): bool => str_contains($sql, 'min("effective_from")'));

        expect($lock)->toBeInt()
            ->and($earliest)->toBeInt()
            ->and($lock)->toBeLessThan($earliest);
    });
});

it('makes the database accept an earlier version only before the earliest one, for the owner too', function () {
    $this->context->run($this->tenant, function () {
        $rate = TaxRate::query()->create(['name' => 'Direct slab', 'kind' => 'taxable']);
        TaxRateVersion::query()->create(['tax_rate_id' => $rate->id, 'effective_from' => '2025-09-22', 'rate' => '5', 'slab_threshold_paise' => 250_000, 'rate_above' => '18']);

        // Earlier than the earliest: allowed.
        TaxRateVersion::query()->create(['tax_rate_id' => $rate->id, 'effective_from' => '2020-01-01', 'rate' => '5']);

        // Between versions, on the earliest, or after the latest but in the past: refused.
        expectSqlState('42501', fn () => TaxRateVersion::query()->create(['tax_rate_id' => $rate->id, 'effective_from' => '2022-01-01', 'rate' => '12']));
        expectSqlState('42501', fn () => TaxRateVersion::query()->create(['tax_rate_id' => $rate->id, 'effective_from' => TaxRates::today()->subDay()->toDateString(), 'rate' => '12']));

        // Before GST began: refused by the check constraint.
        expectSqlState('23514', fn () => TaxRateVersion::query()->create(['tax_rate_id' => $rate->id, 'effective_from' => '2017-06-30', 'rate' => '12']));

        // A slab is both or neither.
        expectSqlState('23514', fn () => TaxRateVersion::query()->create(['tax_rate_id' => $rate->id, 'effective_from' => TaxRates::today()->addDays(9)->toDateString(), 'rate' => '5', 'slab_threshold_paise' => 250_000]));
    });

    $owner = DB::connection('pgsql_owner');
    $tenantId = (string) Str::uuid7();
    $rateId = (string) Str::uuid7();
    $owner->beginTransaction();

    try {
        $owner->insert("INSERT INTO public.tenants (id, name, status, created_at, updated_at) VALUES (?, 'Owner history check', 'active', now(), now())", [$tenantId]);
        $owner->select("SELECT set_config('app.tenant_id', ?, true)", [$tenantId]);
        $owner->insert("INSERT INTO public.tax_rates (id, tenant_id, name, kind, created_at, updated_at) VALUES (?, ?, 'Owner slab', 'taxable', now(), now())", [$rateId, $tenantId]);
        $version = 'INSERT INTO public.tax_rate_versions (id, tenant_id, tax_rate_id, effective_from, rate, created_at, updated_at) VALUES (?, ?, ?, ?::date, 5, now(), now())';
        $owner->insert($version, [(string) Str::uuid7(), $tenantId, $rateId, '2025-09-22']);
        $owner->insert($version, [(string) Str::uuid7(), $tenantId, $rateId, '2019-01-01']);

        expectSqlState('42501', fn () => $owner->insert($version, [(string) Str::uuid7(), $tenantId, $rateId, '2021-01-01']), $owner);
    } finally {
        $owner->rollBack();
    }
});

it('takes two earlier versions for one rate one after the other, across two connections', function () {
    // Committed fixtures, so two separate connections see the same rate;
    // removed by the owner at the end.
    $owner = DB::connection('pgsql_owner');
    $tenantId = (string) Str::uuid7();
    $rateId = (string) Str::uuid7();
    $insert = 'INSERT INTO public.tax_rate_versions (id, tenant_id, tax_rate_id, effective_from, rate, created_at, updated_at) VALUES (?, ?, ?, ?::date, 5, now(), now())';

    $owner->transaction(function () use ($owner, $tenantId, $rateId, $insert): void {
        $owner->insert("INSERT INTO public.tenants (id, name, status, created_at, updated_at) VALUES (?, 'Concurrent history check', 'active', now(), now())", [$tenantId]);
        $owner->select("SELECT set_config('app.tenant_id', ?, true)", [$tenantId]);
        $owner->insert("INSERT INTO public.tax_rates (id, tenant_id, name, kind, created_at, updated_at) VALUES (?, ?, 'Concurrent', 'taxable', now(), now())", [$rateId, $tenantId]);
        $owner->insert($insert, [(string) Str::uuid7(), $tenantId, $rateId, '2025-09-22']);
    });

    config([
        'database.connections.pgsql_history_a' => config('database.connections.pgsql'),
        'database.connections.pgsql_history_b' => config('database.connections.pgsql'),
    ]);
    $a = DB::connection('pgsql_history_a');
    $b = DB::connection('pgsql_history_b');

    try {
        TenantSession::apply($a, $tenantId);
        TenantSession::apply($b, $tenantId);

        // A extends the history to 2020 and holds the rate's lock.
        $a->beginTransaction();
        $a->insert($insert, [(string) Str::uuid7(), $tenantId, $rateId, '2020-01-01']);

        // B, wanting 2021 (earlier than 2025, but not than A's 2020), must
        // wait for A rather than pass on the earliest date it saw.
        $b->statement("SET lock_timeout = '300ms'");
        expectSqlState('55P03', fn () => $b->insert($insert, [(string) Str::uuid7(), $tenantId, $rateId, '2021-01-01']), $b);

        $a->commit();

        // Once A is committed, B sees 2020 as the earliest: 2021 is refused,
        // 2019 is still earlier, and allowed.
        expectSqlState('42501', fn () => $b->insert($insert, [(string) Str::uuid7(), $tenantId, $rateId, '2021-01-01']), $b);
        $b->beginTransaction();
        $b->insert($insert, [(string) Str::uuid7(), $tenantId, $rateId, '2019-01-01']);
        $b->rollBack();
    } finally {
        foreach ([$a, $b] as $connection) {
            while ($connection->transactionLevel() > 0) {
                $connection->rollBack();
            }
        }
        DB::purge('pgsql_history_a');
        DB::purge('pgsql_history_b');

        // The owner may delete (the guards stop everyone else), inside the
        // fixture's tenant: row-level security binds the owner too.
        $owner->transaction(function () use ($owner, $tenantId, $rateId): void {
            $owner->select("SELECT set_config('app.tenant_id', ?, true)", [$tenantId]);
            $owner->delete('DELETE FROM public.tax_rate_versions WHERE tax_rate_id = ?', [$rateId]);
            $owner->delete('DELETE FROM public.tax_rates WHERE id = ?', [$rateId]);
            $owner->delete('DELETE FROM public.tenants WHERE id = ?', [$tenantId]);
        });
    }
});

it('checks a slab: both parts or neither, a positive price, and a different rate above', function () {
    $this->context->run($this->tenant, function () {
        $service = app(TaxRateService::class);

        expect(fn () => $service->create($this->admin, 'Half slab', 'taxable', '5', '2025-09-22', 250_000, null))
            ->toThrow(InvalidArgumentException::class, 'Enter both the price and the rate above it, or neither.')
            ->and(fn () => $service->create($this->admin, 'Zero slab', 'taxable', '5', '2025-09-22', 0, '18'))
            ->toThrow(InvalidArgumentException::class, 'Enter a price of at least ₹1.')
            ->and(fn () => $service->create($this->admin, 'Same slab', 'taxable', '5', '2025-09-22', 250_000, '5.0'))
            ->toThrow(InvalidArgumentException::class, 'The rate above the price must differ from the rate up to it.');

        // Exempt rates never carry a slab.
        $exempt = $service->create($this->admin, 'Exempt goods', 'exempt', '0', '2017-07-01', 250_000, '18');
        expect($exempt->versions()->sole()->hasSlab())->toBeFalse();
    });
});

it('keeps a slab unit per rate: piece by default, pair when chosen, changeable and audited', function () {
    $this->context->run($this->tenant, function () {
        $service = app(TaxRateService::class);

        $shirts = $service->create($this->admin, 'Shirts', 'taxable', '5', '2025-09-22', 250_000, '18');
        $boots = $service->create($this->admin, 'Boots', 'taxable', '5', '2025-09-22', 250_000, '18', 'pair');

        expect($shirts->slab_unit)->toBe('piece')
            ->and($boots->fresh()?->slab_unit)->toBe('pair')
            ->and(fn () => $service->create($this->admin, 'Odd unit', 'taxable', '5', '2025-09-22', null, null, 'dozen'))
            ->toThrow(InvalidArgumentException::class, 'Choose whether the price is per piece or per pair.');

        $service->rename($this->admin, $shirts, 'Shirts', 'pair');

        expect($shirts->fresh()?->slab_unit)->toBe('pair')
            ->and(DB::table('audit_log')->where('subject_id', $shirts->id)->orderBy('seq')->pluck('action')->all())
            ->toBe(['tax_rate.created', 'tax_rate.slab_unit_changed']);

        // Names are still up to 60 characters.
        expect(fn () => $service->create($this->admin, str_repeat('m', 61), 'taxable', '5', '2017-07-01'))
            ->toThrow(InvalidArgumentException::class, 'Give the tax rate a name of up to 60 characters.');
    });
});

it('lets only a role for the whole business extend a rate\'s history', function () {
    $accountant = User::factory()->withTwoFactor()->create();

    $this->context->run($this->tenant, function () use ($accountant) {
        giveRole($accountant, 'accountant', Company::factory()->create());

        expect(fn () => app(TaxRateService::class)->extendHistory($accountant, apparelRate(), '5', '2017-01-01'))
            ->toThrow(AuthorizationException::class, 'for the whole business');
    });
});

it('adds an earlier rate with a slab through the page, typed in whole rupees', function () {
    $rate = $this->context->run($this->tenant, fn () => app(TaxRateService::class)->create($this->admin, 'Sandals', 'taxable', '5', '2025-09-22', 250_000, '18'));

    $this->actingAs($this->admin)
        ->post(route('tax-rates.history.store', $rate->id), [
            'rate' => '5',
            'effective_from' => '2017-07-01',
            'slab_threshold' => '₹1,000',
            'rate_above' => '12',
        ])->assertSessionHasNoErrors()->assertRedirect();

    $this->actingAs($this->admin)
        ->post(route('tax-rates.history.store', $rate->id), ['rate' => '5', 'effective_from' => '2010-01-01', 'slab_threshold' => '1000.50', 'rate_above' => '12'])
        ->assertSessionHasErrors('slab_threshold');

    $this->context->run($this->tenant, function () use ($rate) {
        expect(app(TaxRates::class)->on($rate, '2020-01-01')?->slab_threshold_paise)->toBe(100_000);
    });

    $this->actingAs($this->admin)
        ->get(route('tax-rates.index'))
        ->assertInertia(fn (Assert $page) => $page
            ->where('nameMax', TaxRate::NAME_MAX)
            ->where('rates', fn ($rates): bool => collect($rates)->contains(fn (array $row): bool => $row['name'] === 'Footwear (5% up to ₹2,500 a pair, 18% above)' && $row['slab_unit'] === 'pair')
                && collect($rates)->contains(fn (array $row): bool => $row['id'] === $rate->id
                && $row['versions'][0] === [
                    'id' => $row['versions'][0]['id'],
                    'rate' => '5',
                    'slab_threshold_paise' => 100_000,
                    'rate_above' => '12',
                    'effective_from' => '2017-07-01',
                    'until' => '2025-09-21',
                    'in_effect' => true,
                ])));
});

it('names the invoice PR\'s acceptance test this rule depends on', function () {
    // ADR 0026 amendment of 8 Dec 2026: extending a rate's history backwards
    // changes no document only because billing refuses a line whose rate has
    // no version in force on the document's date. The first invoice PR adds
    // that test: a line with such a rate is refused, and nothing is saved.
})->skip('the first invoice PR: a line whose tax rate has no version in force on the document date is refused');
