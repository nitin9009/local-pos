<?php

declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| HTTP security baseline (ADR 0017, OWASP ASVS 4.0 Level 2, brief §6)
|--------------------------------------------------------------------------
*/

return [

    // Send Content-Security-Policy-Report-Only instead of enforcing. Only as a
    // short-lived emergency switch if the policy breaks a page in production.
    'csp_report_only' => (bool) env('CSP_REPORT_ONLY', false),

    // Strict-Transport-Security max-age in seconds, sent on HTTPS only.
    'hsts_max_age' => (int) env('HSTS_MAX_AGE', 31536000),

    // Sign-in rate limits (per email address and IP, and per email address
    // from any IP, which stops slow guessing spread across many addresses).
    'login_attempts_per_minute' => 5,
    'login_attempts_per_account' => 10,
    'login_account_window_minutes' => 15,

];
