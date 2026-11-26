<?php

declare(strict_types=1);

namespace App\Http;

/**
 * Routes that are deliberately reachable without a permission check
 * (brief §3: authorise every route; ADR 0018). Every other route must carry
 * `can:` middleware with a permission from config/permissions.php or a
 * policy ability. RouteAuthorizationTest fails on any route that is
 * neither, naming it.
 *
 * Keep these lists short. Adding to them is a security decision: say why
 * in the pull request.
 */
final class RouteAccess
{
    /**
     * Reachable signed out: sign-in, password reset, the two-factor
     * challenge, the welcome page and the health check.
     */
    public const PUBLIC = [
        'home',
        'health',
        'login',
        'login.store',
        'password.request',
        'password.email',
        'password.reset',
        'password.update',
        'two-factor.login',
        'two-factor.login.store',
    ];

    /**
     * Signed in, acting only on the user's own account: their profile,
     * password, two-factor sign-in, email verification and sign-out. The
     * dashboard is a landing page with no tenant data yet; it gets a
     * permission when PR-08 puts tenant data on it.
     */
    public const SELF_SERVICE = [
        'dashboard',
        'logout',
        'profile.edit',
        'profile.update',
        'user-password.update',
        'appearance.edit',
        'security.edit',
        'verification.notice',
        'verification.verify',
        'verification.send',
        'password.confirm',
        'password.confirm.store',
        'password.confirmation',
        'two-factor.enable',
        'two-factor.confirm',
        'two-factor.disable',
        'two-factor.qr-code',
        'two-factor.secret-key',
        'two-factor.recovery-codes',
        'two-factor.regenerate-recovery-codes',
    ];

    /**
     * Unnamed routes allowed by URI: plain redirects with no action.
     */
    public const REDIRECTS = [
        'settings',
    ];

    /**
     * Middleware that authorises a route on its own: Inertia's dev tools
     * answer 403 outside the local environment unless a gate allows it.
     */
    public const AUTHORIZING_MIDDLEWARE = [
        'Inertia\\DevTools\\Http\\Authorize',
    ];
}
