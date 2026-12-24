<?php

declare(strict_types=1);

use App\Business\CompanyService;
use App\Models\Company;
use App\Models\GstState;
use App\Models\User;
use App\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;

/*
 * GST states: a platform table changed only by migration (ADR 0026 §1),
 * referenced by companies.state_code.
 */

beforeEach(function () {
    $this->tenant = tenantWithRoles('States shop');
    $this->context = app(TenantContext::class);
    $this->admin = User::factory()->withTwoFactor()->create();
    $this->context->run($this->tenant, fn () => giveRole($this->admin, 'admin', owner: true));
});

it('holds every state code, with 25 and 28 legacy and 96 a place of supply only', function () {
    $states = GstState::query()->orderBy('code')->get()->keyBy('code');

    // PHP turns array keys such as "97" into integers, so compare codes, not keys.
    expect($states)->toHaveCount(40)
        ->and($states->first()?->code)->toBe('01')
        ->and($states->last()?->code)->toBe('97')
        ->and($states->where('legacy', true)->pluck('code')->values()->all())->toBe(['25', '28'])
        ->and($states->where('place_of_supply_only', true)->pluck('code')->values()->all())->toBe(['96'])
        ->and($states['96']->intra_state_levy)->toBeNull()
        ->and($states['97']->name)->toBe('Other Territory')
        ->and($states['97']->intra_state_levy)->toBe('UTGST')
        ->and($states['04']->intra_state_levy)->toBe('UTGST')
        ->and($states['07']->intra_state_levy)->toBe('SGST')
        ->and($states['27']->intra_state_levy)->toBe('SGST')
        ->and($states['38']->intra_state_levy)->toBe('UTGST');
});

it('lets the runtime user read the platform masters and nothing more', function (string $table, string $row) {
    expect(DB::table($table)->count())->toBeGreaterThan(0);

    expectSqlState('42501', fn () => DB::insert("INSERT INTO public.{$table} VALUES {$row}"));
    expectSqlState('42501', fn () => DB::update("UPDATE public.{$table} SET name = 'Changed'"));
    expectSqlState('42501', fn () => DB::delete("DELETE FROM public.{$table}"));
})->with([
    'gst_states' => ['gst_states', "('99', 'Nowhere', 'SGST', false, false)"],
    'uqc_codes' => ['uqc_codes', "('ZZZ', 'Nothing')"],
]);

it('makes the database refuse a company in a state that does not exist', function () {
    $foreignKey = DB::selectOne("SELECT convalidated FROM pg_catalog.pg_constraint WHERE conname = 'companies_state_code_foreign'");
    expect($foreignKey->convalidated)->toBeTrue();

    $this->context->run($this->tenant, function () {
        expectSqlState('23503', fn () => DB::insert(
            'INSERT INTO public.companies (id, tenant_id, name, state_code, created_at, updated_at) VALUES (?, ?, ?, ?, now(), now())',
            [(string) Str::uuid7(), $this->tenant->id, 'Nowhere Stores', '99'],
        ));
    });
});

it('refuses legacy states, 96 and 97 for a new company', function (string $code) {
    $this->context->run($this->tenant, function () use ($code) {
        expect(fn () => app(CompanyService::class)->create($this->admin, ['name' => 'New shop', 'state_code' => $code]))
            ->toThrow(InvalidArgumentException::class, 'Choose the company’s state.');
    });
})->with(['25', '28', '96', '97', '99']);

it('lets a company keep its legacy state, but not move to one', function () {
    $this->context->run($this->tenant, function () {
        $old = Company::factory()->create(['name' => 'Old shop', 'state_code' => '25']);
        $service = app(CompanyService::class);

        $service->update($this->admin, $old, ['name' => 'Old shop, renamed', 'state_code' => '25']);
        expect($old->fresh()?->name)->toBe('Old shop, renamed');

        expect(fn () => $service->update($this->admin, $old, ['name' => 'Old shop', 'state_code' => '28']))
            ->toThrow(InvalidArgumentException::class, 'Choose the company’s state.');

        $service->update($this->admin, $old, ['name' => 'Old shop', 'state_code' => '26']);
        expect($old->fresh()?->state_code)->toBe('26');
    });
});

it('offers the setup wizard the states in code order, without legacy codes, 96 or 97', function () {
    $this->actingAs($this->admin)->get(route('setup.show'))->assertOk()->assertInertia(fn (Assert $page) => $page
        ->component('setup/index')
        ->where('states', function ($states) {
            $codes = collect($states)->pluck('code')->all();

            return $codes[0] === '01'
                && end($codes) === '38'
                && count($codes) === 36
                && array_intersect($codes, ['25', '28', '96', '97']) === []
                && collect($states)->firstWhere('code', '27')['name'] === 'Maharashtra';
        }));
});

it('keeps a legacy state on offer to the company that has it', function () {
    $this->context->run($this->tenant, fn () => Company::factory()->create(['state_code' => '28']));

    $this->actingAs($this->admin)->get(route('setup.show'))->assertOk()->assertInertia(fn (Assert $page) => $page
        ->where('states', fn ($states) => in_array('28', collect($states)->pluck('code')->all(), true)
            && ! in_array('25', collect($states)->pluck('code')->all(), true)));
});
