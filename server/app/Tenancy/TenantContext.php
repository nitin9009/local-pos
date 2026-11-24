<?php

declare(strict_types=1);

namespace App\Tenancy;

use App\Models\Tenant;
use Closure;
use Stancl\Tenancy\Tenancy;

/**
 * The one way application code starts, ends or switches the tenant (ADR 0014).
 *
 * Use run() for work on behalf of a tenant. Unlike stancl's Tenant::run(),
 * it restores the previous context even when the callback throws, so an
 * exception can never leave a request, job or worker running as the wrong
 * tenant.
 */
final class TenantContext
{
    public function __construct(private readonly Tenancy $tenancy) {}

    public function initialize(Tenant $tenant): void
    {
        $this->tenancy->initialize($tenant);
    }

    public function end(): void
    {
        $this->tenancy->end();
    }

    public function isInitialized(): bool
    {
        return $this->tenancy->initialized;
    }

    public function id(): ?string
    {
        $tenant = $this->current();

        return $tenant === null ? null : (string) $tenant->getTenantKey();
    }

    public function current(): ?Tenant
    {
        $tenant = $this->tenancy->initialized ? $this->tenancy->tenant : null;

        return $tenant instanceof Tenant ? $tenant : null;
    }

    /**
     * Runs $callback as $tenant, then restores whatever context came before.
     *
     * @template T
     *
     * @param  Closure(Tenant): T  $callback
     * @return T
     */
    public function run(Tenant $tenant, Closure $callback): mixed
    {
        $previous = $this->current();

        $this->tenancy->initialize($tenant);

        try {
            return $callback($tenant);
        } finally {
            if ($previous !== null) {
                $this->tenancy->initialize($previous);
            } else {
                $this->tenancy->end();
            }
        }
    }
}
