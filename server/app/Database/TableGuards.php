<?php

declare(strict_types=1);

namespace App\Database;

use Illuminate\Database\ConnectionInterface;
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
 *    codes, PINs, pepper checks), and the tables only the owner writes.
 *    DELETE is refused unless the caller owns the table.
 *  - guard_update: tables the runtime user adds to but never changes, and
 *    the tables only the owner writes. cPanel's re-grant includes UPDATE,
 *    so a missing grant alone never keeps a row as it was (ADR 0021
 *    amendment of 19 Dec 2026). The books, document numbers and the audit
 *    logs have their own BEFORE UPDATE triggers, which refuse the owner too.
 *  - guard_insert: the tables only the owner writes.
 *
 * Every guard is statement-level: it refuses even a statement that would
 * touch no row.
 *
 * TenantSchema::create adds guard_truncate itself. Platform tables call
 * protect() in their migration. TableGuardsTest and db:privileges:check
 * name any table without its guards, and db:privileges:check --repair
 * installs missing ones as the owner (installMissing()).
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
        'item_categories',
        'brands',
        'items',
        'item_variants',
        'item_packs',
        'item_barcodes',
        'customer_groups',
        'parties',
        'price_lists',
        'price_list_prices',
        'companies',
        'branches',
        'financial_years',
        'account_groups',
        'accounts',
        'vouchers',
        'voucher_lines',
        'stock_moves',
        'stock_adjustments',
        'sales_invoices',
        'sales_invoice_lines',
        'sales_invoice_payments',
        'voucher_flags',
        'counter_handovers',
        'document_number_gaps',
        'document_number_conflicts',
        'sync_batches',
        'sync_entries',
        'sync_held_entries',
        'sync_held_decisions',
        'device_bills',
        'counter_customer_links',
        'sales_credit_notes',
        'sales_credit_note_lines',
        'sales_credit_note_refunds',
        'counter_shifts',
        'shift_handovers',
        'shift_cash_moves',
        'shift_counts',
        'shift_closes',
        'shift_approvals',
        'cleared_bills',
        'device_bill_holds',
        'device_bill_hold_decisions',
        'device_bill_figures',
        'device_shift_settlements',
        'shift_cash_move_holds',
        'shift_cash_move_decisions',
        // A company's directors (ADR 0044 D2): archived, never deleted.
        'company_directors',
        // Stock written down to net realisable value, and back (ADR 0032, #121).
        'stock_write_downs',
        'stock_write_down_lines',
        // The offline key escrow's blobs (ADR 0047 §7).
        'device_key_escrows',
    ];

    /**
     * Tables only the owner role writes: by migration, by an owner-run
     * command (hsn:import), or through a SECURITY DEFINER function or
     * trigger it owns (tenants, the tenant directory). The runtime user has
     * no INSERT, UPDATE or DELETE on them.
     */
    public const OWNER_WRITES = [
        'migrations',
        'tenants',
        'user_tenant_directory',
        'gst_states',
        'uqc_codes',
        'hsn_codes',
    ];

    /**
     * Tables the runtime user adds rows to but never changes, beyond those
     * with their own BEFORE UPDATE trigger (vouchers, voucher_lines,
     * stock_moves, stock_adjustments, sales invoices and their lines,
     * document_numbers, the audit logs).
     */
    public const NEVER_UPDATE = [
        'device_enrolments',
        'pin_peppers',
        'turnover_declarations',
        'einvoice_coverage',
        'einvoice_coverage_withdrawals',
        'counter_handovers',
        'document_number_gaps',
        'document_number_conflicts',
        'sync_batches',
        'sync_entries',
        'sync_held_entries',
        'sync_held_decisions',
        'device_bills',
        'counter_customer_links',
        'counter_shifts',
        'shift_handovers',
        'shift_cash_moves',
        'shift_counts',
        'shift_closes',
        'shift_approvals',
        'cleared_bills',
        'device_bill_holds',
        'device_bill_hold_decisions',
        'device_bill_figures',
        'device_shift_settlements',
        'shift_cash_move_holds',
        'shift_cash_move_decisions',
        'stock_write_downs',
        'stock_write_down_lines',
        'device_key_escrows',
    ];

    /** Tables with guard_delete (a table may be in both lists). */
    public const DELETE_GUARDED = [...self::NEVER_DELETE, ...self::OWNER_WRITES];

    /** Tables with guard_update. */
    public const UPDATE_GUARDED = [...self::NEVER_UPDATE, ...self::OWNER_WRITES];

    /** Tables with guard_insert. */
    public const INSERT_GUARDED = self::OWNER_WRITES;

    /**
     * The guards that refuse row changes: trigger and function name => the
     * operation it refuses and the tables it sits on. guard_truncate sits
     * on every table.
     */
    public const WRITE_GUARDS = [
        'guard_delete' => ['operation' => 'DELETE', 'tables' => self::DELETE_GUARDED],
        'guard_update' => ['operation' => 'UPDATE', 'tables' => self::UPDATE_GUARDED],
        'guard_insert' => ['operation' => 'INSERT', 'tables' => self::INSERT_GUARDED],
    ];

    /**
     * Creates the two guard functions. Run once, by the migration that
     * introduced them; later migrations only call protect().
     */
    public static function createFunctions(): void
    {
        self::createGuardFunctions(['guard_truncate' => 'TRUNCATE', 'guard_delete' => 'DELETE']);
    }

    /**
     * Creates guard_update and guard_insert (ADR 0021 amendment of 19 Dec
     * 2026). Run once, by the migration that introduced them.
     */
    public static function createWriteFunctions(): void
    {
        self::createGuardFunctions(['guard_update' => 'UPDATE', 'guard_insert' => 'INSERT']);
    }

    /**
     * @param  array<string, string>  $functions  function name => the operation it refuses
     */
    private static function createGuardFunctions(array $functions): void
    {
        // Invoker's rights on purpose: current_user is whoever runs the statement.
        foreach ($functions as $function => $operation) {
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
     * Adds the guards a new table needs: guard_truncate, and each write
     * guard whose list names it. A guard whose function doesn't exist yet
     * (an earlier migration, run from scratch) is left to the migration
     * that creates the function.
     */
    public static function protect(string $table): void
    {
        if (preg_match('/^[a-z_][a-z0-9_]{0,62}$/', $table) !== 1) {
            throw new InvalidArgumentException("Invalid table name [{$table}].");
        }

        $connection = DB::connection();
        foreach (self::guardsFor($table, self::presentFunctions($connection)) as $guard => $operation) {
            self::install($connection, $table, $guard, $operation);
        }
    }

    /**
     * Installs every missing guard: guard_truncate on each table in public,
     * and each write guard on the tables its list names. Run as the owner,
     * who owns every table. Guards only refuse, so adding one is always
     * safe; an older release adds only the guards it knows of. Idempotent.
     *
     * @return list<string> what was installed, as "guard_delete on roles"
     */
    public static function installMissing(ConnectionInterface $owner): array
    {
        $functions = self::presentFunctions($owner);

        if ($functions === []) {
            return [];
        }

        $have = [];
        foreach ($owner->select(<<<'SQL'
            SELECT c.relname AS "table", t.tgname AS "trigger"
            FROM pg_catalog.pg_trigger t
            JOIN pg_catalog.pg_class c ON c.oid = t.tgrelid
            JOIN pg_catalog.pg_namespace n ON n.oid = c.relnamespace
            WHERE n.nspname = 'public' AND NOT t.tgisinternal
              AND t.tgname IN ('guard_truncate', 'guard_delete', 'guard_update', 'guard_insert')
            SQL) as $row) {
            $row = (array) $row;
            $have[(string) $row['table']][(string) $row['trigger']] = true;
        }

        $tables = $owner->select(<<<'SQL'
            SELECT c.relname FROM pg_catalog.pg_class c
            JOIN pg_catalog.pg_namespace n ON n.oid = c.relnamespace
            WHERE n.nspname = 'public' AND c.relkind IN ('r', 'p')
            ORDER BY 1
            SQL);

        $installed = [];
        foreach ($tables as $row) {
            $table = (string) ((array) $row)['relname'];

            // Names come from the catalogue; anything unusual is left for the check to report.
            if (preg_match('/^[a-z_][a-z0-9_]{0,62}$/', $table) !== 1) {
                continue;
            }

            foreach (self::guardsFor($table, $functions) as $guard => $operation) {
                if (! isset($have[$table][$guard])) {
                    self::install($owner, $table, $guard, $operation);
                    $installed[] = "{$guard} on {$table}";
                }
            }
        }

        return $installed;
    }

    /**
     * The guards $table needs, among those whose function exists.
     *
     * @param  list<string>  $functions
     * @return array<string, string> guard => the operation it refuses
     */
    private static function guardsFor(string $table, array $functions): array
    {
        $guards = ['guard_truncate' => 'TRUNCATE'];
        foreach (self::WRITE_GUARDS as $guard => ['operation' => $operation, 'tables' => $tables]) {
            if (in_array($table, $tables, true)) {
                $guards[$guard] = $operation;
            }
        }

        return array_filter($guards, fn (string $guard): bool => in_array($guard, $functions, true), ARRAY_FILTER_USE_KEY);
    }

    /**
     * Statement level: one check per statement, whatever the row count.
     */
    private static function install(ConnectionInterface $connection, string $table, string $guard, string $operation): void
    {
        $connection->statement("CREATE TRIGGER {$guard} BEFORE {$operation} ON public.{$table} FOR EACH STATEMENT EXECUTE PROCEDURE public.{$guard}()");
    }

    /**
     * The guard functions that exist (they arrive in 2026_12_02 and 2026_12_27).
     *
     * @return list<string>
     */
    private static function presentFunctions(ConnectionInterface $connection): array
    {
        $rows = $connection->select(<<<'SQL'
            SELECT f.name FROM unnest(ARRAY['guard_truncate', 'guard_delete', 'guard_update', 'guard_insert']) AS f(name)
            WHERE pg_catalog.to_regprocedure('public.' || f.name || '()') IS NOT NULL
            SQL);

        return array_values(array_map(fn (mixed $row): string => (string) ((array) $row)['name'], $rows));
    }
}
