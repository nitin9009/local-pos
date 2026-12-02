<?php

use App\Devices\DeviceAbility;
use App\Http\Controllers\Api\DeviceAuthController;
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
});
