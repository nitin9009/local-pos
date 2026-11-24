<?php

declare(strict_types=1);

namespace App\Listeners;

use App\Tenancy\TenantContext;
use Illuminate\Database\Events\ConnectionEstablished;

/**
 * Applies session settings to every new PostgreSQL connection in one round trip.
 *
 * - Timeouts: the hosted server has no statement or idle-transaction timeout
 *   (H4), so a stuck query or an abandoned transaction would hold a connection
 *   on a shared server with only 100 connections.
 * - Time zone: times are stored in UTC.
 * - Tenant: app.tenant_id is set from the current tenant context, or cleared
 *   when there is none (ADR 0014). A connection opened, or reopened after a
 *   lost connection, inside a tenant context therefore never runs a query
 *   without its tenant, and one opened outside a context sees no tenant rows.
 */
final class ConfigurePostgresSession
{
    public function __construct(private readonly TenantContext $tenants) {}

    public function handle(ConnectionEstablished $event): void
    {
        $connection = $event->connection;

        if ($connection->getDriverName() !== 'pgsql') {
            return;
        }

        /** @var array{statement_timeout?: int, idle_in_transaction_session_timeout?: int} $session */
        $session = $connection->getConfig('session') ?? [];

        $statementTimeout = max(0, (int) ($session['statement_timeout'] ?? 0));
        $idleTimeout = max(0, (int) ($session['idle_in_transaction_session_timeout'] ?? 0));

        // set_config(..., false) lasts for the whole session, like SET, but
        // takes bound parameters, so all four settings go in one statement.
        $connection->select(
            "SELECT pg_catalog.set_config('statement_timeout', ?, false),
                    pg_catalog.set_config('idle_in_transaction_session_timeout', ?, false),
                    pg_catalog.set_config('TimeZone', 'UTC', false),
                    pg_catalog.set_config('app.tenant_id', ?, false)",
            [(string) $statementTimeout, (string) $idleTimeout, $this->tenants->id() ?? ''],
        );
    }
}
