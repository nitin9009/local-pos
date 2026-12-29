<?php

declare(strict_types=1);

use App\Sync\SyncTables;

/*
 * A customer's address reaches a counter only with a GSTIN (ADR 0038
 * amendment "the counter's series and registered buyers' addresses"): a
 * null, empty or blank GSTIN withholds it (A5-1).
 */

function roRow(?string $gstin): array
{
    return [
        'id' => '0194f3a0-0000-7000-8000-000000000026',
        'is_customer' => true,
        'name' => 'Asha Traders',
        'gstin' => $gstin,
        'address' => 'Shop 4, Laxmi Road',
        'city' => 'Pune',
        'pin_code' => '411030',
    ];
}

it('keeps the address of a customer with a GSTIN', function () {
    expect(SyncTables::withheldForUnregistered(roRow('27AAPFU0939F1ZV')))->toBe(roRow('27AAPFU0939F1ZV'));
});

it('withholds the address when the GSTIN is null, empty or blank', function (?string $gstin) {
    expect(SyncTables::withheldForUnregistered(roRow($gstin)))->toMatchArray([
        'name' => 'Asha Traders', 'gstin' => $gstin, 'address' => null, 'city' => null, 'pin_code' => null,
    ]);
})->with([
    'null' => [null],
    'empty' => [''],
    'blank' => ['   '],
]);

it('withholds every registered-only column', function () {
    expect(SyncTables::REGISTERED_ONLY)->toBe(['address', 'city', 'pin_code'])
        ->and(array_diff(SyncTables::REGISTERED_ONLY, array_keys(SyncTables::PAYLOAD['customers']['columns'])))->toBe([]);
});
