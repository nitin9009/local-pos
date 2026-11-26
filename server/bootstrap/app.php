<?php

use App\Http\Controllers\HealthController;
use App\Http\Middleware\EndTenancy;
use App\Http\Middleware\EnforceAbsoluteSessionLifetime;
use App\Http\Middleware\EnsureUserIsActive;
use App\Http\Middleware\HandleAppearance;
use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\RequireTwoFactor;
use App\Http\Middleware\SecurityHeaders;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Middleware\AddLinkHeadersForPreloadedAssets;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        then: function (): void {
            // Registered outside the "web" group: no session, cookies or CSRF,
            // so the health check never writes a session row.
            Route::get('/up', HealthController::class)->name('health');
        },
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->encryptCookies(except: ['appearance', 'sidebar_state']);

        // Every request, including API and /up, ends with no tenant (ADR 0014).
        $middleware->append(EndTenancy::class);

        // Security headers on every response, including /up and errors (ADR 0017).
        $middleware->append(SecurityHeaders::class);

        $middleware->web(append: [
            // Sign out 12 hours after sign-in; then insist on two-factor
            // sign-in where it is required (ADR 0017).
            EnforceAbsoluteSessionLifetime::class,
            // A deactivated user's session ends at its next request (ADR 0018).
            EnsureUserIsActive::class,
            RequireTwoFactor::class,
            HandleAppearance::class,
            HandleInertiaRequests::class,
            AddLinkHeadersForPreloadedAssets::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );
    })->create();
