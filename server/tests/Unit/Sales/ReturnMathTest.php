<?php

declare(strict_types=1);

use App\Sales\CreditNoteCutoff;
use App\Sales\ReturnLineInput;
use App\Sales\ReturnLineTax;
use App\Sales\ReturnMath;
use App\Stock\Quantity;

/*
 * The credit note rules (ADR 0041 §2), on plain values with no database:
 * these run without one, which is the proof that ReturnMath asks for
 * nothing. The cases are JSON so the counter's calculator runs the same.
 */

/** @return array<string, array{array<string, mixed>}> */
function creditNoteTaxCases(): array
{
    $file = json_decode((string) file_get_contents(dirname(__DIR__, 2).'/Fixtures/credit-note-tax.json'), true, flags: JSON_THROW_ON_ERROR);
    $cases = [];

    foreach ($file['cases'] as $case) {
        $cases[$case['name']] = [$case];
    }

    return $cases;
}

/** @param  array<string, mixed>  $line */
function rmInput(array $line): ReturnLineInput
{
    return new ReturnLineInput(
        soldQuantity: $line['sold'],
        returnedBefore: $line['returned_before'],
        quantity: $line['quantity'],
        taxKind: $line['tax_kind'],
        pricesIncludeTax: $line['includes_tax'],
        grossPaise: $line['gross'],
        lineDiscountPaise: $line['line_discount'],
        billDiscountPaise: $line['bill_discount'],
        taxablePaise: $line['taxable'],
        cgstPaise: $line['cgst'],
        sgstPaise: $line['sgst'],
        igstPaise: $line['igst'],
        cessPaise: $line['cess'],
    );
}

it('passes every shared case', function (array $case) {
    $tax = ReturnMath::calculate(
        array_map(rmInput(...), $case['lines']),
        $case['rounding'],
        $case['reduces_gst'],
        $case['credited_before'],
        $case['refunded_before'],
        $case['completes'],
        $case['invoice_total'],
    );

    expect([
        'lines' => array_map(fn (ReturnLineTax $line): array => [
            'quantity' => $line->quantity,
            'tax_kind' => $line->taxKind,
            'gross' => $line->grossPaise,
            'line_discount' => $line->lineDiscountPaise,
            'bill_discount' => $line->billDiscountPaise,
            'taxable' => $line->taxablePaise,
            'cgst' => $line->cgstPaise,
            'sgst' => $line->sgstPaise,
            'igst' => $line->igstPaise,
            'cess' => $line->cessPaise,
            'total' => $line->totalPaise,
        ], $tax->lines),
        'totals' => [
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
            'round_off' => $tax->roundOffPaise,
            'total' => $tax->totalPaise,
        ],
    ])->toBe($case['expect']);
})->with(creditNoteTaxCases());

it('adds every return of a line up to the line exactly, however it is split', function () {
    // 7 kg sold at ₹123.45 a kg with odd discounts: back in parts of 0.4, 2.333, 1, 3.267 kg.
    $line = ['sold' => '7', 'tax_kind' => 'taxable', 'includes_tax' => true, 'gross' => 86415, 'line_discount' => 4321, 'bill_discount' => 777, 'taxable' => 77445, 'cgst' => 1936, 'sgst' => 1936, 'igst' => 0, 'cess' => 0];
    $done = '0';
    $sums = array_fill_keys(['gross', 'line_discount', 'bill_discount', 'taxable', 'cgst', 'total'], 0);

    foreach (['0.4', '2.333', '1', '3.267'] as $part) {
        $tax = ReturnMath::calculate([rmInput([...$line, 'returned_before' => $done, 'quantity' => $part])], 'none', true, 0, 0, false, 0);
        $one = $tax->lines[0];
        $sums['gross'] += $one->grossPaise;
        $sums['line_discount'] += $one->lineDiscountPaise;
        $sums['bill_discount'] += $one->billDiscountPaise;
        $sums['taxable'] += $one->taxablePaise;
        $sums['cgst'] += $one->cgstPaise;
        $sums['total'] += $one->totalPaise;
        $done = Quantity::fromMilli(Quantity::toMilli($done) + Quantity::toMilli($part));
    }

    expect($sums)->toBe(['gross' => 86415, 'line_discount' => 4321, 'bill_discount' => 777, 'taxable' => 77445, 'cgst' => 1936, 'total' => 81317]);
});

it('refuses more than is left of a line', function () {
    ReturnMath::calculate([rmInput(['sold' => '2', 'returned_before' => '1.5', 'quantity' => '1', 'tax_kind' => 'exempt', 'includes_tax' => true, 'gross' => 100, 'line_discount' => 0, 'bill_discount' => 0, 'taxable' => 100, 'cgst' => 0, 'sgst' => 0, 'igst' => 0, 'cess' => 0])], 'none', true, 0, 0, false, 100);
})->throws(InvalidArgumentException::class);

it('reduces GST through 30 November after the invoice’s year, or the annual return’s date if earlier (s.34(2))', function () {
    // An invoice of 2026-27: its year ends on 31 March 2027.
    expect(CreditNoteCutoff::lastDay('2027-03-31', null))->toBe('2027-11-30')
        ->and(CreditNoteCutoff::reducesGst('2027-11-30', '2027-03-31', null))->toBeTrue()
        ->and(CreditNoteCutoff::reducesGst('2027-12-01', '2027-03-31', null))->toBeFalse()
        // The annual return filed on 15 September 2027: the day itself still reduces GST.
        ->and(CreditNoteCutoff::lastDay('2027-03-31', '2027-09-15'))->toBe('2027-09-15')
        ->and(CreditNoteCutoff::reducesGst('2027-09-15', '2027-03-31', '2027-09-15'))->toBeTrue()
        ->and(CreditNoteCutoff::reducesGst('2027-09-16', '2027-03-31', '2027-09-15'))->toBeFalse()
        // Filed after 30 November: the November date stands.
        ->and(CreditNoteCutoff::lastDay('2027-03-31', '2027-12-20'))->toBe('2027-11-30');
});
