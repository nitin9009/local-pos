<?php

declare(strict_types=1);

use Illuminate\Database\Console\Migrations\FreshCommand;
use Illuminate\Database\Console\Migrations\RefreshCommand;
use Illuminate\Database\Console\Migrations\ResetCommand;
use Illuminate\Database\Console\Migrations\RollbackCommand;
use Illuminate\Database\Console\WipeCommand;

/*
 * The hosted database is shared by local development and staging, so these
 * commands are blocked unless DB_ALLOW_DESTRUCTIVE_COMMANDS=true (CLAUDE.md).
 * The test reads the flag instead of running the commands, so a failure can
 * never wipe the test database.
 */

it('blocks destructive database commands by default', function (string $command) {
    expect(config('database.allow_destructive_commands'))->toBeFalse();

    $prohibited = new ReflectionProperty($command, 'prohibitedFromRunning');

    expect($prohibited->getValue())->toBeTrue();
})->with([
    'migrate:fresh' => FreshCommand::class,
    'migrate:refresh' => RefreshCommand::class,
    'migrate:reset' => ResetCommand::class,
    'migrate:rollback' => RollbackCommand::class,
    'db:wipe' => WipeCommand::class,
]);
