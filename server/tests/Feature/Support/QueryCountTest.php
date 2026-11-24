<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\ExpectationFailedException;

it('passes and returns the result when the callback stays within the limit', function () {
    $rows = assertMaxQueries(1, fn () => DB::select('SELECT 1 AS one'));

    expect($rows[0]->one)->toBe(1);
});

it('fails when the callback runs more queries than allowed', function () {
    assertMaxQueries(1, function (): void {
        DB::select('SELECT 1');
        DB::select('SELECT 2');
    });
})->throws(ExpectationFailedException::class, 'Expected at most 1 queries, got 2');

it('ignores queries made after the callback returns', function () {
    assertMaxQueries(1, fn () => DB::select('SELECT 1'));

    DB::select('SELECT 2');
    DB::select('SELECT 3');

    expect(true)->toBeTrue();
});
