<?php

declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| Super Admin support access (ADR 0024)
|--------------------------------------------------------------------------
|
| Read-only support may use every tenant permission ending in `.view` and
| every `reports.*` permission, except those excluded here and anything
| about people, roles, devices, PINs or support itself. Write access needs
| a separate approval and only ever covers `write_permissions`.
|
*/

return [

    // Permissions a write elevation may grant. Empty until settings
    // (PR-10) and masters (PR-12) land; SupportPermissions refuses
    // anything dangerous here at boot.
    'write_permissions' => [],

    // Exports, downloads and other bulk data: never available to support,
    // read or write. Every catalogue key containing export, download,
    // backup, bulk or print must be listed (SupportPermissionsTest).
    // Printing a copy of a bill or credit note (ADR 0043): support may
    // see bills, never print them.
    'excluded_permissions' => ['sales.reprint'],

    'read_minutes' => ['default' => 60, 'max' => 240],
    'write_minutes' => ['default' => 30, 'max' => 60],

    // A request not approved within this many hours expires.
    'request_hours' => 24,

    // Per business: at most this many requests in any 24 hours.
    'max_requests_per_day' => 3,

    // Entering and requesting write access need a password and TOTP step-up this recent.
    'step_up_seconds' => 300,

];
