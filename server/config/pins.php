<?php

declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| Cashier PINs (ADR 0023)
|--------------------------------------------------------------------------
|
| Peppers live only in .env: PIN_PEPPER_V1, PIN_PEPPER_V2, ..., each 32
| random bytes in base64. PIN_PEPPER_VERSION names the one new hashes use.
| Every hash records its version and is verified with it, then moved to the
| current version at the next successful sign-in. Versions 1 to 9 are read
| here so `config:cache` keeps them. Never change or remove a version
| without the rotation steps in docs/runbooks/deploy.md.
|
*/

$peppers = [];
foreach (range(1, 9) as $version) {
    $value = env("PIN_PEPPER_V{$version}");

    if (is_string($value) && $value !== '') {
        $peppers[$version] = $value;
    }
}

return [

    'pepper_version' => (int) env('PIN_PEPPER_VERSION', 1),

    'peppers' => $peppers,

    // Temporary PINs set or reset by an Admin.
    'temporary_hours' => 24,

    // Counter sessions.
    'idle_minutes' => 5,
    'absolute_hours' => 12,

    // Per cashier: this many wrong PINs in a row lock for lock_minutes,
    // doubling with each further lock up to max_lock_minutes.
    'lock_after' => 5,
    'lock_minutes' => 5,
    'max_lock_minutes' => 60,

    // Per device: this many failed sign-ins in pause_minutes pause PIN entry
    // on that device for pause_minutes.
    'device_failures' => 10,
    'pause_minutes' => 15,

];
