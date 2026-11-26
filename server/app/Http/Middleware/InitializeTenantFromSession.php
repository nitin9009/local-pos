<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Authorization\TenantAccess;
use App\Models\Tenant;
use App\Models\User;
use App\Tenancy\TenantContext;
use App\Tenancy\UserTenants;
use Closure;
use Illuminate\Http\Request;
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
 * EndTenancy ends the tenant after every response.
 */
final class InitializeTenantFromSession
{
    public const SESSION_KEY = 'tenant.id';

    /** Set once the single-tenant shortcut has been tried for this session. */
    private const CHECKED_KEY = 'tenant.checked';

    public function __construct(
        private readonly TenantContext $tenants,
        private readonly TenantAccess $access,
        private readonly UserTenants $userTenants,
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        // Every request decides afresh (scoped already, but be explicit).
        $this->access->forget();

        $user = $request->user();

        if (! $user instanceof User || ! $request->hasSession() || ! $user->isActive()) {
            return $next($request);
        }

        $session = $request->session();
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
     */
    public static function forget(Request $request): void
    {
        $request->session()->forget([self::SESSION_KEY, self::CHECKED_KEY]);
    }
}
