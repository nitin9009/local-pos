<?php

declare(strict_types=1);

use App\Support\Decimal;
use App\Tax\TaxRates;
use Carbon\CarbonImmutable;

/*
 * Rates, factors and quantities are decimals in strings, never floats
 * (CLAUDE.md). Tax dates are calendar dates in India (ADR 0026 §3).
 */

it('reads plain non-negative decimals into one canonical form', function (string $input, ?string $expected) {
    expect(Decimal::parse($input, 3, 4))->toBe($expected);
})->with([
    ['18', '18'],
    ['018.000', '18'],
    [' 0.25 ', '0.25'],
    ['0', '0'],
    ['0.0000', '0'],
    ['100', '100'],
    ['12.5000', '12.5'],
    ['999.9999', '999.9999'],
    ['1000', null],
    ['1.00001', null],
    ['-1', null],
    ['1e2', null],
    ['.5', null],
    ['5.', null],
    ['', null],
    ['१८', null],
]);

it('compares decimals without floats', function (string $a, string $b, int $expected) {
    expect(Decimal::compare($a, $b))->toBe($expected);
})->with([
    ['100', '100.0000', 0],
    ['100.0001', '100', 1],
    ['99.9999', '100', -1],
    ['0.25', '0.3', -1],
    ['18', '5', 1],
    ['0.1', '0.10', 0],
]);

it('trims numeric values read from the database', function () {
    expect(Decimal::trim('18.0000'))->toBe('18')
        ->and(Decimal::trim('0.2500'))->toBe('0.25')
        ->and(Decimal::trim('1000.000000'))->toBe('1000')
        ->and(Decimal::isZero('0.0000'))->toBeTrue()
        ->and(Decimal::isZero('0.0001'))->toBeFalse();
});

it('takes tax dates as calendar dates in India', function () {
    expect(TaxRates::day('2025-09-22'))->toBe('2025-09-22')
        ->and(TaxRates::day(CarbonImmutable::parse('2025-09-21 18:29:59', 'UTC')))->toBe('2025-09-21')
        ->and(TaxRates::day(CarbonImmutable::parse('2025-09-21 18:30:00', 'UTC')))->toBe('2025-09-22')
        ->and(fn () => TaxRates::day('2025-9-22'))->toThrow(InvalidArgumentException::class)
        ->and(fn () => TaxRates::day('2025-02-29'))->toThrow(InvalidArgumentException::class)
        ->and(fn () => TaxRates::day('22-09-2025'))->toThrow(InvalidArgumentException::class);
});
