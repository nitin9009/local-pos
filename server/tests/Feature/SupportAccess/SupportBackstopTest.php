<?php

declare(strict_types=1);

use App\Http\Middleware\SupportModeGuard;
use Illuminate\Support\Facades\DB;

/*
 * The read-only backstop itself (ADR 0024 §3), on PostgreSQL 10.
 *
 * Feature tests run inside one transaction, and SET SESSION
 * CHARACTERISTICS governs the transactions that start after it, so the
 * middleware tests (SupportAccessTest) prove the order and the reset. This
 * proves the effect, on a connection of its own, outside that transaction.
 */

it('makes the database refuse writes once READ ONLY is set, and accept them again after READ WRITE', function () {
    config(['database.connections.pgsql_backstop' => config('database.connections.pgsql')]);
    $connection = DB::connection('pgsql_backstop');
    $insert = fn () => $connection->insert('INSERT INTO public.cache (key, value, expiration) VALUES (?, ?, ?)', ['support-backstop-test', 'x', 0]);

    try {
        $connection->statement(SupportModeGuard::READ_ONLY);
        expectSqlState('25006', $insert, $connection);

        $connection->statement(SupportModeGuard::READ_WRITE);
        $connection->beginTransaction();
        $insert();
        $connection->rollBack();

        expect($connection->selectOne('SHOW default_transaction_read_only')->default_transaction_read_only)->toBe('off');
    } finally {
        DB::purge('pgsql_backstop');
    }
});
