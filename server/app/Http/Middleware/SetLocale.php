<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Models\User;
use App\Support\Locales;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Sets the interface language for the request (ADR 0019): the signed-in
 * user's choice, else the guest's choice in the session, else English.
 * The browser's language is not guessed: a shared shop computer would
 * switch language between staff.
 */
final class SetLocale
{
    public const SESSION_KEY = 'locale';

    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        $locale = $user instanceof User ? $user->locale : null;

        if ($locale === null && $request->hasSession()) {
            $chosen = $request->session()->get(self::SESSION_KEY);
            $locale = is_string($chosen) ? $chosen : null;
        }

        app()->setLocale(Locales::isSupported($locale) ? (string) $locale : Locales::DEFAULT);

        return $next($request);
    }
}
