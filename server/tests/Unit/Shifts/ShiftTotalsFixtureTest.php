<?php

declare(strict_types=1);

use App\Shifts\ShiftTotals;

/*
 * What a shift's drawer and machines are expected to hold (ADR 0042 §3),
 * on the cases in tests/Fixtures/shift-totals.json. The counter app works
 * its close out on the same cases (store::shifts::Totals, A8-3a, ADR 0047
 * §19), in Rust rather than in the counter's TypeScript, so the file is
 * held to the app's tests here rather than in SharedFixturesTest.
 */

/**
 * @return list<array{name: string, float_paise: int, paid: array<string, int>, refunded: array<string, int>, cash_in_paise: int, cash_out_paise: int, expected: array{cash_paise: int, upi_paise: int, card_paise: int, credit_paise: int}}>
 */
function shiftTotalsCases(): array
{
    /** @var array{cases: list<array{name: string, float_paise: int, paid: array<string, int>, refunded: array<string, int>, cash_in_paise: int, cash_out_paise: int, expected: array{cash_paise: int, upi_paise: int, card_paise: int, credit_paise: int}}>} $file */
    $file = json_decode((string) file_get_contents(dirname(__DIR__, 2).'/Fixtures/shift-totals.json'), true, 64, JSON_THROW_ON_ERROR);

    return $file['cases'];
}

it('works each case out as the counter app does', function (array $case) {
    $totals = new ShiftTotals($case['float_paise'], $case['paid'], $case['refunded'], $case['cash_in_paise'], $case['cash_out_paise'], 0, 0, 0, 0, 0);

    expect([
        'cash_paise' => $totals->expectedCashPaise(),
        'upi_paise' => $totals->expectedUpiPaise(),
        'card_paise' => $totals->expectedCardPaise(),
        'credit_paise' => $totals->creditPaise(),
    ])->toBe($case['expected']);
})->with(fn (): array => array_combine(
    array_map(fn (array $case): string => $case['name'], shiftTotalsCases()),
    array_map(fn (array $case): array => [$case], shiftTotalsCases()),
));

it('is read by the counter app’s own tests', function () {
    $tests = (string) file_get_contents(dirname(__DIR__, 4).'/counter/src-tauri/src/store/shifts/tests.rs');

    expect($tests)->toContain('shift-totals.json');
});
