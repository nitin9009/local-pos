<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Two-factor sign-in is each user's choice, except for Super Admins
 * (ADR 0027). A Super Admin can't use the back office until it is set up
 * and confirmed, and can't turn it off. Until it is set up, only the routes
 * needed to set it up, verify email and sign out are reachable.
 */
final class RequireTwoFactor
{
    /** Route names that stay reachable while two-factor sign-in is being set up. */
    private const ALLOWED = [
        'logout',
        'security.edit',
        'two-factor.*',
        'password.confirm',
        'password.confirm.store',
        'password.confirmation',
        'verification.*',
        'health',
    ];

    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if (! $user instanceof User || ! $user->mustUseTwoFactor()) {
            return $next($request);
        }

        // Fortify's own route; refused here, so no form or API can do it.
        if ($request->routeIs('two-factor.disable')) {
            if ($request->expectsJson() && ! $request->header('X-Inertia')) {
                abort(403, 'Super Admins keep two-factor sign-in on.');
            }

            return back()->withErrors(['two_factor' => __('Super Admins keep two-factor sign-in on. It protects every business on the platform.')]);
        }

        if ($user->hasConfirmedTwoFactor() || $request->routeIs(...self::ALLOWED)) {
            return $next($request);
        }

        if ($request->expectsJson() && ! $request->header('X-Inertia')) {
            abort(403, 'Two-factor sign-in must be set up first.');
        }

        return redirect()->route('security.edit')
            ->with('status', __('Set up two-factor sign-in to continue.'));
    }
}
