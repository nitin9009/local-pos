<?php

declare(strict_types=1);

namespace App\Listeners;

use Illuminate\Database\Events\ConnectionEstablished;

/**
 * Applies session settings to every new PostgreSQL connection in one round trip.
 *
 * The hosted server has no statement or idle-transaction timeout (H4), so a
 * stuck query or an abandoned transaction would hold a connection on a shared
 * server with only 100 connections. Times are stored in UTC.
 */
final class ConfigurePostgresSession
{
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
        // takes bound parameters, so all three settings go in one statement.
        $connection->select(
            "SELECT set_config('statement_timeout', ?, false),
                    set_config('idle_in_transaction_session_timeout', ?, false),
                    set_config('TimeZone', 'UTC', false)",
            [(string) $statementTimeout, (string) $idleTimeout],
        );
    }
}
