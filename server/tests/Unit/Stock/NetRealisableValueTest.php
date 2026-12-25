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

it('gives the departed units’ share of a backdated write-down, pro rata by quantity', function () {
    // 10 held on the day, 6 now: 4 left, so 4/10 of ₹314.30 comes back.
    expect(NetRealisableValue::departedShare(31_430, 10_000, 6_000))->toBe(12_572)
        // All gone, or below zero now: the whole amount, with no paise lost.
        ->and(NetRealisableValue::departedShare(31_430, 10_000, 0))->toBe(31_430)
        ->and(NetRealisableValue::departedShare(31_430, 10_000, -2_000))->toBe(31_430)
        // More held now than then (bought since): none departed.
        ->and(NetRealisableValue::departedShare(31_430, 10_000, 12_000))->toBe(0)
        ->and(NetRealisableValue::departedShare(31_430, 10_000, 10_000))->toBe(0)
        // One of three: ₹104.77, half up.
        ->and(NetRealisableValue::departedShare(31_431, 3_000, 2_000))->toBe(10_477);

    expect(fn () => NetRealisableValue::departedShare(100, 0, 0))->toThrow(InvalidArgumentException::class);
});
