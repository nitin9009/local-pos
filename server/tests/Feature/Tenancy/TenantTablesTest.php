<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;

/*
 * Architecture test (ADR 0014): every table with a tenant_id column must be
 * built the TenantSchema way. A table added by hand, without these rules,
 * fails here with its name in the message.
 *
 * Exactly one platform table carries tenant_id without being a tenant
 * table: user_tenant_directory (ADR 0019). The runtime user has no rights on
 * it (RuntimePrivilegesTest), and it is read only through
 * public.platform_user_tenants(). Add nothing else here.
 */

const PLATFORM_TABLES_WITH_TENANT_ID = ['user_tenant_directory'];

/** @return list<string> */
function tenantTables(): array
{
    $tables = array_map(fn (object $row): string => (string) $row->relname, DB::select(<<<'SQL'
        SELECT c.relname
        FROM pg_catalog.pg_class c
        JOIN pg_catalog.pg_namespace n ON n.oid = c.relnamespace
        JOIN pg_catalog.pg_attribute a ON a.attrelid = c.oid AND a.attname = 'tenant_id' AND NOT a.attisdropped
        WHERE n.nspname = 'public' AND c.relkind IN ('r', 'p')
        ORDER BY c.relname
        SQL));

    return array_values(array_diff($tables, PLATFORM_TABLES_WITH_TENANT_ID));
}

it('keeps the tenant directory out of reach of the runtime user', function () {
    $rights = DB::selectOne("SELECT has_table_privilege('public.user_tenant_directory', 'SELECT, INSERT, UPDATE, DELETE, TRUNCATE, REFERENCES, TRIGGER') AS any_right");

    expect($rights->any_right)->toBeFalse();
});

it('finds the tenant tables', function () {
    expect(tenantTables())->toContain('companies', 'branches', 'godowns', 'financial_years', 'roles', 'role_permissions', 'memberships', 'membership_roles');
});

it('enables and forces row-level security on every tenant table', function () {
    $violations = DB::select(<<<'SQL'
        SELECT c.relname, c.relrowsecurity, c.relforcerowsecurity
        FROM pg_catalog.pg_class c
        JOIN pg_catalog.pg_namespace n ON n.oid = c.relnamespace
        JOIN pg_catalog.pg_attribute a ON a.attrelid = c.oid AND a.attname = 'tenant_id' AND NOT a.attisdropped
        WHERE n.nspname = 'public' AND c.relkind IN ('r', 'p')
          AND NOT (c.relrowsecurity AND c.relforcerowsecurity)
        SQL);
    $violations = array_values(array_filter($violations, fn (object $row): bool => ! in_array($row->relname, PLATFORM_TABLES_WITH_TENANT_ID, true)));

    expect($violations)->toBe([]);
});

it('gives every tenant table a restrictive tenant_isolation policy on app.tenant_id', function () {
    $missing = [];

    foreach (tenantTables() as $table) {
        $policy = DB::selectOne(<<<'SQL'
            SELECT p.polpermissive, p.polcmd,
                   pg_catalog.pg_get_expr(p.polqual, p.polrelid) AS using_expr,
                   pg_catalog.pg_get_expr(p.polwithcheck, p.polrelid) AS check_expr
            FROM pg_catalog.pg_policy p
            WHERE p.polrelid = ('public.' || ?)::regclass AND p.polname = 'tenant_isolation'
            SQL, [$table]);

        $ok = is_object($policy)
            && $policy->polpermissive === false
            && $policy->polcmd === '*'
            && str_contains((string) $policy->using_expr, "current_setting('app.tenant_id'")
            && str_contains((string) $policy->check_expr, "current_setting('app.tenant_id'")
            // The sub-select makes it an InitPlan: evaluated once and indexable (V5).
            && str_contains((string) $policy->using_expr, 'SELECT')
            && str_contains((string) $policy->check_expr, 'SELECT');

        if (! $ok) {
            $missing[] = $table;
        }
    }

    expect($missing)->toBe([]);
});

it('makes tenant_id NOT NULL and gives every tenant table a unique (tenant_id, id) key', function () {
    $violations = [];

    foreach (tenantTables() as $table) {
        $notNull = DB::selectOne(<<<'SQL'
            SELECT a.attnotnull FROM pg_catalog.pg_attribute a
            WHERE a.attrelid = ('public.' || ?)::regclass AND a.attname = 'tenant_id'
            SQL, [$table]);

        $compositeKey = DB::selectOne(<<<'SQL'
            SELECT 1 AS found
            FROM pg_catalog.pg_index i
            WHERE i.indrelid = ('public.' || ?)::regclass AND i.indisunique AND i.indpred IS NULL
              AND i.indnatts = 2
              AND (SELECT array_agg(a.attname::text ORDER BY k.ord)
                   FROM unnest(i.indkey::int2[]) WITH ORDINALITY AS k(attnum, ord)
                   JOIN pg_catalog.pg_attribute a ON a.attrelid = i.indrelid AND a.attnum = k.attnum)
                  = ARRAY['tenant_id', 'id']
            SQL, [$table]);

        if (! (is_object($notNull) && $notNull->attnotnull === true && $compositeKey !== null)) {
            $violations[] = $table;
        }
    }

    expect($violations)->toBe([]);
});

it('starts every unique key on a tenant table with tenant_id', function () {
    $violations = DB::select(<<<'SQL'
        SELECT c.relname AS table_name, ic.relname AS index_name
        FROM pg_catalog.pg_index i
        JOIN pg_catalog.pg_class c ON c.oid = i.indrelid
        JOIN pg_catalog.pg_class ic ON ic.oid = i.indexrelid
        JOIN pg_catalog.pg_namespace n ON n.oid = c.relnamespace
        JOIN pg_catalog.pg_attribute t ON t.attrelid = c.oid AND t.attname = 'tenant_id' AND NOT t.attisdropped
        JOIN pg_catalog.pg_attribute first ON first.attrelid = c.oid AND first.attnum = (i.indkey::int2[])[0]
        WHERE n.nspname = 'public' AND i.indisunique AND NOT i.indisprimary
          AND first.attname <> 'tenant_id'
        SQL);

    expect($violations)->toBe([]);
});

it('makes every foreign key between tenant tables include tenant_id', function () {
    $violations = DB::select(<<<'SQL'
        SELECT con.conname, src.relname AS from_table, dst.relname AS to_table
        FROM pg_catalog.pg_constraint con
        JOIN pg_catalog.pg_class src ON src.oid = con.conrelid
        JOIN pg_catalog.pg_class dst ON dst.oid = con.confrelid
        JOIN pg_catalog.pg_namespace n ON n.oid = src.relnamespace
        JOIN pg_catalog.pg_attribute st ON st.attrelid = src.oid AND st.attname = 'tenant_id' AND NOT st.attisdropped
        JOIN pg_catalog.pg_attribute dt ON dt.attrelid = dst.oid AND dt.attname = 'tenant_id' AND NOT dt.attisdropped
        WHERE n.nspname = 'public' AND con.contype = 'f'
          AND NOT (st.attnum = ANY (con.conkey))
        SQL);

    expect($violations)->toBe([]);
});
