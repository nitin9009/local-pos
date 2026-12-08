<?php

declare(strict_types=1);

use App\Items\Barcodes;
use App\Items\ItemService;
use App\Support\Rupees;
use Tests\TestCase;

/*
 * The plain values behind the item master (ADR 0028): barcodes and their
 * check digits, rupees and paise, and pack factors from a conversion.
 */

// The app, for translated refusals; no database.
uses(TestCase::class);

it('checks EAN-8, EAN-13 and UPC-A check digits', function () {
    expect(Barcodes::normalise('8901030865275'))->toBe(['barcode' => '8901030865275', 'symbology' => 'ean13'])
        ->and(Barcodes::normalise('96385074'))->toBe(['barcode' => '96385074', 'symbology' => 'ean8'])
        // UPC-A is kept in its EAN-13 form, so both spellings find it.
        ->and(Barcodes::normalise('036000291452'))->toBe(['barcode' => '0036000291452', 'symbology' => 'upca'])
        ->and(Barcodes::lookupForm('036000291452'))->toBe('0036000291452')
        ->and(Barcodes::lookupForm('0036000291452'))->toBe('0036000291452')
        // A shop's own codes and Code 128 are stored as given.
        ->and(Barcodes::normalise(' SHIRT-M-RED '))->toBe(['barcode' => 'SHIRT-M-RED', 'symbology' => 'other'])
        ->and(Barcodes::normalise('12345'))->toBe(['barcode' => '12345', 'symbology' => 'other'])
        // Weighing-scale prefix 2: an ordinary EAN-13 for now (ADR 0028 §6).
        ->and(Barcodes::normalise('2000001000007'))->toBe(['barcode' => '2000001000007', 'symbology' => 'ean13']);

    expect(fn () => Barcodes::normalise('8901030865271'))->toThrow(InvalidArgumentException::class, 'EAN-13')
        ->and(fn () => Barcodes::normalise('96385075'))->toThrow(InvalidArgumentException::class, 'EAN-8')
        ->and(fn () => Barcodes::normalise('036000291453'))->toThrow(InvalidArgumentException::class, 'UPC-A')
        ->and(fn () => Barcodes::normalise('has space'))->toThrow(InvalidArgumentException::class, 'no spaces')
        ->and(fn () => Barcodes::normalise(str_repeat('A', 33)))->toThrow(InvalidArgumentException::class)
        ->and(fn () => Barcodes::normalise(''))->toThrow(InvalidArgumentException::class);
});

it('reads rupees and paise as typed, without floats', function () {
    expect(Rupees::toPaise('49.50'))->toBe(4950)
        ->and(Rupees::toPaise('49.5'))->toBe(4950)
        ->and(Rupees::toPaise('₹1,23,456.05'))->toBe(12345605)
        ->and(Rupees::toPaise('12'))->toBe(1200)
        ->and(Rupees::toPaise('0'))->toBe(0)
        ->and(Rupees::toPaise('99999999999.99'))->toBe(9_999_999_999_999)
        ->and(Rupees::toPaise('0.1'))->toBe(10)
        ->and(Rupees::toPaise('1.234'))->toBeNull()
        ->and(Rupees::toPaise('-5'))->toBeNull()
        ->and(Rupees::toPaise('1e3'))->toBeNull()
        ->and(Rupees::toPaise('100000000000'))->toBeNull()
        ->and(Rupees::toPaise(''))->toBeNull();

    expect(Rupees::fromPaise(4950))->toBe('49.50')
        ->and(Rupees::fromPaise(1200))->toBe('12')
        ->and(Rupees::fromPaise(5))->toBe('0.05');
});

it('turns a conversion round only when three decimal places say it exactly', function () {
    expect(ItemService::reciprocal('1000'))->toBe('0.001')
        ->and(ItemService::reciprocal('1000.000000'))->toBe('0.001')
        ->and(ItemService::reciprocal('100'))->toBe('0.01')
        ->and(ItemService::reciprocal('0.5'))->toBe('2')
        ->and(ItemService::reciprocal('8'))->toBe('0.125')
        ->and(ItemService::reciprocal('12'))->toBeNull()
        ->and(ItemService::reciprocal('10000'))->toBeNull()
        ->and(ItemService::reciprocal('0'))->toBeNull();
});
