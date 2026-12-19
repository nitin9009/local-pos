<?php

declare(strict_types=1);

use App\Imports\CsvFile;
use App\Imports\ImportRefused;
use Tests\TestCase;

/*
 * Reading an import file (ADR 0033): CSV UTF-8 only, with a clear reason
 * for a workbook, another encoding, semicolons or tabs; headers matched
 * whatever their case; unknown, doubled and missing columns refused by
 * name; blank lines skipped and line numbers kept as the file has them.
 */

uses(TestCase::class);

const CSV_TEST_COLUMNS = ['name', 'sale_price', 'sku', 'phone'];

/** @param  list<string>  $required */
function csvRefusal(string $bytes, array $required = ['name']): string
{
    try {
        CsvFile::read($bytes, CSV_TEST_COLUMNS, $required);
    } catch (ImportRefused $e) {
        return $e->getMessage();
    }

    return '';
}

it('reads CSV UTF-8, with or without the byte-order mark, and matches headers whatever their case', function () {
    $file = CsvFile::read("\u{FEFF}Name,Sale Price,SKU\r\n\"Dal, 1 kg\",\"1,250.00\",D-1\r\n\r\nचावल,90,\r\n", CSV_TEST_COLUMNS, ['name']);

    expect($file->headers)->toBe(['name', 'sale_price', 'sku'])
        ->and($file->has('sku'))->toBeTrue()
        ->and($file->has('phone'))->toBeFalse()
        ->and($file->rows)->toBe([
            ['line' => 2, 'cells' => ['name' => 'Dal, 1 kg', 'sale_price' => '1,250.00', 'sku' => 'D-1'], 'extra' => false],
            // The blank line 3 is skipped; the numbering still counts it.
            ['line' => 4, 'cells' => ['name' => 'चावल', 'sale_price' => '90', 'sku' => ''], 'extra' => false],
        ]);
});

it('marks a line with more values than columns, and fills a short line with empty values', function () {
    $file = CsvFile::read("name,sku\nSoap,S1,extra\nOil\n", CSV_TEST_COLUMNS, ['name']);

    expect($file->rows[0]['extra'])->toBeTrue()
        ->and($file->rows[1])->toBe(['line' => 3, 'cells' => ['name' => 'Oil', 'sku' => ''], 'extra' => false]);
});

it('refuses a workbook, another encoding and an empty file, saying how to save CSV UTF-8', function () {
    expect(csvRefusal("PK\x03\x04rest of a zip"))->toContain('Excel workbook')
        ->and(csvRefusal("\xFF\xFEn\x00a\x00"))->toContain('UTF-8')
        // "Café" saved as Windows-1252 isn't valid UTF-8.
        ->and(csvRefusal("name,sale_price\nCaf\xE9,90\n"))->toContain('isn’t saved as UTF-8')
        ->and(csvRefusal("\u{FEFF}  \r\n"))->toBe('The file is empty.')
        ->and(csvRefusal("name\n"))->toBe('The file has a header row but no lines of data.');
});

it('spots semicolons and tabs between the columns', function () {
    expect(csvRefusal("name;sale_price\nSoap;40\n"))->toContain('separated by semicolons')
        ->and(csvRefusal("name\tsale_price\nSoap\t40\n"))->toContain('separated by tabs')
        // One column alone needs no separator.
        ->and(csvRefusal("name\nSoap\n"))->toBe('');
});

it('refuses unknown, doubled and missing columns, each by name', function () {
    expect(csvRefusal("name,colour,Name\nSoap,red,Soap\n", ['name', 'sale_price']))
        ->toContain('The column “colour” isn’t one this import knows.')
        ->toContain('The column “name” is in the file twice.')
        ->toContain('The file needs a “sale_price” column.');
});

it('refuses a file over 2,000 lines of data', function () {
    $bytes = "name\n".str_repeat("Soap\n", CsvFile::MAX_LINES);
    expect(csvRefusal($bytes))->toBe('')
        ->and(csvRefusal($bytes."Oil\n"))->toContain('up to 2,000 lines');
});

it('knows Excel’s scientific notation', function (string $value, bool $scientific) {
    expect(CsvFile::isScientific($value))->toBe($scientific);
})->with([
    ['8.90123E+12', true],
    ['8.9e12', true],
    ['1E+5', true],
    ['8901234567890', false],
    ['E12', false],
    ['SKU-1E5', false],
    ['', false],
]);

it('in a SKU, knows only the shape Excel writes, so a SKU such as 12E3 is allowed', function (string $value, bool $scientific) {
    expect(CsvFile::isExcelScientific($value))->toBe($scientific);
})->with([
    ['8.90123E+12', true],
    ['8E+12', true],
    [' 8.9E+12 ', true],
    ['12E3', false],
    ['8.9e+12', false],
    ['8.9E12', false],
    ['AB-1E+5', false],
    ['', false],
]);
