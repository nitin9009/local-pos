<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Counter\WebCounters;
use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The first page after sign-in (ADR 0035 §9). Sign-in goes back to the
 * page the user last asked for, which may be one they can't open now:
 *
 *  - someone who holds only the counter's rights always lands on
 *    /counter, whatever page was remembered;
 *  - anyone else whose remembered page answers 403 goes to the dashboard
 *    instead of the refusal.
 *
 * Sign-in marks the session (AuthenticationAuditor::onLogin); the first
 * GET after it reads and clears the mark. After InitializeTenantFromSession,
 * so the business chosen at sign-in decides the rights.
 */
final class LandAfterSignIn
{
    public const SESSION_KEY = 'auth.landing';

    public function __construct(private readonly WebCounters $webCounters) {}

    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if (! $user instanceof User || ! $request->isMethod('GET') || ! $request->hasSession()
            || $request->session()->pull(self::SESSION_KEY) !== true) {
            return $next($request);
        }

        if (! $request->routeIs('counter.*') && $this->webCounters->onlyBills($user)) {
            return redirect()->route('counter.show');
        }

        $response = $next($request);

        if ($response->getStatusCode() === Response::HTTP_FORBIDDEN && ! $request->routeIs('dashboard')) {
            return redirect()->route('dashboard');
        }

        return $response;
    }
}
