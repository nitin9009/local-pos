<?php

declare(strict_types=1);

use App\Stock\AdjustmentValue;

/*
 * What a stock adjustment's line is worth (ADR 0032): the weighted average
 * of what is on hand, else the saved cost, else nothing (a rate is typed).
 */

it('values a move at the average of what is on hand, rounded half up once', function () {
    // 15 kg worth ₹1,275: 3 kg is ₹255.
    expect(AdjustmentValue::of(true, 15_000, 127_500, 3_000, 9_000))->toBe([25_500, 'average'])
        // 3 pieces worth ₹10: one is ₹3.33, rounded half up.
        ->and(AdjustmentValue::of(true, 3_000, 1_000, 1_000, null))->toBe([333, 'average'])
        ->and(AdjustmentValue::of(true, 3_000, 1_001, 1_500, null))->toBe([501, 'average'])
        // Found extra, with stock on hand: at its average too.
        ->and(AdjustmentValue::of(false, 3_000, 1_000, 6_000, 9_000))->toBe([2_000, 'average']);
});

it('takes the whole value with the whole quantity, and anything beyond it at the same average', function () {
    expect(AdjustmentValue::of(true, 2_000, 667, 2_000, null))->toBe([667, 'average'])
        // 10 kg worth ₹900, and 2 kg more at ₹90 a kg.
        ->and(AdjustmentValue::of(true, 10_000, 90_000, 12_000, null))->toBe([108_000, 'average'])
        // Never more than an int can hold.
        ->and(AdjustmentValue::of(true, 1, PHP_INT_MAX - 1, 3, null))->toBe([PHP_INT_MAX, 'average']);
});

it('uses the saved cost when nothing is on hand to average, and nothing when there is no saved cost', function () {
    // Below zero, writing off more still goes at the saved cost (finding it fills the hole, below).
    expect(AdjustmentValue::of(true, -2_000, -18_000, 2_500, 9_000))->toBe([22_500, 'saved']);

    foreach ([[0, 0], [5_000, 0], [5_000, -10], [-1_000, 500]] as [$quantity, $value]) {
        expect(AdjustmentValue::of(true, $quantity, $value, 2_500, 9_000))->toBe([22_500, 'saved'])
            ->and(AdjustmentValue::of(true, $quantity, $value, 2_500, null))->toBeNull()
            ->and(AdjustmentValue::of(true, $quantity, $value, 2_500, 0))->toBeNull();
    }

    foreach ([[0, 0], [5_000, 0], [5_000, -10]] as [$quantity, $value]) {
        expect(AdjustmentValue::of(false, $quantity, $value, 2_500, 9_000))->toBe([22_500, 'saved'])
            ->and(AdjustmentValue::correction(false, $quantity, $value, 2_500, 9_000))->toBe(0);
    }
});

it('fills a hole below zero at its own average, so stock back at zero is worth zero whatever the saved cost is now', function () {
    // 2 kg written off beyond what was on hand at ₹48 a kg: −2 kg, −₹96.
    // The saved cost has since gone up to ₹60 a kg.
    $value = AdjustmentValue::of(false, -2_000, -9_600, 2_000, 6_000);
    expect($value)->toBe([9_600, AdjustmentValue::AVERAGE])
        ->and(-2_000 + 2_000)->toBe(0)
        ->and(-9_600 + $value[0])->toBe(0);

    // A hole that doesn't divide evenly: −3 pcs worth −₹10.00.
    $first = AdjustmentValue::of(false, -3_000, -1_000, 1_000, 500);
    $second = AdjustmentValue::of(false, -2_000, -1_000 + ($first[0] ?? 0), 2_000, 500);
    expect($first)->toBe([333, AdjustmentValue::AVERAGE])
        ->and($second)->toBe([667, AdjustmentValue::AVERAGE]);
});

it('takes only the rest beyond the hole at the saved cost, or a typed rate', function () {
    // Overfilled: 2 kg fill the hole at ₹48, 3 kg more at the saved ₹60.
    expect(AdjustmentValue::of(false, -2_000, -9_600, 5_000, 6_000))->toBe([9_600 + 18_000, AdjustmentValue::AVERAGE_AND_SAVED])
        // No saved cost: the typed ₹250 for all 5 kg is ₹50 a kg, so 3 kg is ₹150.
        ->and(AdjustmentValue::of(false, -2_000, -9_600, 5_000, null, 25_000))->toBe([9_600 + 15_000, AdjustmentValue::AVERAGE_AND_TYPED])
        ->and(AdjustmentValue::of(false, -2_000, -9_600, 5_000, null))->toBeNull()
        ->and(AdjustmentValue::needsRate(false, -2_000, -9_600, 5_000, null))->toBeTrue();
});

it('fills part of a hole at its average, leaving the rest of the hole at the same average', function () {
    // 1 kg of a 4 kg hole worth −₹200.
    expect(AdjustmentValue::of(false, -4_000, -20_000, 1_000, 6_000))->toBe([5_000, AdjustmentValue::AVERAGE])
        // No rate is needed, even without a saved cost.
        ->and(AdjustmentValue::needsRate(false, -4_000, -20_000, 1_000, null))->toBeFalse()
        // Writing off from a hole still goes at the saved cost: there is nothing to average.
        ->and(AdjustmentValue::of(true, -4_000, -20_000, 1_000, 6_000))->toBe([6_000, AdjustmentValue::SAVED])
        // A hole with nothing taken out for it (sold without a cost): the
        // move fills it at nil, and the whole incoming cost corrects Cost of goods sold.
        ->and(AdjustmentValue::of(false, -4_000, 0, 1_000, 6_000))->toBe([0, AdjustmentValue::AVERAGE])
        ->and(AdjustmentValue::correction(false, -4_000, 0, 1_000, 6_000))->toBe(6_000);
});

/*
 * ADR 0040 §5: stock coming in while the branch is below zero corrects the
 * cost of what was taken out for the hole, in Cost of goods sold.
 */

it('corrects the cost of goods sold without a cost when stock comes in', function () {
    // Sold 2 pcs at nil (no cost known), then 5 pcs come in at ₹100.
    expect(AdjustmentValue::of(false, -2_000, 0, 5_000, 10_000))->toBe([30_000, AdjustmentValue::AVERAGE_AND_SAVED])
        ->and(AdjustmentValue::correction(false, -2_000, 0, 5_000, 10_000))->toBe(20_000)
        // The same at a typed ₹500 for the 5.
        ->and(AdjustmentValue::of(false, -2_000, 0, 5_000, null, 50_000))->toBe([30_000, AdjustmentValue::AVERAGE_AND_TYPED])
        ->and(AdjustmentValue::correction(false, -2_000, 0, 5_000, null, 50_000))->toBe(20_000);
});

it('corrects a stale average, up or down, and leaves nil with nil when the hole is filled exactly', function () {
    // −3 pcs worth −₹150 (a ₹50 average), then 5 come in at ₹80 (typed ₹400):
    // the 3 cost ₹240, ₹90 more than was taken out. 2 pcs left, worth ₹160.
    expect(AdjustmentValue::of(false, -3_000, -15_000, 5_000, null, 40_000))->toBe([31_000, AdjustmentValue::AVERAGE_AND_TYPED])
        ->and(AdjustmentValue::correction(false, -3_000, -15_000, 5_000, null, 40_000))->toBe(9_000)
        ->and(-15_000 + 31_000)->toBe(16_000);

    // −2 pcs worth −₹300, filled exactly at ₹100: ₹100 too much was taken out.
    expect(AdjustmentValue::of(false, -2_000, -30_000, 2_000, 10_000))->toBe([30_000, AdjustmentValue::AVERAGE])
        ->and(AdjustmentValue::correction(false, -2_000, -30_000, 2_000, 10_000))->toBe(-10_000)
        ->and(-30_000 + 30_000)->toBe(0);
});

it('corrects nothing going out, with no hole, or with no incoming value', function () {
    expect(AdjustmentValue::correction(true, -2_000, 0, 1_000, 10_000))->toBe(0)
        ->and(AdjustmentValue::correction(false, 2_000, 20_000, 1_000, 10_000))->toBe(0)
        // A move only filling the hole with no cost goes at the hole's average, as before.
        ->and(AdjustmentValue::of(false, -2_000, -9_600, 1_000, null))->toBe([4_800, AdjustmentValue::AVERAGE])
        ->and(AdjustmentValue::correction(false, -2_000, -9_600, 1_000, null))->toBe(0)
        ->and(AdjustmentValue::holeCorrection(-2_000, 0, 5_000, 50_000))->toBe(20_000)
        ->and(AdjustmentValue::holeCorrection(0, 0, 5_000, 50_000))->toBe(0);
});

it('takes a typed rate where it corrects a hole without a saved cost, and nowhere it isn’t used', function () {
    expect(AdjustmentValue::acceptsRate(false, -2_000, -9_600, 1_000, null))->toBeTrue()
        ->and(AdjustmentValue::acceptsRate(false, -2_000, -9_600, 1_000, 6_000))->toBeFalse()
        ->and(AdjustmentValue::acceptsRate(false, 2_000, 9_600, 1_000, null))->toBeFalse()
        ->and(AdjustmentValue::acceptsRate(true, -2_000, -9_600, 1_000, null))->toBeTrue()
        ->and(AdjustmentValue::acceptsRate(true, 2_000, 9_600, 1_000, null))->toBeFalse();
});
