<?php

declare(strict_types=1);

use App\SupportAccess\SupportPermissions;

/*
 * What support access may ever use (ADR 0024 §3): reads, an allowlist for
 * writes, and never exports, people, roles, devices or support itself.
 */

it('reads every .view and reports permission, except support itself', function () {
    $readable = app(SupportPermissions::class)->readable();

    expect($readable)->toContain('users.view', 'roles.view', 'audit.view', 'stock.view', 'reports.sales', 'reports.gst')
        ->not->toContain('support.view', 'users.manage', 'sales.bill', 'devices.manage');
});

it('writes nothing until the allowlist names it, and never people, roles, devices, support or the books', function () {
    expect(app(SupportPermissions::class)->writable())->toBe([]);

    config(['support.write_permissions' => ['settings.manage', 'items.manage']]);
    expect(app(SupportPermissions::class)->writable())->toBe(['settings.manage', 'items.manage']);

    foreach (['users.manage', 'roles.manage', 'devices.manage', 'support.view', 'accounts.manage', 'vouchers.post', 'vouchers.reverse', 'financial_years.lock'] as $dangerous) {
        config(['support.write_permissions' => [$dangerous]]);

        expect(fn () => SupportPermissions::assertSafeConfiguration())->toThrow(LogicException::class)
            ->and(app(SupportPermissions::class)->writable())->toBe([]);
    }
});

it('has every export-like permission excluded by name', function () {
    expect(app(SupportPermissions::class)->unlistedBulkPermissions())->toBe([]);
});

it('catches a new export permission until it is excluded, and never reads it meanwhile', function () {
    config(['permissions.tenant' => [...config('permissions.tenant'), 'reports.sales.export' => 'Export sales reports']]);

    expect(app(SupportPermissions::class)->unlistedBulkPermissions())->toBe(['reports.sales.export'])
        ->and(app(SupportPermissions::class)->readable())->not->toContain('reports.sales.export');

    config(['support.excluded_permissions' => [...config('support.excluded_permissions'), 'reports.sales.export']]);

    expect(app(SupportPermissions::class)->unlistedBulkPermissions())->toBe([]);

    config(['support.write_permissions' => ['reports.sales.export']]);
    expect(fn () => SupportPermissions::assertSafeConfiguration())->toThrow(LogicException::class);
});
