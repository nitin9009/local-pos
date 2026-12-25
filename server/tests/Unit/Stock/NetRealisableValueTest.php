<?php

declare(strict_types=1);

use App\Sales\TaxTerms;
use App\Stock\NetRealisableValue;

/*
 * The arithmetic of a write-down to net realisable value (ADR 0032
 * amendment of 25 Dec 2026, #121): pure, so the page and the books agree.
 */

it('takes GST out of a price that includes it, as InvoiceMath does, slab and cess too', function () {
    // ₹80 with 5% GST: ₹76.19 without it.
    expect(NetRealisableValue::priceWithoutTax(8_000, true, new TaxTerms('5')))->toBe(7_619)
        // A price without tax, or a supply without GST, is the price itself.
        ->and(NetRealisableValue::priceWithoutTax(8_000, false, new TaxTerms('5')))->toBe(8_000)
        ->and(NetRealisableValue::priceWithoutTax(8_000, true, null))->toBe(8_000)
        // GST at 28% and cess at 12%: ₹140 is ₹100 before both.
        ->and(NetRealisableValue::priceWithoutTax(14_000, true, new TaxTerms('28', '12')))->toBe(10_000)
        // A slab: ₹1,120 at 5% is above ₹1,000, so the rate is 18%.
        ->and(NetRealisableValue::priceWithoutTax(112_000, true, new TaxTerms('5', '0', 100_000, '18')))->toBe(94_915);

    expect(fn () => NetRealisableValue::priceWithoutTax(-1, true, null))->toThrow(InvalidArgumentException::class);
});

it('takes a selling cost as an amount or a share of the price, and never offers NRV below nil', function () {
    expect(NetRealisableValue::sellingCost(7_619, null, '10'))->toBe(762)
        ->and(NetRealisableValue::sellingCost(7_619, null, '2.5'))->toBe(190)
        ->and(NetRealisableValue::sellingCost(7_619, 1_500, null))->toBe(1_500)
        ->and(NetRealisableValue::sellingCost(7_619, null, null))->toBe(0)
        ->and(NetRealisableValue::offered(7_619, 762))->toBe(6_857)
        ->and(NetRealisableValue::offered(500, 762))->toBe(0);
});

it('writes down the value held less NRV times the quantity held, half up to the paisa', function () {
    // 10 pieces worth ₹1,000, NRV ₹68.57 a piece: ₹685.70, so ₹314.30 down.
    expect(NetRealisableValue::worth(6_857, 10_000))->toBe(68_570)
        ->and(NetRealisableValue::worth(6_857, 1_500))->toBe(10_286)
        ->and(NetRealisableValue::writeDown(100_000, 10_000, 6_857))->toBe(31_430)
        // NRV at or above cost: nothing to write down.
        ->and(NetRealisableValue::writeDown(100_000, 10_000, 10_000))->toBe(0)
        ->and(NetRealisableValue::writeDown(100_000, 10_000, 12_000))->toBe(-20_000);
});

it('picks the moves out after a day and through another', function () {
    $outflows = [['2026-12-20', 1_000, 10_000], ['2026-12-23', 2_000, 9_000], ['2026-12-25', 500, 7_000], ['2026-12-26', 100, 6_500]];

    expect(NetRealisableValue::between($outflows, '2026-12-20', '2026-12-25'))->toBe([[2_000, 9_000], [500, 7_000]])
        ->and(NetRealisableValue::between($outflows, '2026-12-25', '2026-12-25'))->toBe([])
        ->and(NetRealisableValue::between([], '2026-12-01', '2026-12-25'))->toBe([]);
});

it('gives the departed units’ share of a backdated run as weighted average took it out, move by move', function () {
    // 10 held on the day, 4 out since: 4/10 of ₹314.30 left at the old value.
    expect(NetRealisableValue::departedShare(31_430, [[4_000, 10_000]]))->toBe(12_572)
        // All gone, or more than there was: the whole amount, with no paise lost.
        ->and(NetRealisableValue::departedShare(31_430, [[10_000, 10_000]]))->toBe(31_430)
        ->and(NetRealisableValue::departedShare(31_430, [[12_000, 10_000]]))->toBe(31_430)
        // Nothing out since: nothing departed, however much came in.
        ->and(NetRealisableValue::departedShare(31_430, []))->toBe(0)
        // 10 bought after the day, then 15 of the 20 out: 3/4 departed, not 5/10.
        ->and(NetRealisableValue::departedShare(31_430, [[15_000, 20_000]]))->toBe(23_573)
        // Two moves: 4 of 10, then 3 of 6.
        ->and(NetRealisableValue::departedShare(31_430, [[4_000, 10_000], [3_000, 6_000]]))->toBe(22_001)
        // One of three: ₹104.77, half up.
        ->and(NetRealisableValue::departedShare(31_431, [[1_000, 3_000]]))->toBe(10_477);

    expect(NetRealisableValue::surviving(31_430, [[4_000, 10_000], [3_000, 6_000]]))->toBe(9_429)
        ->and(NetRealisableValue::surviving(0, [[1_000, 3_000]]))->toBe(0);
});

it('leaves to write back what is left of a write-down, less its write-backs, each followed through the moves out since its day', function () {
    // Staging: ₹314.30 on 10 pieces on 22 Dec, ₹114.30 written back on
    // 23 Dec, then 4 of the 10 sold: 6/10 of each is left, ₹120.
    expect(NetRealisableValue::leftToWriteBack(31_430, [[4_000, 10_000]], [[11_430, [[4_000, 10_000]]]]))->toBe(12_000)
        // Nothing out, nothing written back: all of it.
        ->and(NetRealisableValue::leftToWriteBack(31_430, [], []))->toBe(31_430)
        // 10 bought since, then 15 of the 20 out: only a quarter is still in stock.
        ->and(NetRealisableValue::leftToWriteBack(31_430, [[15_000, 20_000]], []))->toBe(7_857)
        // Written back in full, or more by rounding: nothing, never below nil.
        ->and(NetRealisableValue::leftToWriteBack(31_430, [], [[31_430, []]]))->toBe(0)
        ->and(NetRealisableValue::leftToWriteBack(100, [], [[150, []]]))->toBe(0);
});

it('writes back the rise of NRV over the value held, at most what is left, never below nil', function () {
    // 10 pieces worth ₹685.70, NRV now ₹80: ₹114.30 back.
    expect(NetRealisableValue::writeBack(68_570, 10_000, 8_000, 31_430))->toBe(11_430)
        // 6 pieces worth ₹480 at NRV ₹120 would rise ₹240, but ₹120 is left: back to cost.
        ->and(NetRealisableValue::writeBack(48_000, 6_000, 12_000, 12_000))->toBe(12_000)
        // NRV not above the value: nothing.
        ->and(NetRealisableValue::writeBack(15_000, 5_000, 3_000, 10_000))->toBe(0)
        ->and(NetRealisableValue::writeBack(15_000, 5_000, 2_500, 10_000))->toBe(0)
        // Nothing left: nothing, whatever the NRV.
        ->and(NetRealisableValue::writeBack(15_000, 5_000, 9_000, 0))->toBe(0);
});
