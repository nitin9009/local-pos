<?php

use App\Devices\DeviceAbility;
use App\Http\Controllers\Api\CounterController;
use App\Http\Controllers\Api\DeviceAuthController;
use App\Http\Controllers\Api\KeyEscrowController;
use App\Http\Controllers\Api\SyncController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Device API, version 1 (ADR 0022)
|--------------------------------------------------------------------------
|
| No session, cookies or CSRF. Sign-up, challenge and token are public and
| rate-limited (RouteAccess::PUBLIC says why); everything else goes behind
| the device guard with an ability: `device:<ability>`.
|
*/

Route::prefix('v1')->name('api.v1.')->group(function () {
    Route::post('devices/enrol', [DeviceAuthController::class, 'enrol'])->middleware('throttle:device-enrol')->name('devices.enrol');
    Route::post('devices/challenge', [DeviceAuthController::class, 'challenge'])->middleware('throttle:device-auth')->name('devices.challenge');
    Route::post('devices/token', [DeviceAuthController::class, 'token'])->middleware('throttle:device-auth')->name('devices.token');

    Route::get('device', [DeviceAuthController::class, 'show'])
        ->middleware(['device:'.DeviceAbility::DEVICE, 'throttle:120,1'])
        ->name('device.show');

    // The device's database key, wrapped to the escrow key (ADR 0047 §7).
    // After the guard, so the limit counts per proven device too.
    Route::post('device/key-escrow', [KeyEscrowController::class, 'store'])
        ->middleware(['device:'.DeviceAbility::DEVICE, 'throttle:key-escrow'])
        ->name('device.key-escrow');

    // Cashier PIN sign-in and counter sessions (ADR 0023). Sign-in is limited
    // here per device and IP; CounterSessions also locks cashiers and pauses
    // the device after repeated wrong PINs.
    Route::middleware('device:'.DeviceAbility::PIN_LOGIN)->prefix('counter')->name('counter.')->group(function () {
        Route::get('cashiers', [CounterController::class, 'cashiers'])->middleware('throttle:60,1')->name('cashiers');
        Route::post('sessions', [CounterController::class, 'signIn'])->middleware('throttle:counter-pin')->name('sessions.store');

        Route::middleware(['counter.session:any', 'throttle:120,1'])->group(function () {
            Route::get('session', [CounterController::class, 'show'])->name('session.show');
            Route::put('pin', [CounterController::class, 'changePin'])->name('pin.update');
            Route::delete('sessions/current', [CounterController::class, 'signOut'])->name('sessions.destroy');
        });

        // The bill a return is against, found online by its number (A7-0),
        // for a cashier with sales.return here: not with a temporary PIN.
        Route::get('return-bill', [CounterController::class, 'returnBill'])
            ->middleware(['counter.session', 'throttle:60,1'])
            ->name('return-bill');
    });

    // What a counter pulls (ADR 0038): cashiers and settings in full, then the changed masters.
    Route::get('sync/pull', [SyncController::class, 'pull'])
        ->middleware(['device:'.DeviceAbility::SYNC, 'throttle:120,1'])
        ->name('sync.pull');

    // What a counter pushes (ADR 0039): signed batches. A revoked device has
    // no token and proves itself by the signature (`device.push`).
    Route::post('sync/push', [SyncController::class, 'push'])
        ->middleware(['throttle:sync-push', 'device.push'])
        ->name('sync.push');
});
