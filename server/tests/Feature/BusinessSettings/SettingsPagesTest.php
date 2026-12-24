<?php

declare(strict_types=1);

use App\EInvoicing\EInvoicing;
use App\Models\Branch;
use App\Models\Company;
use App\Models\User;
use App\Settings\Gstin;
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
        ->assertSessionHasErrors('branch_code');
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
        ->where('settings', fn ($settings) => collect($settings)->pluck('key')->all() === ['business.display_name', 'business.constitution', 'billing.series_format', 'billing.credit_note_series_format', 'billing.bill_of_supply_series_format', 'billing.rounding', 'billing.payment_modes', 'billing.upi_id', 'sync.figures_tolerance_paise', 'shifts.required', 'shifts.blind_count', 'shifts.close_tolerance_paise', 'shifts.petty_expense_accounts'])
        ->where('settings.5.source', 'default')
        ->where('settings.5.can_change', true));

    $this->actingAs($this->admin)->put(route('business-settings.update'), ['key' => 'billing.rounding', 'level' => 'company:'.$company->id, 'value' => 'none'])->assertSessionHasNoErrors();
    $this->actingAs($this->admin)->get(route('business-settings.index', ['level' => 'company:'.$company->id]))
        ->assertInertia(fn (Assert $page) => $page->where('settings.5.value', 'none')->where('settings.5.set_here', true));

    $this->actingAs($this->admin)->post(route('business-settings.reset'), ['key' => 'billing.rounding', 'level' => 'company:'.$company->id])->assertSessionHasNoErrors();
    $this->actingAs($this->admin)->get(route('business-settings.index', ['level' => 'company:'.$company->id]))
        ->assertInertia(fn (Assert $page) => $page->where('settings.5.set_here', false));
});

it('shows the business profile and lets an Admin change it, the address and signatory printed on bills too', function () {
    $company = withCompany();
    $this->context->run($this->tenant, fn () => giveRole($this->admin, 'admin', owner: true));
    $gstin = '07AAACA1234A1Z'.Gstin::checkCharacter('07AAACA1234A1Z');

    // The whole business shows the main company's profile; a company's
    // level shows its own, without the address again in the list.
    $this->actingAs($this->admin)->get(route('business-settings.index'))->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('businessProfile.company_id', $company->id)
            ->where('businessProfile.name', 'Main company')
            ->where('businessProfile.address', '')
            ->where('businessProfile.signatory_name', '')
            ->where('businessProfile.can_change', true)
            ->where('businessProfile.states', fn ($states) => collect($states)->contains('code', '07')));

    $profile = ['name' => 'Asha Stores', 'legal_name' => 'Asha Stores Pvt Ltd', 'gstin' => strtolower($gstin), 'state_code' => '07', 'address' => '12 Main Road, Delhi', 'signatory_name' => ' Asha Verma '];
    $this->actingAs($this->admin)->put(route('business-settings.profile', $company->id), $profile)->assertSessionHasNoErrors();

    $this->context->run($this->tenant, function () use ($company, $gstin) {
        $saved = Company::query()->findOrFail($company->id);

        expect($saved->only(['name', 'legal_name', 'gstin']))->toBe(['name' => 'Asha Stores', 'legal_name' => 'Asha Stores Pvt Ltd', 'gstin' => $gstin])
            ->and(app(Settings::class)->get('business.address', $saved))->toBe('12 Main Road, Delhi')
            ->and(app(Settings::class)->get('business.signatory_name', $saved))->toBe('Asha Verma')
            ->and(DB::table('audit_log')->where('action', 'company.changed')->count())->toBe(1);
    });

    // Saved again unchanged: nothing more to audit.
    $this->actingAs($this->admin)->put(route('business-settings.profile', $company->id), $profile)->assertSessionHasNoErrors();
    expect($this->context->run($this->tenant, fn () => DB::table('audit_log')->where('action', 'company.changed')->count()))->toBe(1);

    $this->actingAs($this->admin)->get(route('business-settings.index', ['level' => 'company:'.$company->id]))
        ->assertInertia(fn (Assert $page) => $page
            ->where('businessProfile.address', '12 Main Road, Delhi')
            ->where('businessProfile.signatory_name', 'Asha Verma')
            ->where('settings', fn ($settings) => ! collect($settings)->contains('key', 'business.address')
                && ! collect($settings)->contains('key', 'business.signatory_name')));
});

it('refuses a business profile by its fields, all at once', function () {
    $company = withCompany();
    $this->context->run($this->tenant, fn () => giveRole($this->admin, 'admin', owner: true));

    $this->actingAs($this->admin)->put(route('business-settings.profile', $company->id), ['name' => ' ', 'state_code' => '07', 'gstin' => '27AAACA1234A1Z5', 'address' => ''])
        ->assertSessionHasErrors(['name']);
    $this->actingAs($this->admin)->put(route('business-settings.profile', $company->id), ['name' => 'Asha Stores', 'state_code' => '07', 'gstin' => '27AAACA1234A1Z5', 'address' => str_repeat('x', 201)])
        ->assertSessionHasErrors(['address']);
    $this->actingAs($this->admin)->put(route('business-settings.profile', $company->id), ['name' => 'Asha Stores', 'state_code' => '07', 'gstin' => '', 'address' => '', 'signatory_name' => str_repeat('x', 61)])
        ->assertSessionHasErrors(['signatory_name']);
    $this->actingAs($this->admin)->put(route('business-settings.profile', $company->id), ['name' => 'Asha Stores', 'state_code' => '07', 'gstin' => '27AAACA1234A1Z5', 'address' => ''])
        ->assertSessionHasErrors(['gstin'])
        ->assertSessionDoesntHaveErrors(['name', 'state_code']);

    expect($this->context->run($this->tenant, fn () => Company::query()->findOrFail($company->id)->name))->toBe('Main company');
});

it('lets a Manager see settings but not change them', function () {
    $company = withCompany();
    $this->context->run($this->tenant, fn () => giveRole($this->manager, 'manager', Branch::query()->sole()));

    $this->actingAs($this->manager)->get(route('business-settings.index'))->assertOk()
        ->assertInertia(fn (Assert $page) => $page->where('settings', fn ($settings) => collect($settings)->every(fn ($setting) => $setting['can_change'] === false)));
    $this->actingAs($this->manager)->put(route('business-settings.update'), ['key' => 'billing.rounding', 'level' => 'tenant', 'value' => 'none'])->assertForbidden();

    $this->actingAs($this->manager)->get(route('business-settings.index'))
        ->assertInertia(fn (Assert $page) => $page->where('businessProfile.can_change', false));
    $this->actingAs($this->manager)->put(route('business-settings.profile', $company->id), ['name' => 'Mine now', 'state_code' => '07'])->assertForbidden();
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

it('reminds a registered business to declare its turnover, which HSN length goes by', function () {
    $company = withCompany();
    $this->context->run($this->tenant, function () use ($company) {
        giveRole($this->admin, 'admin', owner: true);
        DB::table('companies')->where('id', $company->id)->update(['gstin' => '07AAACA1234A1Z'.Gstin::checkCharacter('07AAACA1234A1Z')]);
    });

    $this->actingAs($this->admin)->get(route('business-settings.index'))->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('businessProfile.turnover_undeclared', true)
            ->where('businessProfile.turnover_link', route('einvoicing.index', [], false)));

    $this->context->run($this->tenant, fn () => app(EInvoicing::class)->declare($this->admin, Company::query()->findOrFail($company->id), 2025, 100_000_000));

    $this->actingAs($this->admin)->get(route('business-settings.index'))->assertOk()
        ->assertInertia(fn (Assert $page) => $page->where('businessProfile.turnover_undeclared', false));
});
