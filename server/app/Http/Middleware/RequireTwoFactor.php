<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Authorization\TwoFactorRule;
use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Two-factor sign-in is each user's choice (ADR 0027), except where
 * TwoFactorRule says otherwise: Super Admins, and the Admins and
 * Accountants of a business that requires it. They can't use the back
 * office until it is set up and confirmed, and can't turn it off. Until it
 * is set up, only the routes needed to set it up, verify email and sign
 * out are reachable.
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

    public function __construct(private readonly TwoFactorRule $rule) {}

    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        $requiredBy = $user instanceof User ? $this->rule->requiredBy($user) : null;

        if (! $user instanceof User || $requiredBy === null) {
            return $next($request);
        }

        // Fortify's own route; refused here, so no form or API can do it.
        if ($request->routeIs('two-factor.disable')) {
            if ($request->expectsJson() && ! $request->header('X-Inertia')) {
                abort(403, 'Two-factor sign-in must stay on for this account.');
            }

            return back()->withErrors(['two_factor' => self::keepReason($requiredBy)]);
        }

        if ($user->hasConfirmedTwoFactor() || $request->routeIs(...self::ALLOWED)) {
            return $next($request);
        }

        if ($request->expectsJson() && ! $request->header('X-Inertia')) {
            abort(403, 'Two-factor sign-in must be set up first.');
        }

        return redirect()->route('security.edit')
            ->with('status', $requiredBy === TwoFactorRule::BY_BUSINESS
                ? __('Your business requires two-factor sign-in for Admins and Accountants. Set it up to continue.')
                : __('Set up two-factor sign-in to continue.'));
    }

    /** Why two-factor sign-in can't be turned off, for the user to read. */
    public static function keepReason(string $requiredBy): string
    {
        return $requiredBy === TwoFactorRule::BY_BUSINESS
            ? (string) __('Your business requires two-factor sign-in for Admins and Accountants, so it stays on.')
            : (string) __('Super Admins keep two-factor sign-in on. It protects every business on the platform.');
    }
}
