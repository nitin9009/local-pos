<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * Signs a user out a fixed time after they signed in, however active they
 * have been (ADR 0017, ASVS 3.3.2). The idle timeout is the session
 * lifetime itself (SESSION_LIFETIME).
 *
 * The sign-in time is set by the Login listener; a session without one
 * (signed in before this was deployed) starts counting now.
 */
final class EnforceAbsoluteSessionLifetime
{
    public const SESSION_KEY = 'auth.signed_in_at';

    public function handle(Request $request, Closure $next): Response
    {
        if (! Auth::guard('web')->check() || ! $request->hasSession()) {
            return $next($request);
        }

        $session = $request->session();
        $signedInAt = $session->get(self::SESSION_KEY);

        if (! is_int($signedInAt)) {
            $session->put(self::SESSION_KEY, now()->getTimestamp());

            return $next($request);
        }

        $limitSeconds = config()->integer('session.absolute_lifetime') * 60;

        if (now()->getTimestamp() - $signedInAt <= $limitSeconds) {
            return $next($request);
        }

        Auth::guard('web')->logout();
        $session->invalidate();
        $session->regenerateToken();

        return redirect()->guest(route('login'))
            ->with('status', __('Your session has ended. Please sign in again.'));
    }
}
