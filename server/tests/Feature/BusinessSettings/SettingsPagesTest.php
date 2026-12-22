<?php

declare(strict_types=1);

use App\Models\Branch;
use App\Models\Company;
use App\Models\User;
use App\Settings\Settings;
use App\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;

/*
 * The Settings page, the setup wizard and platform defaults (ADR 0025 §7).
 */

beforeEach(function () {
    $this->tenant = tenantWithRoles('Page shop');
    $this->context = app(TenantContext::class);
    $this->admin = User::factory()->withTwoFactor()->create();
    $this->manager = User::factory()->create();
});

function withCompany(): Company
{
    return app(TenantContext::class)->run(test()->tenant, function (): Company {
        $company = Company::factory()->create(['name' => 'Main company', 'state_code' => '07']);
        Branch::factory()->create(['company_id' => $company->id, 'code' => 'MAIN']);

        return $company;
    });
}

it('walks an Admin through setup, from no company to done', function () {
    $this->context->run($this->tenant, fn () => giveRole($this->admin, 'admin', owner: true));

    $this->actingAs($this->admin)->get(route('dashboard'))->assertInertia(fn (Assert $page) => $page->where('setup', ['done' => 0, 'total' => 4]));
    $this->actingAs($this->admin)->get(route('setup.show'))->assertOk()->assertInertia(fn (Assert $page) => $page
        ->component('setup/index')
        ->where('company', null)
        ->where('hasBranch', false));

    // A refused branch leaves no company behind.
    $this->actingAs($this->admin)->post(route('setup.business'), ['name' => 'Asha Stores', 'state_code' => '07', 'branch_name' => 'Main Road', 'branch_code' => 'MAIN ROAD'])
        ->assertSessionHasErrors('setup');
    expect($this->context->run($this->tenant, fn () => Company::query()->count()))->toBe(0);

    $this->actingAs($this->admin)->post(route('setup.business'), ['name' => 'Asha Stores', 'state_code' => '07', 'gstin' => '', 'branch_name' => 'Main Road', 'branch_code' => 'mr1'])
        ->assertSessionHasNoErrors();
    $this->actingAs($this->admin)->post(route('setup.invoice'), ['format' => '{BR}/{FY}/{SEQ:5}'])->assertSessionHasNoErrors();
    $this->actingAs($this->admin)->post(route('setup.complete', 'printer'))->assertSessionHasNoErrors();
    $this->actingAs($this->admin)->post(route('setup.complete', 'items'))->assertSessionHasNoErrors();

    $this->context->run($this->tenant, function () {
        $company = Company::query()->sole();

        expect($company->name)->toBe('Asha Stores')
            ->and(Branch::query()->sole()->code)->toBe('MR1')
            ->and(app(Settings::class)->get('billing.series_format', $company))->toBe('{BR}/{FY}/{SEQ:5}')
            ->and(DB::table('audit_log')->whereIn('action', ['company.created', 'branch.created'])->count())->toBe(2);
    });

    $this->actingAs($this->admin)->get(route('dashboard'))->assertInertia(fn (Assert $page) => $page->where('setup', ['done' => 4, 'total' => 4]));
});

it('keeps setup to those who may change settings', function () {
    $this->context->run($this->tenant, fn () => giveRole($this->manager, 'manager', Branch::factory()->create(['company_id' => Company::factory()->create()->id])));

    $this->actingAs($this->manager)->get(route('setup.show'))->assertForbidden();
    $this->actingAs($this->manager)->get(route('dashboard'))->assertInertia(fn (Assert $page) => $page->where('setup', null));
});

it('shows each level\'s settings, where they come from, and lets an Admin set and reset them', function () {
    $company = withCompany();
    $this->context->run($this->tenant, fn () => giveRole($this->admin, 'admin', owner: true));

    $response = assertMaxQueries(25, fn () => $this->actingAs($this->admin)->get(route('business-settings.index', ['level' => 'company:'.$company->id])));
    $response->assertOk()->assertInertia(fn (Assert $page) => $page
        ->component('business-settings/index')
        ->where('settings', fn ($settings) => collect($settings)->pluck('key')->all() === ['business.display_name', 'business.address', 'billing.series_format', 'billing.credit_note_series_format', 'billing.rounding', 'billing.payment_modes'])
        ->where('settings.4.source', 'default')
        ->where('settings.4.can_change', true));

    $this->actingAs($this->admin)->put(route('business-settings.update'), ['key' => 'billing.rounding', 'level' => 'company:'.$company->id, 'value' => 'none'])->assertSessionHasNoErrors();
    $this->actingAs($this->admin)->get(route('business-settings.index', ['level' => 'company:'.$company->id]))
        ->assertInertia(fn (Assert $page) => $page->where('settings.3.value', 'none')->where('settings.3.set_here', true));

    $this->actingAs($this->admin)->post(route('business-settings.reset'), ['key' => 'billing.rounding', 'level' => 'company:'.$company->id])->assertSessionHasNoErrors();
    $this->actingAs($this->admin)->get(route('business-settings.index', ['level' => 'company:'.$company->id]))
        ->assertInertia(fn (Assert $page) => $page->where('settings.3.set_here', false));
});

it('lets a Manager see settings but not change them', function () {
    $company = withCompany();
    $this->context->run($this->tenant, fn () => giveRole($this->manager, 'manager', Branch::query()->sole()));

    $this->actingAs($this->manager)->get(route('business-settings.index'))->assertOk()
        ->assertInertia(fn (Assert $page) => $page->where('settings', fn ($settings) => collect($settings)->every(fn ($setting) => $setting['can_change'] === false)));
    $this->actingAs($this->manager)->put(route('business-settings.update'), ['key' => 'billing.rounding', 'level' => 'tenant', 'value' => 'none'])->assertForbidden();
});

it('lets only a Super Admin change platform defaults, recorded in the platform chain', function () {
    $superAdmin = User::factory()->superAdmin()->withTwoFactor()->create();
    $this->context->run($this->tenant, fn () => giveRole($this->admin, 'admin', owner: true));

    $this->actingAs($this->admin)->get(route('platform.settings.index'))->assertForbidden();

    $this->flushSession();
    $this->actingAs($superAdmin)->get(route('platform.settings.index'))->assertOk()
        ->assertInertia(fn (Assert $page) => $page->where('settings.0.key', 'einvoice.threshold_paise')->where('settings.0.value', 5_000_000_000));
    // Whole rupees only: the page takes rupees.
    $this->actingAs($superAdmin)->put(route('platform.settings.update'), ['key' => 'einvoice.threshold_paise', 'value' => 2_000_000_050])->assertSessionHasErrors('settings');
    $this->actingAs($superAdmin)->put(route('platform.settings.update'), ['key' => 'einvoice.threshold_paise', 'value' => 2_000_000_000])->assertSessionHasNoErrors();

    expect(app(Settings::class)->get('einvoice.threshold_paise'))->toBe(2_000_000_000)
        ->and(DB::table('platform_audit_log')->where('action', 'setting.changed')->exists())->toBeTrue();
});
