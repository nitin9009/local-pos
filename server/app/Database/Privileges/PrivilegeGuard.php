<?php

declare(strict_types=1);

namespace App\Database\Privileges;

use App\Database\TableGuards;
use App\Sync\SyncTables;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\DatabaseManager;
use InvalidArgumentException;

/**
 * The runtime user's rights, pinned (ADR 0006, ADR 0015, ADR 0016).
 *
 * drift() compares the runtime user's EFFECTIVE privileges, including those
 * inherited from group roles, with the matrix below. revokeGroupRole() removes
 * whatever the cPanel group role has been granted. Used by every deploy, by
 * the scheduler every minute, and by RuntimePrivilegesTest.
 */
class PrivilegeGuard
{
    /** Rights on every table not listed in TABLE_EXCEPTIONS. */
    public const TABLE_DEFAULT = ['SELECT', 'INSERT', 'UPDATE', 'DELETE'];

    public const TABLE_EXCEPTIONS = [
        'migrations' => [],
        // Written only through public.platform_create_tenant/update_tenant (ADR 0015).
        'tenants' => ['SELECT'],
        // Append-only (ADR 0015).
        'audit_log' => ['SELECT', 'INSERT'],
        'platform_audit_log' => ['SELECT', 'INSERT'],
        // Deactivated, archived or retired; never deleted (ADR 0018).
        'memberships' => ['SELECT', 'INSERT', 'UPDATE'],
        'permissions' => ['SELECT', 'INSERT', 'UPDATE'],
        'roles' => ['SELECT', 'INSERT', 'UPDATE'],
        'users' => ['SELECT', 'INSERT', 'UPDATE'],
        // Read only through public.platform_user_tenants(); kept by a trigger (ADR 0019).
        'user_tenant_directory' => [],
        // Revoked or accepted, kept for the record (ADR 0020).
        'member_invitations' => ['SELECT', 'INSERT', 'UPDATE'],
        'tenant_invitations' => ['SELECT', 'INSERT', 'UPDATE'],
        // Archived or revoked, kept for the record (ADR 0022).
        'counters' => ['SELECT', 'INSERT', 'UPDATE'],
        'devices' => ['SELECT', 'INSERT', 'UPDATE'],
        // Read and used only through platform_device_enrolment() and
        // platform_claim_device_enrolment(); kept for the record (ADR 0022 amendment).
        'device_enrolments' => ['INSERT'],
        // Never deleted (ADR 0023).
        'cashier_pins' => ['SELECT', 'INSERT', 'UPDATE'],
        'pin_peppers' => ['SELECT', 'INSERT'],
        // Ended or expired, kept for the record (ADR 0024).
        'support_sessions' => ['SELECT', 'INSERT', 'UPDATE'],
        'support_elevations' => ['SELECT', 'INSERT', 'UPDATE'],
        // The books hang off them (ADR 0031).
        'companies' => ['SELECT', 'INSERT', 'UPDATE'],
        'branches' => ['SELECT', 'INSERT', 'UPDATE'],
        'financial_years' => ['SELECT', 'INSERT', 'UPDATE'],
        // Accounts and their groups: archived, never deleted (ADR 0031).
        'account_groups' => ['SELECT', 'INSERT', 'UPDATE'],
        'accounts' => ['SELECT', 'INSERT', 'UPDATE'],
        // The books: posted, never changed or deleted; mistakes are reversed (ADR 0031).
        'vouchers' => ['SELECT', 'INSERT'],
        'voucher_lines' => ['SELECT', 'INSERT'],
        // The stock ledger, posted with its voucher (ADR 0032).
        'stock_moves' => ['SELECT', 'INSERT'],
        // Why stock was adjusted, written with its voucher (ADR 0032).
        'stock_adjustments' => ['SELECT', 'INSERT'],
        // Stock written down to net realisable value, and back (ADR 0032, #121).
        'stock_write_downs' => ['SELECT', 'INSERT'],
        'stock_write_down_lines' => ['SELECT', 'INSERT'],
        // The offline key escrow's blobs, stored as received (ADR 0047 §7).
        'device_key_escrows' => ['SELECT', 'INSERT'],
        // Issued invoices are credited, never edited or deleted (ADR 0036).
        'sales_invoices' => ['SELECT', 'INSERT'],
        'sales_invoice_lines' => ['SELECT', 'INSERT'],
        // How an invoice was paid, and what a voucher leaves for review (ADR 0040).
        'sales_invoice_payments' => ['SELECT', 'INSERT'],
        'voucher_flags' => ['SELECT', 'INSERT'],
        // Issued credit notes are never edited or deleted (ADR 0041).
        'sales_credit_notes' => ['SELECT', 'INSERT'],
        'sales_credit_note_lines' => ['SELECT', 'INSERT'],
        'sales_credit_note_refunds' => ['SELECT', 'INSERT'],
        // Shifts (ADR 0042): opened, handed over, counted, closed and approved, never changed.
        'counter_shifts' => ['SELECT', 'INSERT'],
        'shift_handovers' => ['SELECT', 'INSERT'],
        'shift_cash_moves' => ['SELECT', 'INSERT'],
        'shift_counts' => ['SELECT', 'INSERT'],
        'shift_closes' => ['SELECT', 'INSERT'],
        'shift_approvals' => ['SELECT', 'INSERT'],
        'cleared_bills' => ['SELECT', 'INSERT'],
        // Platform defaults are changed, never deleted (ADR 0025).
        'platform_settings' => ['SELECT', 'INSERT', 'UPDATE'],
        // A number once issued stays issued (CGST Rule 46, ADR 0025): the
        // series moves on; an issued number is never changed or deleted.
        'document_series' => ['SELECT', 'INSERT', 'UPDATE'],
        'document_numbers' => ['SELECT', 'INSERT'],
        // Device-issued numbers (ADR 0037): a handover, a gap's reason and a
        // quarantined number are kept as written.
        'counter_handovers' => ['SELECT', 'INSERT'],
        'document_number_gaps' => ['SELECT', 'INSERT'],
        'document_number_conflicts' => ['SELECT', 'INSERT'],
        // What counters push (ADR 0039): kept as received, decided once.
        'sync_batches' => ['SELECT', 'INSERT'],
        'sync_entries' => ['SELECT', 'INSERT'],
        'sync_held_entries' => ['SELECT', 'INSERT'],
        'sync_held_decisions' => ['SELECT', 'INSERT'],
        'device_bills' => ['SELECT', 'INSERT'],
        'counter_customer_links' => ['SELECT', 'INSERT'],
        // Posting what counters push (ADR 0044): holds, decisions, the server's figures.
        'device_bill_holds' => ['SELECT', 'INSERT'],
        'device_bill_hold_decisions' => ['SELECT', 'INSERT'],
        'device_bill_figures' => ['SELECT', 'INSERT'],
        'device_shift_settlements' => ['SELECT', 'INSERT'],
        'shift_cash_move_holds' => ['SELECT', 'INSERT'],
        'shift_cash_move_decisions' => ['SELECT', 'INSERT'],
        // Platform masters, changed only by migration (ADR 0026).
        'gst_states' => ['SELECT'],
        'uqc_codes' => ['SELECT'],
        // Tenant masters: archived or superseded, never deleted (ADR 0026).
        'units' => ['SELECT', 'INSERT', 'UPDATE'],
        'unit_conversions' => ['SELECT', 'INSERT', 'UPDATE'],
        'tax_rates' => ['SELECT', 'INSERT', 'UPDATE'],
        'tax_rate_versions' => ['SELECT', 'INSERT', 'UPDATE'],
        // Filled only by hsn:import as the owner (ADR 0026 §5).
        'hsn_codes' => ['SELECT'],
        // Declared, superseded, never changed; coverage stays (ADR 0026 §6).
        'turnover_declarations' => ['SELECT', 'INSERT'],
        'einvoice_coverage' => ['SELECT', 'INSERT'],
        'einvoice_coverage_withdrawals' => ['SELECT', 'INSERT'],
        // The item master: archived, never deleted (ADR 0028).
        'item_categories' => ['SELECT', 'INSERT', 'UPDATE'],
        'brands' => ['SELECT', 'INSERT', 'UPDATE'],
        'items' => ['SELECT', 'INSERT', 'UPDATE'],
        'item_variants' => ['SELECT', 'INSERT', 'UPDATE'],
        'item_packs' => ['SELECT', 'INSERT', 'UPDATE'],
        'item_barcodes' => ['SELECT', 'INSERT', 'UPDATE'],
        // Customers and suppliers: archived or anonymised, never deleted (ADR 0029).
        'customer_groups' => ['SELECT', 'INSERT', 'UPDATE'],
        'parties' => ['SELECT', 'INSERT', 'UPDATE'],
        // A company's directors: archived, never deleted (ADR 0044 D2).
        'company_directors' => ['SELECT', 'INSERT', 'UPDATE'],
        // Price lists and their prices: archived, never deleted (ADR 0030).
        'price_lists' => ['SELECT', 'INSERT', 'UPDATE'],
        'price_list_prices' => ['SELECT', 'INSERT', 'UPDATE'],
    ];

    public const SEQUENCE_DEFAULT = ['USAGE', 'SELECT'];

    public const SEQUENCE_EXCEPTIONS = [
        // Created by `migrate` before the first migration grants anything.
        'migrations_id_seq' => [],
        // Used only by the sync_stamp trigger, as its owner (ADR 0038).
        'sync_seq' => [],
    ];

    /** Functions the runtime user must be able to call. */
    /**
     * Every trigger allowed in public (ADR 0021): name => the function it
     * runs and the tables it may sit on ('*' for every table). Anything
     * else is drift; with --repair it is dropped. cPanel's re-grant
     * includes TRIGGER, so an unknown trigger is a possible backdoor.
     */
    public const TRIGGERS = [
        'guard_truncate' => ['function' => 'guard_truncate', 'tables' => '*'],
        'guard_delete' => ['function' => 'guard_delete', 'tables' => TableGuards::DELETE_GUARDED],
        'guard_update' => ['function' => 'guard_update', 'tables' => TableGuards::UPDATE_GUARDED],
        'guard_insert' => ['function' => 'guard_insert', 'tables' => TableGuards::INSERT_GUARDED],
        'audit_log_no_update_or_delete' => ['function' => 'reject_audit_change', 'tables' => ['audit_log']],
        'audit_log_no_truncate' => ['function' => 'reject_audit_change', 'tables' => ['audit_log']],
        'platform_audit_log_no_update_or_delete' => ['function' => 'reject_audit_change', 'tables' => ['platform_audit_log']],
        'platform_audit_log_no_truncate' => ['function' => 'reject_audit_change', 'tables' => ['platform_audit_log']],
        'financial_years_default_books_begin_on' => ['function' => 'financial_years_default_books_begin_on', 'tables' => ['financial_years']],
        'memberships_sync_directory' => ['function' => 'sync_user_tenant_directory', 'tables' => ['memberships']],
        'document_numbers_immutable' => ['function' => 'reject_document_number_change', 'tables' => ['document_numbers']],
        // A series only moves forward (ADR 0037).
        'document_series_fixed' => ['function' => 'reject_document_series_change', 'tables' => ['document_series']],
        'tax_rate_versions_frozen' => ['function' => 'reject_tax_rate_version_change', 'tables' => ['tax_rate_versions']],
        'tax_rate_versions_not_backdated' => ['function' => 'reject_backdated_tax_rate_version', 'tables' => ['tax_rate_versions']],
        // The books (ADR 0031): balanced at commit, posted only into open days, parties on party lines only, never changed.
        'vouchers_balanced' => ['function' => 'check_voucher_balanced', 'tables' => ['vouchers']],
        'voucher_lines_balanced' => ['function' => 'check_voucher_balanced', 'tables' => ['voucher_lines']],
        'vouchers_open_period' => ['function' => 'check_voucher_period', 'tables' => ['vouchers']],
        'voucher_lines_party' => ['function' => 'check_voucher_line_party', 'tables' => ['voucher_lines']],
        'vouchers_immutable' => ['function' => 'reject_voucher_change', 'tables' => ['vouchers']],
        'voucher_lines_immutable' => ['function' => 'reject_voucher_change', 'tables' => ['voucher_lines']],
        // The stock ledger (ADR 0032): worth what the Stock account moves by, at commit; godown in the company; goods only; never changed.
        'vouchers_stock_value' => ['function' => 'check_voucher_stock', 'tables' => ['vouchers']],
        'stock_moves_stock_value' => ['function' => 'check_voucher_stock', 'tables' => ['stock_moves']],
        'stock_moves_valid' => ['function' => 'check_stock_move', 'tables' => ['stock_moves']],
        'stock_moves_immutable' => ['function' => 'reject_voucher_change', 'tables' => ['stock_moves']],
        // Stock adjustments (ADR 0032): the reason is kept as posted.
        'stock_adjustments_immutable' => ['function' => 'reject_voucher_change', 'tables' => ['stock_adjustments']],
        'sales_invoices_immutable' => ['function' => 'reject_voucher_change', 'tables' => ['sales_invoices']],
        'sales_invoice_lines_immutable' => ['function' => 'reject_voucher_change', 'tables' => ['sales_invoice_lines']],
        // Posting a sale (ADR 0040): payments add up to the total at commit; payments and flags never change.
        'sales_invoices_paid' => ['function' => 'check_invoice_paid', 'tables' => ['sales_invoices']],
        'sales_invoice_payments_paid' => ['function' => 'check_invoice_paid', 'tables' => ['sales_invoice_payments']],
        'sales_invoice_payments_immutable' => ['function' => 'reject_voucher_change', 'tables' => ['sales_invoice_payments']],
        'voucher_flags_immutable' => ['function' => 'reject_voucher_change', 'tables' => ['voucher_flags']],
        // Credit notes (ADR 0041): refunds add up at commit, no line back beyond what was sold, an exchange's halves equal; never changed.
        'sales_credit_notes_immutable' => ['function' => 'reject_voucher_change', 'tables' => ['sales_credit_notes']],
        'sales_credit_note_lines_immutable' => ['function' => 'reject_voucher_change', 'tables' => ['sales_credit_note_lines']],
        'sales_credit_note_refunds_immutable' => ['function' => 'reject_voucher_change', 'tables' => ['sales_credit_note_refunds']],
        'sales_credit_notes_refunded' => ['function' => 'check_credit_note_refunded', 'tables' => ['sales_credit_notes']],
        'sales_credit_note_refunds_refunded' => ['function' => 'check_credit_note_refunded', 'tables' => ['sales_credit_note_refunds']],
        'sales_credit_note_lines_returned' => ['function' => 'check_credit_note_returned', 'tables' => ['sales_credit_note_lines']],
        'sales_credit_note_refunds_exchange' => ['function' => 'check_exchange_settled', 'tables' => ['sales_credit_note_refunds']],
        'sales_invoice_payments_exchange' => ['function' => 'check_exchange_settled', 'tables' => ['sales_invoice_payments']],
        // Shifts (ADR 0042): one open at a counter, at commit.
        'counter_shifts_one_open' => ['function' => 'check_one_open_shift', 'tables' => ['counter_shifts']],
        // What a counter pulls (ADR 0038): every insert and update gets the next sync_seq and its transaction's ID.
        'sync_stamp' => ['function' => 'stamp_sync_version', 'tables' => SyncTables::TABLES],
    ];

    public const REQUIRED_FUNCTIONS = [
        'public.platform_create_tenant(uuid, text, jsonb)',
        'public.platform_update_tenant(uuid, text, text, jsonb)',
        'public.platform_user_tenants(uuid)',
        'public.platform_device_enrolment(text)',
        'public.platform_claim_device_enrolment(uuid, uuid)',
    ];

    private const TABLE_PRIVILEGES = ['SELECT', 'INSERT', 'UPDATE', 'DELETE', 'TRUNCATE', 'REFERENCES', 'TRIGGER'];

    private const SEQUENCE_PRIVILEGES = ['USAGE', 'SELECT', 'UPDATE'];

    public function __construct(private readonly DatabaseManager $db) {}

    /**
     * Problems with the runtime user's effective privileges; empty when they
     * match the matrix exactly.
     *
     * @return list<string>
     */
    public function drift(): array
    {
        return self::driftFor(
            $this->db->connection(),
            config()->string('database.connections.pgsql.username'),
            (string) config('database.connections.pgsql_owner.username'),
        );
    }

    /**
     * Revokes every grant the cPanel group role holds on tables, sequences and
     * functions in public. Database-level rights (CONNECT) are left alone.
     *
     * @return int|null the number of grants removed, or null when no group
     *                  role is configured or it doesn't exist
     */
    public function revokeGroupRole(): ?int
    {
        $group = config()->string('database.cpanel_group_role');

        if ($group === '') {
            return null;
        }

        return self::revokeFrom(
            $this->db->connection('pgsql_owner'),
            $group,
            [
                config()->string('database.connections.pgsql.username'),
                (string) config('database.connections.pgsql_owner.username'),
            ],
        );
    }

    /**
     * Drops triggers outside the allowlist, as the owner (ADR 0021). Call
     * only when migrationsUnknownToThisRelease() is empty: an older release
     * would drop the triggers a newer one's migrations added.
     */
    public function dropUnknownTriggersAsOwner(): int
    {
        return self::dropUnknownTriggers($this->db->connection('pgsql_owner'));
    }

    /**
     * Installs missing guard triggers, as the owner (ADR 0021 amendment).
     *
     * @return list<string> what was installed
     */
    public function installMissingGuardsAsOwner(): array
    {
        return TableGuards::installMissing($this->db->connection('pgsql_owner'));
    }

    /**
     * Migrations the database has run that this release doesn't have: the
     * schema is newer than this code. That happens while a deploy runs (the
     * scheduler still runs the previous release) and after a rollback.
     *
     * @return list<string>
     */
    public function migrationsUnknownToThisRelease(): array
    {
        return self::unknownMigrations($this->db->connection('pgsql_owner'), database_path('migrations'));
    }

    /**
     * @return list<string>
     */
    public static function unknownMigrations(ConnectionInterface $db, string $directory): array
    {
        $known = array_map(fn (string $file): string => basename($file, '.php'), glob($directory.'/*.php') ?: []);
        $ran = array_map(fn (mixed $name): string => (string) $name, $db->table('migrations')->orderBy('id')->pluck('migration')->all());

        return array_values(array_diff($ran, $known));
    }

    /**
     * @return list<string>
     */
    public static function driftFor(ConnectionInterface $db, string $role, ?string $owner = null): array
    {
        $problems = [];

        $attributes = $db->selectOne('SELECT rolsuper, rolbypassrls FROM pg_catalog.pg_roles WHERE rolname = ?', [$role]);
        if (! is_object($attributes)) {
            return ["role {$role} does not exist"];
        }
        $attributes = (array) $attributes;
        if ($attributes['rolsuper'] === true) {
            $problems[] = "role {$role} is a superuser";
        }
        if ($attributes['rolbypassrls'] === true) {
            $problems[] = "role {$role} can bypass row-level security";
        }

        foreach (self::relations($db, $role, ['r', 'p'], 'has_table_privilege', self::TABLE_PRIVILEGES) as $name => $actual) {
            $expected = self::TABLE_EXCEPTIONS[$name] ?? self::TABLE_DEFAULT;
            if ($actual !== $expected) {
                $problems[] = self::mismatch('table', $name, $expected, $actual);
            }
        }

        foreach (self::relations($db, $role, ['S'], 'has_sequence_privilege', self::SEQUENCE_PRIVILEGES) as $name => $actual) {
            $expected = self::SEQUENCE_EXCEPTIONS[$name] ?? self::SEQUENCE_DEFAULT;
            if ($actual !== $expected) {
                $problems[] = self::mismatch('sequence', $name, $expected, $actual);
            }
        }

        // Owning a relation, directly or through a group, carries every right
        // and the power to re-grant them (ADR 0006).
        $owned = $db->select(<<<'SQL'
            SELECT c.relname FROM pg_catalog.pg_class c
            JOIN pg_catalog.pg_namespace n ON n.oid = c.relnamespace
            WHERE n.nspname = 'public' AND pg_catalog.pg_has_role(?, c.relowner, 'USAGE')
            ORDER BY c.relname
            SQL, [$role]);
        foreach ($owned as $row) {
            $problems[] = 'relation '.((array) $row)['relname']." is owned by {$role} or a role it inherits";
        }

        foreach (self::REQUIRED_FUNCTIONS as $function) {
            $row = $db->selectOne('SELECT pg_catalog.has_function_privilege(?, ?, ?) AS ok', [$role, $function, 'EXECUTE']);
            if (! is_object($row) || ((array) $row)['ok'] !== true) {
                $problems[] = "function {$function} is not executable by {$role}";
            }
        }

        // Functions owned by the runtime user, directly or through a group
        // (ADR 0021): the public schema lets PUBLIC create objects on PG 10.
        $ownedFunctions = $db->select(<<<'SQL'
            SELECT p.oid::regprocedure::text AS signature
            FROM pg_catalog.pg_proc p
            JOIN pg_catalog.pg_namespace n ON n.oid = p.pronamespace
            WHERE n.nspname = 'public' AND pg_catalog.pg_has_role(?, p.proowner, 'USAGE')
            ORDER BY 1
            SQL, [$role]);
        foreach ($ownedFunctions as $row) {
            $problems[] = 'function '.((array) $row)['signature']." is owned by {$role} or a role it inherits";
        }

        if ($owner !== null && $owner !== '') {
            array_push($problems, ...self::ownershipProblems($db, $owner), ...self::triggerProblems($db));
        }

        // SECURITY DEFINER functions run with the owner's rights: never for PUBLIC.
        $open = $db->select(<<<'SQL'
            SELECT p.oid::regprocedure::text AS signature
            FROM pg_catalog.pg_proc p
            JOIN pg_catalog.pg_namespace n ON n.oid = p.pronamespace
            WHERE n.nspname = 'public' AND p.prosecdef
              AND (p.proacl IS NULL OR EXISTS (
                  SELECT 1 FROM pg_catalog.aclexplode(p.proacl) a WHERE a.grantee = 0 AND a.privilege_type = 'EXECUTE'
              ))
            SQL);
        foreach ($open as $row) {
            $problems[] = 'SECURITY DEFINER function '.((array) $row)['signature'].' is executable by PUBLIC';
        }

        return $problems;
    }

    /**
     * Every relation and function in public belongs to the owner role
     * (ADR 0006, ADR 0021).
     *
     * @return list<string>
     */
    public static function ownershipProblems(ConnectionInterface $db, string $owner): array
    {
        $rows = $db->select(<<<'SQL'
            SELECT 'relation' AS kind, c.relname AS name, pg_catalog.pg_get_userbyid(c.relowner) AS owner
            FROM pg_catalog.pg_class c
            JOIN pg_catalog.pg_namespace n ON n.oid = c.relnamespace
            WHERE n.nspname = 'public' AND pg_catalog.pg_get_userbyid(c.relowner) <> ?
            UNION ALL
            SELECT 'function', p.oid::regprocedure::text, pg_catalog.pg_get_userbyid(p.proowner)
            FROM pg_catalog.pg_proc p
            JOIN pg_catalog.pg_namespace n ON n.oid = p.pronamespace
            WHERE n.nspname = 'public' AND pg_catalog.pg_get_userbyid(p.proowner) <> ?
            ORDER BY 1, 2
            SQL, [$owner, $owner]);

        return array_values(array_map(function (mixed $row) use ($owner): string {
            $row = (array) $row;

            return "{$row['kind']} {$row['name']} is owned by {$row['owner']}, not {$owner}";
        }, $rows));
    }

    /**
     * Triggers outside the allowlist, and tables missing their guards
     * (ADR 0021).
     *
     * @return list<string>
     */
    public static function triggerProblems(ConnectionInterface $db): array
    {
        $problems = [];

        foreach (self::triggers($db) as ['table' => $table, 'trigger' => $trigger, 'function' => $function]) {
            $allowed = self::TRIGGERS[$trigger] ?? null;

            if ($allowed === null
                || $allowed['function'] !== $function
                || ($allowed['tables'] !== '*' && ! in_array($table, $allowed['tables'], true))) {
                $problems[] = "trigger {$trigger} on {$table} (function {$function}) is not in the allowlist";
            }
        }

        $guarded = [];
        foreach (self::triggers($db) as ['table' => $table, 'trigger' => $trigger]) {
            $guarded[$table][$trigger] = true;
        }

        $tables = $db->select(<<<'SQL'
            SELECT c.relname FROM pg_catalog.pg_class c
            JOIN pg_catalog.pg_namespace n ON n.oid = c.relnamespace
            WHERE n.nspname = 'public' AND c.relkind IN ('r', 'p')
            ORDER BY 1
            SQL);
        foreach ($tables as $row) {
            $table = (string) ((array) $row)['relname'];

            if (! isset($guarded[$table]['guard_truncate'])) {
                $problems[] = "table {$table} has no guard_truncate trigger";
            }

            foreach (TableGuards::WRITE_GUARDS as $guard => ['tables' => $guardedTables]) {
                if (in_array($table, $guardedTables, true) && ! isset($guarded[$table][$guard])) {
                    $problems[] = "table {$table} has no {$guard} trigger";
                }
            }

            // Without it, counters would never hear of the table's changes.
            if (in_array($table, SyncTables::TABLES, true) && ! isset($guarded[$table]['sync_stamp'])) {
                $problems[] = "table {$table} has no sync_stamp trigger";
            }
        }

        return $problems;
    }

    /**
     * Drops triggers that aren't in the allowlist. Run as the owner, who
     * owns every table and so may drop any trigger on it.
     *
     * @return int the number dropped
     */
    public static function dropUnknownTriggers(ConnectionInterface $owner): int
    {
        $dropped = 0;

        foreach (self::triggers($owner) as ['table' => $table, 'trigger' => $trigger, 'function' => $function]) {
            $allowed = self::TRIGGERS[$trigger] ?? null;

            if ($allowed !== null
                && $allowed['function'] === $function
                && ($allowed['tables'] === '*' || in_array($table, $allowed['tables'], true))) {
                continue;
            }

            $statement = $owner->selectOne("SELECT pg_catalog.format('DROP TRIGGER %I ON public.%I', ?::text, ?::text) AS sql", [$trigger, $table]);
            $owner->statement((string) ((array) $statement)['sql']);
            $dropped++;
        }

        return $dropped;
    }

    /**
     * User-defined triggers on tables in public.
     *
     * @return list<array{table: string, trigger: string, function: string}>
     */
    private static function triggers(ConnectionInterface $db): array
    {
        $rows = $db->select(<<<'SQL'
            SELECT c.relname AS "table", t.tgname AS "trigger", p.proname AS "function"
            FROM pg_catalog.pg_trigger t
            JOIN pg_catalog.pg_class c ON c.oid = t.tgrelid
            JOIN pg_catalog.pg_namespace n ON n.oid = c.relnamespace
            JOIN pg_catalog.pg_proc p ON p.oid = t.tgfoid
            WHERE n.nspname = 'public' AND NOT t.tgisinternal
            ORDER BY 1, 2
            SQL);

        return array_values(array_map(function (mixed $row): array {
            $row = (array) $row;

            return ['table' => (string) $row['table'], 'trigger' => (string) $row['trigger'], 'function' => (string) $row['function']];
        }, $rows));
    }

    /**
     * @param  list<string>  $neverRevokeFrom  role names that must not be treated as the group
     */
    public static function revokeFrom(ConnectionInterface $owner, string $group, array $neverRevokeFrom = []): ?int
    {
        if (preg_match('/^[A-Za-z0-9_]{1,63}$/', $group) !== 1) {
            throw new InvalidArgumentException("Invalid group role name [{$group}].");
        }

        if (in_array($group, [...$neverRevokeFrom, 'postgres', 'public', 'PUBLIC'], true)) {
            throw new InvalidArgumentException("Refusing to revoke from [{$group}]: it is one of the application's own roles.");
        }

        if ($owner->selectOne('SELECT 1 AS found FROM pg_catalog.pg_roles WHERE rolname = ?', [$group]) === null) {
            return null;
        }

        $before = self::grantsHeldBy($owner, $group);
        $quoted = '"'.$group.'"';

        $owner->transaction(function () use ($owner, $quoted): void {
            $owner->statement("REVOKE ALL ON ALL TABLES IN SCHEMA public FROM {$quoted}");
            $owner->statement("REVOKE ALL ON ALL SEQUENCES IN SCHEMA public FROM {$quoted}");
            $owner->statement("REVOKE ALL ON ALL FUNCTIONS IN SCHEMA public FROM {$quoted}");
        });

        return $before - self::grantsHeldBy($owner, $group);
    }

    /**
     * Grants held directly by $role on relations and functions in public.
     */
    public static function grantsHeldBy(ConnectionInterface $db, string $role): int
    {
        $row = $db->selectOne(<<<'SQL'
            SELECT count(*) AS n FROM (
                SELECT (pg_catalog.aclexplode(c.relacl)).grantee AS grantee
                FROM pg_catalog.pg_class c
                JOIN pg_catalog.pg_namespace n ON n.oid = c.relnamespace
                WHERE n.nspname = 'public' AND c.relacl IS NOT NULL
                UNION ALL
                SELECT (pg_catalog.aclexplode(p.proacl)).grantee
                FROM pg_catalog.pg_proc p
                JOIN pg_catalog.pg_namespace n ON n.oid = p.pronamespace
                WHERE n.nspname = 'public' AND p.proacl IS NOT NULL
            ) grants
            WHERE grantee = (SELECT oid FROM pg_catalog.pg_roles WHERE rolname = ?)
            SQL, [$role]);

        return is_object($row) ? (int) ((array) $row)['n'] : 0;
    }

    /**
     * Effective privileges per relation of the given kinds in public.
     *
     * @param  list<string>  $kinds  pg_class.relkind values
     * @param  list<string>  $privileges
     * @return array<string, list<string>>
     */
    private static function relations(ConnectionInterface $db, string $role, array $kinds, string $function, array $privileges): array
    {
        $checks = implode(', ', array_map(
            fn (string $privilege): string => "CASE WHEN pg_catalog.{$function}(?, c.oid, '{$privilege}') THEN '{$privilege}' END",
            $privileges,
        ));
        $kindList = implode(', ', array_map(fn (string $kind): string => "'{$kind}'", $kinds));

        $rows = $db->select(<<<SQL
            SELECT c.relname, concat_ws(',', {$checks}) AS privileges
            FROM pg_catalog.pg_class c
            JOIN pg_catalog.pg_namespace n ON n.oid = c.relnamespace
            WHERE n.nspname = 'public' AND c.relkind IN ({$kindList})
            ORDER BY c.relname
            SQL, array_fill(0, count($privileges), $role));

        $result = [];
        foreach ($rows as $row) {
            $row = (array) $row;
            $list = (string) $row['privileges'];
            $result[(string) $row['relname']] = $list === '' ? [] : explode(',', $list);
        }

        return $result;
    }

    /**
     * A drift by kind of right, for the log and the platform audit entry
     * (ADR 0021 amendment of 19 Dec 2026): how many tables (or sequences)
     * gained each right, and every problem that isn't a right gained (a
     * right lost, an owner, a trigger, a function) in full. Reads the
     * problems mismatch() writes.
     *
     * @param  list<string>  $problems
     * @return array{rights: array<string, int>, relations: int, other: list<string>}
     */
    public static function summarise(array $problems): array
    {
        $rights = [];
        $relations = 0;
        $other = [];

        foreach ($problems as $problem) {
            if (preg_match('/^(table|sequence) [a-z0-9_]+: has ([A-Z]+(?:, [A-Z]+)*) \(not allowed\)$/', $problem, $match) !== 1) {
                $other[] = $problem;

                continue;
            }

            $relations++;
            foreach (explode(', ', $match[2]) as $right) {
                $kind = $match[1] === 'table' ? $right : "sequence {$right}";
                $rights[$kind] = ($rights[$kind] ?? 0) + 1;
            }
        }

        ksort($rights);

        return ['rights' => $rights, 'relations' => $relations, 'other' => $other];
    }

    /**
     * @param  list<string>  $expected
     * @param  list<string>  $actual
     */
    private static function mismatch(string $kind, string $name, array $expected, array $actual): string
    {
        $extra = array_values(array_diff($actual, $expected));
        $missing = array_values(array_diff($expected, $actual));

        return trim(sprintf(
            '%s %s: %s%s',
            $kind,
            $name,
            $extra === [] ? '' : 'has '.implode(', ', $extra).' (not allowed) ',
            $missing === [] ? '' : 'lacks '.implode(', ', $missing),
        ));
    }
}
