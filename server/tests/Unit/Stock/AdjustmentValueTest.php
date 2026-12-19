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
    foreach ([[0, 0], [-2_000, -18_000], [5_000, 0], [5_000, -10], [-1_000, 500]] as [$quantity, $value]) {
        expect(AdjustmentValue::of(true, $quantity, $value, 2_500, 9_000))->toBe([22_500, 'saved'])
            ->and(AdjustmentValue::of(false, $quantity, $value, 2_500, 9_000))->toBe([22_500, 'saved'])
            ->and(AdjustmentValue::of(true, $quantity, $value, 2_500, null))->toBeNull()
            ->and(AdjustmentValue::of(true, $quantity, $value, 2_500, 0))->toBeNull();
    }
});
