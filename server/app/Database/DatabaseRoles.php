<?php

declare(strict_types=1);

namespace App\Database;

use Illuminate\Support\Facades\DB;

/**
 * Names of the two database users (ADR 0006), for migrations that grant or
 * revoke rights.
 */
final class DatabaseRoles
{
    /**
     * The runtime user (DB_USERNAME) as a quoted identifier, or null when the
     * migration is running as that same user (a single-user database, where
     * there is nothing to grant or revoke).
     */
    public static function runtime(): ?string
    {
        if (DB::connection()->getDriverName() !== 'pgsql') {
            return null;
        }

        $runtime = config()->string('database.connections.pgsql.username');
        $current = (string) DB::connection()->getConfig('username');

        if ($runtime === '' || $runtime === $current) {
            return null;
        }

        return '"'.str_replace('"', '""', $runtime).'"';
    }
}
