<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * There is no "remember me" (ADR 0017): a long-lived remember cookie would
 * outlast both the idle and the absolute session limits. Runs on Fortify's
 * routes and drops the flag before Fortify reads it at sign-in.
 */
final class IgnoreRememberMe
{
    public function handle(Request $request, Closure $next): Response
    {
        if ($request->routeIs('login.store')) {
            // replace() edits the request's own input source: form data or,
            // for Inertia's JSON posts, the JSON body.
            $request->replace($request->except('remember'));
            $request->query->remove('remember');
        }

        return $next($request);
    }
}
