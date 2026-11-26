<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Tenancy\TenantContext;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Route middleware `tenant`: the page needs a chosen tenant. Without one,
 * the user goes to the tenant picker (ADR 0019).
 */
final class EnsureTenantSelected
{
    public function __construct(private readonly TenantContext $tenants) {}

    public function handle(Request $request, Closure $next): Response
    {
        if ($this->tenants->isInitialized()) {
            return $next($request);
        }

        if ($request->expectsJson() && ! $request->header('X-Inertia')) {
            abort(409, 'Choose a business first.');
        }

        return redirect()->route('tenant.select');
    }
}
