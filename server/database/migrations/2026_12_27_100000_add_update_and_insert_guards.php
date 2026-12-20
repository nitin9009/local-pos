<?php

declare(strict_types=1);

use App\Database\TableGuards;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * guard_update and guard_insert (ADR 0021 amendment of 19 Dec 2026).
 * cPanel's grant synchronisation re-grants ALL, UPDATE and INSERT
 * included, to the group role the runtime user inherits, twice a day. A
 * table that the runtime user may only add to, or not write at all, was
 * kept that way by its missing grants alone. These statement-level
 * triggers refuse the write unless the caller owns the table, like
 * guard_truncate and guard_delete:
 *
 *  - guard_update on TableGuards::NEVER_UPDATE and OWNER_WRITES;
 *  - guard_insert on OWNER_WRITES;
 *  - guard_delete now on OWNER_WRITES too (migrations and
 *    user_tenant_directory were the two without it).
 *
 * The owner writes those tables by migration, hsn:import, or SECURITY
 * DEFINER functions it owns, so nothing the application does changes.
 * Runs as the owner. Guards only refuse; they are never removed.
 */
return new class extends Migration
{
    public function up(): void
    {
        TableGuards::createWriteFunctions();
        TableGuards::installMissing(DB::connection());
    }

    public function down(): void
    {
        // Guards are never removed.
    }
};
