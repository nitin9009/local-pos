<?php

declare(strict_types=1);

use App\Audit\AuditLogger;
use App\Models\Counter;
use App\Notices\Notices;
use App\Settings\DocumentNumbering;
use App\Settings\Settings;
use Carbon\CarbonImmutable;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\DatabaseManager;
use Mockery\MockInterface;

/*
 * DocumentNumbering refuses to issue a number outside a transaction: the
 * number must be taken and saved with its document, or given back with it.
 * Feature tests always run inside a transaction, so the connection is
 * stubbed here.
 */

/** @param int $level the stubbed connection's transaction level */
function numberingAtLevel(int $level, MockInterface&ConnectionInterface $connection): DocumentNumbering
{
    $connection->shouldReceive('transactionLevel')->andReturn($level);

    $db = Mockery::mock(DatabaseManager::class);
    $db->shouldReceive('connection')->andReturn($connection);

    // issue() refuses before it reads a setting, tells anyone or audits anything.
    $settings = (new ReflectionClass(Settings::class))->newInstanceWithoutConstructor();
    $notices = (new ReflectionClass(Notices::class))->newInstanceWithoutConstructor();
    $audit = (new ReflectionClass(AuditLogger::class))->newInstanceWithoutConstructor();

    return new DocumentNumbering($settings, $db, $notices, $audit);
}

afterEach(fn () => Mockery::close());

it('refuses to issue a number outside a transaction, before touching the database', function () {
    $connection = Mockery::mock(ConnectionInterface::class);
    $connection->shouldNotReceive('insert', 'selectOne', 'update', 'select', 'statement');

    expect(fn () => numberingAtLevel(0, $connection)->issue(new Counter, 'sales_invoice', CarbonImmutable::parse('2026-12-08')))
        ->toThrow(LogicException::class, 'inside the transaction that saves the document');
});

it('refuses a document type it doesn\'t know', function () {
    $connection = Mockery::mock(ConnectionInterface::class);
    $connection->shouldNotReceive('insert', 'selectOne', 'update', 'select', 'statement');

    expect(fn () => numberingAtLevel(1, $connection)->issue(new Counter, 'purchase_bill', CarbonImmutable::parse('2026-12-08')))
        ->toThrow(LogicException::class, 'Unknown document type [purchase_bill]');
});
