<?php

declare(strict_types=1);

use App\Business\CompanyService;
use App\Devices\CounterService;
use App\Models\ClearedBill;
use App\Models\CounterShift;
use App\Models\DeviceShiftSettlement;
use App\Models\Membership;
use App\Models\ShiftClose;
use App\Models\ShiftCount;
use App\Models\ShiftHandover;
use App\Models\User;
use App\Settings\Gstin;
use App\Sync\Push\PushBatch;
use App\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;
use Tests\Support\DeviceKeyPair;

/*
 * The counter app's own shift entries (A8-3a, ADR 0047 §19), recorded in
 * tests/Fixtures/sync/shift-entries.json by the app's store::shifts tests,
 * which fail whenever the app writes anything else: a shift opened with a
 * ₹500 float, taken over with a count, a bill cleared in it and its close
 * counted by notes. Pushed here as the app pushes them, they are stored as
 * recorded by DeviceShiftEntries, and the close settles at once (no bill
 * waits), the server's expected figures matching the app's.
 *
 * The app's cashiers are Priya and Ravi; their memberships here stand in
 * for the recorded ones.
 */

const SHIFT_ENTRY_PRIYA = '0194f3a0-0000-7000-8000-000000000101';
const SHIFT_ENTRY_RAVI = '0194f3a0-0000-7000-8000-000000000102';

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-26 18:30', 'Asia/Kolkata'));

    $this->tenant = tenantWithRoles('Shift entries shop');
    $this->context = app(TenantContext::class);
    $this->owner = User::factory()->withTwoFactor()->create(['name' => 'Saanvi Admin']);
    $this->priya = User::factory()->create(['name' => 'Priya']);
    $this->ravi = User::factory()->create(['name' => 'Ravi']);

    $set = $this->context->run($this->tenant, function (): array {
        giveRole($this->owner, 'admin', owner: true);
        giveRole($this->priya, 'cashier');
        giveRole($this->ravi, 'cashier');
        $companies = app(CompanyService::class);
        $first14 = '27AAACS1234A1Z';
        $company = $companies->create($this->owner, ['name' => 'Saanvi Fashions', 'gstin' => $first14.Gstin::checkCharacter($first14), 'state_code' => '27']);
        $branch = $companies->createBranch($this->owner, $company, 'Pune', 'PUN');

        return [
            'counter' => app(CounterService::class)->create($this->owner, $branch, 'Counter 1', 'P1')->load('branch'),
            'memberships' => [
                SHIFT_ENTRY_PRIYA => (string) Membership::query()->where('user_id', $this->priya->id)->value('id'),
                SHIFT_ENTRY_RAVI => (string) Membership::query()->where('user_id', $this->ravi->id)->value('id'),
            ],
        ];
    });

    foreach ($set as $key => $value) {
        $this->{$key} = $value;
    }

    $this->pair = DeviceKeyPair::generate();
    [$this->device, $this->token] = approvedCounterDevice($this->tenant, $this->counter, ['device', 'pin-login', 'sync'], $this->pair);
});

/**
 * The recorded entries, with this test's memberships for the app's.
 *
 * @return list<array{kind: string, at: string, data: array<string, mixed>}>
 */
function shiftEntries(object $test): array
{
    /** @var array{entries: list<array{kind: string, at: string, data: array<string, mixed>}>} $fixture */
    $fixture = json_decode((string) file_get_contents(dirname(__DIR__, 2).'/Fixtures/sync/shift-entries.json'), true, 64, JSON_THROW_ON_ERROR);

    return array_map(function (array $entry) use ($test): array {
        $entry['data'] = array_map(fn (mixed $value): mixed => is_string($value) ? ($test->memberships[$value] ?? $value) : $value, $entry['data']);

        return $entry;
    }, $fixture['entries']);
}

it('stores the counter app’s own shift entries as recorded, and settles the close on the app’s figures', function () {
    $entries = shiftEntries($this);
    $body = json_encode([
        'v' => 1,
        'tenant_id' => $this->device->tenant_id,
        'device_id' => $this->device->id,
        'entries' => array_map(fn (array $entry, int $index): array => [
            'id' => (string) Str::uuid7(),
            'seq' => $index + 1,
            'kind' => $entry['kind'],
            'at' => $entry['at'],
            'data' => $entry['data'],
        ], $entries, array_keys($entries)),
    ], JSON_THROW_ON_ERROR);

    $response = $this->call('POST', route('api.v1.sync.push'), [], [], [], [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_ACCEPT' => 'application/json',
        'HTTP_X_BATCH_SIGNATURE' => $this->pair->sign(PushBatch::message($body)),
        'HTTP_AUTHORIZATION' => 'Bearer '.$this->token,
    ], $body);

    // The server's answer, should it refuse the batch.
    expect($response->status())->toBe(200, (string) $response->getContent());

    expect(array_column((array) $response->json('results'), 'result'))->toBe(['stored', 'stored', 'stored', 'stored'])
        ->and(array_column($entries, 'kind'))->toBe(['shift_open', 'shift_handover', 'bill_cleared', 'shift_close']);

    $this->context->run($this->tenant, function () use ($entries) {
        $shiftId = (string) $entries[0]['data']['shift_id'];
        $shift = CounterShift::query()->sole();

        expect($shift->only(['id', 'source', 'device_id', 'opened_by', 'float_paise']))->toBe([
            'id' => $shiftId, 'source' => 'device', 'device_id' => $this->device->id, 'opened_by' => $this->priya->id, 'float_paise' => 50_000,
        ])
            ->and($shift->business_date->toDateString())->toBe('2026-12-26')
            ->and(ShiftHandover::query()->sole()->only(['from_user', 'to_user', 'counted_cash_paise', 'expected_cash_paise']))->toBe([
                'from_user' => $this->priya->id, 'to_user' => $this->ravi->id, 'counted_cash_paise' => 50_000, 'expected_cash_paise' => 50_000,
            ])
            ->and(ClearedBill::query()->sole()->only(['shift_id', 'cleared_by', 'line_count', 'total_paise']))->toBe([
                'shift_id' => $shiftId, 'cleared_by' => $this->ravi->id, 'line_count' => 1, 'total_paise' => 11_800,
            ]);

        $count = ShiftCount::query()->sole();
        expect($count->only(['counted_by', 'blind', 'cash_paise', 'upi_paise', 'card_paise', 'expected_cash_paise', 'difference_paise']))->toBe([
            'counted_by' => $this->ravi->id, 'blind' => true, 'cash_paise' => 50_000, 'upi_paise' => null, 'card_paise' => 0, 'expected_cash_paise' => 50_000, 'difference_paise' => 0,
        ])
            ->and($count->denominations)->toEqual(['500' => 1, '200' => 0, '100' => 0, '50' => 0, '20' => 0, '10' => 0, 'coins' => 0])
            ->and(ShiftClose::query()->sole()->needs_approval)->toBeFalse();

        expect(DeviceShiftSettlement::query()->sole()->only(['shift_id', 'server_expected_cash_paise', 'expected_differs', 'voucher_id']))->toBe([
            'shift_id' => $shiftId, 'server_expected_cash_paise' => 50_000, 'expected_differs' => false, 'voucher_id' => null,
        ]);
    });
});

it('is written by the counter app’s own tests', function () {
    $tests = (string) file_get_contents(dirname(__DIR__, 4).'/counter/src-tauri/src/store/shifts/tests.rs');

    expect($tests)->toContain('sync/shift-entries.json');
});
