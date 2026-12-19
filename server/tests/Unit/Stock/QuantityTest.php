<?php

declare(strict_types=1);

use App\Stock\Quantity;

/*
 * Stock quantities as whole thousandths (ADR 0032), so running balances
 * add up exactly.
 */

it('reads quantities as PostgreSQL and its sums return them, signed', function (string $value, int $milli) {
    expect(Quantity::toMilli($value))->toBe($milli);
})->with([
    ['12.500', 12_500],
    ['12.5', 12_500],
    ['3', 3_000],
    ['-0.25', -250],
    ['-110.000', -110_000],
    ['0', 0],
    ['0.001', 1],
    [' 7 ', 7_000],
]);

it('writes thousandths without trailing zeros', function (int $milli, string $value) {
    expect(Quantity::fromMilli($milli))->toBe($value);
})->with([
    [12_500, '12.5'],
    [3_000, '3'],
    [-250, '-0.25'],
    [-7_000, '-7'],
    [0, '0'],
    [1, '0.001'],
    [123_456_789, '123456.789'],
]);

it('refuses anything that is not a quantity', function (string $value) {
    expect(fn () => Quantity::toMilli($value))->toThrow(InvalidArgumentException::class);
})->with(['', 'abc', '1,5', '--1', '1e3', '.5']);
