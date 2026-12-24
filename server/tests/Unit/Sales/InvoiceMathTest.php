<?php

declare(strict_types=1);

use App\Sales\Discount;
use App\Sales\InvoiceLineInput;
use App\Sales\InvoiceMath;
use App\Sales\InvoiceTax;
use App\Sales\LineTax;
use App\Sales\TaxTerms;

/*
 * The invoice tax rules (ADR 0036), on plain values with no database:
 * these run without one, which is the proof that InvoiceMath asks for
 * nothing. The cases are JSON so the counter's calculator runs the same.
 */

/** @return array<string, array{array<string, mixed>}> */
function invoiceTaxCases(): array
{
    $file = json_decode((string) file_get_contents(dirname(__DIR__, 2).'/Fixtures/invoice-tax.json'), true, flags: JSON_THROW_ON_ERROR);
    $cases = [];

    foreach ($file['cases'] as $case) {
        $cases[$case['name']] = [$case];
    }

    return $cases;
}

/** @param  array{basis_points?: int, paise?: int}|null  $discount */
function imDiscount(?array $discount): ?Discount
{
    return match (true) {
        $discount === null => null,
        isset($discount['basis_points']) => Discount::percent($discount['basis_points']),
        default => Discount::amount((int) ($discount['paise'] ?? 0)),
    };
}

/** @param  array<string, mixed>  $case */
function imCalculate(array $case): InvoiceTax
{
    $lines = array_map(fn (array $line): InvoiceLineInput => new InvoiceLineInput(
        quantity: $line['quantity'],
        unitPricePaise: $line['price'],
        pricesIncludeTax: $line['includes_tax'],
        terms: new TaxTerms($line['terms']['rate'], $line['terms']['cess'], $line['terms']['slab_threshold'], $line['terms']['rate_above']),
        factor: $line['factor'],
        discount: imDiscount($line['discount']),
        taxKind: $line['tax_kind'],
    ), $case['lines']);

    return InvoiceMath::calculate($lines, $case['inter_state'], imDiscount($case['bill_discount']), $case['rounding']);
}

/** @return array<string, int|string> */
function imLine(LineTax $tax): array
{
    return [
        'gross' => $tax->grossPaise,
        'line_discount' => $tax->lineDiscountPaise,
        'bill_discount' => $tax->billDiscountPaise,
        'taxable' => $tax->taxablePaise,
        'rate' => $tax->rate,
        'cess_rate' => $tax->cessRate,
        'cgst' => $tax->cgstPaise,
        'sgst' => $tax->sgstPaise,
        'igst' => $tax->igstPaise,
        'cess' => $tax->cessPaise,
        'total' => $tax->totalPaise,
        'tax_kind' => $tax->taxKind,
    ];
}

it('passes every shared case', function (array $case) {
    $tax = imCalculate($case);

    expect([
        'lines' => array_map(imLine(...), $tax->lines),
        'gross' => $tax->grossPaise,
        'discount' => $tax->discountPaise,
        'taxable' => $tax->taxablePaise,
        'exempt' => $tax->exemptPaise,
        'nil_rated' => $tax->nilRatedPaise,
        'non_gst' => $tax->nonGstPaise,
        'cgst' => $tax->cgstPaise,
        'sgst' => $tax->sgstPaise,
        'igst' => $tax->igstPaise,
        'cess' => $tax->cessPaise,
        'before_rounding' => $tax->beforeRoundingPaise,
        'round_off' => $tax->roundOffPaise,
        'total' => $tax->totalPaise,
    ])->toBe($case['expect']);
})->with(invoiceTaxCases());

it('keeps every case in balance: lines add up, and a price that includes tax keeps its total', function (array $case) {
    $tax = imCalculate($case);

    foreach ($tax->lines as $index => $line) {
        expect($line->totalPaise)->toBe($line->taxablePaise + $line->cgstPaise + $line->sgstPaise + $line->igstPaise + $line->cessPaise)
            ->and($line->cgstPaise)->toBe($line->sgstPaise);

        if ($case['lines'][$index]['includes_tax']) {
            expect($line->totalPaise)->toBe($line->grossPaise - $line->lineDiscountPaise - $line->billDiscountPaise);
        }
    }

    // Taxable and the values without GST make up the lines' values.
    expect($tax->taxablePaise + $tax->exemptPaise + $tax->nilRatedPaise + $tax->nonGstPaise)
        ->toBe(array_sum(array_map(fn (LineTax $line): int => $line->taxablePaise, $tax->lines)));

    expect($tax->totalPaise)->toBe($tax->beforeRoundingPaise + $tax->roundOffPaise)
        ->and($tax->discountPaise)->toBe(array_sum(array_map(fn (LineTax $line): int => $line->lineDiscountPaise + $line->billDiscountPaise, $tax->lines)));
})->with(invoiceTaxCases());

it('rounds the bill’s total half up to the step', function (int $paise, string $rounding, int $total) {
    expect(InvoiceMath::round($paise, $rounding))->toBe($total);
})->with(function (): array {
    $file = json_decode((string) file_get_contents(dirname(__DIR__, 2).'/Fixtures/invoice-tax.json'), true, flags: JSON_THROW_ON_ERROR);

    return array_map(fn (array $case): array => [$case['paise'], $case['rounding'], $case['total']], $file['rounding']);
});

it('shares out a discount exactly, by value, the earlier line first on a tie', function () {
    expect(InvoiceMath::allocate(100, [1000, 1000, 1000]))->toBe([34, 33, 33])
        ->and(InvoiceMath::allocate(2, [1, 1, 1]))->toBe([1, 1, 0])
        ->and(InvoiceMath::allocate(10, [0, 5, 0]))->toBe([0, 10, 0])
        ->and(InvoiceMath::allocate(0, [5, 5]))->toBe([0, 0])
        ->and(array_sum(InvoiceMath::allocate(997, [333, 1, 4_999_999, 17])))->toBe(997);
});

it('values one piece over the quantity and the pack', function () {
    expect(InvoiceMath::pieceValue(480_000, '2', '1'))->toBe(240_000)
        ->and(InvoiceMath::pieceValue(600_000, '1', '3'))->toBe(200_000)
        ->and(InvoiceMath::pieceValue(1_000, '3', '1'))->toBe(333);
});

it('refuses what no invoice can hold', function (Closure $calculate) {
    expect($calculate)->toThrow(InvalidArgumentException::class);
})->with([
    'no lines' => [fn () => InvoiceMath::calculate([], false, null, '1.00')],
    'no quantity' => [fn () => InvoiceMath::calculate([new InvoiceLineInput('0', 100, false, new TaxTerms('5'))], false, null, '1.00')],
    'a negative price' => [fn () => InvoiceMath::calculate([new InvoiceLineInput('1', -1, false, new TaxTerms('5'))], false, null, '1.00')],
    'a line discount above its value' => [fn () => InvoiceMath::calculate([new InvoiceLineInput('1', 100, false, new TaxTerms('5'), discount: Discount::amount(101))], false, null, '1.00')],
    'a bill discount above its value' => [fn () => InvoiceMath::calculate([new InvoiceLineInput('1', 100, false, new TaxTerms('5'))], false, Discount::amount(101), '1.00')],
    'an unknown rounding' => [fn () => InvoiceMath::calculate([new InvoiceLineInput('1', 100, false, new TaxTerms('5'))], false, null, '0.10')],
    'prices with and without tax on one bill' => [fn () => InvoiceMath::calculate([new InvoiceLineInput('1', 100, true, new TaxTerms('5')), new InvoiceLineInput('1', 100, false, new TaxTerms('5'))], false, null, '1.00')],
    'a rate on an exempt line' => [fn () => InvoiceMath::calculate([new InvoiceLineInput('1', 100, false, new TaxTerms('5'), taxKind: 'exempt')], false, null, '1.00')],
    'cess on a nil-rated line' => [fn () => InvoiceMath::calculate([new InvoiceLineInput('1', 100, false, new TaxTerms('0', '1'), taxKind: 'nil_rated')], false, null, '1.00')],
    'an unknown tax kind' => [fn () => InvoiceMath::calculate([new InvoiceLineInput('1', 100, false, new TaxTerms('0'), taxKind: 'zero_rated')], false, null, '1.00')],
    'a percentage above 100' => [fn () => Discount::percent(10_001)],
    'a slab without its rate' => [fn () => new TaxTerms('5', '0', 250_000, null)],
]);
