<?php

declare(strict_types=1);

use App\Database\Privileges\PrivilegeGuard;
use App\Database\TableGuards;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/*
 * Architecture test (ADR 0021): table-owner triggers that cPanel's grant
 * synchronisation can't undo, and a check that names any trigger, function
 * or relation that shouldn't be there.
 */

function ownerRole(): string
{
    return (string) config('database.connections.pgsql_owner.username');
}

function groupRole(): string
{
    return config()->string('database.cpanel_group_role');
}

function groupRoleExists(): bool
{
    return groupRole() !== '' && DB::selectOne('SELECT 1 AS found FROM pg_catalog.pg_roles WHERE rolname = ?', [groupRole()]) !== null;
}

/** @return array<string, list<string>> table => its user-defined triggers */
function triggersByTable(): array
{
    $rows = DB::select(<<<'SQL'
        SELECT c.relname AS table_name, t.tgname AS trigger_name
        FROM pg_catalog.pg_trigger t
        JOIN pg_catalog.pg_class c ON c.oid = t.tgrelid
        JOIN pg_catalog.pg_namespace n ON n.oid = c.relnamespace
        WHERE n.nspname = 'public' AND NOT t.tgisinternal
        SQL);

    $byTable = [];
    foreach ($rows as $row) {
        $byTable[$row->table_name][] = $row->trigger_name;
    }

    return $byTable;
}

it('guards every table in public against TRUNCATE', function () {
    $triggers = triggersByTable();
    $tables = array_map(fn ($row) => $row->relname, DB::select("SELECT c.relname FROM pg_catalog.pg_class c JOIN pg_catalog.pg_namespace n ON n.oid = c.relnamespace WHERE n.nspname = 'public' AND c.relkind IN ('r', 'p')"));

    $unguarded = array_values(array_filter($tables, fn (string $table): bool => ! in_array('guard_truncate', $triggers[$table] ?? [], true)));

    expect($tables)->not->toBeEmpty()
        ->and($unguarded)->toBe([]);
});

it('guards the never-delete tables against DELETE', function () {
    $triggers = triggersByTable();

    expect(TableGuards::NEVER_DELETE)->toBe(['users', 'tenants', 'memberships', 'roles', 'permissions', 'tenant_invitations', 'member_invitations', 'counters', 'devices', 'device_enrolments', 'cashier_pins', 'pin_peppers', 'support_sessions', 'support_elevations', 'platform_settings', 'document_series', 'document_numbers', 'gst_states', 'uqc_codes', 'units', 'unit_conversions', 'tax_rates', 'tax_rate_versions', 'hsn_codes', 'turnover_declarations', 'einvoice_coverage', 'einvoice_coverage_withdrawals', 'item_categories', 'brands', 'items', 'item_variants', 'item_packs', 'item_barcodes', 'customer_groups', 'parties', 'price_lists', 'price_list_prices', 'companies', 'branches', 'financial_years', 'account_groups', 'accounts', 'vouchers', 'voucher_lines', 'stock_moves', 'stock_adjustments', 'sales_invoices', 'sales_invoice_lines', 'sales_invoice_payments', 'voucher_flags', 'counter_handovers', 'document_number_gaps', 'document_number_conflicts', 'sync_batches', 'sync_entries', 'sync_held_entries', 'sync_held_decisions', 'device_bills', 'counter_customer_links', 'sales_credit_notes', 'sales_credit_note_lines', 'sales_credit_note_refunds', 'counter_shifts', 'shift_handovers', 'shift_cash_moves', 'shift_counts', 'shift_closes', 'shift_approvals', 'cleared_bills', 'device_bill_holds', 'device_bill_hold_decisions', 'device_bill_figures', 'device_shift_settlements', 'shift_cash_move_holds', 'shift_cash_move_decisions', 'company_directors', 'stock_write_downs', 'stock_write_down_lines', 'device_key_escrows']);

    foreach (TableGuards::NEVER_DELETE as $table) {
        expect($triggers[$table] ?? [])->toContain('guard_delete');
    }
});

it('pins the trigger allowlist', function () {
    expect(array_keys(PrivilegeGuard::TRIGGERS))->toBe([
        'guard_truncate',
        'guard_delete',
        'guard_update',
        'guard_insert',
        'audit_log_no_update_or_delete',
        'audit_log_no_truncate',
        'platform_audit_log_no_update_or_delete',
        'platform_audit_log_no_truncate',
        'financial_years_default_books_begin_on',
        'memberships_sync_directory',
        'document_numbers_immutable',
        'document_series_fixed',
        'tax_rate_versions_frozen',
        'tax_rate_versions_not_backdated',
        'vouchers_balanced',
        'voucher_lines_balanced',
        'vouchers_open_period',
        'voucher_lines_party',
        'vouchers_immutable',
        'voucher_lines_immutable',
        'vouchers_stock_value',
        'stock_moves_stock_value',
        'stock_moves_valid',
        'stock_moves_immutable',
        'stock_adjustments_immutable',
        'sales_invoices_immutable',
        'sales_invoice_lines_immutable',
        'sales_invoices_paid',
        'sales_invoice_payments_paid',
        'sales_invoice_payments_immutable',
        'voucher_flags_immutable',
        'sales_credit_notes_immutable',
        'sales_credit_note_lines_immutable',
        'sales_credit_note_refunds_immutable',
        'sales_credit_notes_refunded',
        'sales_credit_note_refunds_refunded',
        'sales_credit_note_lines_returned',
        'sales_credit_note_refunds_exchange',
        'sales_invoice_payments_exchange',
        'counter_shifts_one_open',
        'sync_stamp',
    ]);
});

it('never leaves a write the runtime user may not make to its missing grant alone', function () {
    // cPanel's re-grant brings back INSERT, UPDATE and DELETE with the rest
    // (ADR 0021 amendment of 19 Dec 2026). Every one the matrix withholds
    // needs a BEFORE trigger that refuses it.
    $refusing = ['guard_insert', 'guard_update', 'guard_delete', 'reject_audit_change', 'reject_voucher_change', 'reject_document_number_change'];
    // pg_trigger.tgtype: BEFORE is 2; INSERT 4, DELETE 8, UPDATE 16.
    $events = ['INSERT' => 4, 'UPDATE' => 16, 'DELETE' => 8];

    $before = [];
    foreach (DB::select(<<<'SQL'
        SELECT c.relname AS table_name, t.tgtype, p.proname
        FROM pg_catalog.pg_trigger t
        JOIN pg_catalog.pg_class c ON c.oid = t.tgrelid
        JOIN pg_catalog.pg_namespace n ON n.oid = c.relnamespace
        JOIN pg_catalog.pg_proc p ON p.oid = t.tgfoid
        WHERE n.nspname = 'public' AND NOT t.tgisinternal AND (t.tgtype & 2) = 2
        SQL) as $row) {
        foreach ($events as $event => $bit) {
            if (((int) $row->tgtype & $bit) === $bit && in_array($row->proname, $refusing, true)) {
                $before[$row->table_name][$event] = true;
            }
        }
    }

    $tables = array_map(fn ($row) => $row->relname, DB::select("SELECT c.relname FROM pg_catalog.pg_class c JOIN pg_catalog.pg_namespace n ON n.oid = c.relnamespace WHERE n.nspname = 'public' AND c.relkind IN ('r', 'p')"));

    $grantsAlone = [];
    foreach (PrivilegeGuard::TABLE_EXCEPTIONS as $table => $rights) {
        if (! in_array($table, $tables, true)) {
            continue;
        }

        foreach (array_keys($events) as $event) {
            if (! in_array($event, $rights, true) && ! isset($before[$table][$event])) {
                $grantsAlone[] = "{$event} on {$table}";
            }
        }
    }

    expect($grantsAlone)->toBe([])
        ->and(TableGuards::OWNER_WRITES)->toBe(['migrations', 'tenants', 'user_tenant_directory', 'gst_states', 'uqc_codes', 'hsn_codes'])
        ->and(TableGuards::NEVER_UPDATE)->toBe(['device_enrolments', 'pin_peppers', 'turnover_declarations', 'einvoice_coverage', 'einvoice_coverage_withdrawals', 'counter_handovers', 'document_number_gaps', 'document_number_conflicts', 'sync_batches', 'sync_entries', 'sync_held_entries', 'sync_held_decisions', 'device_bills', 'counter_customer_links', 'counter_shifts', 'shift_handovers', 'shift_cash_moves', 'shift_counts', 'shift_closes', 'shift_approvals', 'cleared_bills', 'device_bill_holds', 'device_bill_hold_decisions', 'device_bill_figures', 'device_shift_settlements', 'shift_cash_move_holds', 'shift_cash_move_decisions', 'stock_write_downs', 'stock_write_down_lines', 'device_key_escrows']);
});

it('stops the runtime role inserting into or updating guarded tables while cPanel has re-granted everything', function () {
    $owner = DB::connection('pgsql_owner');
    $group = groupRole();
    $tables = array_values(array_unique([...TableGuards::UPDATE_GUARDED, ...TableGuards::INSERT_GUARDED]));
    $list = implode(', ', array_map(fn (string $table): string => "public.{$table}", $tables));

    $owner->statement("GRANT ALL ON {$list} TO \"{$group}\"");

    $refusal = function (string $sql): string {
        try {
            DB::transaction(fn () => DB::statement($sql));
        } catch (QueryException $e) {
            return (string) $e->getCode().' '.$e->getMessage();
        }

        return 'not refused';
    };

    try {
        // Statement level: refused even when no row would change.
        foreach (TableGuards::UPDATE_GUARDED as $table) {
            $column = DB::selectOne("SELECT column_name FROM information_schema.columns WHERE table_schema = 'public' AND table_name = ? ORDER BY ordinal_position LIMIT 1", [$table])->column_name;
            expect(DB::selectOne('SELECT has_table_privilege(?, ?) AS granted', ["public.{$table}", 'UPDATE'])->granted)->toBeTrue()
                ->and($refusal("UPDATE public.{$table} SET \"{$column}\" = \"{$column}\" WHERE false"))
                ->toStartWith('42501')
                ->toContain("UPDATE on public.{$table} is not allowed");
        }

        foreach (TableGuards::INSERT_GUARDED as $table) {
            expect($refusal("INSERT INTO public.{$table} SELECT * FROM public.{$table} WHERE false"))
                ->toStartWith('42501')
                ->toContain("INSERT on public.{$table} is not allowed");
        }

        foreach (['migrations', 'user_tenant_directory'] as $table) {
            expect($refusal("DELETE FROM public.{$table} WHERE false"))
                ->toStartWith('42501')
                ->toContain("DELETE on public.{$table} is not allowed");
        }
    } finally {
        $owner->statement("REVOKE ALL ON {$list} FROM \"{$group}\"");
    }
})->skip(fn () => ! groupRoleExists(), 'no cPanel group role in this database');

it('lets no TRIGGER grant disable, drop, rename or replace a trigger, or switch them off', function () {
    // TRIGGER only lets a role create a trigger, which the check flags and
    // the repair drops. Everything that would undo ours needs the owner.
    $owner = DB::connection('pgsql_owner');
    $group = groupRole();
    $owner->statement("GRANT ALL ON public.users TO \"{$group}\"");
    $owner->statement("GRANT ALL ON ALL FUNCTIONS IN SCHEMA public TO \"{$group}\"");

    $refusal = function (string $sql): string {
        try {
            DB::transaction(fn () => DB::statement($sql));
        } catch (QueryException $e) {
            return (string) $e->getCode();
        }

        return 'not refused';
    };

    try {
        expect(DB::selectOne("SELECT has_table_privilege('public.users', 'TRIGGER') AS granted")->granted)->toBeTrue()
            ->and($refusal('ALTER TABLE public.users DISABLE TRIGGER guard_delete'))->toBe('42501')
            ->and($refusal('ALTER TABLE public.users DISABLE TRIGGER ALL'))->toBe('42501')
            ->and($refusal('DROP TRIGGER guard_delete ON public.users'))->toBe('42501')
            ->and($refusal('ALTER TRIGGER guard_delete ON public.users RENAME TO guard_gone'))->toBe('42501')
            ->and($refusal('ALTER TABLE public.users DISABLE ROW LEVEL SECURITY'))->toBe('42501')
            ->and($refusal('ALTER FUNCTION public.guard_delete() RENAME TO guard_gone'))->toBe('42501')
            ->and($refusal('CREATE OR REPLACE FUNCTION public.guard_delete() RETURNS trigger LANGUAGE plpgsql AS $$ BEGIN RETURN NULL; END $$'))->toBe('42501')
            // Replica mode skips ordinary triggers: superusers only.
            ->and($refusal('SET LOCAL session_replication_role = replica'))->toBe('42501');
    } finally {
        $owner->statement("REVOKE ALL ON ALL FUNCTIONS IN SCHEMA public FROM \"{$group}\"");
        $owner->statement("REVOKE ALL ON public.users FROM \"{$group}\"");
    }
})->skip(fn () => ! groupRoleExists(), 'no cPanel group role in this database');

it('finds no trigger, function or relation that shouldn\'t be there', function () {
    expect(PrivilegeGuard::triggerProblems(DB::connection()))->toBe([])
        ->and(PrivilegeGuard::ownershipProblems(DB::connection(), ownerRole()))->toBe([]);
});

it('stops the runtime role truncating or deleting even while cPanel has re-granted everything', function () {
    $owner = DB::connection('pgsql_owner');
    $group = groupRole();

    // What cPanel's synchronisation does, committed so this session sees it.
    // password_reset_tokens: nothing references it, so TRUNCATE gets as far
    // as the trigger rather than failing on a foreign key.
    $owner->statement("GRANT ALL ON public.users, public.password_reset_tokens TO \"{$group}\"");

    $refusal = function (Closure $statement): string {
        try {
            DB::transaction($statement);
        } catch (QueryException $e) {
            return (string) $e->getCode().' '.$e->getMessage();
        }

        return 'not refused';
    };

    try {
        // The grant really is there: only the trigger stands in the way.
        expect(DB::selectOne("SELECT has_table_privilege('public.password_reset_tokens', 'TRUNCATE') AND has_table_privilege('public.users', 'DELETE') AS granted")->granted)->toBeTrue();

        expect($refusal(fn () => DB::statement('TRUNCATE public.password_reset_tokens')))
            ->toStartWith('42501')
            ->toContain('TRUNCATE on public.password_reset_tokens is not allowed');

        // Statement level: refused even when no row would go.
        expect($refusal(fn () => DB::delete('DELETE FROM public.users WHERE false')))
            ->toStartWith('42501')
            ->toContain('DELETE on public.users is not allowed');
    } finally {
        $owner->statement("REVOKE ALL ON public.users, public.password_reset_tokens FROM \"{$group}\"");
    }
})->skip(fn () => ! groupRoleExists(), 'no cPanel group role in this database');

it('flags a trigger outside the allowlist, and drops it on repair', function () {
    $owner = DB::connection('pgsql_owner');
    $owner->beginTransaction();

    try {
        $owner->statement('CREATE TRIGGER sneaky AFTER INSERT ON public.users FOR EACH STATEMENT EXECUTE PROCEDURE public.guard_truncate()');

        expect(implode("\n", PrivilegeGuard::triggerProblems($owner)))->toContain('trigger sneaky on users (function guard_truncate) is not in the allowlist');

        expect(PrivilegeGuard::dropUnknownTriggers($owner))->toBe(1)
            ->and(PrivilegeGuard::triggerProblems($owner))->toBe([]);
    } finally {
        $owner->rollBack();
    }
});

it('flags a missing guard', function () {
    $owner = DB::connection('pgsql_owner');
    $owner->beginTransaction();

    try {
        $owner->statement('DROP TRIGGER guard_delete ON public.roles');

        expect(PrivilegeGuard::triggerProblems($owner))->toContain('table roles has no guard_delete trigger');
    } finally {
        $owner->rollBack();
    }
});

it('reinstalls missing guards as the owner, and only those', function () {
    $owner = DB::connection('pgsql_owner');
    $owner->beginTransaction();

    try {
        // What the host had: the previous release's repair dropped the guard.
        $owner->statement('DROP TRIGGER guard_delete ON public.einvoice_coverage_withdrawals');
        $owner->statement('DROP TRIGGER guard_truncate ON public.password_reset_tokens');

        expect(PrivilegeGuard::triggerProblems($owner))
            ->toContain('table einvoice_coverage_withdrawals has no guard_delete trigger')
            ->toContain('table password_reset_tokens has no guard_truncate trigger');

        expect(TableGuards::installMissing($owner))->toBe([
            'guard_delete on einvoice_coverage_withdrawals',
            'guard_truncate on password_reset_tokens',
        ])
            ->and(PrivilegeGuard::triggerProblems($owner))->toBe([])
            // Idempotent.
            ->and(TableGuards::installMissing($owner))->toBe([]);
    } finally {
        $owner->rollBack();
    }
});

it('installs no guard on a database that has them all', function () {
    $owner = DB::connection('pgsql_owner');
    $owner->beginTransaction();

    try {
        expect(TableGuards::installMissing($owner))->toBe([]);
    } finally {
        $owner->rollBack();
    }
});

it('knows when the database has migrations this release does not', function () {
    $owner = DB::connection('pgsql_owner');
    $directory = database_path('migrations');

    expect(PrivilegeGuard::unknownMigrations($owner, $directory))->toBe([]);

    $owner->beginTransaction();

    try {
        $owner->table('migrations')->insert(['migration' => '2099_01_01_000000_from_the_next_release', 'batch' => 999]);

        expect(PrivilegeGuard::unknownMigrations($owner, $directory))->toBe(['2099_01_01_000000_from_the_next_release']);
    } finally {
        $owner->rollBack();
    }
});

it('repairs with the owner\'s credentials, but only ever revokes rights, adds guards and drops unknown triggers', function () {
    // The 5-minute repair connects as the owner (shared .env). Whatever it
    // finds, it may only take rights away or add refusals: never grant.
    $owner = DB::connection('pgsql_owner');
    $group = groupRole();
    $statements = [];

    $owner->beginTransaction();

    try {
        // Every kind of drift the repair acts on, at once.
        $owner->statement("GRANT ALL ON public.password_reset_tokens TO \"{$group}\"");
        $owner->statement('DROP TRIGGER guard_delete ON public.einvoice_coverage_withdrawals');
        $owner->statement('CREATE TRIGGER sneaky AFTER INSERT ON public.users FOR EACH STATEMENT EXECUTE PROCEDURE public.guard_truncate()');

        DB::listen(function (QueryExecuted $query) use (&$statements): void {
            if ($query->connectionName === 'pgsql_owner') {
                $statements[] = trim((string) preg_replace('/\s+/', ' ', $query->sql));
            }
        });

        $guard = app(PrivilegeGuard::class);
        $runtimeGrantsBefore = PrivilegeGuard::grantsHeldBy($owner, config()->string('database.connections.pgsql.username'));

        // The command's repair steps, in its order.
        expect($guard->revokeGroupRole())->toBeGreaterThan(0)
            ->and($guard->installMissingGuardsAsOwner())->toBe(['guard_delete on einvoice_coverage_withdrawals'])
            ->and($guard->migrationsUnknownToThisRelease())->toBe([])
            ->and($guard->dropUnknownTriggersAsOwner())->toBe(1);

        $allowed = [
            '/^select /i',
            '/^REVOKE ALL ON ALL (TABLES|SEQUENCES|FUNCTIONS) IN SCHEMA public FROM "[A-Za-z0-9_]+"$/',
            '/^CREATE TRIGGER guard_truncate BEFORE TRUNCATE ON public\.[a-z_][a-z0-9_]* FOR EACH STATEMENT EXECUTE PROCEDURE public\.guard_truncate\(\)$/',
            '/^CREATE TRIGGER guard_delete BEFORE DELETE ON public\.[a-z_][a-z0-9_]* FOR EACH STATEMENT EXECUTE PROCEDURE public\.guard_delete\(\)$/',
            '/^DROP TRIGGER [a-z_][a-z0-9_]* ON public\.[a-z_][a-z0-9_]*$/',
        ];

        $writes = array_values(array_filter($statements, fn (string $sql): bool => preg_match('/^select /i', $sql) !== 1));
        $outside = array_values(array_filter($statements, function (string $sql) use ($allowed): bool {
            foreach ($allowed as $pattern) {
                if (preg_match($pattern, $sql) === 1) {
                    return false;
                }
            }

            return true;
        }));

        expect($outside)->toBe([])
            ->and($writes)->not->toBeEmpty()
            ->and(implode("\n", $writes))->not->toMatch('/\bGRANT\b|\bALTER\b|SET ROLE|CREATE (FUNCTION|ROLE)|set_config/i')
            // Reads are reads: no data-changing or session-changing functions.
            ->and(implode("\n", array_diff($statements, $writes)))->not->toMatch('/set_config|pg_catalog\.(lo_|pg_terminate|pg_cancel)|\b(insert|update|delete)\b/i')
            // And the runtime user holds no more than before.
            ->and(PrivilegeGuard::grantsHeldBy($owner, config()->string('database.connections.pgsql.username')))->toBeLessThanOrEqual($runtimeGrantsBefore)
            ->and(PrivilegeGuard::grantsHeldBy($owner, $group))->toBe(0)
            ->and(PrivilegeGuard::triggerProblems($owner))->toBe([]);
    } finally {
        $owner->rollBack();
    }
})->skip(fn () => ! groupRoleExists(), 'no cPanel group role in this database');

it('flags an object the runtime role created in public', function () {
    // PostgreSQL 10 lets PUBLIC create in the public schema.
    DB::transaction(function () {
        DB::statement('CREATE FUNCTION public.backdoor() RETURNS integer LANGUAGE sql AS $$ SELECT 1 $$');

        $problems = implode("\n", PrivilegeGuard::driftFor(DB::connection(), config()->string('database.connections.pgsql.username'), ownerRole()));

        expect($problems)->toContain('function backdoor() is owned by')
            ->and($problems)->toContain('function backdoor() is owned by '.config()->string('database.connections.pgsql.username').', not '.ownerRole());

        DB::statement('DROP FUNCTION public.backdoor()');
    });
})->skip(fn () => DB::selectOne("SELECT has_schema_privilege('public', 'CREATE') AS can")->can !== true, 'the runtime role cannot create in public here');
