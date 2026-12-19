<?php

declare(strict_types=1);

namespace App\Http;

use App\Http\Middleware\SetLocale;
use App\Models\User;
use App\Support\Locales;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\Response;

/**
 * 403, 404 and 419 as a page of the app, translated, with a way back,
 * instead of Laravel's bare page. The status code is kept. API and JSON
 * requests keep their JSON; other statuses keep Laravel's own response
 * (500 stays plain).
 *
 * A refusal inside the web middleware (a `can:` check, a record not found,
 * an unknown address through the fallback route) has the shared props, so
 * a signed-in user gets the sidebar. A refused CSRF token (419) comes before
 * them: the page then has the visitor's language only, without the sidebar.
 */
final class ErrorPage
{
    public const STATUSES = [403, 404, 419];

    public static function render(Response $response, Request $request): Response
    {
        $status = $response->getStatusCode();

        if (! in_array($status, self::STATUSES, true) || $request->is('api/*') || $request->expectsJson()) {
            return $response;
        }

        if (Inertia::getShared('translations') === null) {
            $locale = self::locale($request);
            app()->setLocale($locale);
            Inertia::share([
                'name' => config('app.name'),
                'auth' => ['user' => null],
                'locale' => $locale,
                'locales' => Locales::SUPPORTED,
                'translations' => Locales::translations($locale),
            ]);
        }

        return Inertia::render('error', ['httpStatus' => $status])
            ->toResponse($request)
            ->setStatusCode($status);
    }

    /** As SetLocale chooses it: the user's, else the session's, else the default. */
    private static function locale(Request $request): string
    {
        if (! $request->hasSession()) {
            return Locales::DEFAULT;
        }

        $user = $request->user();
        $locale = $user instanceof User ? $user->locale : null;
        $chosen = $request->session()->get(SetLocale::SESSION_KEY);
        $locale ??= is_string($chosen) ? $chosen : null;

        return Locales::isSupported($locale) ? (string) $locale : Locales::DEFAULT;
    }
}
