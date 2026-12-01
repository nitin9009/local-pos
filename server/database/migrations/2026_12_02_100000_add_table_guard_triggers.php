<?php

declare(strict_types=1);

use App\Database\TableGuards;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Table-owner guards against TRUNCATE everywhere, and DELETE where rows are
 * never deleted (ADR 0021). cPanel re-grants ALL to its group role on a
 * schedule (01:00, 07:00, 19:00 UTC); these triggers hold during the
 * minutes before db:privileges:check revokes it again.
 *
 * Expand-only: the previous release never truncates a table, and never
 * deletes from the guarded tables (the runtime user had no DELETE there).
 */
return new class extends Migration
{
    public function up(): void
    {
        TableGuards::createFunctions();

        $tables = DB::select(<<<'SQL'
            SELECT c.relname
            FROM pg_catalog.pg_class c
            JOIN pg_catalog.pg_namespace n ON n.oid = c.relnamespace
            WHERE n.nspname = 'public' AND c.relkind IN ('r', 'p')
            ORDER BY c.relname
            SQL);

        foreach ($tables as $row) {
            TableGuards::protect((string) $row->relname);
        }
    }

    public function down(): void
    {
        throw new LogicException('The table guards are not removed; a rollback switches code, not schema.');
    }
};
