<?php

declare(strict_types=1);

namespace App\Tenancy;

use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * The database side of the tenant context (ADR 0014).
 *
 * The current tenant lives in the PostgreSQL session setting app.tenant_id.
 * Every row-level security policy compares tenant_id with CURRENT_TENANT_SQL.
 * An empty or missing setting gives NULL, and NULL matches no row, so code
 * that runs without a tenant sees nothing and can write nothing (fail closed).
 */
final class TenantSession
{
    public const SETTING = 'app.tenant_id';

    /**
     * SQL expression for the current tenant's ID, or NULL when none is set.
     *
     * - Fully qualified, so it can't be redirected through the search path.
     * - Wrapped in a scalar sub-select, so PostgreSQL evaluates it once per
     *   query (an InitPlan) and can use it as an index condition. Without the
     *   wrapper, the stable expression is re-evaluated for every row scanned,
     *   which the V5 benchmark measured at about 5x slower (ADR 0014).
     */
    public const CURRENT_TENANT_SQL = "(SELECT (NULLIF(pg_catalog.current_setting('app.tenant_id', true), ''))::uuid)";

    /**
     * Sets (or, with null, clears) the tenant for the whole database session.
     *
     * The setting is session-level, but it follows transaction semantics: set
     * inside a transaction that rolls back, it reverts, and queries then see
     * no rows. That fails closed.
     */
    public static function apply(ConnectionInterface $connection, ?string $tenantId): void
    {
        if ($tenantId !== null && ! Str::isUuid($tenantId)) {
            throw new InvalidArgumentException('A tenant ID must be a UUID.');
        }

        $connection->select(
            "SELECT pg_catalog.set_config('app.tenant_id', ?, false)",
            [$tenantId ?? ''],
        );
    }

    /**
     * The tenant ID the database session is currently using, or null.
     */
    public static function current(ConnectionInterface $connection): ?string
    {
        $row = $connection->selectOne("SELECT pg_catalog.current_setting('app.tenant_id', true) AS tenant_id");
        $value = is_object($row) && isset($row->tenant_id) ? (string) $row->tenant_id : '';

        return $value === '' ? null : $value;
    }
}
