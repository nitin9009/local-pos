<?php

declare(strict_types=1);

use App\Masters\DefaultMasters;
use App\Masters\UnitService;
use App\Models\Branch;
use App\Models\Company;
use App\Models\TaxRate;
use App\Models\Tenant;
use App\Models\Unit;
use App\Models\UnitConversion;
use App\Models\User;
use App\Tax\TaxRates;
use App\Tenancy\TenantContext;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;

/*
 * Units, fixed conversions, and the defaults every business starts with
 * (ADR 0026 §2, §3).
 */

beforeEach(function () {
    $this->tenant = tenantWithRoles('Units shop');
    $this->context = app(TenantContext::class);
    $this->admin = User::factory()->withTwoFactor()->create();
    $this->context->run($this->tenant, fn () => giveRole($this->admin, 'admin', owner: true));
});

it('gives a new business the default units, conversions and tax rates', function () {
    $this->context->run($this->tenant, function () {
        expect(Unit::query()->whereNotNull('system_key')->count())->toBe(count(DefaultMasters::UNITS))
            ->and(UnitConversion::query()->whereNotNull('system_key')->count())->toBe(count(DefaultMasters::CONVERSIONS))
            ->and(TaxRate::query()->orderBy('system_key')->pluck('system_key')->all())
            ->toBe(['apparel', 'exempt', 'footwear', 'gst_0', 'gst_0_25', 'gst_18', 'gst_3', 'gst_40', 'gst_5', 'nil_rated', 'non_gst']);

        // Every default unit has a plural, for sentences.
        expect(array_keys(DefaultMasters::UNIT_PLURALS))->toBe(array_keys(DefaultMasters::UNITS));

        // Pinned, so a change to the defaults is deliberate: 11 rates, and
        // 15 units + 4 conversions + 12 rate versions = 31 audit entries
        // (apparel's older version is a tax_rate.history_extended entry).
        expect(count(DefaultMasters::TAX_RATES))->toBe(11)
            ->and(DefaultMasters::auditEntries())->toBe(31);

        $rates = app(TaxRates::class);
        $gst40 = TaxRate::query()->where('system_key', 'gst_40')->sole();
        $gold = TaxRate::query()->where('system_key', 'gst_3')->sole();

        // The 40% slab arrived on 22 Sep 2025.
        expect($rates->on($gst40, '2025-09-21'))->toBeNull()
            ->and($rates->on($gst40, '2025-09-22')?->rate)->toBe('40.0000')
            ->and($rates->on($gold, '2017-07-01')?->rate)->toBe('3.0000')
            ->and($rates->on($gold, '2017-07-01')?->cess_rate)->toBe('0.0000');

        $kg = Unit::query()->where('system_key', 'kg')->sole();
        expect($kg->uqc_code)->toBe('KGS')
            ->and($kg->decimals)->toBe(3)
            ->and(UnitConversion::query()->where('system_key', 'kg_g')->sole()->factor)->toBe('1000.000000');

        expect(DB::table('audit_log')->whereIn('action', ['unit.created', 'unit_conversion.created', 'tax_rate.created', 'tax_rate.history_extended'])->count())
            ->toBe(DefaultMasters::auditEntries());
    });
});

it('installs defaults idempotently, leaving the business\'s own changes alone', function () {
    $this->context->run($this->tenant, function () {
        $units = app(UnitService::class);
        $box = Unit::query()->where('system_key', 'box')->sole();
        $units->update($this->admin, $box, ['name' => 'Carton box', 'symbol' => 'ctn', 'uqc_code' => 'CTN', 'decimals' => 0]);
        $units->archive($this->admin, Unit::query()->where('system_key', 'bottle')->sole());
        $units->archiveConversion($this->admin, UnitConversion::query()->where('system_key', 'dozen_pcs')->sole());

        expect(app(DefaultMasters::class)->install())->toBe(['units' => 0, 'conversions' => 0, 'tax_rates' => 0])
            ->and($box->fresh()?->name)->toBe('Carton box')
            ->and(Unit::query()->where('system_key', 'bottle')->sole()->isArchived())->toBeTrue()
            ->and(UnitConversion::query()->whereNull('archived_at')->where('system_key', 'dozen_pcs')->exists())->toBeFalse();
    });
});

it('installs defaults in businesses created before them, through permissions:sync', function () {
    // Made without TenantService, like a business from before this PR.
    $older = Tenant::factory()->create();

    $this->artisan('permissions:sync')->assertSuccessful();

    $this->context->run($older, function () {
        expect(Unit::query()->count())->toBe(count(DefaultMasters::UNITS))
            ->and(TaxRate::query()->count())->toBe(count(DefaultMasters::TAX_RATES));
    });

    $this->artisan('permissions:sync')->expectsOutputToContain('Default masters: 0 units, conversions and tax rates added.')->assertSuccessful();
});

it('skips a default whose name the business already uses for its own', function () {
    $older = Tenant::factory()->create();

    $this->context->run($older, function () {
        Unit::query()->create(['name' => 'KILOGRAM', 'symbol' => 'kilo', 'uqc_code' => 'KGS', 'decimals' => 2]);

        $installed = app(DefaultMasters::class)->install();

        expect($installed['units'])->toBe(count(DefaultMasters::UNITS) - 1)
            ->and(Unit::query()->where('system_key', 'kg')->exists())->toBeFalse()
            // kg→g needs the default kilogram, so it waits.
            ->and(UnitConversion::query()->where('system_key', 'kg_g')->exists())->toBeFalse()
            ->and($installed['conversions'])->toBe(count(DefaultMasters::CONVERSIONS) - 1);
    });
});

it('adds, changes and archives units, with conversions in either direction kept single', function () {
    $this->context->run($this->tenant, function () {
        $service = app(UnitService::class);
        $quintal = $service->create($this->admin, ['name' => 'Quintal', 'symbol' => 'qtl', 'uqc_code' => 'qtl', 'decimals' => 2]);
        $kg = Unit::query()->where('system_key', 'kg')->sole();

        expect($quintal->uqc_code)->toBe('QTL');

        $conversion = $service->addConversion($this->admin, $quintal, $kg, '100');
        expect($conversion->fresh()?->factor)->toBe('100.000000');

        expect(fn () => $service->addConversion($this->admin, $kg, $quintal, '0.01'))
            ->toThrow(InvalidArgumentException::class, 'These two units already have a conversion.')
            ->and(fn () => $service->addConversion($this->admin, $kg, $kg, '1'))
            ->toThrow(InvalidArgumentException::class, 'A conversion needs two different units.')
            ->and(fn () => $service->addConversion($this->admin, $quintal, Unit::query()->where('system_key', 'pcs')->sole(), '0'))
            ->toThrow(InvalidArgumentException::class, 'Enter how many of the second unit')
            ->and(fn () => $service->archive($this->admin, $quintal))
            ->toThrow(InvalidArgumentException::class, 'Archive this unit’s conversions first.')
            ->and(fn () => $service->create($this->admin, ['name' => 'quintal', 'symbol' => 'q', 'uqc_code' => 'QTL', 'decimals' => 0]))
            ->toThrow(InvalidArgumentException::class, 'There is already a unit with that name.')
            ->and(fn () => $service->create($this->admin, ['name' => 'Odd', 'symbol' => 'o', 'uqc_code' => 'XYZ', 'decimals' => 0]))
            ->toThrow(InvalidArgumentException::class, 'Choose the GST unit code (UQC) for this unit.')
            ->and(fn () => $service->create($this->admin, ['name' => 'Fine', 'symbol' => 'f', 'uqc_code' => 'OTH', 'decimals' => 4]))
            ->toThrow(InvalidArgumentException::class, 'A quantity can have 0 to 3 decimal places.');

        $service->archiveConversion($this->admin, $conversion);
        $service->archive($this->admin, $quintal);

        // Archived, so the name and the pair are free again.
        $again = $service->create($this->admin, ['name' => 'Quintal', 'symbol' => 'qtl', 'uqc_code' => 'QTL', 'decimals' => 2]);
        $service->addConversion($this->admin, $kg, $again, '0.01');

        expect(DB::table('audit_log')->where('subject_id', $quintal->id)->orderBy('seq')->pluck('action')->all())
            ->toBe(['unit.created', 'unit.archived']);
    });
});

it('never lets the runtime user delete units or conversions', function () {
    $this->context->run($this->tenant, function () {
        expectSqlState('42501', fn () => DB::delete('DELETE FROM public.units'));
        expectSqlState('42501', fn () => DB::delete('DELETE FROM public.unit_conversions'));
        expectSqlState('42501', fn () => DB::delete('DELETE FROM public.tax_rates'));
        expectSqlState('23514', fn () => DB::update("UPDATE public.unit_conversions SET factor = 0 WHERE system_key = 'kg_g'"));
    });
});

it('lets only a role for the whole business change units', function () {
    $inventory = User::factory()->create();

    $this->context->run($this->tenant, function () use ($inventory) {
        giveRole($inventory, 'inventory', Branch::factory()->create(['company_id' => Company::factory()->create()->id]));

        expect(fn () => app(UnitService::class)->create($inventory, ['name' => 'Tin', 'symbol' => 'tin', 'uqc_code' => 'CAN', 'decimals' => 0]))
            ->toThrow(AuthorizationException::class, 'for the whole business');
    });

    $this->actingAs($inventory)->get(route('units.index'))->assertOk()
        ->assertInertia(fn (Assert $page) => $page->where('canManage', false));
});

it('lists units and conversions in a fixed number of queries, defaults in the reader\'s language', function () {
    $this->admin->forceFill(['locale' => 'hi'])->save();

    $response = assertMaxQueries(20, fn () => $this->actingAs($this->admin)->get(route('units.index')));

    $response->assertOk()->assertInertia(fn (Assert $page) => $page
        ->component('masters/units')
        ->where('canManage', true)
        ->has('units', count(DefaultMasters::UNITS))
        ->has('conversions', count(DefaultMasters::CONVERSIONS))
        ->has('uqcCodes', 45)
        ->where('units', fn ($units) => collect($units)->contains(fn ($unit) => $unit['name'] === 'किलोग्राम' && $unit['uqc_code'] === 'KGS' && $unit['uqc_name'] === 'किलोग्राम'))
        ->where('conversions', fn ($conversions) => collect($conversions)->contains(fn ($conversion) => $conversion['from']['symbol'] === 'kg' && $conversion['to']['symbol'] === 'g' && $conversion['factor'] === '1000')));
});

it('adds and archives units through the page', function () {
    $this->actingAs($this->admin)->post(route('units.store'), ['name' => 'Tin', 'symbol' => 'tin', 'uqc_code' => 'CAN', 'decimals' => 0])
        ->assertSessionHasNoErrors();
    $tin = $this->context->run($this->tenant, fn () => Unit::query()->where('name', 'Tin')->sole());

    $this->actingAs($this->admin)->put(route('units.update', $tin->id), ['name' => 'Tin can', 'symbol' => 'tin', 'uqc_code' => 'CAN', 'decimals' => 0])
        ->assertSessionHasNoErrors();
    $this->actingAs($this->admin)->post(route('units.archive', $tin->id))->assertSessionHasNoErrors();
    $this->actingAs($this->admin)->post(route('units.store'), ['name' => 'Tin', 'symbol' => 'tin', 'uqc_code' => 'NOPE', 'decimals' => 0])
        ->assertSessionHasErrors('uqc_code');

    $this->context->run($this->tenant, fn () => expect($tin->fresh()?->isArchived())->toBeTrue()
        ->and($tin->fresh()?->name)->toBe('Tin can'));
});

it('restores an archived unit, audited, unless its name is taken', function () {
    $tin = $this->context->run($this->tenant, function () {
        $service = app(UnitService::class);
        $tin = $service->create($this->admin, ['name' => 'Tin', 'symbol' => 'tin', 'uqc_code' => 'OTH', 'decimals' => 0]);
        $service->archive($this->admin, $tin);
        $other = $service->create($this->admin, ['name' => 'tin', 'symbol' => 'tn', 'uqc_code' => 'OTH', 'decimals' => 0]);

        expect(fn () => $service->restore($this->admin, $tin->fresh() ?? $tin))
            ->toThrow(InvalidArgumentException::class, 'There is already a unit with that name.');

        $service->archive($this->admin, $other);

        return $tin;
    });

    $this->actingAs($this->admin)->get(route('units.index'))
        ->assertInertia(fn (Assert $page) => $page->has('archivedUnits', 2));
    $this->actingAs($this->admin)->post(route('units.restore', $tin->id))->assertSessionHasNoErrors();

    $this->context->run($this->tenant, fn () => expect($tin->fresh()?->archived_at)->toBeNull()
        ->and(DB::table('audit_log')->where('subject_id', $tin->id)->orderBy('seq')->pluck('action')->all())
        ->toBe(['unit.created', 'unit.archived', 'unit.restored'])
        ->and(fn () => app(UnitService::class)->restore($this->admin, $tin->fresh() ?? $tin))
        ->toThrow(InvalidArgumentException::class, 'This unit is in use.'));
});

it('shows a unit after "/" in its singular where the default has one, in the reader’s language', function () {
    expect(DefaultMasters::shownPerSymbol('pcs', 'pcs'))->toBe('pc')
        ->and(DefaultMasters::shownPerSymbol('nos', 'nos'))->toBe('no.')
        ->and(DefaultMasters::shownPerSymbol('kg', 'kg'))->toBe('kg')
        // A symbol the business changed is as it wrote it.
        ->and(DefaultMasters::shownPerSymbol('pcs', 'pieces'))->toBe('pieces')
        ->and(DefaultMasters::shownPerSymbol(null, 'tin'))->toBe('tin');

    app()->setLocale('hi');
    expect(DefaultMasters::shownPerSymbol('pcs', 'pcs'))->toBe('पीस');
    app()->setLocale('en');
});
