<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;

/*
 * ADR 0006: the application connects as a runtime role that can't bypass row
 * security and owns nothing, so it can't re-grant itself rights, disable
 * triggers or drop tables. The schema belongs to a separate owner role.
 */

it('uses a different role from the schema owner', function () {
    expect(config('database.connections.pgsql.username'))
        ->not->toBeEmpty()
        ->not->toBe(config('database.connections.pgsql_owner.username'));
});

it('connects as a role that is neither superuser nor exempt from row security', function () {
    $role = DB::selectOne('SELECT rolsuper, rolbypassrls FROM pg_roles WHERE rolname = current_user');

    expect($role->rolsuper)->toBeFalse()
        ->and($role->rolbypassrls)->toBeFalse();
});

it('connects as a role that owns no tables, views or sequences', function () {
    $owned = DB::select(<<<'SQL'
        SELECT c.relname
        FROM pg_class c
        JOIN pg_namespace n ON n.oid = c.relnamespace
        WHERE n.nspname = 'public'
          AND pg_has_role(current_user, c.relowner, 'USAGE')
        SQL);

    expect(array_column($owned, 'relname'))->toBe([]);
});

it('can read and write the tables the owner creates', function () {
    $rights = DB::selectOne(<<<'SQL'
        SELECT has_table_privilege('public.companies', 'SELECT') AS can_select,
               has_table_privilege('public.companies', 'INSERT') AS can_insert,
               has_table_privilege('public.companies', 'UPDATE') AS can_update,
               has_table_privilege('public.companies', 'DELETE') AS can_delete,
               has_table_privilege('public.companies', 'TRUNCATE') AS can_truncate
        SQL);

    expect((array) $rights)->toBe([
        'can_select' => true,
        'can_insert' => true,
        'can_update' => true,
        'can_delete' => true,
        'can_truncate' => false,
    ]);
});

it('has no rights on the migrations table', function () {
    $rights = DB::selectOne(<<<'SQL'
        SELECT has_table_privilege('public.migrations', 'SELECT, INSERT, UPDATE, DELETE, TRUNCATE') AS any_right
        SQL);

    expect($rights->any_right)->toBeFalse();
});

it('applies the session settings on connect', function () {
    $settings = DB::selectOne(<<<'SQL'
        SELECT current_setting('search_path') AS search_path,
               current_setting('statement_timeout') AS statement_timeout,
               current_setting('idle_in_transaction_session_timeout') AS idle_timeout,
               current_setting('TimeZone') AS time_zone
        SQL);

    expect((array) $settings)->toBe([
        'search_path' => 'public',
        'statement_timeout' => '30s',
        'idle_timeout' => '1min',
        'time_zone' => 'UTC',
    ]);
});
