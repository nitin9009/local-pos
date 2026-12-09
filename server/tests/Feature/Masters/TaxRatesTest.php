<?php

declare(strict_types=1);

use App\Masters\DefaultMasters;
use App\Models\Branch;
use App\Models\Company;
use App\Models\TaxRate;
use App\Models\TaxRateVersion;
use App\Models\User;
use App\Tax\TaxRates;
use App\Tax\TaxRateService;
use App\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;

/*
 * Tax rates with dated versions, resolved by document date (ADR 0026 §3).
 * The boundary is the GST rate change of 22 Sep 2025: a garment line at
 * 12% until 21 Sep 2025 and 5% from 22 Sep 2025.
 */

beforeEach(function () {
    $this->tenant = tenantWithRoles('Rates shop');
    $this->context = app(TenantContext::class);
    $this->admin = User::factory()->withTwoFactor()->create();
    $this->context->run($this->tenant, fn () => giveRole($this->admin, 'admin', owner: true));
});

/**
 * Test set-up only: a rate with versions written directly, past the
 * service. The database still refuses a later version dated before today
 * (ADR 0026 amendment), so history here is a first version from any date
 * and later ones from today on.
 *
 * @param  array<string, string>  $versions  effective_from => rate
 */
function rateWithHistory(string $name, array $versions): TaxRate
{
    $rate = TaxRate::query()->create(['name' => $name, 'kind' => 'taxable']);

    foreach ($versions as $from => $percent) {
        TaxRateVersion::query()->create(['tax_rate_id' => $rate->id, 'effective_from' => $from, 'rate' => $percent]);
    }

    return $rate;
}

/** A calendar date in India, $days from today. */
function indiaDay(int $days): string
{
    return TaxRates::today()->addDays($days)->toDateString();
}

it('resolves the rate in force on each side of a change', function () {
    $this->context->run($this->tenant, function () {
        $garments = rateWithHistory('Garments up to ₹2,500', ['2017-07-01' => '12', indiaDay(0) => '5']);
        $rates = app(TaxRates::class);

        expect($rates->on($garments, '2017-06-30'))->toBeNull()
            ->and($rates->on($garments, '2017-07-01')?->rate)->toBe('12.0000')
            ->and($rates->on($garments, indiaDay(-1))?->rate)->toBe('12.0000')
            ->and($rates->on($garments, indiaDay(0))?->rate)->toBe('5.0000')
            ->and($rates->on($garments->id, indiaDay(400))?->rate)->toBe('5.0000');
    });
});

it('takes the date in India, not in UTC', function () {
    $this->context->run($this->tenant, function () {
        $garments = rateWithHistory('Garments', ['2017-07-01' => '12', indiaDay(0) => '5']);
        $rates = app(TaxRates::class);

        // Midnight in India is 18:30 the evening before in UTC.
        expect($rates->on($garments, CarbonImmutable::parse(indiaDay(-1).' 18:29:59', 'UTC'))?->rate)->toBe('12.0000')
            ->and($rates->on($garments, CarbonImmutable::parse(indiaDay(-1).' 18:30:00', 'UTC'))?->rate)->toBe('5.0000')
            ->and(TaxRates::day(CarbonImmutable::parse('2025-09-21 23:59', 'Asia/Kolkata')))->toBe('2025-09-21');

        expect(fn () => $rates->on($garments, '22/09/2025'))->toThrow(InvalidArgumentException::class)
            ->and(fn () => $rates->on($garments, '2025-02-30'))->toThrow(InvalidArgumentException::class);
    });
});

it('resolves a whole bill\'s rates in one query', function () {
    $this->context->run($this->tenant, function () {
        $garments = rateWithHistory('Garments', ['2017-07-01' => '12', indiaDay(0) => '5']);
        $cars = rateWithHistory('Small cars', ['2017-07-01' => '28', indiaDay(0) => '18']);
        $future = rateWithHistory('Not yet', [indiaDay(30) => '18']);

        $resolved = assertMaxQueries(1, fn () => app(TaxRates::class)->onMany([$garments->id, $cars->id, $future->id, $garments->id], indiaDay(-1)));

        expect(array_keys($resolved))->toEqualCanonicalizing([$garments->id, $cars->id])
            ->and($resolved[$garments->id]->rate)->toBe('12.0000')
            ->and($resolved[$cars->id]->rate)->toBe('28.0000')
            ->and(app(TaxRates::class)->onMany([], indiaDay(-1)))->toBe([]);
    });
});

it('never changes what an earlier date resolves to when a rate changes', function () {
    $this->context->run($this->tenant, function () {
        $service = app(TaxRateService::class);
        $rates = app(TaxRates::class);
        $rate = $service->create($this->admin, 'Footwear', 'taxable', '12', '2017-07-01');
        $yesterday = indiaDay(-1);

        // A change from an earlier date would rewrite history: refused.
        expect(fn () => $service->addVersion($this->admin, $rate, '5', $yesterday))
            ->toThrow(InvalidArgumentException::class, 'A rate change takes effect today or later.');

        $service->addVersion($this->admin, $rate, '5', indiaDay(0));

        expect($rates->on($rate, $yesterday)?->rate)->toBe('12.0000')
            ->and($rates->on($rate, indiaDay(0))?->rate)->toBe('5.0000');

        // Not on or before the latest version either.
        expect(fn () => $service->addVersion($this->admin, $rate, '18', indiaDay(0)))
            ->toThrow(InvalidArgumentException::class, 'A new rate must take effect after the latest one already set.');
    });
});

it('lets a scheduled change be corrected until it takes effect, and never after', function () {
    $this->context->run($this->tenant, function () {
        $service = app(TaxRateService::class);
        $rate = $service->create($this->admin, 'Furniture', 'taxable', '28', '2017-07-01');
        $scheduled = $service->addVersion($this->admin, $rate, '18', indiaDay(10));

        $service->changeVersion($this->admin, $scheduled, '12.5', indiaDay(20));
        expect($scheduled->fresh()?->rate)->toBe('12.5000')
            ->and($scheduled->fresh()?->effective_from->toDateString())->toBe(indiaDay(20));

        expect(fn () => $service->changeVersion($this->admin, $scheduled, '18', indiaDay(0)))
            ->toThrow(InvalidArgumentException::class, 'A scheduled change can only move to a later date than today.');

        $inEffect = TaxRateVersion::query()->where('tax_rate_id', $rate->id)->where('effective_from', '2017-07-01')->sole();
        expect(fn () => $service->changeVersion($this->admin, $inEffect, '18', indiaDay(5)))
            ->toThrow(InvalidArgumentException::class, 'This rate is already in effect');

        expect(DB::table('audit_log')->where('action', 'tax_rate.version_changed')->count())->toBe(1);
    });
});

it('makes the database refuse a change to a version in effect, for the owner too', function () {
    $this->context->run($this->tenant, function () {
        $rate = rateWithHistory('Cement', ['2017-07-01' => '28', indiaDay(10) => '18']);
        $inEffect = TaxRateVersion::query()->where('tax_rate_id', $rate->id)->where('effective_from', '2017-07-01')->sole();
        $scheduled = TaxRateVersion::query()->where('tax_rate_id', $rate->id)->where('effective_from', indiaDay(10))->sole();

        expectSqlState('42501', fn () => DB::update('UPDATE public.tax_rate_versions SET rate = 1 WHERE id = ?', [$inEffect->id]));
        // Moving a scheduled change into the past is the same thing.
        expectSqlState('42501', fn () => DB::update('UPDATE public.tax_rate_versions SET effective_from = ? WHERE id = ?', [indiaDay(-1), $scheduled->id]));
        // A version stays with its rate.
        $other = rateWithHistory('Other', ['2017-07-01' => '5']);
        expectSqlState('42501', fn () => DB::update('UPDATE public.tax_rate_versions SET tax_rate_id = ? WHERE id = ?', [$other->id, $scheduled->id]));
        // Versions are never deleted.
        expectSqlState('42501', fn () => DB::delete('DELETE FROM public.tax_rate_versions WHERE id = ?', [$scheduled->id]));

        expect(DB::update('UPDATE public.tax_rate_versions SET rate = 12 WHERE id = ?', [$scheduled->id]))->toBe(1);
    });

    // The owner: its own session can't see this test's uncommitted rows, so
    // it makes a business, a rate and a version of its own, all rolled
    // back. FORCE row-level security binds it, so it sets the tenant too.
    $owner = DB::connection('pgsql_owner');
    $tenantId = (string) Str::uuid7();
    $rateId = (string) Str::uuid7();
    $owner->beginTransaction();

    try {
        $owner->insert("INSERT INTO public.tenants (id, name, status, created_at, updated_at) VALUES (?, 'Owner check', 'active', now(), now())", [$tenantId]);
        $owner->select("SELECT set_config('app.tenant_id', ?, true)", [$tenantId]);
        $owner->insert("INSERT INTO public.tax_rates (id, tenant_id, name, kind, created_at, updated_at) VALUES (?, ?, 'Cement', 'taxable', now(), now())", [$rateId, $tenantId]);
        $owner->insert("INSERT INTO public.tax_rate_versions (id, tenant_id, tax_rate_id, effective_from, rate, created_at, updated_at) VALUES (?, ?, ?, DATE '2017-07-01', 28, now(), now())", [(string) Str::uuid7(), $tenantId, $rateId]);

        try {
            $owner->update('UPDATE public.tax_rate_versions SET rate = 18 WHERE tax_rate_id = ?', [$rateId]);
            $refused = 'not refused';
        } catch (QueryException $e) {
            $refused = (string) $e->getCode();
        }

        expect($refused)->toBe('42501');
    } finally {
        $owner->rollBack();
    }
});

it('makes the database refuse a backdated later version, but not a rate\'s first one, for the owner too', function () {
    $this->context->run($this->tenant, function () {
        // A first version may be dated any day from 1 Jul 2017.
        $rate = app(TaxRateService::class)->create($this->admin, 'Paint', 'taxable', '28', '2017-07-01');
        $direct = TaxRate::query()->create(['name' => 'Direct', 'kind' => 'taxable']);
        TaxRateVersion::query()->create(['tax_rate_id' => $direct->id, 'effective_from' => '2019-04-01', 'rate' => '12']);

        // A later one dated before today, past the service: refused.
        expectSqlState('42501', fn () => TaxRateVersion::query()->create(['tax_rate_id' => $rate->id, 'effective_from' => indiaDay(-1), 'rate' => '18']));
        expectSqlState('42501', fn () => TaxRateVersion::query()->create(['tax_rate_id' => $direct->id, 'effective_from' => '2025-09-22', 'rate' => '5']));

        // From today on: allowed.
        TaxRateVersion::query()->create(['tax_rate_id' => $rate->id, 'effective_from' => indiaDay(0), 'rate' => '18']);
        TaxRateVersion::query()->create(['tax_rate_id' => $direct->id, 'effective_from' => indiaDay(7), 'rate' => '5']);

        expect(TaxRateVersion::query()->whereIn('tax_rate_id', [$rate->id, $direct->id])->count())->toBe(4);
    });

    // The owner, in a business of its own, all rolled back (see above).
    $owner = DB::connection('pgsql_owner');
    $tenantId = (string) Str::uuid7();
    $rateId = (string) Str::uuid7();
    $owner->beginTransaction();

    try {
        $owner->insert("INSERT INTO public.tenants (id, name, status, created_at, updated_at) VALUES (?, 'Owner backdate check', 'active', now(), now())", [$tenantId]);
        $owner->select("SELECT set_config('app.tenant_id', ?, true)", [$tenantId]);
        $owner->insert("INSERT INTO public.tax_rates (id, tenant_id, name, kind, created_at, updated_at) VALUES (?, ?, 'Paint', 'taxable', now(), now())", [$rateId, $tenantId]);
        $owner->insert("INSERT INTO public.tax_rate_versions (id, tenant_id, tax_rate_id, effective_from, rate, created_at, updated_at) VALUES (?, ?, ?, DATE '2017-07-01', 28, now(), now())", [(string) Str::uuid7(), $tenantId, $rateId]);

        expectSqlState('42501', fn () => $owner->insert("INSERT INTO public.tax_rate_versions (id, tenant_id, tax_rate_id, effective_from, rate, created_at, updated_at) VALUES (?, ?, ?, DATE '2025-09-22', 18, now(), now())", [(string) Str::uuid7(), $tenantId, $rateId]), $owner);
    } finally {
        $owner->rollBack();
    }
});

it('refuses a backdated change through the service, and reads the latest version under a lock', function () {
    $this->context->run($this->tenant, function () {
        $service = app(TaxRateService::class);
        $rate = $service->create($this->admin, 'Tiles', 'taxable', '28', '2017-07-01');

        expect(fn () => $service->addVersion($this->admin, $rate, '18', indiaDay(-1)))
            ->toThrow(InvalidArgumentException::class, 'A rate change takes effect today or later.');

        $queries = [];
        DB::listen(function ($query) use (&$queries) {
            $queries[] = $query->sql;
        });
        $service->addVersion($this->admin, $rate, '18', indiaDay(3));

        expect(collect($queries)->contains(fn (string $sql): bool => str_contains($sql, 'from "tax_rates"') && str_contains($sql, 'for update')))->toBeTrue();
    });
});

it('keeps exempt, nil-rated and non-GST rates at 0%', function () {
    $this->context->run($this->tenant, function () {
        $service = app(TaxRateService::class);
        $exempt = $service->create($this->admin, 'Fresh vegetables', 'exempt', '5', '2017-07-01');

        expect(app(TaxRates::class)->on($exempt, '2026-12-08')?->rate)->toBe('0.0000');
        expect(fn () => $service->addVersion($this->admin, $exempt, '5', indiaDay(1)))
            ->toThrow(InvalidArgumentException::class, 'Exempt, nil-rated and non-GST rates are always 0%.');
    });
});

it('checks rates, dates and names', function () {
    $this->context->run($this->tenant, function () {
        $service = app(TaxRateService::class);

        expect($service->create($this->admin, 'Gold', 'taxable', '3%', '2017-07-01')->versions()->sole()->rate)->toBe('3.0000')
            ->and($service->create($this->admin, 'Diamonds', 'taxable', ' 0.25 ', '2017-07-01')->versions()->sole()->rate)->toBe('0.2500');

        foreach (['100.01', '-5', '18.00001', 'eighteen', ''] as $bad) {
            expect(fn () => $service->create($this->admin, 'Bad '.$bad, 'taxable', $bad, '2017-07-01'))
                ->toThrow(InvalidArgumentException::class, 'Enter a rate from 0 to 100');
        }

        expect(fn () => $service->create($this->admin, 'Too early', 'taxable', '18', '2017-06-30'))
            ->toThrow(InvalidArgumentException::class, 'GST rates start on 1 Jul 2017 or later.')
            ->and(fn () => $service->create($this->admin, 'Bad date', 'taxable', '18', '30/06/2018'))
            ->toThrow(InvalidArgumentException::class, 'Enter the date the rate takes effect.')
            ->and(fn () => $service->create($this->admin, 'gold', 'taxable', '3', '2017-07-01'))
            ->toThrow(InvalidArgumentException::class, 'There is already a tax rate with that name.')
            ->and(fn () => $service->create($this->admin, 'Odd', 'luxury', '3', '2017-07-01'))
            ->toThrow(InvalidArgumentException::class, 'Choose what kind of rate this is.');
    });
});

it('lets only a role for the whole business change rates', function () {
    $accountant = User::factory()->withTwoFactor()->create();

    $this->context->run($this->tenant, function () use ($accountant) {
        $company = Company::factory()->create();
        giveRole($accountant, 'accountant', $company);
        $rate = TaxRate::query()->where('system_key', 'gst_18')->sole();

        expect(fn () => app(TaxRateService::class)->rename($accountant, $rate, 'Standard'))
            ->toThrow(AuthorizationException::class, 'for the whole business');
    });

    // The accountant sees the page, without the forms.
    $this->actingAs($accountant)->get(route('tax-rates.index'))->assertOk()
        ->assertInertia(fn (Assert $page) => $page->where('canManage', false));
});

it('keeps tax rates to those who may see them', function () {
    $cashier = User::factory()->create();
    $this->context->run($this->tenant, fn () => giveRole($cashier, 'cashier', Branch::factory()->create(['company_id' => Company::factory()->create()->id])));

    $this->actingAs($cashier)->get(route('tax-rates.index'))->assertForbidden();
    $this->actingAs($cashier)->post(route('tax-rates.store'), ['name' => 'Sneaky', 'kind' => 'taxable', 'rate' => '1', 'effective_from' => '2017-07-01'])->assertForbidden();
});

it('lists rates with their history in two queries, defaults in the reader\'s language', function () {
    $this->context->run($this->tenant, fn () => rateWithHistory('Garments', ['2017-07-01' => '12', indiaDay(0) => '5', indiaDay(30) => '18']));
    $this->admin->forceFill(['locale' => 'hi'])->save();

    $response = assertMaxQueries(20, fn () => $this->actingAs($this->admin)->get(route('tax-rates.index')));

    $response->assertOk()->assertInertia(fn (Assert $page) => $page
        ->component('masters/tax-rates')
        ->where('canManage', true)
        ->where('today', indiaDay(0))
        ->where('rates', function ($rates) {
            $rates = collect($rates);
            $garments = $rates->firstWhere('name', 'Garments');

            return $rates->count() === count(DefaultMasters::TAX_RATES) + 1
                && $rates->contains('name', 'GST 18%')
                && $rates->contains('name', 'टैक्स-मुक्त')
                && $garments['current'] === ['id' => $garments['versions'][1]['id'], 'rate' => '5', 'slab_threshold_paise' => null, 'rate_above' => null, 'effective_from' => indiaDay(0), 'until' => indiaDay(29), 'in_effect' => true]
                && $garments['versions'][2]['in_effect'] === false
                && $garments['versions'][2]['rate'] === '18';
        }));
});

it('adds, renames, schedules and archives rates through the page, with every change audited', function () {
    $this->actingAs($this->admin)->post(route('tax-rates.store'), ['name' => 'Garments', 'kind' => 'taxable', 'rate' => '12', 'effective_from' => '2017-07-01'])
        ->assertSessionHasNoErrors();
    $id = $this->context->run($this->tenant, fn () => TaxRate::query()->where('name', 'Garments')->value('id'));

    $this->actingAs($this->admin)->put(route('tax-rates.rename', $id), ['name' => 'Garments up to ₹2,500'])->assertSessionHasNoErrors();
    $this->actingAs($this->admin)->post(route('tax-rates.versions.store', $id), ['rate' => '5', 'effective_from' => indiaDay(3)])->assertSessionHasNoErrors();
    $this->actingAs($this->admin)->post(route('tax-rates.versions.store', $id), ['rate' => '5', 'effective_from' => '2025-09-22'])
        ->assertSessionHasErrors('effective_from');
    $this->actingAs($this->admin)->post(route('tax-rates.archive', $id))->assertSessionHasNoErrors();

    $this->context->run($this->tenant, function () use ($id) {
        expect(TaxRate::query()->findOrFail($id)->isArchived())->toBeTrue()
            ->and(DB::table('audit_log')->where('subject_id', $id)->orderBy('seq')->pluck('action')->all())
            ->toBe(['tax_rate.created', 'tax_rate.renamed', 'tax_rate.version_added', 'tax_rate.archived']);
    });
});

it('keeps one business\'s rates from another', function () {
    $other = tenantWithRoles('Other shop');

    $this->context->run($this->tenant, fn () => rateWithHistory('Ours only', ['2017-07-01' => '12']));

    $this->context->run($other, function () {
        expect(TaxRate::query()->where('name', 'Ours only')->exists())->toBeFalse()
            ->and(DB::table('tax_rates')->count())->toBe(count(DefaultMasters::TAX_RATES));
    });
});

it('lists rates by kind, then today’s rate as a number, and shows when each version ended', function () {
    $this->actingAs($this->admin)->get(route('tax-rates.index'))->assertOk()
        ->assertInertia(fn (Assert $page) => $page->where('rates', function ($rates): bool {
            $rates = collect($rates);
            $apparel = $rates->firstWhere('name', 'Apparel (5% up to ₹2,500 a piece, 18% above)');

            expect($rates->pluck('name')->all())->toBe([
                'GST 0%',
                'GST 0.25%',
                'GST 3%',
                'Apparel (5% up to ₹2,500 a piece, 18% above)',
                'Footwear (5% up to ₹2,500 a pair, 18% above)',
                'GST 5%',
                'GST 18%',
                'GST 40%',
                'Exempt',
                'Nil-rated',
                'Non-GST',
            ])
                ->and(array_column($apparel['versions'], 'until'))->toBe(['2025-09-21', null]);

            return true;
        }));
});

it('restores an archived rate, such as the default Non-GST, audited, unless its name is taken', function () {
    $nonGst = $this->context->run($this->tenant, fn () => TaxRate::query()->where('system_key', 'non_gst')->sole());

    $this->actingAs($this->admin)->post(route('tax-rates.archive', $nonGst->id))->assertSessionHasNoErrors();
    $this->actingAs($this->admin)->get(route('tax-rates.index'))
        ->assertInertia(fn (Assert $page) => $page->where('rates.10.name', 'Non-GST')->where('rates.10.archived', true));
    $this->actingAs($this->admin)->post(route('tax-rates.restore', $nonGst->id))->assertSessionHasNoErrors();

    $this->context->run($this->tenant, function () use ($nonGst) {
        expect($nonGst->fresh()?->archived_at)->toBeNull()
            ->and(array_slice(DB::table('audit_log')->where('subject_id', $nonGst->id)->orderBy('seq')->pluck('action')->all(), -2))
            ->toBe(['tax_rate.archived', 'tax_rate.restored']);

        $service = app(TaxRateService::class);
        $garments = $service->create($this->admin, 'Garments', 'taxable', '12', '2017-07-01');
        $service->archive($this->admin, $garments);
        $service->create($this->admin, 'garments', 'taxable', '5', '2017-07-01');

        expect(fn () => $service->restore($this->admin, $garments->fresh() ?? $garments))
            ->toThrow(InvalidArgumentException::class, 'There is already a tax rate with that name.')
            ->and(fn () => $service->restore($this->admin, $nonGst->fresh() ?? $nonGst))
            ->toThrow(InvalidArgumentException::class, 'This tax rate is in use.');
    });
});
