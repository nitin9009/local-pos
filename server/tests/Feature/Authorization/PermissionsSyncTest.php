<?php

declare(strict_types=1);

use App\Authorization\PermissionCatalogue;
use App\Models\Permission;
use App\Models\Role;
use App\Models\Tenant;
use App\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;

/*
 * The permission catalogue lives in config/permissions.php and is copied
 * into the database by permissions:sync (ADR 0018): idempotent, and it
 * retires keys rather than deleting them.
 */

it('has a well-formed catalogue', function () {
    expect(app(PermissionCatalogue::class)->problems())->toBe([]);
});

it('matches the database once synced (CI and every deploy run the sync)', function () {
    $active = Permission::query()->whereNull('retired_at')->orderBy('key')->pluck('key')->all();
    $expected = [...array_keys(config('permissions.tenant')), ...array_keys(config('permissions.platform'))];
    sort($expected);

    expect($active)->toBe($expected);
});

it('is idempotent', function () {
    $this->artisan('permissions:sync')->assertSuccessful();
    $before = DB::select('SELECT key, scope, "group", description, retired_at FROM public.permissions ORDER BY key');

    $this->artisan('permissions:sync')
        ->expectsOutputToContain('0 added, 0 retired')
        ->assertSuccessful();

    expect(DB::select('SELECT key, scope, "group", description, retired_at FROM public.permissions ORDER BY key'))->toEqual($before);
});

it('retires a key that leaves the catalogue, and restores it if it comes back', function () {
    $tenant = config('permissions.tenant');
    unset($tenant['audit.view']);
    config()->set('permissions.tenant', $tenant);

    $this->artisan('permissions:sync')->expectsOutputToContain('1 retired')->assertSuccessful();
    expect(Permission::query()->findOrFail('audit.view')->retired_at)->not->toBeNull();

    config()->set('permissions.tenant', [...$tenant, 'audit.view' => 'Read the audit log']);
    $this->artisan('permissions:sync')->assertSuccessful();
    expect(Permission::query()->findOrFail('audit.view')->retired_at)->toBeNull();
});

it('refuses a malformed catalogue', function () {
    config()->set('permissions.tenant', [...config('permissions.tenant'), 'platform.sneaky' => 'A platform key in the tenant list']);

    $this->artisan('permissions:sync')->assertFailed();
    expect(Permission::query()->find('platform.sneaky'))->toBeNull();
});

it('installs missing system roles in existing tenants and gives the Admin role new permissions', function () {
    // Made without TenantService, like a tenant from before roles existed.
    $tenant = Tenant::factory()->create();

    config()->set('permissions.tenant', [...config('permissions.tenant'), 'widgets.view' => 'See widgets']);
    config()->set('permissions.groups.widgets', 'Widgets');
    $this->artisan('permissions:sync')->assertSuccessful();

    app(TenantContext::class)->run($tenant, function () {
        expect(Role::query()->whereNotNull('system_key')->count())->toBe(5);

        $admin = Role::query()->where('system_key', 'admin')->with('permissions')->firstOrFail();
        expect($admin->permissionKeys())->toContain('widgets.view');

        // Other system roles keep what they have.
        $manager = Role::query()->where('system_key', 'manager')->with('permissions')->firstOrFail();
        expect($manager->permissionKeys())->not->toContain('widgets.view');
    });

    // A second run changes nothing.
    $this->artisan('permissions:sync')->expectsOutputToContain('0 created and 0 Admin permissions added')->assertSuccessful();
});

it('keeps permissions in the database: the runtime user can\'t delete them', function () {
    expectSqlState('42501', fn () => DB::delete("DELETE FROM public.permissions WHERE key = 'users.view'"));
});
