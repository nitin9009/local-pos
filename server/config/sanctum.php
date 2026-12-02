<?php

declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| Sanctum (TDR-9, ADR 0022)
|--------------------------------------------------------------------------
|
| Sanctum is used only for device tokens: their SHA-256 storage, abilities
| and expiry. Devices authenticate through App\Http\Middleware\
| AuthenticateDevice, not the `sanctum` guard, so the tenant is set before
| the device is read and last-use is written at most every 5 minutes.
|
| Cookie-based SPA authentication is off: the back office uses the normal
| web session, and the CSRF-cookie route is not registered.
|
*/

return [

    'stateful' => [],

    'guard' => [],

    // Each device token carries its own expires_at (1 hour).
    'expiration' => null,

    // Lets secret scanners recognise a leaked device token.
    'token_prefix' => 'lpd_',

    'routes' => false,

    'middleware' => [],

];
