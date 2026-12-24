<?php

declare(strict_types=1);

use App\Authorization\PermissionCatalogue;
use App\Authorization\RoleService;
use App\Devices\CounterService;
use App\Models\Branch;
use App\Models\Company;
use App\Models\Role;
use App\Models\SettingValue;
use App\Models\User;
use App\Settings\SeriesFormat;
use App\Settings\Settings;
use App\Settings\SettingsCatalogue;
use App\Settings\SettingsService;
use App\Tenancy\TenantContext;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

/*
 * Settings (ADR 0025): the catalogue, resolution from counter to default
 * in two queries, and changes through SettingsService, authorised at the
 * level and audited.
 */

beforeEach(function () {
    $this->tenant = tenantWithRoles('Settings shop');
    $this->context = app(TenantContext::class);
    $this->context->initialize($this->tenant);

    $this->admin = User::factory()->withTwoFactor()->create();
    giveRole($this->admin, 'admin', owner: true);

    $this->company = Company::factory()->create();
    $this->branch = Branch::factory()->create(['company_id' => $this->company->id]);
    $this->otherBranch = Branch::factory()->create(['company_id' => $this->company->id]);
    $this->counter = app(CounterService::class)->create($this->admin, $this->branch, 'Counter 1')->load('branch.company');

    $this->settings = app(Settings::class);
    $this->service = app(SettingsService::class);
});

afterEach(fn () => $this->context->end());

it('has a sound catalogue whose defaults pass their own validation', function () {
    $catalogue = app(SettingsCatalogue::class);
    $permissions = app(PermissionCatalogue::class);

    expect($catalogue->problems([...array_keys($permissions->tenantPermissions()), ...array_keys($permissions->platformPermissions())]))->toBe([]);

    foreach ($catalogue->all() as $key => $definition) {
        $rules = $catalogue->rules($definition);
        if ($definition['type'] === 'series_format') {
            expect(fn () => SeriesFormat::assertFits($definition['default'], 10, SeriesFormat::MAX_COUNTER_CODE))->not->toThrow(InvalidArgumentException::class);
        }

        expect(Validator::make(['value' => $definition['default']], $rules)->passes())->toBeTrue("{$key}: its default fails its own rules");
    }
});

it('refuses a catalogue that would store a secret', function () {
    // Keys contain dots, so merge rather than use dot notation.
    config(['settings.definitions' => [
        ...config('settings.definitions'),
        'billing.api_key' => ['label' => 'x', 'group' => 'billing', 'type' => 'string', 'default' => '', 'scopes' => ['tenant'], 'permission' => 'settings.manage', 'rules' => []],
    ]]);

    expect(app(SettingsCatalogue::class)->problems(['settings.manage']))->toContain('billing.api_key: settings never hold secrets');
});

it('resolves from the counter up to the code default, and says where each value comes from', function () {
    expect($this->settings->explain('billing.rounding', $this->counter))->toMatchArray(['value' => '1.00', 'source' => 'default']);

    $this->service->set($this->admin, 'billing.rounding', null, 'none');
    expect($this->settings->explain('billing.rounding', $this->counter))->toMatchArray(['value' => 'none', 'source' => 'tenant']);

    $this->service->set($this->admin, 'billing.rounding', $this->company, '0.50');
    expect($this->settings->explain('billing.rounding', $this->counter))->toMatchArray(['value' => '0.50', 'source' => 'company']);

    $this->service->set($this->admin, 'billing.rounding', $this->branch, '1.00');
    expect($this->settings->explain('billing.rounding', $this->counter))->toMatchArray(['value' => '1.00', 'source' => 'branch'])
        // Another branch still gets the company's value.
        ->and($this->settings->get('billing.rounding', $this->otherBranch))->toBe('0.50');

    $this->service->reset($this->admin, 'billing.rounding', $this->branch);
    expect($this->settings->explain('billing.rounding', $this->counter)['source'])->toBe('company');
});

it('reads every setting of a request in two queries', function () {
    $this->service->set($this->admin, 'billing.rounding', $this->company, '0.50');
    $this->service->set($this->admin, 'printing.paper', $this->counter, '58mm');
    $this->settings->forget();
    $counter = $this->counter;

    assertMaxQueries(2, function () use ($counter) {
        foreach (array_keys(app(SettingsCatalogue::class)->all()) as $key) {
            $this->settings->get($key, $counter);
        }
    });
});

it('ignores keys the code no longer knows, so a rollback is safe', function () {
    $row = new SettingValue;
    $row->forceFill(['key' => 'billing.retired_thing', 'scope_type' => 'tenant', 'scope_id' => null, 'value' => true])->save();

    expect($this->settings->get('billing.rounding'))->toBe('1.00')
        ->and(fn () => $this->settings->get('billing.retired_thing'))->toThrow(InvalidArgumentException::class);
});

it('records every change and reset with the old and new value', function () {
    $this->service->set($this->admin, 'billing.payment_modes', $this->branch, ['card', 'cash']);
    $this->service->set($this->admin, 'billing.payment_modes', $this->branch, ['upi']);
    $this->service->reset($this->admin, 'billing.payment_modes', $this->branch);

    $entries = DB::table('audit_log')->whereIn('action', ['setting.changed', 'setting.reset'])->orderBy('seq')->get();

    expect($entries->pluck('action')->all())->toBe(['setting.changed', 'setting.changed', 'setting.reset'])
        // Lists keep the catalogue's order.
        ->and(json_decode((string) $entries[0]->new_values, true)['value'])->toBe(['cash', 'card'])
        ->and(json_decode((string) $entries[1]->old_values, true)['value'])->toBe(['cash', 'card'])
        ->and(json_decode((string) $entries[2]->old_values, true)['value'])->toBe(['upi']);
});

it('validates values against the definition, naming the setting', function () {
    expect(fn () => $this->service->set($this->admin, 'billing.rounding', null, '0.25'))->toThrow(InvalidArgumentException::class, 'Round bill totals to')
        ->and(fn () => $this->service->set($this->admin, 'billing.payment_modes', null, ['cash', 'cheque']))->toThrow(InvalidArgumentException::class)
        ->and(fn () => $this->service->set($this->admin, 'billing.payment_modes', null, []))->toThrow(InvalidArgumentException::class)
        ->and(fn () => $this->service->set($this->admin, 'business.display_name', $this->company, str_repeat('x', 61)))->toThrow(InvalidArgumentException::class);
});

it('allows each setting only at its own levels', function () {
    expect(fn () => $this->service->set($this->admin, 'billing.rounding', $this->counter, 'none'))->toThrow(InvalidArgumentException::class, 'can’t be set at this level')
        ->and(fn () => $this->service->set($this->admin, 'einvoice.threshold_paise', null, 1))->toThrow(InvalidArgumentException::class);
});

it('needs the setting\'s permission at the level being changed', function () {
    $keeper = User::factory()->create();
    $role = app(RoleService::class)->create($this->admin, 'Branch settings', 3, Role::SCOPE_BRANCH, ['settings.view', 'settings.manage'], roleLimits());
    giveRole($keeper, $role->refresh(), $this->branch);

    $this->service->set($keeper, 'billing.rounding', $this->branch, 'none');

    expect(fn () => $this->service->set($keeper, 'billing.rounding', $this->otherBranch, 'none'))->toThrow(AuthorizationException::class)
        ->and(fn () => $this->service->set($keeper, 'billing.rounding', $this->company, 'none'))->toThrow(AuthorizationException::class)
        ->and(fn () => $this->service->set($keeper, 'billing.rounding', null, 'none'))->toThrow(AuthorizationException::class)
        ->and($this->service->canChange($keeper, 'billing.rounding', $this->branch))->toBeTrue()
        ->and($this->service->canChange($keeper, 'billing.rounding', null))->toBeFalse();
});
