<?php

declare(strict_types=1);

use App\Models\TaxRateVersion;
use App\Pricing\TaxedPrice;

/*
 * A price with and without tax (ADR 0030 §5), at one version of its rate,
 * with no database.
 */

function rateVersion(string $rate, ?int $slab = null, ?string $above = null, string $cess = '0.0000'): TaxRateVersion
{
    return new TaxRateVersion(['rate' => $rate, 'cess_rate' => $cess, 'slab_threshold_paise' => $slab, 'rate_above' => $above]);
}

it('works out both sides of a price', function (int $paise, bool $includes, TaxRateVersion $version, ?int $with, ?int $without) {
    $price = TaxedPrice::of($paise, $includes, $version);

    expect($price->withPaise)->toBe($with)->and($price->withoutPaise)->toBe($without);
})->with([
    '₹105 with 5% is ₹100 without' => [10_500, true, fn () => rateVersion('5.0000'), 10_500, 10_000],
    '₹100 without 18% is ₹118 with' => [10_000, false, fn () => rateVersion('18.0000'), 11_800, 10_000],
    '₹450 with 5% is ₹428.57 without' => [45_000, true, fn () => rateVersion('5.0000'), 45_000, 42_857],
    'no tax' => [45_000, true, fn () => rateVersion('0.0000'), 45_000, 45_000],
    'a quarter of a percent' => [10_000, false, fn () => rateVersion('0.2500'), 10_025, 10_000],
    'cess on top' => [10_000, false, fn () => rateVersion('28.0000', cess: '12.0000'), 14_000, 10_000],
    'a price of nothing' => [0, true, fn () => rateVersion('18.0000'), 0, 0],
]);

it('takes a price slab by the value of a piece before tax', function (int $paise, bool $includes, string $factor, int $with, int $without) {
    $price = TaxedPrice::of($paise, $includes, rateVersion('5.0000', 250_000, '18.0000'), $factor);

    expect($price->withPaise)->toBe($with)->and($price->withoutPaise)->toBe($without);
})->with([
    '₹2,500 before tax is inside the slab' => [250_000, false, '1', 262_500, 250_000],
    '₹2,500.01 before tax is above it' => [250_001, false, '1', 295_001, 250_001],
    '₹2,625 with tax is ₹2,500 before: inside' => [262_500, true, '1', 262_500, 250_000],
    '₹2,950 with tax is ₹2,500 at 18%' => [295_000, true, '1', 295_000, 250_000],
    'a box of 10 at ₹20,000 is ₹2,000 a piece: inside' => [2_000_000, false, '10', 2_100_000, 2_000_000],
    'a box of 10 at ₹30,000 is ₹3,000 a piece: above' => [3_000_000, false, '10', 3_540_000, 3_000_000],
]);

it('gives only the side it knows when no version is in force', function () {
    $with = TaxedPrice::of(10_000, true, null);
    $without = TaxedPrice::of(10_000, false, null);

    expect([$with->withPaise, $with->withoutPaise])->toBe([10_000, null])
        ->and([$without->withPaise, $without->withoutPaise])->toBe([null, 10_000]);
});
