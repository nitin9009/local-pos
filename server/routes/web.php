<?php

use App\Http\Controllers\Access\RoleIndexController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\LocaleController;
use App\Http\Controllers\Tenancy\TenantSelectionController;
use Illuminate\Routing\RouteCollection;
use Illuminate\Support\Facades\Route;

Route::inertia('/', 'welcome')->name('home');

// Interface language, signed in or not (ADR 0019).
Route::post('locale', LocaleController::class)->middleware('throttle:20,1')->name('locale.update');

Route::middleware(['auth', 'verified'])->group(function () {
    Route::get('dashboard', DashboardController::class)->name('dashboard');

    // The signed-in user's own tenants (ADR 0019).
    Route::get('tenants', [TenantSelectionController::class, 'index'])->name('tenant.select');
    Route::post('tenants/{tenantId}', [TenantSelectionController::class, 'store'])
        ->whereUuid('tenantId')
        ->middleware('throttle:20,1')
        ->name('tenant.switch');

    // Tenant pages: a chosen tenant, then a permission (ADR 0018).
    Route::middleware('tenant')->group(function () {
        Route::get('roles', RoleIndexController::class)->middleware('can:roles.view')->name('roles.index');
    });
});

require __DIR__.'/settings.php';

// Recovery codes are shown once and never fetched (ADR 0017, amendments of
// 1 Dec 2026). Fortify registers GET user/two-factor-recovery-codes; remove
// it outright so it is a 404 for everyone, signed in or not, confirmed or
// not. Regenerating (POST) stays. Fortify's routes are registered before
// this file loads, and `route:cache` captures the collection without it.
$kept = new RouteCollection;
foreach (Route::getRoutes()->getRoutes() as $route) {
    if ($route->getName() !== 'two-factor.recovery-codes') {
        $kept->add($route);
    }
}
Route::setRoutes($kept);

// With only the POST left, a GET would be a 405. Answer 404 instead, to
// everyone, before any sign-in or password check.
Route::get('user/two-factor-recovery-codes', fn () => abort(404))->name('two-factor.recovery-codes.removed');
