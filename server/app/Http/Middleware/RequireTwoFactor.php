<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * A user who must use two-factor sign-in can't use the back office until it
 * is set up and confirmed (brief §6, ADR 0017). Until then, only the routes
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

        if (! $user instanceof User || ! $user->mustUseTwoFactor() || $user->hasConfirmedTwoFactor()) {
            return $next($request);
        }

        if ($request->routeIs(...self::ALLOWED)) {
            return $next($request);
        }

        if ($request->expectsJson() && ! $request->header('X-Inertia')) {
            abort(403, 'Two-factor sign-in must be set up first.');
        }

        return redirect()->route('security.edit')
            ->with('status', __('Set up two-factor sign-in to continue.'));
    }
}
