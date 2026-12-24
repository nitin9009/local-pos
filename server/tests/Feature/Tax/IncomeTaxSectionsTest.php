<?php

declare(strict_types=1);

use App\Tax\IncomeTaxSections;

/*
 * Which Income-tax Act section a warning cites, by the transaction's day
 * (ADR 0044 amendment D1): the 2025 Act from 1 April 2026, the 1961 Act
 * before. The counter's copy reads the same cases
 * (resources/js/test/calc/calculators.test.ts).
 */

/** @return array{from_2025_act: string, sections: array<string, array{0: string, 1: string|null}>, cases: list<array{name: string, provision: string, day: string, act: int, number: string|null}>} */
function itsFixture(): array
{
    return json_decode((string) file_get_contents(dirname(__DIR__, 2).'/Fixtures/income-tax-sections.json'), true, flags: JSON_THROW_ON_ERROR);
}

it('holds the same table as income-tax-sections.json', function () {
    expect(IncomeTaxSections::SECTIONS)->toBe(itsFixture()['sections'])
        ->and(IncomeTaxSections::ACT_2025_FROM)->toBe(itsFixture()['from_2025_act']);
});

it('cites each section by the Act of its day', function (string $provision, string $day, int $act, ?string $number) {
    expect(IncomeTaxSections::act($day))->toBe($act)
        ->and(IncomeTaxSections::number($provision, $day))->toBe($number);
})->with(fn (): array => array_combine(
    array_column(itsFixture()['cases'], 'name'),
    array_map(fn (array $case): array => [$case['provision'], $case['day'], $case['act'], $case['number']], itsFixture()['cases']),
));

it('names a section with its Act, and the Act alone while its number is to be confirmed', function () {
    expect(IncomeTaxSections::cite(IncomeTaxSections::LOAN_REPAID_IN_CASH, '2026-03-31'))->toBe('s.269T of the Income-tax Act, 1961')
        ->and(IncomeTaxSections::cite(IncomeTaxSections::LOAN_REPAID_IN_CASH, '2026-04-01'))->toBe('s.188 of the Income-tax Act, 2025')
        ->and(IncomeTaxSections::cite(IncomeTaxSections::DEEMED_DIVIDEND, '2026-03-31'))->toBe('s.2(22)(e) of the Income-tax Act, 1961')
        ->and(IncomeTaxSections::cite(IncomeTaxSections::DEEMED_DIVIDEND, '2026-04-01'))->toBe('the Income-tax Act, 2025');

    app()->setLocale('hi');

    expect(IncomeTaxSections::cite(IncomeTaxSections::LOAN_REPAID_IN_CASH, '2026-04-01'))->toBe('इनकम टैक्स एक्ट, 2025 की धारा 188')
        ->and(IncomeTaxSections::cite(IncomeTaxSections::CASH_EXPENSE, '2026-04-01'))->toBe('इनकम टैक्स एक्ट, 2025');
});

it('refuses a provision it doesn’t know', function () {
    IncomeTaxSections::number('cash_gift', '2026-04-01');
})->throws(InvalidArgumentException::class);
