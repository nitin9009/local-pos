<?php

use App\Http\Controllers\HealthController;
use App\Http\ErrorPage;
use App\Http\Middleware\AuthenticateCounterSession;
use App\Http\Middleware\AuthenticateDevice;
use App\Http\Middleware\AuthenticatePush;
use App\Http\Middleware\EndTenancy;
use App\Http\Middleware\EnforceAbsoluteSessionLifetime;
use App\Http\Middleware\EnsureTenantSelected;
use App\Http\Middleware\EnsureUserIsActive;
use App\Http\Middleware\HandleAppearance;
use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\InitializeTenantFromSession;
use App\Http\Middleware\LandAfterSignIn;
use App\Http\Middleware\RequireTwoFactor;
use App\Http\Middleware\SecurityHeaders;
use App\Http\Middleware\SetLocale;
use App\Http\Middleware\SupportModeGuard;
use Illuminate\Auth\Middleware\Authorize;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Middleware\AddLinkHeadersForPreloadedAssets;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Symfony\Component\HttpFoundation\Response;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        // The device API (ADR 0022): stateless, under /api.
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        then: function (): void {
            // Registered outside the "web" group: no session, cookies or CSRF,
            // so the health check never writes a session row.
            Route::get('/up', HealthController::class)->name('health');
        },
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->encryptCookies(except: ['appearance', 'sidebar_state']);

        $middleware->alias([
            // The page needs a chosen tenant; otherwise go to the picker (ADR 0019).
            'tenant' => EnsureTenantSelected::class,
            // Device API routes: device:<ability> (ADR 0022).
            'device' => AuthenticateDevice::class,
            'device.push' => AuthenticatePush::class,
            // The cashier's PIN session, after device: (ADR 0023).
            'counter.session' => AuthenticateCounterSession::class,
        ]);
        // Always before `can:`: without a tenant, send to the picker, not a 403.
        $middleware->prependToPriorityList(Authorize::class, EnsureTenantSelected::class);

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
            // Interface language, then the tenant chosen for this session,
            // re-checked on every request (ADR 0019). Before RequireTwoFactor,
            // because a role in the tenant can require two-factor sign-in.
            SetLocale::class,
            InitializeTenantFromSession::class,
            RequireTwoFactor::class,
            // The first page after sign-in: the counter for counter-only
            // users, the dashboard instead of a 403 (ADR 0035 §9).
            LandAfterSignIn::class,
            // A Super Admin in support mode: every request audited, read-only
            // without approved write access (ADR 0024).
            SupportModeGuard::class,
            HandleAppearance::class,
            HandleInertiaRequests::class,
            AddLinkHeadersForPreloadedAssets::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        // A refused form's contact details aren't kept in the session
        // (ADR 0029 §5); Inertia forms keep what was typed themselves.
        $exceptions->dontFlash(['phone', 'email', 'address', 'city', 'pin_code']);
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );
        // 403, 404 and 419 as a page of the app, with their status codes.
        $exceptions->respond(fn (Response $response, Throwable $e, Request $request): Response => ErrorPage::render($response, $request));
    })->create();
