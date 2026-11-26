<?php

use App\Http\Controllers\Access\RoleIndexController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\LocaleController;
use App\Http\Controllers\Tenancy\TenantSelectionController;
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
