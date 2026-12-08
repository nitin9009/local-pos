<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Authorization\TenantAccess;
use App\Models\Tenant;
use App\Models\User;
use App\SupportAccess\SupportAccess;
use App\SupportAccess\SupportContext;
use App\Tenancy\TenantContext;
use App\Tenancy\UserTenants;
use Closure;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\Response;

/**
 * Starts the tenant the signed-in user chose for this session (ADR 0019).
 *
 * The choice is only a hint: on every request the tenant must still be
 * active and the user must still hold an active membership in it, checked
 * with the tenant context set (row-level security applies). Otherwise the
 * choice is dropped and the request runs with no tenant, which sees no
 * tenant rows. A user with exactly one tenant gets it chosen at sign-in.
 *
 * A Super Admin in support mode (ADR 0024) takes a second path: the
 * support session named in the session must be approved, not ended,
 * inside its window, theirs, and its business active, checked on every
 * request. Otherwise support mode ends, the business is cleared, and the
 * Super Admin goes to that business's support page with the reason. An
 * Inertia request gets a 409 with X-Inertia-Location, so the browser loads
 * the page in full rather than patching the old one.
 *
 * EndTenancy ends the tenant after every response.
 */
final class InitializeTenantFromSession
{
    public const SESSION_KEY = 'tenant.id';

    /** The support session a Super Admin entered (ADR 0024). */
    public const SUPPORT_KEY = 'support.session_id';

    /** Flashed for the platform support page: why support mode ended. */
    public const ENDED_KEY = 'support.ended';

    /** Set once the single-tenant shortcut has been tried for this session. */
    private const CHECKED_KEY = 'tenant.checked';

    public function __construct(
        private readonly TenantContext $tenants,
        private readonly TenantAccess $access,
        private readonly UserTenants $userTenants,
        private readonly SupportAccess $support,
        private readonly SupportContext $supportContext,
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        // Every request decides afresh (scoped already, but be explicit: a
        // long-lived worker, or a test, must never carry support mode over).
        $this->access->forget();
        $this->supportContext->clear();

        $user = $request->user();

        if (! $user instanceof User || ! $request->hasSession() || ! $user->isActive()) {
            return $next($request);
        }

        $session = $request->session();

        if (is_string($session->get(self::SUPPORT_KEY))) {
            return $this->support($request, $user, $next);
        }

        $tenantId = $session->get(self::SESSION_KEY);

        if (! is_string($tenantId) && $session->get(self::CHECKED_KEY) !== true) {
            $session->put(self::CHECKED_KEY, true);
            $choices = $this->userTenants->forSignedInUser($user);

            if (count($choices) === 1) {
                $tenantId = $choices[0]['id'];
                $session->put(self::SESSION_KEY, $tenantId);
            }
        }

        if (! is_string($tenantId)) {
            return $next($request);
        }

        $tenant = Tenant::query()->find($tenantId);

        if (! $tenant instanceof Tenant || $tenant->status !== Tenant::STATUS_ACTIVE) {
            $session->forget(self::SESSION_KEY);

            return $next($request);
        }

        $this->tenants->initialize($tenant);

        if ($this->access->membership($user) === null) {
            $this->tenants->end();
            $session->forget(self::SESSION_KEY);
        }

        return $next($request);
    }

    /**
     * Forget the session's choice so the single-tenant shortcut runs again.
     * Also leaves support mode.
     */
    public static function forget(Request $request): void
    {
        $request->session()->forget([self::SESSION_KEY, self::CHECKED_KEY, self::SUPPORT_KEY]);
    }

    /**
     * Support mode: start the business and the support context, or end
     * support mode and send the Super Admin to the business's support page
     * with the reason.
     */
    private function support(Request $request, User $user, Closure $next): Response
    {
        $session = $request->session();
        $tenantId = $session->get(self::SESSION_KEY);
        $supportId = (string) $session->get(self::SUPPORT_KEY);
        $tenant = is_string($tenantId) ? Tenant::query()->find($tenantId) : null;
        $current = null;

        if ($tenant instanceof Tenant && $tenant->status === Tenant::STATUS_ACTIVE) {
            $this->tenants->initialize($tenant);
            $current = $this->support->current($user, $supportId);
        }

        if ($current !== null) {
            $this->supportContext->start(...$current);

            return $next($request);
        }

        // Why, read inside the business (support_sessions is a tenant table).
        $reason = $tenant instanceof Tenant
            ? $this->tenants->run($tenant, fn (): string => $this->support->whyClosed($user, $supportId, $tenant))
            : $this->support->whyClosed($user, $supportId, null);

        if ($this->tenants->isInitialized()) {
            $this->tenants->end();
        }

        self::forget($request);

        // Signing out still signs out.
        if ($request->route()?->getName() === 'logout') {
            return $next($request);
        }

        $session->flash(self::ENDED_KEY, $reason);

        $to = $tenant instanceof Tenant && $user->is_super_admin
            ? route('platform.support.show', $tenant->id)
            : route('dashboard');

        // A full page load for Inertia (409 + X-Inertia-Location): the old
        // page, its banner and its deferred props must not survive.
        return $request->header('X-Inertia') !== null
            ? Inertia::location($to)
            : redirect()->to($to, $request->isMethod('GET') ? 302 : 303);
    }
}
