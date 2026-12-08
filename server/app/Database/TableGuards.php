<?php

declare(strict_types=1);

namespace App\Database;

use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Table-owner triggers that cPanel's grant synchronisation can't undo
 * (ADR 0021). cPanel re-grants ALL on every table to its group role, which
 * the runtime user inherits, until db:privileges:check revokes it again.
 * Grants come and go; these triggers belong to the table owner, and only
 * the owner can remove them.
 *
 *  - guard_truncate: every table in public. TRUNCATE is refused unless the
 *    caller owns the table. TRUNCATE ignores row-level security, so this
 *    also protects every tenant's rows.
 *  - guard_delete: tables whose rows are never deleted (users, memberships,
 *    roles, permissions, tenants, invitations, counters, devices, sign-up
 *    codes, PINs, pepper checks). DELETE is refused unless the caller owns
 *    the table.
 *
 * TenantSchema::create adds guard_truncate itself. Platform tables call
 * protect() in their migration. TableGuardsTest and db:privileges:check
 * name any table without its guards.
 */
final class TableGuards
{
    /** Tables whose rows are deactivated, archived or revoked, never deleted. */
    public const NEVER_DELETE = [
        'users',
        'tenants',
        'memberships',
        'roles',
        'permissions',
        'tenant_invitations',
        'member_invitations',
        'counters',
        'devices',
        'device_enrolments',
        'cashier_pins',
        'pin_peppers',
        'support_sessions',
        'support_elevations',
        'platform_settings',
        'document_series',
        'document_numbers',
        'gst_states',
        'uqc_codes',
        'units',
        'unit_conversions',
        'tax_rates',
        'tax_rate_versions',
        'hsn_codes',
        'turnover_declarations',
        'einvoice_coverage',
        'einvoice_coverage_withdrawals',
    ];

    /**
     * Creates the two guard functions. Run once, by the migration that
     * introduced them; later migrations only call protect().
     */
    public static function createFunctions(): void
    {
        // Invoker's rights on purpose: current_user is whoever runs the statement.
        foreach (['guard_truncate' => 'TRUNCATE', 'guard_delete' => 'DELETE'] as $function => $operation) {
            DB::statement(<<<SQL
                CREATE FUNCTION public.{$function}() RETURNS trigger
                    LANGUAGE plpgsql
                    SET search_path = pg_catalog
                AS \$\$
                BEGIN
                    IF current_user <> (
                        SELECT pg_catalog.pg_get_userbyid(c.relowner)
                        FROM pg_catalog.pg_class c
                        WHERE c.oid = TG_RELID
                    ) THEN
                        RAISE EXCEPTION '{$operation} on %.% is not allowed for %', TG_TABLE_SCHEMA, TG_TABLE_NAME, current_user
                            USING ERRCODE = 'insufficient_privilege';
                    END IF;
                    RETURN NULL;
                END
                \$\$
                SQL);
            DB::statement("REVOKE ALL ON FUNCTION public.{$function}() FROM PUBLIC");
        }
    }

    /**
     * Whether the guard functions exist yet (they arrive in 2026_12_02).
     */
    public static function available(): bool
    {
        $row = DB::selectOne("SELECT pg_catalog.to_regprocedure('public.guard_truncate()') IS NOT NULL AS present");

        return is_object($row) && ((array) $row)['present'] === true;
    }

    /**
     * Adds guard_truncate, and guard_delete for a never-delete table.
     */
    public static function protect(string $table): void
    {
        if (preg_match('/^[a-z_][a-z0-9_]{0,62}$/', $table) !== 1) {
            throw new InvalidArgumentException("Invalid table name [{$table}].");
        }

        // Statement level: one check per statement, whatever the row count.
        DB::statement("CREATE TRIGGER guard_truncate BEFORE TRUNCATE ON public.{$table} FOR EACH STATEMENT EXECUTE PROCEDURE public.guard_truncate()");

        if (in_array($table, self::NEVER_DELETE, true)) {
            DB::statement("CREATE TRIGGER guard_delete BEFORE DELETE ON public.{$table} FOR EACH STATEMENT EXECUTE PROCEDURE public.guard_delete()");
        }
    }
}
