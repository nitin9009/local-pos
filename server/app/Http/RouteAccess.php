<?php

declare(strict_types=1);

namespace App\Http;

/**
 * Routes that are deliberately reachable without a permission check
 * (brief §3: authorise every route; ADR 0018). Every other route must carry
 * `can:` middleware with a permission from config/permissions.php or a
 * policy ability, or, on the device API, `device:<ability>` (ADR 0022). RouteAuthorizationTest fails on any route that is
 * neither, naming it.
 *
 * Keep these lists short. Adding to them is a security decision: say why
 * in the pull request.
 */
final class RouteAccess
{
    /**
     * Reachable signed out: sign-in, password reset, the two-factor
     * challenge, the welcome page, the health check, and choosing the
     * interface language (it changes only the visitor's own session).
     */
    public const PUBLIC = [
        'home',
        'locale.update',
        'health',
        'login',
        'login.store',
        'password.request',
        'password.email',
        'password.reset',
        'password.update',
        'two-factor.login',
        'two-factor.login.store',
        // Answers 404 to everyone: recovery codes are never fetched (ADR 0017).
        'two-factor.recovery-codes.removed',
        // Any address no other route has: answers 404 to everyone, as a page
        // of the app (ErrorPage), with nothing but the visitor's own session.
        'not-found',
        // Invitation links (ADR 0020): `signed` and expiring; the token in
        // them must be the invitation's current one, and acceptance is
        // bound to the invited email address.
        'invitations.owner.show',
        'invitations.owner.accept',
        'invitations.member.show',
        'invitations.member.accept',
        // Device sign-up and token (ADR 0022): before a device holds a token.
        // Rate-limited per IP and device; a sign-up needs a one-time code,
        // and a token needs a signature from the device's registered key.
        'api.v1.devices.enrol',
        'api.v1.devices.challenge',
        'api.v1.devices.token',
    ];

    /**
     * Signed in, acting only on the user's own account: their profile,
     * password, two-factor sign-in, email verification and sign-out. Also
     * the tenant picker, which lists and switches only among the user's own
     * memberships (ADR 0019), and the dashboard, a landing page that shows
     * no tenant data; it gets a permission when tenant data appears on it.
     */
    public const SELF_SERVICE = [
        'dashboard',
        'tenant.select',
        'tenant.switch',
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
        'two-factor.regenerate-recovery-codes',
        // Hides the two-factor suggestion on the user's own account (ADR 0027).
        'two-factor-prompt.dismiss',
        // The member's own notices in the chosen business: listed and marked
        // read only for their own membership (ADR 0023 amendment).
        'notices.index',
        'notices.read',
        'notices.read-all',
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
        // POST /api/v1/sync/push (ADR 0039): a token goes through the device
        // guard with the sync ability; without one, only a batch signed by a
        // once-approved device's registered key, revoked within 90 days, is
        // accepted, and everything it brings is held for an Admin.
        'device.push',
    ];
}
