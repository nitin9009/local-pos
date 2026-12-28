<?php

declare(strict_types=1);

use App\Masters\DefaultMasters;
use Illuminate\Support\Facades\App;

/*
 * The counter app shows a unit's symbol as the server does, through
 * packages/ui's unitShown and unitPerShown (A4-1b). Both sides read
 * tests/Fixtures/unit-symbols.json: this holds it to DefaultMasters, and a
 * new default unit fails here until the file, and the TypeScript, follow.
 */

/** @return array{cases: list<array{about: string, system_key: string|null, symbol: string, shown: string, per_shown: string}>} */
function unitSymbolsFixture(): array
{
    /** @var array{cases: list<array{about: string, system_key: string|null, symbol: string, shown: string, per_shown: string}>} */
    return json_decode((string) file_get_contents(dirname(__DIR__, 2).'/Fixtures/unit-symbols.json'), true, 8, JSON_THROW_ON_ERROR);
}

it('shows each case as DefaultMasters does, in English', function (array $case) {
    App::setLocale('en');

    expect(DefaultMasters::shownSymbol($case['system_key'], $case['symbol']))->toBe($case['shown'])
        ->and(DefaultMasters::shownPerSymbol($case['system_key'], $case['symbol']))->toBe($case['per_shown']);
})->with(fn (): array => array_map(fn (array $case): array => [$case], unitSymbolsFixture()['cases']));

it('has a case for every default unit and its singular', function () {
    $covered = array_map(fn (array $case): string => $case['system_key'].':'.$case['symbol'], unitSymbolsFixture()['cases']);

    foreach (DefaultMasters::UNITS as $key => [, $symbol]) {
        expect($covered)->toContain($key.':'.$symbol);
    }

    $singulars = [];
    foreach (unitSymbolsFixture()['cases'] as $case) {
        if ($case['system_key'] !== null && $case['shown'] !== $case['per_shown']) {
            $singulars[$case['system_key']] = $case['per_shown'];
        }
    }
    expect($singulars)->toBe(DefaultMasters::UNIT_SINGULAR_SYMBOLS);
});
