<?php

declare(strict_types=1);

use App\Tax\TaxRateLabels;

/*
 * A tax rate as the item form lists it (rateOption in item.tsx): the name,
 * with today's rate in brackets unless the name already says it. Imports
 * accept the same label.
 */
it('adds today’s rate unless the name says it', function (string $name, ?string $rate, string $label) {
    expect(TaxRateLabels::label($name, $rate))->toBe($label);
})->with([
    ['GST 5%', '5%', 'GST 5%'],
    ['GST 0.25%', '0.25%', 'GST 0.25%'],
    ['Exempt', '0%', 'Exempt (0%)'],
    ['Garments', '5%', 'Garments (5%)'],
    // 25% doesn't say 5%.
    ['GST 25%', '5%', 'GST 25% (5%)'],
    ['Apparel 5% / 18%', '5% / 18%', 'Apparel 5% / 18%'],
    ['Apparel', '5% / 18%', 'Apparel (5% / 18%)'],
    // The built-in slab rate's name says both rates (the Items list showed them twice).
    ['Apparel (5% up to ₹2,500 a piece, 18% above)', '5% / 18%', 'Apparel (5% up to ₹2,500 a piece, 18% above)'],
    ['Exempt', null, 'Exempt'],
]);
