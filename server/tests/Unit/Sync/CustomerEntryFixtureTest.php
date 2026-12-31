<?php

declare(strict_types=1);

use App\Models\Party;
use App\Parties\Phone;
use App\Settings\Gstin;
use App\Sync\Push\DeviceBillData;
use App\Sync\Push\DeviceBillFigureCheck;
use Illuminate\Support\Str;
use Tests\TestCase;

/*
 * The counter app's own customer entries and the bills naming them (A8-1,
 * ADR 0047 §19), recorded in tests/Fixtures/sync/customer-entry.json by
 * the app's store::customers tests, which fail whenever the app saves
 * anything else. The server reads them here as CounterCustomers and
 * PartyService take a counter's customer (its UUID, a name, an E.164
 * phone or a GSTIN with its check character, the state, how it is
 * registered) and with DeviceBillData, which names the customer by the
 * PC's UUID for the link CounterCustomers records. SyncPushTest applies
 * customers of this shape; DeviceBillPostingTest posts bills naming one.
 */

// The app, for translated refusals; no database.
uses(TestCase::class);

/**
 * @return array{customers: list<array<string, mixed>>, bills: list<array<string, mixed>>}
 */
function customerEntries(): array
{
    /** @var array{customers: list<array<string, mixed>>, bills: list<array<string, mixed>>} $fixture */
    $fixture = json_decode((string) file_get_contents(dirname(__DIR__, 2).'/Fixtures/sync/customer-entry.json'), true, 64, JSON_THROW_ON_ERROR);

    return $fixture;
}

it('reads each customer the counter app adds as PartyService takes a counter’s customer', function () {
    [$byPhone, $byGstin] = customerEntries()['customers'];

    foreach ([$byPhone, $byGstin] as $customer) {
        expect(Str::isUuid($customer['id']))->toBeTrue()
            ->and($customer['name'])->toBeString()
            ->and(mb_strlen($customer['name']))->toBeLessThanOrEqual(Party::NAME_MAX)
            ->and($customer['name'])->toBe(trim((string) preg_replace('/\s+/u', ' ', $customer['name'])))
            ->and(Party::REGISTRATION_TYPES)->toContain($customer['registration_type']);
    }

    expect($byPhone['phone'])->toBe(Phone::normalise((string) $byPhone['phone']))
        ->and($byPhone['gstin'])->toBeNull()
        ->and($byPhone['registration_type'])->toBe('consumer')
        ->and($byPhone['state_code'])->toBe('27');

    expect(Gstin::formatRefusal((string) $byGstin['gstin']))->toBeNull()
        ->and($byGstin['phone'])->toBeNull()
        ->and($byGstin['registration_type'])->toBe('regular')
        ->and($byGstin['state_code'])->toBe(substr((string) $byGstin['gstin'], 0, 2));
});

it('reads the bills naming them by the counter’s UUID, for the link, as bills it posts as printed', function () {
    $entries = customerEntries();
    [$byPhone, $byGstin] = $entries['customers'];
    [$toPhone, $toGstin] = array_map(fn (array $bill): DeviceBillData => DeviceBillData::from($bill), $entries['bills']);

    expect($toPhone->counterCustomerId)->toBe($byPhone['id'])
        ->and($toPhone->partyId)->toBeNull()
        ->and($toPhone->buyerGstin)->toBeNull()
        ->and($toPhone->totalPaise)->toBe(11_800)
        ->and(DeviceBillFigureCheck::problems($toPhone))->toBe([]);

    expect($toGstin->counterCustomerId)->toBe($byGstin['id'])
        ->and($toGstin->partyId)->toBeNull()
        ->and($toGstin->buyerGstin)->toBe($byGstin['gstin'])
        ->and($toGstin->totalPaise)->toBe(11_800)
        ->and(DeviceBillFigureCheck::problems($toGstin))->toBe([]);
});
