<?php

declare(strict_types=1);

use App\Devices\DeviceAbility;
use App\Http\RouteAccess;
use Illuminate\Routing\Route as RoutingRoute;
use Illuminate\Support\Facades\Route;

/*
 * Architecture test (brief §3, ADR 0018): every route is authorised. Each
 * one must be listed in App\Http\RouteAccess as public or self-service, or
 * carry `can:` middleware. A new route that is neither fails here, by name.
 */

it('authorises every route', function () {
    $unauthorised = [];

    foreach (Route::getRoutes()->getRoutes() as $route) {
        /** @var RoutingRoute $route */
        $name = $route->getName();
        $middleware = $route->gatherMiddleware();

        $allowed = ($name !== null && (in_array($name, RouteAccess::PUBLIC, true) || in_array($name, RouteAccess::SELF_SERVICE, true)))
            || ($name === null && in_array($route->uri(), RouteAccess::REDIRECTS, true))
            || array_intersect($middleware, RouteAccess::AUTHORIZING_MIDDLEWARE) !== []
            || array_filter($middleware, fn (mixed $m): bool => is_string($m) && (str_starts_with($m, 'can:') || str_starts_with($m, 'device:'))) !== [];

        if (! $allowed) {
            $unauthorised[] = implode('|', $route->methods()).' '.$route->uri().($name === null ? '' : " ({$name})");
        }
    }

    expect($unauthorised)->toBe([]);
});

it('keeps self-service routes behind sign-in', function () {
    foreach (RouteAccess::SELF_SERVICE as $name) {
        $route = Route::getRoutes()->getByName($name);

        expect($route)->not->toBeNull("{$name} is listed as self-service but doesn't exist");

        $middleware = $route?->gatherMiddleware() ?? [];
        expect(array_filter($middleware, fn (mixed $m): bool => $m === 'auth' || (is_string($m) && str_starts_with($m, 'auth:'))))
            ->not->toBe([], "{$name} is self-service but not behind auth");
    }
});

it('lists only routes that exist', function () {
    foreach (RouteAccess::PUBLIC as $name) {
        expect(Route::has($name))->toBeTrue("{$name} is listed as public but doesn't exist");
    }
});

it('no longer serves the private disk over HTTP', function () {
    expect(Route::has('storage.local'))->toBeFalse()
        ->and(Route::has('storage.local.upload'))->toBeFalse();
});

it('names a known ability on every device route', function () {
    $found = 0;

    foreach (Route::getRoutes()->getRoutes() as $route) {
        /** @var RoutingRoute $route */
        foreach ($route->gatherMiddleware() as $middleware) {
            if (is_string($middleware) && str_starts_with($middleware, 'device:')) {
                $found++;
                foreach (explode(',', substr($middleware, strlen('device:'))) as $ability) {
                    expect(DeviceAbility::ALL)->toContain($ability);
                }
            }
        }

        // Device routes are API routes: no session, cookies or CSRF.
        if (str_starts_with($route->uri(), 'api/')) {
            expect($route->gatherMiddleware())->not->toContain('web');
        }
    }

    expect($found)->toBeGreaterThan(0);
});
