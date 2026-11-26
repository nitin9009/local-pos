<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;

/*
 * Architecture test: the runtime role's exact rights (ADR 0006, ADR 0015).
 * Every table not listed here gets the default from the first migration:
 * SELECT, INSERT, UPDATE, DELETE. A change in either direction fails.
 */

const RUNTIME_DEFAULT = ['SELECT', 'INSERT', 'UPDATE', 'DELETE'];

const RUNTIME_EXCEPTIONS = [
    'migrations' => [],
    // Written only through public.platform_create_tenant/update_tenant.
    'tenants' => ['SELECT'],
    // Append-only.
    'audit_log' => ['SELECT', 'INSERT'],
    'platform_audit_log' => ['SELECT', 'INSERT'],
];

it('gives the runtime role exactly the expected rights on every table', function () {
    $tables = array_map(fn (object $row): string => (string) $row->relname, DB::select(<<<'SQL'
        SELECT c.relname FROM pg_catalog.pg_class c
        JOIN pg_catalog.pg_namespace n ON n.oid = c.relnamespace
        WHERE n.nspname = 'public' AND c.relkind IN ('r', 'p')
        ORDER BY c.relname
        SQL));

    expect($tables)->toContain('tenants', 'audit_log', 'platform_audit_log', 'companies');

    $mismatches = [];

    foreach ($tables as $table) {
        $actual = [];
        foreach (['SELECT', 'INSERT', 'UPDATE', 'DELETE', 'TRUNCATE', 'REFERENCES', 'TRIGGER'] as $privilege) {
            $has = DB::selectOne('SELECT has_table_privilege(?, ?) AS ok', ['public.'.$table, $privilege]);
            if ($has->ok === true) {
                $actual[] = $privilege;
            }
        }

        $expected = RUNTIME_EXCEPTIONS[$table] ?? RUNTIME_DEFAULT;

        if ($actual !== $expected) {
            $mismatches[$table] = ['expected' => $expected, 'actual' => $actual];
        }
    }

    expect($mismatches)->toBe([]);
});

it('lets only the runtime role call the tenant functions', function (string $signature) {
    $function = DB::selectOne(
        'SELECT p.proacl::text AS acl, p.prosecdef, p.proconfig::text AS config FROM pg_catalog.pg_proc p WHERE p.oid = ?::regprocedure',
        [$signature],
    );

    expect(DB::selectOne('SELECT has_function_privilege(?, ?) AS ok', [$signature, 'EXECUTE'])->ok)->toBeTrue()
        // An ACL entry for PUBLIC starts with "=" (no role name before it).
        ->and((string) $function->acl)->not->toMatch('/[{,]=X/')
        ->and($function->prosecdef)->toBeTrue()
        ->and((string) $function->config)->toContain('search_path=pg_catalog');
})->with([
    'create' => 'public.platform_create_tenant(uuid, text, jsonb)',
    'update' => 'public.platform_update_tenant(uuid, text, text, jsonb)',
]);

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
