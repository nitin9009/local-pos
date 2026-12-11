<?php

declare(strict_types=1);

use App\Pricing\ListPrices;
use App\Pricing\PackPrice;
use App\Pricing\PriceResolver;
use App\Pricing\PriceSource;
use App\Pricing\ResolvedPrice;
use App\Pricing\VariantPrice;
use App\Support\Ratio;

/*
 * The price rules (ADR 0030 §3), on plain values with no database: these
 * run without one, which is the proof that PriceResolver asks for nothing.
 * The cases are JSON so the offline counter's version runs the same ones.
 */

/** @return array<string, array{array<string, mixed>}> */
function priceRules(): array
{
    $file = json_decode((string) file_get_contents(dirname(__DIR__, 2).'/Fixtures/price-rules.json'), true, flags: JSON_THROW_ON_ERROR);
    $cases = [];

    foreach ($file['cases'] as $case) {
        $cases[$case['name']] = [$case];
    }

    return $cases;
}

function resolveRule(array $case): ResolvedPrice
{
    $pack = $case['pack'] === null ? null : new PackPrice('pack-1', $case['pack']['factor'], $case['pack']['price']);
    $fixed = [];

    if (isset($case['list']['item'])) {
        $fixed['variant-1'][''] = $case['list']['item'];
    }

    if (isset($case['list']['pack'])) {
        $fixed['variant-1']['pack-1'] = $case['list']['pack'];
    }

    $list = $case['list'] === null ? null : new ListPrices('list-1', $case['list']['discount'], $case['list']['rupee'], $fixed);

    return PriceResolver::resolve(new VariantPrice('variant-1', $case['sale']), $pack, $list);
}

it('finds the price and where it came from', function (array $case) {
    expect(resolveRule($case)->toArray())->toBe([
        'price_paise' => $case['price'],
        'source' => $case['source'],
        'price_list_id' => $case['from_list'] ? 'list-1' : null,
        'normal_price_paise' => $case['normal'],
    ]);
})->with(priceRules());

it('has a case for every source', function () {
    $sources = array_values(array_unique(array_column(array_map(fn (array $case): array => $case[0], array_values(priceRules())), 'source')));

    expect($sources)->toEqualCanonicalizing(array_map(fn (PriceSource $source): string => $source->value, PriceSource::cases()));
});

it('never renames a source: invoice lines and offline counters store them', function () {
    expect(array_map(fn (PriceSource $source): string => $source->value, PriceSource::cases()))->toBe([
        'item_price',
        'pack_price',
        'item_price_times_pack',
        'list_item_price',
        'list_pack_price',
        'list_item_price_times_pack',
        'list_percentage',
    ]);

    foreach (priceRules() as [$case]) {
        expect(PriceSource::from($case['source'])->isFromList())->toBe($case['from_list']);
    }
});

it('keeps another variant’s or pack’s fixed price to itself', function () {
    $list = new ListPrices('list-1', null, false, ['variant-2' => ['' => 100, 'pack-2' => 900]]);

    expect(PriceResolver::resolve(new VariantPrice('variant-1', 500), null, $list)->pricePaise)->toBe(500)
        ->and(PriceResolver::resolve(new VariantPrice('variant-2', 500), null, $list)->pricePaise)->toBe(100)
        ->and(PriceResolver::resolve(new VariantPrice('variant-2', 500), new PackPrice('pack-1', '10', null), $list)->pricePaise)->toBe(1000)
        ->and(PriceResolver::resolve(new VariantPrice('variant-2', 500), new PackPrice('pack-2', '10', null), $list)->pricePaise)->toBe(900);
});

it('multiplies by a ratio exactly, half up, without overflowing', function () {
    expect(Ratio::halfUp(1, 1, 2))->toBe(1)
        ->and(Ratio::halfUp(1, 1, 3))->toBe(0)
        ->and(Ratio::halfUp(2, 1, 3))->toBe(1)
        ->and(Ratio::halfUp(0, 5, 7))->toBe(0)
        ->and(Ratio::halfUp(7, 0, 7))->toBe(0)
        // The product alone is beyond a 64-bit integer.
        ->and(Ratio::halfUp(99_999_999_999_99, 1_180_000, 1_000_000))->toBe(11_799_999_999_999)
        ->and(Ratio::halfUp(99_999_999_999_99, 999_999_999_999_999, 1000))->toBe(PHP_INT_MAX)
        ->and(fn () => Ratio::halfUp(-1, 1, 1))->toThrow(InvalidArgumentException::class)
        ->and(fn () => Ratio::halfUp(1, 1, 0))->toThrow(InvalidArgumentException::class);
});
