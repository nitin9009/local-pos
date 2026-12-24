<?php

declare(strict_types=1);

use App\Masters\DefaultMasters;
use App\Models\TaxRate;
use App\Support\Decimal;
use App\Tax\TaxRates;
use App\Tenancy\TenantContext;

/*
 * Which version of a tax rate is in force on a date, from the shared
 * fixture the counter's calculator reads too (tests/Fixtures/
 * tax-rate-versions.json): TaxRates::on in SQL, on the versions every
 * business is given.
 */

/** @return array<string, mixed> */
function taxRateVersionsFixture(): array
{
    return json_decode((string) file_get_contents(base_path('tests/Fixtures/tax-rate-versions.json')), true, flags: JSON_THROW_ON_ERROR);
}

it('lists the default masters’ own versions', function () {
    foreach (taxRateVersionsFixture()['rates'] as $key => $versions) {
        expect(DefaultMasters::TAX_RATES[$key][2])->toBe($versions);
    }
});

it('finds the version in force on each date as the fixture says', function () {
    $tenant = tenantWithRoles('Versions shop');

    app(TenantContext::class)->run($tenant, function () {
        foreach (taxRateVersionsFixture()['cases'] as $case) {
            $rate = TaxRate::query()->where('system_key', $case['rate'])->sole();
            $version = app(TaxRates::class)->on($rate, $case['date']);
            $found = $version === null ? null : [
                $version->effective_from->toDateString(),
                Decimal::trim($version->rate),
                $version->slab_threshold_paise,
                $version->rate_above === null ? null : Decimal::trim($version->rate_above),
            ];

            expect($found)->toBe($case['version'], $case['name']);
        }
    });
});
