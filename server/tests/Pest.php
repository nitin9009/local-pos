<?php

declare(strict_types=1);

use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\MessageBag;
use Illuminate\Support\ViewErrorBag;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| Database
|--------------------------------------------------------------------------
|
| Tests run on PostgreSQL 10.23 as the runtime role, which can't create or
| drop tables (ADR 0006). CI migrates the schema once as the owner role
| before the suite, and every test runs in a transaction that is rolled
| back. Never use RefreshDatabase: it needs migrate:fresh, which is blocked.
|
*/

pest()->extend(TestCase::class)->use(DatabaseTransactions::class)->in('Feature');

/*
|--------------------------------------------------------------------------
| Helpers
|--------------------------------------------------------------------------
*/

/**
 * Runs $callback and fails when it issues more than $max database queries.
 *
 * Use it on list pages and API endpoints to catch N+1 queries. Every query
 * from India to the US East database costs latency (ADR 0001).
 *
 * @template T
 *
 * @param  Closure(): T  $callback
 * @return T
 */
function assertMaxQueries(int $max, Closure $callback): mixed
{
    $queries = [];
    $counting = true;

    DB::listen(function (QueryExecuted $query) use (&$queries, &$counting): void {
        if ($counting) {
            $queries[] = $query->sql;
        }
    });

    try {
        $result = $callback();
    } finally {
        $counting = false;
    }

    expect(count($queries))->toBeLessThanOrEqual(
        $max,
        sprintf("Expected at most %d queries, got %d:\n- %s", $max, count($queries), implode("\n- ", $queries)),
    );

    return $result;
}

/**
 * Runs $callback in a savepoint and fails unless PostgreSQL rejects it with
 * $sqlState, for example 42501 (row-level security or privilege), 23503
 * (foreign key) or 23505 (unique). The savepoint keeps the test's own
 * transaction usable after the error.
 */
function expectSqlState(string $sqlState, Closure $callback, ?ConnectionInterface $connection = null): void
{
    $connection ??= DB::connection();

    try {
        $connection->transaction(fn () => $callback());
    } catch (QueryException $e) {
        expect((string) $e->getCode())->toBe($sqlState, 'Unexpected SQLSTATE: '.$e->getMessage());

        return;
    }

    test()->fail("Expected the database to reject this with SQLSTATE {$sqlState}, but it succeeded.");
}

/**
 * The first validation error for $key in the current session, whichever
 * shape the session holds it in: an error bag, or a plain array.
 */
function sessionError(string $key): string
{
    $errors = session('errors');

    if ($errors instanceof ViewErrorBag || $errors instanceof MessageBag) {
        return (string) $errors->first($key);
    }

    if (! is_array($errors)) {
        return '';
    }

    $find = function (array $values) use (&$find, $key): ?string {
        foreach ($values as $name => $value) {
            if ($name === $key) {
                return is_array($value) ? (string) (array_values($value)[0] ?? '') : (string) $value;
            }
            if (is_array($value) && ($found = $find($value)) !== null) {
                return $found;
            }
        }

        return null;
    };

    return $find($errors) ?? '';
}
