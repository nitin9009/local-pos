<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Tenancy\TenantContext;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Ends the tenant context after every request (ADR 0002, ADR 0014).
 *
 * Under the standard PHP lifecycle the process ends anyway. Under Octane the
 * worker lives on, and without this the next request would start as the
 * previous request's tenant.
 */
final class EndTenancy
{
    public function __construct(private readonly TenantContext $tenants) {}

    public function handle(Request $request, Closure $next): Response
    {
        return $next($request);
    }

    public function terminate(Request $request, Response $response): void
    {
        if ($this->tenants->isInitialized()) {
            $this->tenants->end();
        }
    }
}
