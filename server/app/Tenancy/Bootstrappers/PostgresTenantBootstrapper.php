<?php

declare(strict_types=1);

namespace App\Tenancy\Bootstrappers;

use App\Tenancy\TenantSession;
use Illuminate\Database\DatabaseManager;
use Stancl\Tenancy\Contracts\TenancyBootstrapper;
use Stancl\Tenancy\Contracts\Tenant;

/**
 * Points every open PostgreSQL connection at the tenant when tenancy starts,
 * and clears it when tenancy ends (ADR 0014).
 *
 * Connections opened later get the tenant from ConfigurePostgresSession when
 * they connect, so a reconnect never loses the tenant.
 */
final class PostgresTenantBootstrapper implements TenancyBootstrapper
{
    public function __construct(private readonly DatabaseManager $db) {}

    public function bootstrap(Tenant $tenant): void
    {
        $this->applyToOpenConnections((string) $tenant->getTenantKey());
    }

    public function revert(): void
    {
        $this->applyToOpenConnections(null);
    }

    private function applyToOpenConnections(?string $tenantId): void
    {
        foreach ($this->db->getConnections() as $connection) {
            if ($connection->getDriverName() === 'pgsql') {
                TenantSession::apply($connection, $tenantId);
            }
        }
    }
}
