<?php

declare(strict_types=1);

use App\Database\Privileges\PrivilegeGuard;
use Illuminate\Support\Facades\DB;

/*
 * Architecture test: the runtime role's EFFECTIVE rights, including those
 * inherited from cPanel's per-database group role (ADR 0006, 0015, 0016).
 * CI reproduces that role (.github/ci/postgres-init.sql): the runtime role is
 * an inheriting member of a group named after the database, and CI grants it
 * ALL on every table before running db:privileges:enforce.
 */

function runtimeRole(): string
{
    return config()->string('database.connections.pgsql.username');
}

it('pins the privilege matrix', function () {
    expect(PrivilegeGuard::TABLE_DEFAULT)->toBe(['SELECT', 'INSERT', 'UPDATE', 'DELETE'])
        ->and(PrivilegeGuard::TABLE_EXCEPTIONS)->toBe([
            'migrations' => [],
            'tenants' => ['SELECT'],
            'audit_log' => ['SELECT', 'INSERT'],
            'platform_audit_log' => ['SELECT', 'INSERT'],
            'memberships' => ['SELECT', 'INSERT', 'UPDATE'],
            'permissions' => ['SELECT', 'INSERT', 'UPDATE'],
            'roles' => ['SELECT', 'INSERT', 'UPDATE'],
            'users' => ['SELECT', 'INSERT', 'UPDATE'],
            'user_tenant_directory' => [],
            'member_invitations' => ['SELECT', 'INSERT', 'UPDATE'],
            'tenant_invitations' => ['SELECT', 'INSERT', 'UPDATE'],
            'counters' => ['SELECT', 'INSERT', 'UPDATE'],
            'devices' => ['SELECT', 'INSERT', 'UPDATE'],
            'device_enrolments' => ['INSERT'],
            'cashier_pins' => ['SELECT', 'INSERT', 'UPDATE'],
            'pin_peppers' => ['SELECT', 'INSERT'],
            'support_sessions' => ['SELECT', 'INSERT', 'UPDATE'],
            'support_elevations' => ['SELECT', 'INSERT', 'UPDATE'],
            'companies' => ['SELECT', 'INSERT', 'UPDATE'],
            'branches' => ['SELECT', 'INSERT', 'UPDATE'],
            'financial_years' => ['SELECT', 'INSERT', 'UPDATE'],
            'account_groups' => ['SELECT', 'INSERT', 'UPDATE'],
            'accounts' => ['SELECT', 'INSERT', 'UPDATE'],
            'vouchers' => ['SELECT', 'INSERT'],
            'voucher_lines' => ['SELECT', 'INSERT'],
            'stock_moves' => ['SELECT', 'INSERT'],
            'stock_adjustments' => ['SELECT', 'INSERT'],
            'stock_write_downs' => ['SELECT', 'INSERT'],
            'stock_write_down_lines' => ['SELECT', 'INSERT'],
            'device_key_escrows' => ['SELECT', 'INSERT'],
            'sales_invoices' => ['SELECT', 'INSERT'],
            'sales_invoice_lines' => ['SELECT', 'INSERT'],
            'sales_invoice_payments' => ['SELECT', 'INSERT'],
            'voucher_flags' => ['SELECT', 'INSERT'],
            'sales_credit_notes' => ['SELECT', 'INSERT'],
            'sales_credit_note_lines' => ['SELECT', 'INSERT'],
            'sales_credit_note_refunds' => ['SELECT', 'INSERT'],
            'counter_shifts' => ['SELECT', 'INSERT'],
            'shift_handovers' => ['SELECT', 'INSERT'],
            'shift_cash_moves' => ['SELECT', 'INSERT'],
            'shift_counts' => ['SELECT', 'INSERT'],
            'shift_closes' => ['SELECT', 'INSERT'],
            'shift_approvals' => ['SELECT', 'INSERT'],
            'cleared_bills' => ['SELECT', 'INSERT'],
            'platform_settings' => ['SELECT', 'INSERT', 'UPDATE'],
            'document_series' => ['SELECT', 'INSERT', 'UPDATE'],
            'document_numbers' => ['SELECT', 'INSERT'],
            'counter_handovers' => ['SELECT', 'INSERT'],
            'document_number_gaps' => ['SELECT', 'INSERT'],
            'document_number_conflicts' => ['SELECT', 'INSERT'],
            'sync_batches' => ['SELECT', 'INSERT'],
            'sync_entries' => ['SELECT', 'INSERT'],
            'sync_held_entries' => ['SELECT', 'INSERT'],
            'sync_held_decisions' => ['SELECT', 'INSERT'],
            'device_bills' => ['SELECT', 'INSERT'],
            'counter_customer_links' => ['SELECT', 'INSERT'],
            'device_bill_holds' => ['SELECT', 'INSERT'],
            'device_bill_hold_decisions' => ['SELECT', 'INSERT'],
            'device_bill_figures' => ['SELECT', 'INSERT'],
            'device_shift_settlements' => ['SELECT', 'INSERT'],
            'shift_cash_move_holds' => ['SELECT', 'INSERT'],
            'shift_cash_move_decisions' => ['SELECT', 'INSERT'],
            'gst_states' => ['SELECT'],
            'uqc_codes' => ['SELECT'],
            'units' => ['SELECT', 'INSERT', 'UPDATE'],
            'unit_conversions' => ['SELECT', 'INSERT', 'UPDATE'],
            'tax_rates' => ['SELECT', 'INSERT', 'UPDATE'],
            'tax_rate_versions' => ['SELECT', 'INSERT', 'UPDATE'],
            'hsn_codes' => ['SELECT'],
            'turnover_declarations' => ['SELECT', 'INSERT'],
            'einvoice_coverage' => ['SELECT', 'INSERT'],
            'einvoice_coverage_withdrawals' => ['SELECT', 'INSERT'],
            'item_categories' => ['SELECT', 'INSERT', 'UPDATE'],
            'brands' => ['SELECT', 'INSERT', 'UPDATE'],
            'items' => ['SELECT', 'INSERT', 'UPDATE'],
            'item_variants' => ['SELECT', 'INSERT', 'UPDATE'],
            'item_packs' => ['SELECT', 'INSERT', 'UPDATE'],
            'item_barcodes' => ['SELECT', 'INSERT', 'UPDATE'],
            'customer_groups' => ['SELECT', 'INSERT', 'UPDATE'],
            'parties' => ['SELECT', 'INSERT', 'UPDATE'],
            'company_directors' => ['SELECT', 'INSERT', 'UPDATE'],
            'price_lists' => ['SELECT', 'INSERT', 'UPDATE'],
            'price_list_prices' => ['SELECT', 'INSERT', 'UPDATE'],
        ])
        ->and(PrivilegeGuard::SEQUENCE_DEFAULT)->toBe(['USAGE', 'SELECT'])
        ->and(PrivilegeGuard::SEQUENCE_EXCEPTIONS)->toBe(['migrations_id_seq' => [], 'sync_seq' => []])
        ->and(PrivilegeGuard::REQUIRED_FUNCTIONS)->toBe([
            'public.platform_create_tenant(uuid, text, jsonb)',
            'public.platform_update_tenant(uuid, text, text, jsonb)',
            'public.platform_user_tenants(uuid)',
            'public.platform_device_enrolment(text)',
            'public.platform_claim_device_enrolment(uuid, uuid)',
        ]);
});

it('gives the runtime role exactly the matrix, counting inherited rights', function () {
    // With the owner: also ownership, triggers and guards (ADR 0021).
    expect(PrivilegeGuard::driftFor(DB::connection(), runtimeRole(), (string) config('database.connections.pgsql_owner.username')))->toBe([]);
});

it('runs against a database that reproduces cPanel\'s group role', function () {
    $group = config()->string('database.cpanel_group_role');
    $membership = DB::selectOne(<<<'SQL'
        SELECT pg_catalog.pg_has_role(?, ?, 'MEMBER') AS member,
               (SELECT rolinherit FROM pg_catalog.pg_roles WHERE rolname = ?) AS inherits
        SQL, [runtimeRole(), $group, runtimeRole()]);

    expect($group)->not->toBe('')
        ->and($membership->member)->toBeTrue()
        ->and($membership->inherits)->toBeTrue();
})->skip(fn () => DB::selectOne('SELECT 1 AS found FROM pg_catalog.pg_roles WHERE rolname = ?', [config()->string('database.cpanel_group_role')]) === null, 'no cPanel group role in this database');

it('detects a cPanel re-grant to the group role and revokes it', function () {
    $owner = DB::connection('pgsql_owner');
    $group = config()->string('database.cpanel_group_role');
    $owner->beginTransaction();

    try {
        // What cPanel's "Synchronize Grants" does, on one table and one sequence.
        $owner->statement("GRANT ALL ON public.password_reset_tokens TO \"{$group}\"");
        $owner->statement("GRANT ALL ON public.jobs_id_seq TO \"{$group}\"");

        $drift = PrivilegeGuard::driftFor($owner, runtimeRole());
        expect(implode("\n", $drift))
            ->toContain('table password_reset_tokens: has TRUNCATE, REFERENCES, TRIGGER (not allowed)')
            ->toContain('sequence jobs_id_seq: has UPDATE (not allowed)');

        $removed = PrivilegeGuard::revokeFrom($owner, $group, [runtimeRole()]);

        expect($removed)->toBeGreaterThanOrEqual(2)
            ->and(PrivilegeGuard::grantsHeldBy($owner, $group))->toBe(0)
            ->and(PrivilegeGuard::driftFor($owner, runtimeRole()))->toBe([]);
    } finally {
        $owner->rollBack();
    }
})->skip(fn () => DB::selectOne('SELECT 1 AS found FROM pg_catalog.pg_roles WHERE rolname = ?', [config()->string('database.cpanel_group_role')]) === null, 'no cPanel group role in this database');

it('refuses to treat the application\'s own roles as the group role', function (string $name) {
    expect(fn () => PrivilegeGuard::revokeFrom(DB::connection(), $name, [runtimeRole(), 'pos_owner']))
        ->toThrow(InvalidArgumentException::class);
})->with([
    'runtime user' => fn () => runtimeRole(),
    'owner' => 'pos_owner',
    'superuser' => 'postgres',
    'not an identifier' => 'x"; DROP TABLE tenants; --',
]);

it('lets only the runtime role call the tenant functions', function (string $signature) {
    $function = DB::selectOne(
        'SELECT p.prosecdef, p.proconfig::text AS config FROM pg_catalog.pg_proc p WHERE p.oid = ?::regprocedure',
        [$signature],
    );

    expect($function->prosecdef)->toBeTrue()
        ->and((string) $function->config)->toContain('search_path=pg_catalog');
})->with(PrivilegeGuard::REQUIRED_FUNCTIONS);

it('pins the search path of every SECURITY DEFINER function', function () {
    $unpinned = DB::select(<<<'SQL'
        SELECT p.proname
        FROM pg_catalog.pg_proc p
        JOIN pg_catalog.pg_namespace n ON n.oid = p.pronamespace
        WHERE n.nspname = 'public' AND p.prosecdef
          AND NOT coalesce(p.proconfig::text LIKE '%search_path=pg_catalog%', false)
        SQL);

    expect($unpinned)->toBe([]);
});
