<?php

declare(strict_types=1);

use App\Sales\InvoiceLineInput;
use App\Sales\InvoiceMath;
use App\Sales\LineTax;
use App\Sales\SlabBand;
use App\Sales\TaxTerms;

/*
 * The band above a price slab (ADR 0030 amendment of 22 Dec 2026). Its
 * lower edge must be where billing changes rate, so it is checked against
 * InvoiceMath itself.
 */

function sbLine(TaxTerms $terms, int $pricePaise): LineTax
{
    $tax = InvoiceMath::calculate([new InvoiceLineInput('1', $pricePaise, true, $terms)], false, null, 'none');

    return $tax->lines[0];
}

it('finds the apparel band: above ₹2,625 and up to ₹2,950', function (): void {
    $band = SlabBand::of(new TaxTerms('5', '0', 250_000, '18'));

    expect($band)->not->toBeNull()
        ->and($band?->lowerRate)->toBe('5')
        ->and($band?->higherRate)->toBe('18')
        ->and($band?->lowerUpToPaise)->toBe(262_500)
        ->and($band?->clearFromPaise)->toBe(295_001)
        ->and($band?->contains(262_500))->toBeFalse()
        ->and($band?->contains(262_501))->toBeTrue()
        ->and($band?->contains(280_000))->toBeTrue()
        ->and($band?->contains(295_000))->toBeTrue()
        ->and($band?->contains(295_001))->toBeFalse();

    // Billing agrees: 5% up to ₹2,625, 18% from a paisa above it. At
    // ₹2,950 the value before tax is ₹2,500, within the slab: the band.
    // A paisa more and the 18% value is above it.
    expect(sbLine(new TaxTerms('5', '0', 250_000, '18'), 262_500)->rate)->toBe('5')
        ->and(sbLine(new TaxTerms('5', '0', 250_000, '18'), 262_501)->rate)->toBe('18')
        ->and(sbLine(new TaxTerms('5', '0', 250_000, '18'), 295_000)->taxablePaise)->toBe(250_000)
        ->and(sbLine(new TaxTerms('5', '0', 250_000, '18'), 295_001)->taxablePaise)->toBe(250_001);
});

it('puts its lower edge where billing changes rate, cess and odd thresholds included', function (TaxTerms $terms): void {
    $band = SlabBand::of($terms);

    expect($band)->not->toBeNull();
    assert($band instanceof SlabBand);

    expect(sbLine($terms, $band->lowerUpToPaise)->rate)->toBe($band->lowerRate)
        ->and(sbLine($terms, $band->lowerUpToPaise + 1)->rate)->toBe($band->higherRate)
        ->and($band->clearFromPaise)->toBeGreaterThan($band->lowerUpToPaise + 1);
})->with([
    'footwear' => [new TaxTerms('5', '0', 250_000, '18')],
    'odd threshold' => [new TaxTerms('5', '0', 100_001, '18')],
    'with cess' => [new TaxTerms('12', '1', 99_999, '28')],
    'fractional rates' => [new TaxTerms('0.25', '0', 33_333, '3')],
]);

it('has no band without a slab, or with no rise above it', function (): void {
    expect(SlabBand::of(new TaxTerms('18')))->toBeNull()
        ->and(SlabBand::of(new TaxTerms('18', '0', 250_000, '18')))->toBeNull()
        ->and(SlabBand::of(new TaxTerms('18', '0', 250_000, '5')))->toBeNull();
});
