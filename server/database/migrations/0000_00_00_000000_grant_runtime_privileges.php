<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Gives the runtime user (DB_USERNAME) data access to every table and sequence
 * that the owner (DB_OWNER_USERNAME) creates from now on (ADR 0006).
 *
 * Runs first, while only the `migrations` table exists, so the runtime user
 * never gets rights on `migrations`. Tables that need narrower rights, such
 * as `audit_log` (INSERT and SELECT only), revoke the extra rights in their
 * own migration.
 */
return new class extends Migration
{
    public function up(): void
    {
        $role = $this->runtimeRole();

        if ($role === null) {
            return;
        }

        DB::statement("ALTER DEFAULT PRIVILEGES IN SCHEMA public GRANT SELECT, INSERT, UPDATE, DELETE ON TABLES TO {$role}");
        DB::statement("ALTER DEFAULT PRIVILEGES IN SCHEMA public GRANT USAGE, SELECT ON SEQUENCES TO {$role}");
    }

    public function down(): void
    {
        $role = $this->runtimeRole();

        if ($role === null) {
            return;
        }

        DB::statement("ALTER DEFAULT PRIVILEGES IN SCHEMA public REVOKE SELECT, INSERT, UPDATE, DELETE ON TABLES FROM {$role}");
        DB::statement("ALTER DEFAULT PRIVILEGES IN SCHEMA public REVOKE USAGE, SELECT ON SEQUENCES FROM {$role}");
    }

    /**
     * The quoted runtime role, or null when migrations run as that same user
     * (a single-user database, where there is nothing to grant).
     */
    private function runtimeRole(): ?string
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
};
