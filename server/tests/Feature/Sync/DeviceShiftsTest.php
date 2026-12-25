<?php

declare(strict_types=1);

use App\Accounting\FinancialYears;
use App\Accounting\PostingService;
use App\Business\CompanyDirectors;
use App\Business\CompanyService;
use App\Devices\CounterService;
use App\Items\ItemService;
use App\Models\Account;
use App\Models\ClearedBill;
use App\Models\CounterShift;
use App\Models\DeviceBill;
use App\Models\DeviceBillHold;
use App\Models\DeviceShiftSettlement;
use App\Models\Item;
use App\Models\ItemVariant;
use App\Models\Membership;
use App\Models\Notice;
use App\Models\ShiftApproval;
use App\Models\ShiftCashMove;
use App\Models\ShiftCashMoveDecision;
use App\Models\ShiftCashMoveHold;
use App\Models\ShiftClose;
use App\Models\ShiftCount;
use App\Models\SyncHeldEntry;
use App\Models\TaxRate;
use App\Models\Unit;
use App\Models\User;
use App\Models\Voucher;
use App\Models\VoucherFlag;
use App\Models\VoucherLine;
use App\Notices\Notices;
use App\Sales\InvoiceLineInput;
use App\Sales\InvoiceMath;
use App\Sales\TaxTerms;
use App\Settings\Gstin;
use App\Settings\SettingsService;
use App\Shifts\CounterShifts;
use App\Shifts\HeldPayOuts;
use App\Shifts\ShiftReport;
use App\Support\FieldErrors;
use App\Sync\Push\PushBatch;
use App\Tax\TaxRates;
use App\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Support\DeviceKeyPair;

/*
 * Shifts from the counter app (ADR 0044 amendment, S7b-3a). A device's
 * open, cash moves, cleared bills and close are stored as recorded; the
 * close is recorded at once, and its difference posts once every bill and
 * note of the shift has posted or been decided.
 *
 * Today is 10 Dec 2026. Asha Stores (Maharashtra, 27) sells soap at ₹100,
 * tax included. Counter C1's device opens a shift with a ₹2,000 float; a
 * soap bill paid in cash makes the drawer ₹2,100.
 */

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-10 18:00', 'Asia/Kolkata'));

    $this->tenant = tenantWithRoles('Device shifts shop');
    $this->context = app(TenantContext::class);
    $this->owner = User::factory()->withTwoFactor()->create(['name' => 'Asha Admin']);
    $this->manager = User::factory()->create(['name' => 'Mohan Manager']);
    $this->cashier = User::factory()->create(['name' => 'Ravi Cashier']);
    $this->seq = 0;
    $this->running = 0;

    $set = $this->context->run($this->tenant, function (): array {
        giveRole($this->owner, 'admin', owner: true);
        giveRole($this->cashier, 'cashier');
        $companies = app(CompanyService::class);
        $first14 = '27AAACA1234A1Z';
        $company = $companies->create($this->owner, ['name' => 'Asha Stores', 'gstin' => $first14.Gstin::checkCharacter($first14), 'state_code' => '27']);
        $branch = $companies->createBranch($this->owner, $company, 'Pune', 'PUN');
        giveRole($this->manager, 'manager', $branch);
        $counters = app(CounterService::class);

        return [
            'company' => $company,
            'branch' => $branch,
            'counter' => $counters->create($this->owner, $branch, 'Counter 1', 'C1')->load('branch'),
            'other' => $counters->create($this->owner, $branch, 'Counter 2', 'C2')->load('branch'),
            'soap' => app(ItemService::class)->create($this->owner, [
                'name' => 'Neem soap',
                'kind' => 'goods',
                'category_id' => null,
                'brand_id' => null,
                'hsn_code' => null,
                'tax_rate_id' => TaxRate::query()->where('system_key', 'gst_18')->sole()->id,
                'base_unit_id' => Unit::query()->where('system_key', 'pcs')->sole()->id,
                'prices_include_tax' => true,
            ], ['sku' => null, 'options' => [], 'mrp_paise' => null, 'sale_price_paise' => 10_000, 'cost_paise' => 4_000]),
            'membership' => Membership::query()->where('user_id', $this->cashier->id)->value('id'),
        ];
    });

    foreach ($set as $key => $value) {
        $this->{$key} = $value;
    }

    $this->pair = DeviceKeyPair::generate();
    [$this->device, $this->token] = approvedCounterDevice($this->tenant, $this->counter, ['device', 'pin-login', 'sync'], $this->pair);
    $this->shiftId = (string) Str::uuid7();
});

/**
 * A soap bill as the counter app prints it (entry format v1), of the
 * test's shift, paid in $mode.
 *
 * @param  array<string, mixed>  $more
 * @return array<string, mixed>
 */
function dshBill(object $test, string $mode = 'cash', array $more = []): array
{
    $running = ++$test->running;

    return $test->context->run($test->tenant, function () use ($test, $mode, $more, $running): array {
        /** @var Item $item */
        $item = $test->soap;
        $variant = ItemVariant::query()->where('item_id', $item->id)->where('is_default', true)->sole();
        $version = app(TaxRates::class)->on($item->tax_rate_id, '2026-12-10') ?? throw new LogicException('No rate.');
        $input = new InvoiceLineInput('1', 10_000, true, TaxTerms::of($version), '1', null, 'taxable');
        $tax = InvoiceMath::calculate([$input], false, null, '1.00');
        $line = $tax->lines[0];
        $total = (int) ($more['total_paise'] ?? $tax->totalPaise);

        return [
            'v' => 1,
            'id' => (string) Str::uuid7(),
            'number' => 'C1/2627/'.str_pad((string) $running, 5, '0', STR_PAD_LEFT),
            'prefix' => 'C1/2627/',
            'running_number' => $running,
            'date' => '2026-12-10',
            'issued_at' => '2026-12-10T11:58:00+05:30',
            'cashier_membership_id' => $test->membership,
            'shift_id' => $test->shiftId,
            'customer' => null,
            'buyer_gstin' => null,
            'buyer' => null,
            'place_of_supply' => '27',
            'inter_state' => false,
            'prices_include_tax' => true,
            'rounding' => '1.00',
            'price_list_id' => null,
            'bill_discount_basis_points' => null,
            'lines' => [[
                'variant_id' => $variant->id,
                'pack_id' => null,
                'quantity' => '1',
                'factor' => '1',
                'unit_price_paise' => 10_000,
                'price_source' => 'item_price',
                'tax_kind' => $line->taxKind,
                'tax_rate' => $line->rate,
                'cess_rate' => $line->cessRate,
                'discount_basis_points' => null,
                'gross_paise' => $line->grossPaise,
                'line_discount_paise' => $line->lineDiscountPaise,
                'bill_discount_paise' => $line->billDiscountPaise,
                'taxable_paise' => $line->taxablePaise,
                'cgst_paise' => $line->cgstPaise,
                'sgst_paise' => $line->sgstPaise,
                'igst_paise' => $line->igstPaise,
                'cess_paise' => $line->cessPaise,
                'total_paise' => $line->totalPaise,
            ]],
            'round_off_paise' => $tax->roundOffPaise,
            'total_paise' => $total,
            'payments' => [['mode' => $mode, 'amount_paise' => $total, 'tendered_paise' => null]],
            'copy' => 'original',
            'shop' => ['name' => 'Asha Stores', 'legal_name' => 'Asha Stores Pvt Ltd', 'address' => 'FC Road, Pune', 'signatory' => 'Asha'],
        ];
    });
}

/** @return array<string, mixed> */
function dshOpen(object $test, int $float = 200_000, array $more = []): array
{
    return ['v' => 1, 'shift_id' => $test->shiftId, 'cashier_membership_id' => $test->membership, 'opened_at' => '2026-12-10T09:00:00+05:30', 'business_date' => '2026-12-10', 'float_paise' => $float, ...$more];
}

/** @return array<string, mixed> */
function dshMove(object $test, string $reason, int $amount, array $more = []): array
{
    return ['v' => 1, 'shift_id' => $test->shiftId, 'move_id' => (string) Str::uuid7(), 'reason' => $reason, 'amount_paise' => $amount, 'membership_id' => $test->membership, 'moved_at' => '2026-12-10T13:00:00+05:30', ...$more];
}

/**
 * The close, counted $cash against the device's expected cash (and UPI).
 *
 * @return array<string, mixed>
 */
function dshClose(object $test, int $cash, int $expectedCash, int $expectedUpi = 0, string $closedOn = '2026-12-10'): array
{
    return [
        'v' => 1,
        'shift_id' => $test->shiftId,
        'count_id' => (string) Str::uuid7(),
        'membership_id' => $test->membership,
        'closed_at' => $closedOn.'T17:30:00+05:30',
        'closed_on' => $closedOn,
        'blind' => true,
        'cash_paise' => $cash,
        'denominations' => null,
        'upi_paise' => $expectedUpi,
        'card_paise' => 0,
        'expected_cash_paise' => $expectedCash,
        'expected_upi_paise' => $expectedUpi,
        'expected_card_paise' => 0,
        'credit_paise' => 0,
    ];
}

/**
 * @param  list<array{0: string, 1: array<string, mixed>}>  $entries  kind, data
 * @return TestResponse<JsonResponse>
 */
function dshPush(object $test, array $entries): TestResponse
{
    $body = json_encode([
        'v' => 1,
        'tenant_id' => $test->device->tenant_id,
        'device_id' => $test->device->id,
        'entries' => array_map(fn (array $entry): array => [
            'id' => (string) Str::uuid7(),
            'seq' => ++$test->seq,
            'kind' => $entry[0],
            'at' => '2026-12-10T17:30:00+05:30',
            'data' => $entry[1],
        ], $entries),
    ], JSON_THROW_ON_ERROR);

    return $test->call('POST', route('api.v1.sync.push'), [], [], [], [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_ACCEPT' => 'application/json',
        'HTTP_X_BATCH_SIGNATURE' => $test->pair->sign(PushBatch::message($body)),
        'HTTP_AUTHORIZATION' => 'Bearer '.$test->token,
    ], $body);
}

/**
 * @template T
 *
 * @param  Closure(): T  $read
 * @return T
 */
function dshIn(object $test, Closure $read): mixed
{
    return $test->context->run($test->tenant, $read);
}

/** @return list<string> the results of the answer, in order */
function dshResults(TestResponse $response): array
{
    return array_map(fn (array $result): string => (string) $result['result'], (array) $response->json('results'));
}

it('records a counter app’s shift as it came, and settles a close counted right at once', function () {
    $cash = dshBill($this);
    $upi = dshBill($this, 'upi');
    $drop = dshMove($this, 'safe_drop', 50_000, ['note' => 'Evening drop']);
    $change = dshMove($this, 'safe_change', 20_000);
    $undo = dshMove($this, 'correction', 1, ['corrects_id' => $change['move_id']]);
    $clear = ['v' => 1, 'shift_id' => $this->shiftId, 'clear_id' => (string) Str::uuid7(), 'line_count' => 2, 'total_paise' => 15_000, 'membership_id' => $this->membership, 'cleared_at' => '2026-12-10T15:00:00+05:30'];
    // ₹2,000 + ₹100 cash − ₹500 to the safe; the change and its correction cancel out.
    $close = dshClose($this, 160_000, 160_000, 10_000);

    $response = dshPush($this, [
        ['shift_open', dshOpen($this)], ['sales_invoice', $cash], ['sales_invoice', $upi], ['cash_move', $drop],
        ['cash_move', $change], ['cash_move', $undo], ['bill_cleared', $clear], ['shift_close', $close],
    ])->assertOk();

    expect(dshResults($response))->toBe(array_fill(0, 8, 'stored'));

    dshIn($this, function () use ($change) {
        $shift = CounterShift::query()->sole();
        $moves = ShiftCashMove::query()->orderBy('moved_at')->orderBy('reason')->get();

        expect($shift->only(['id', 'source', 'device_id', 'counter_id', 'opened_by', 'float_paise']))->toBe([
            'id' => $this->shiftId, 'source' => 'device', 'device_id' => $this->device->id, 'counter_id' => $this->counter->id,
            'opened_by' => $this->cashier->id, 'float_paise' => 200_000,
        ])
            ->and(DeviceBill::query()->where('shift_id', $this->shiftId)->count())->toBe(2)
            ->and($moves->map(fn (ShiftCashMove $move): array => [$move->reason, $move->direction, $move->amount_paise])->all())
            ->toEqualCanonicalizing([['safe_drop', 'out', 50_000], ['safe_change', 'in', 20_000], ['correction', 'out', 20_000]])
            ->and($moves->firstWhere('reason', 'correction')?->corrects_id)->toBe($change['move_id'])
            ->and(ClearedBill::query()->sole()->only(['line_count', 'total_paise', 'cleared_by']))->toBe(['line_count' => 2, 'total_paise' => 15_000, 'cleared_by' => $this->cashier->id])
            ->and(ShiftCount::query()->sole()->difference_paise)->toBe(0)
            ->and(ShiftClose::query()->sole()->needs_approval)->toBeFalse();

        $settlement = DeviceShiftSettlement::query()->sole();
        expect($settlement->only(['shift_id', 'server_expected_cash_paise', 'server_expected_upi_paise', 'expected_differs', 'voucher_id']))->toBe([
            'shift_id' => $this->shiftId, 'server_expected_cash_paise' => 160_000, 'server_expected_upi_paise' => 10_000, 'expected_differs' => false, 'voucher_id' => null,
        ]);

        $audit = DB::table('audit_log')->where('action', 'like', 'shift.%')->orderBy('id')->pluck('action')->all();
        expect($audit)->toBe(['shift.opened', 'shift.cash_moved', 'shift.cash_moved', 'shift.cash_moved', 'shift.closed', 'shift.settled'])
            ->and(DB::table('audit_log')->where('action', 'shift.opened')->sole()->actor_type)->toBe('device');

        $report = app(ShiftReport::class)->of(CounterShift::query()->sole());
        expect($report['device'])->toBe(['provisional' => false, 'waiting_bills' => 0, 'server_expected' => null]);
    });

    $this->actingAs($this->owner)->get(route('shifts.index'))->assertOk()->assertInertia(fn (Assert $page) => $page
        ->where('branch.closed.0.status', 'final')
        ->where('branch.closed.0.device', true)
        ->where('branch.closed.0.waiting_bills', 0)
        ->where('branch.closed.0.expected_differs', false));
});

it('posts a short within the tolerance by the device, dated the close day', function () {
    dshIn($this, fn () => app(SettingsService::class)->set($this->owner, 'shifts.close_tolerance_paise', $this->company, 1_000));

    dshPush($this, [['shift_open', dshOpen($this)], ['sales_invoice', dshBill($this)], ['shift_close', dshClose($this, 209_000, 210_000)]])->assertOk();

    dshIn($this, function () {
        $voucher = Voucher::query()->where('source_type', 'counter_shift')->sole();

        expect($voucher->only(['kind', 'source_id', 'total_paise', 'posted_by']))->toBe(['kind' => 'shift_difference', 'source_id' => $this->shiftId, 'total_paise' => 1_000, 'posted_by' => null])
            ->and($voucher->document_date->toDateString())->toBe('2026-12-10')
            ->and($voucher->reported_late)->toBeFalse()
            ->and(DeviceShiftSettlement::query()->sole()->voucher_id)->toBe($voucher->id);
    });
});

it('waits for a held bill before settling, and settles once an Admin decides it', function () {
    // The bill says ₹101 for a ₹100 soap: held. The device expected its ₹101.
    $held = dshBill($this, 'cash', ['total_paise' => 10_100]);
    dshPush($this, [['shift_open', dshOpen($this)], ['sales_invoice', $held], ['shift_close', dshClose($this, 210_000, 210_100)]])->assertOk();
    $this->withExceptionHandling();

    dshIn($this, fn () => expect(DeviceShiftSettlement::query()->count())->toBe(0)
        ->and(ShiftClose::query()->sole()->needs_approval)->toBeTrue()
        ->and(app(ShiftReport::class)->of(CounterShift::query()->sole())['device'])->toBe(['provisional' => true, 'waiting_bills' => 1, 'server_expected' => null]));

    $this->actingAs($this->owner)->get(route('shifts.index'))->assertOk()->assertInertia(fn (Assert $page) => $page
        ->where('branch.closed.0.status', 'settling')
        ->where('branch.closed.0.waiting_bills', 1));
    $this->actingAs($this->owner)->get(route('devices.index'))->assertOk()->assertInertia(fn (Assert $page) => $page
        ->where('devices.0.sync.shift_close_waiting', 1));

    // Nobody approves it while it waits.
    $this->actingAs($this->manager)->postJson(route('shifts.approve', ['shift' => $this->shiftId]))
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['shift_id' => 'This close waits for 1 bill or note from the counter. Approve it once it has posted or been decided.']);

    $hold = dshIn($this, fn () => DeviceBillHold::query()->sole());
    $this->actingAs($this->owner)->post(route('devices.bills.reject', $hold->id), ['reason' => 'Printed twice'])->assertSessionHasNoErrors();

    dshIn($this, function () {
        $settlement = DeviceShiftSettlement::query()->sole();

        // Without the rejected bill, the server expected ₹2,000 in cash, not ₹2,101.
        expect($settlement->only(['server_expected_cash_paise', 'expected_differs', 'voucher_id']))->toBe(['server_expected_cash_paise' => 200_000, 'expected_differs' => true, 'voucher_id' => null])
            ->and(Notice::query()->where('kind', Notices::SHIFT_AWAITS_APPROVAL)->exists())->toBeTrue()
            ->and(app(ShiftReport::class)->of(CounterShift::query()->sole())['device'])->toBe([
                'provisional' => true,
                'waiting_bills' => 0,
                'server_expected' => ['cash_paise' => 200_000, 'upi_paise' => 0, 'card_paise' => 0],
            ]);
    });

    // The device's difference (₹1 short) posts at the approval, by the approver.
    $this->actingAs($this->manager)->postJson(route('shifts.approve', ['shift' => $this->shiftId]))->assertOk();

    dshIn($this, function () {
        $approval = ShiftApproval::query()->sole();
        $voucher = Voucher::query()->findOrFail($approval->voucher_id);

        expect($voucher->only(['kind', 'total_paise', 'posted_by']))->toBe(['kind' => 'shift_difference', 'total_paise' => 100, 'posted_by' => $this->manager->id])
            ->and(app(ShiftReport::class)->of(CounterShift::query()->sole())['device']['provisional'])->toBeFalse();
    });
});

it('posts a difference whose close day was locked by then on the first open day, reported late', function () {
    dshIn($this, fn () => app(SettingsService::class)->set($this->owner, 'shifts.close_tolerance_paise', $this->company, 1_000));
    $held = dshBill($this, 'cash', ['total_paise' => 10_100]);
    // Closed on 30 Nov, ₹5 short of what the device expected.
    dshPush($this, [['shift_open', dshOpen($this)], ['sales_invoice', $held], ['shift_close', dshClose($this, 209_600, 210_100, 0, '2026-11-30')]])->assertOk();

    dshIn($this, fn () => app(FinancialYears::class)->lock($this->owner, $this->company, '2026-11-30'));
    $hold = dshIn($this, fn () => DeviceBillHold::query()->sole());
    $this->actingAs($this->owner)->post(route('devices.bills.accept', $hold->id))->assertSessionHasNoErrors();

    dshIn($this, function () {
        $voucher = Voucher::query()->where('source_type', 'counter_shift')->sole();

        expect($voucher->document_date->toDateString())->toBe('2026-11-30')
            ->and($voucher->posting_date->toDateString())->toBe('2026-12-01')
            ->and($voucher->reported_late)->toBeTrue()
            ->and($voucher->total_paise)->toBe(500)
            ->and(Notice::query()->where('kind', Notices::SHIFT_DIFFERENCE_REPORTED_LATE)->exists())->toBeTrue();
    });
});

it('holds a shift entry that can’t be read or contradicts the device’s shifts, for an Admin to reject', function () {
    $response = dshPush($this, [
        ['shift_open', dshOpen($this)],
        // A second open while the first is open.
        ['shift_open', dshOpen($this, 100_000, ['shift_id' => (string) Str::uuid7()])],
        // A petty expense that names no account.
        ['cash_move', dshMove($this, 'petty_expense', 5_000)],
        // A shift the server doesn't have.
        ['cash_move', dshMove($this, 'safe_drop', 5_000, ['shift_id' => (string) Str::uuid7()])],
        // An unknown cashier.
        ['cash_move', dshMove($this, 'safe_drop', 5_000, ['membership_id' => (string) Str::uuid7()])],
    ])->assertOk();

    expect(dshResults($response))->toBe(['stored', 'held', 'held', 'held', 'held']);

    dshIn($this, function () {
        $held = SyncHeldEntry::query()->orderBy('seq')->get();

        expect($held->pluck('reason')->unique()->all())->toBe([SyncHeldEntry::INVALID_ENTRY])
            ->and($held[0]->detail)->toStartWith('This device’s shift opened ')
            ->and($held[1]->detail)->toBe('A petty expense names its expense account by ID.')
            ->and($held[2]->detail)->toContain('its open was held or hasn’t arrived')
            ->and($held[3]->detail)->toContain('doesn’t know the cashier')
            ->and(CounterShift::query()->count())->toBe(1)
            ->and(ShiftCashMove::query()->count())->toBe(0);
    });
});

it('lets a replacement device open a shift while the old device’s shift stays open', function () {
    // The replaced PC (here, Counter 2's device) left a shift open at Counter 1.
    [$old] = approvedCounterDevice($this->tenant, $this->other, ['device', 'sync']);
    dshIn($this, fn () => (new CounterShift)->forceFill([
        'id' => (string) Str::uuid7(), 'company_id' => $this->company->id, 'branch_id' => $this->branch->id, 'counter_id' => $this->counter->id,
        'business_date' => '2026-12-09', 'opened_by' => $this->cashier->id, 'opened_at' => CarbonImmutable::parse('2026-12-09 09:00'),
        'received_at' => CarbonImmutable::now(), 'float_paise' => 0, 'source' => 'device', 'device_id' => $old->id,
    ])->save());

    expect(dshResults(dshPush($this, [['shift_open', dshOpen($this)]])))->toBe(['stored']);
});

it('refuses back-office pay-outs on a device’s shift: the counter app records its own drawer', function () {
    dshPush($this, [['shift_open', dshOpen($this)]])->assertOk();
    $shift = dshIn($this, fn () => CounterShift::query()->sole());

    expect(fn () => dshIn($this, fn () => app(CounterShifts::class)->pay($this->owner, $shift, (string) Str::uuid7(), 'owner_drawings', 10_000, 'Drawings', null, false)))
        ->toThrow(FieldErrors::class, 'The counter app records its own drawer’s cash moves: record this one on the counter.');
    expect(fn () => dshIn($this, fn () => app(CounterShifts::class)->undo($this->owner, $shift, (string) Str::uuid7(), (string) Str::uuid7())))
        ->toThrow(FieldErrors::class, 'The counter app records its own drawer’s cash moves: record this one on the counter.');

    $this->actingAs($this->owner)->get(route('shifts.index'))->assertOk()->assertInertia(fn (Assert $page) => $page
        ->where('branch.open.0.device', true)
        ->where('branch.open.0.pay', []));
});

it('reads a shift entry’s time with its offset, as a bill’s is: a close at 23:50 in India stays on its day', function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-10 23:55', 'Asia/Kolkata'));
    dshIn($this, fn () => app(SettingsService::class)->set($this->owner, 'shifts.close_tolerance_paise', $this->company, 1_000));
    $drop = dshMove($this, 'safe_drop', 50_000, ['moved_at' => '2026-12-10T21:15:00+05:30']);
    $close = [...dshClose($this, 149_500, 150_000), 'closed_at' => '2026-12-10T23:50:00+05:30'];

    dshPush($this, [['shift_open', dshOpen($this)], ['cash_move', $drop], ['shift_close', $close]])->assertOk();

    dshIn($this, function () {
        $shift = CounterShift::query()->sole();
        $close = ShiftClose::query()->sole();

        // The same instants as the device's, whatever the offset it wrote them in.
        expect($shift->opened_at->equalTo(CarbonImmutable::parse('2026-12-10 03:30:00', 'UTC')))->toBeTrue()
            ->and(ShiftCashMove::query()->sole()->moved_at->equalTo(CarbonImmutable::parse('2026-12-10 15:45:00', 'UTC')))->toBeTrue()
            ->and($close->closed_at->equalTo(CarbonImmutable::parse('2026-12-10 18:20:00', 'UTC')))->toBeTrue()
            ->and($close->closed_at->setTimezone('Asia/Kolkata')->format('Y-m-d H:i'))->toBe('2026-12-10 23:50')
            ->and($shift->business_date->toDateString())->toBe('2026-12-10')
            ->and($close->closed_on->toDateString())->toBe('2026-12-10');

        $voucher = Voucher::query()->where('source_type', 'counter_shift')->sole();
        expect($voucher->document_date->toDateString())->toBe('2026-12-10')
            ->and($voucher->posting_date->toDateString())->toBe('2026-12-10')
            ->and($voucher->total_paise)->toBe(500);
    });
});

/** The company's account with $key. */
function dshAccount(object $test, string $key): string
{
    return dshIn($test, fn (): string => Account::query()->where('company_id', $test->company->id)->where('system_key', $key)->sole()->id);
}

/**
 * A voucher's lines as [account key, debit, credit].
 *
 * @return list<array{0: string, 1: int, 2: int}>
 */
function dshLines(object $test, string $voucherId): array
{
    return dshIn($test, function () use ($voucherId): array {
        $lines = VoucherLine::query()->where('voucher_id', $voucherId)->orderBy('line_no')->get();
        // A built-in account by its key; a director's, by its name.
        $keys = Account::query()->whereIn('id', $lines->pluck('account_id'))->get()->mapWithKeys(fn (Account $account): array => [$account->id => $account->system_key ?? $account->name]);

        return array_values($lines->map(fn (VoucherLine $line): array => [(string) $keys[$line->account_id], $line->debit_paise, $line->credit_paise])->all());
    });
}

/** @return list<string> the voucher's flags */
function dshFlags(object $test, ?string $voucherId): array
{
    return dshIn($test, fn (): array => VoucherFlag::query()->where('voucher_id', $voucherId)->orderBy('flag')->pluck('flag')->all());
}

it('posts a counter app’s pay-outs and pay-ins by the device, dated the day recorded, flagged when the cashier lacked the right (S7b-3b)', function () {
    $stationery = dshAccount($this, 'stationery');
    dshIn($this, fn () => app(SettingsService::class)->set($this->owner, 'shifts.petty_expense_accounts', $this->company, [$stationery]));
    $petty = dshMove($this, 'petty_expense', 30_000, ['account_id' => $stationery, 'note' => 'Till rolls']);
    $drawings = dshMove($this, 'owner_drawings', 50_000, ['note' => 'For home']);
    $capital = dshMove($this, 'owner_capital', 2_500_000, ['note' => 'Change for the week']);
    // 2,000 − 300 − 500 + 25,000.
    $close = dshClose($this, 2_620_000, 2_620_000);

    $response = dshPush($this, [['shift_open', dshOpen($this)], ['cash_move', $petty], ['cash_move', $drawings], ['cash_move', $capital], ['shift_close', $close]])->assertOk();

    expect(dshResults($response))->toBe(array_fill(0, 5, 'stored'));

    $moves = dshIn($this, fn () => ShiftCashMove::query()->get()->keyBy('id'));
    $vouchers = dshIn($this, fn () => Voucher::query()->where('source_type', 'shift_cash_move')->get()->keyBy('source_id'));

    expect($vouchers)->toHaveCount(3)
        ->and($vouchers->every(fn (Voucher $voucher): bool => $voucher->posted_by === null && $voucher->document_date->toDateString() === '2026-12-10'))->toBeTrue()
        ->and($moves[$petty['move_id']]->only(['direction', 'account_id', 'voucher_id']))->toBe(['direction' => 'out', 'account_id' => $stationery, 'voucher_id' => $vouchers[$petty['move_id']]->id])
        ->and(dshLines($this, $vouchers[$petty['move_id']]->id))->toBe([['stationery', 30_000, 0], ['cash', 0, 30_000]])
        ->and(dshLines($this, $vouchers[$drawings['move_id']]->id))->toBe([['drawings', 50_000, 0], ['cash', 0, 50_000]])
        ->and(dshLines($this, $vouchers[$capital['move_id']]->id))->toBe([['cash', 2_500_000, 0], ['capital', 0, 2_500_000]])
        // A Cashier holds neither shifts.pay_expenses nor shifts.owner_cash. Not a company: no loan.
        ->and(dshFlags($this, $vouchers[$petty['move_id']]->id))->toBe(['without_right'])
        ->and(dshFlags($this, $vouchers[$capital['move_id']]->id))->toBe(['without_right']);

    dshIn($this, function () {
        expect(DeviceShiftSettlement::query()->sole()->only(['server_expected_cash_paise', 'expected_differs', 'voucher_id']))
            ->toBe(['server_expected_cash_paise' => 2_620_000, 'expected_differs' => false, 'voucher_id' => null])
            ->and(DB::table('audit_log')->where('action', 'shift.cash_moved')->pluck('actor_type')->unique()->all())->toBe(['device'])
            ->and(ShiftCashMoveHold::query()->count())->toBe(0);
    });
});

it('posts a company director’s cash to that director’s loan account, flagged by what was owed to them on the move’s day (S7b-3c)', function () {
    $director = dshIn($this, function () {
        app(SettingsService::class)->set($this->owner, 'business.constitution', $this->company, 'private_company');

        return app(CompanyDirectors::class)->add($this->owner, $this->company, 'Vikram Rao', null);
    });
    $named = ['director_id' => $director->id];
    $capital = dshMove($this, 'owner_capital', 2_000_000, $named);
    // Owed ₹20,000: even ₹500 out repays a loan of ₹20,000 or more in cash.
    $drawings = dshMove($this, 'owner_drawings', 50_000, $named);
    // Owed ₹19,500 by then: ₹25,000 out leaves his account ₹5,500 in debit, and nothing else.
    $repaid = dshMove($this, 'owner_drawings', 2_500_000, $named);

    expect(dshResults(dshPush($this, [['shift_open', dshOpen($this)], ['cash_move', $capital], ['cash_move', $drawings], ['cash_move', $repaid]])))->toBe(array_fill(0, 4, 'stored'));

    $vouchers = dshIn($this, fn () => Voucher::query()->where('source_type', 'shift_cash_move')->get()->keyBy('source_id'));
    $debit = dshIn($this, fn () => VoucherFlag::query()->where('flag', 'director_loan_debit')->sole());

    expect(dshLines($this, $vouchers[$capital['move_id']]->id))->toBe([['cash', 2_000_000, 0], ['Vikram Rao', 0, 2_000_000]])
        ->and(dshLines($this, $vouchers[$drawings['move_id']]->id))->toBe([['Vikram Rao', 50_000, 0], ['cash', 0, 50_000]])
        ->and(dshFlags($this, $vouchers[$capital['move_id']]->id))->toBe(['cash_loan_limit', 'without_right'])
        ->and(dshFlags($this, $vouchers[$drawings['move_id']]->id))->toBe(['cash_repayment_limit', 'without_right'])
        ->and(dshFlags($this, $vouchers[$repaid['move_id']]->id))->toBe(['director_loan_debit', 'without_right'])
        ->and($debit->only(['voucher_id', 'amount_paise']))->toBe(['voucher_id' => $vouchers[$repaid['move_id']]->id, 'amount_paise' => 550_000])
        ->and($vouchers[$capital['move_id']]->narration)->toStartWith('Director’s loan: cash in from the drawer at Counter 1')
        ->and(dshIn($this, fn () => ShiftCashMove::query()->whereKey($capital['move_id'])->sole()->director_id))->toBe($director->id)
        ->and(dshIn($this, fn () => PostingService::balanceOf(Account::query()->where('system_key', 'directors_loan')->where('company_id', $this->company->id)->sole())))->toBe(0);
});

it('holds a director’s cash that names no director or one not in use, and an Admin posts it on the director chosen, with that director’s checks', function () {
    $director = dshIn($this, function () {
        app(SettingsService::class)->set($this->owner, 'business.constitution', $this->company, 'private_company');

        return app(CompanyDirectors::class)->add($this->owner, $this->company, 'Vikram Rao', null);
    });
    $capital = dshMove($this, 'owner_capital', 500_000, ['director_id' => $director->id]);
    $unnamed = dshMove($this, 'owner_drawings', 800_000, ['note' => 'For home']);
    $unknown = dshMove($this, 'owner_drawings', 100_000, ['director_id' => (string) Str::uuid7(), 'note' => 'Petrol']);

    expect(dshResults(dshPush($this, [['shift_open', dshOpen($this)], ['cash_move', $capital], ['cash_move', $unnamed], ['cash_move', $unknown]])))->toBe(array_fill(0, 4, 'stored'));

    $holds = dshIn($this, fn () => ShiftCashMoveHold::query()->get()->keyBy('move_id'));

    expect($holds->map(fn (ShiftCashMoveHold $hold): string => $hold->reason)->all())->toEqual([
        $unnamed['move_id'] => 'director_not_named', $unknown['move_id'] => 'unknown_director',
    ])
        ->and($holds[$unknown['move_id']]->recorded_director_id)->toBe($unknown['director_id'])
        ->and(dshIn($this, fn () => ShiftCashMove::query()->whereKey($unknown['move_id'])->sole()->director_id))->toBeNull();

    // Owed ₹5,000 on the day: ₹8,000 out would leave his account ₹3,000 in debit.
    $this->actingAs($this->owner)->get(route('devices.index'))->assertOk()->assertInertia(fn (Assert $page) => $page
        ->has('heldPayOuts', 2)
        ->where('heldPayOuts.0.by_directors', true)
        ->where('heldPayOuts.0.reason', 'director_not_named')
        ->where('heldPayOuts.0.director_id', null)
        ->where('heldPayOuts.0.shared_note', null)
        ->where('heldPayOuts.0.directors', [[
            'id' => $director->id,
            'name' => 'Vikram Rao',
            'warnings' => ['This leaves Vikram Rao’s loan account in debit by ₹3,000: the company would be lending to a director. Section 185 of the Companies Act, 2013 restricts loans to directors, and income tax can treat them as a deemed dividend (the Income-tax Act, 2025).'],
        ]]));

    $decide = fn (string $moveId, array $body) => $this->actingAs($this->owner)->post(route('devices.pay-outs.decide', $holds[$moveId]->id), $body);

    $decide($unknown['move_id'], ['decision' => 'as_recorded', 'reason' => 'Vikram took it'])->assertSessionHasErrors(['director_id' => 'Choose the director whose loan this is.']);
    $decide($unnamed['move_id'], ['decision' => 'as_recorded', 'director_id' => $director->id, 'reason' => 'Vikram took it home'])->assertSessionHasNoErrors();
    // Owed −₹3,000 now: ₹1,000 more leaves ₹4,000 in debit.
    $decide($unknown['move_id'], ['decision' => 'as_recorded', 'director_id' => $director->id, 'reason' => 'Vikram, petrol'])->assertSessionHasNoErrors();

    $decisions = dshIn($this, fn () => ShiftCashMoveDecision::query()->get()->keyBy('hold_id'));
    $voucherOf = fn (string $moveId): Voucher => dshIn($this, fn () => Voucher::query()->findOrFail($decisions[$holds[$moveId]->id]->voucher_id));

    expect($decisions[$holds[$unnamed['move_id']]->id]->director_id)->toBe($director->id)
        ->and(dshLines($this, $voucherOf($unnamed['move_id'])->id))->toBe([['Vikram Rao', 800_000, 0], ['cash', 0, 800_000]])
        ->and(dshFlags($this, $voucherOf($unnamed['move_id'])->id))->toBe(['director_loan_debit', 'without_right'])
        ->and(dshIn($this, fn () => VoucherFlag::query()->where('voucher_id', $voucherOf($unknown['move_id'])->id)->where('flag', 'director_loan_debit')->value('amount_paise')))->toBe(400_000)
        ->and(dshIn($this, fn () => DB::table('audit_log')->where('action', 'shift.pay_decided')->count()))->toBe(2);
});

it('holds a petty expense to an account it may not post to, and an Admin posts it as recorded, to another account or to Cash short or over', function () {
    $stationery = dshAccount($this, 'stationery');
    $rent = dshAccount($this, 'rent');
    dshIn($this, fn () => app(SettingsService::class)->set($this->owner, 'shifts.petty_expense_accounts', $this->company, [$stationery]));
    $notChosen = dshMove($this, 'petty_expense', 40_000, ['account_id' => $rent, 'note' => 'Rent part']);
    $unknown = dshMove($this, 'petty_expense', 10_000, ['account_id' => (string) Str::uuid7(), 'note' => 'Tea']);
    $missing = dshMove($this, 'petty_expense', 5_000, ['account_id' => $rent, 'note' => 'Cleaner']);

    expect(dshResults(dshPush($this, [['shift_open', dshOpen($this)], ['sales_invoice', dshBill($this)], ['cash_move', $notChosen], ['cash_move', $unknown], ['cash_move', $missing]])))
        ->toBe(array_fill(0, 5, 'stored'));

    $holds = dshIn($this, fn () => ShiftCashMoveHold::query()->get()->keyBy('move_id'));

    expect($holds->map(fn (ShiftCashMoveHold $hold): string => $hold->reason)->all())->toEqual([
        $notChosen['move_id'] => 'account_not_chosen', $unknown['move_id'] => 'unknown_account', $missing['move_id'] => 'account_not_chosen',
    ])
        ->and($holds[$notChosen['move_id']]->detail)->toBe('“Rent” isn’t one of the company’s petty expense accounts.')
        ->and(dshIn($this, fn () => Voucher::query()->where('source_type', 'shift_cash_move')->count()))->toBe(0)
        ->and(dshIn($this, fn () => ShiftCashMove::query()->whereKey($unknown['move_id'])->sole()->account_id))->toBeNull()
        ->and(dshIn($this, fn () => Notice::query()->where('kind', Notices::SHIFT_PAY_HELD)->get()->pluck('data')->firstWhere('amount_paise', 40_000)))
        ->toEqual(['counter' => 'Counter 1', 'device' => $this->device->name, 'reason' => 'account_not_chosen', 'what' => 'petty_expense', 'by_directors' => false, 'amount_paise' => 40_000]);

    // The report shows them held, and the shift by cashier: the bill and the cash moved out.
    $report = dshIn($this, fn () => app(ShiftReport::class)->of(CounterShift::query()->sole()));
    expect(array_column($report['moves'], 'held'))->toBe(['account_not_chosen', 'unknown_account', 'account_not_chosen'])
        ->and($report['cashiers'])->toBe([['name' => 'Ravi Cashier', 'bills' => 1, 'bills_paise' => 10_000, 'notes' => 0, 'notes_paise' => 0, 'cash_paise' => 10_000, 'moved_in_paise' => 0, 'moved_out_paise' => 55_000]]);

    // The Devices page lists them for an Admin to decide.
    $this->actingAs($this->owner)->get(route('devices.index'))->assertOk()->assertInertia(fn (Assert $page) => $page
        ->has('heldPayOuts', 3)
        ->where('heldPayOuts.0.what', 'petty_expense')
        ->where('heldPayOuts.0.amount_paise', 40_000)
        ->where('heldPayOuts.0.recorded_account', 'Rent')
        ->where('heldPayOuts.0.cashier', 'Ravi Cashier')
        ->where('heldPayOuts.0.reason', 'account_not_chosen')
        ->where('heldPayOuts.0.can_decide', true)
        ->where('heldPayOuts.0.by_directors', false)
        ->where('heldPayOuts.0.accounts', [['id' => $stationery, 'name' => 'Printing and stationery']])
        ->where('heldPayOuts.1.recorded_account', null));

    // Only an Admin decides.
    expect(fn () => dshIn($this, fn () => app(HeldPayOuts::class)->decide($this->manager, $holds[$notChosen['move_id']], 'as_recorded', null, 'Rent is fine')))
        ->toThrow(AuthorizationException::class);

    $decide = fn (string $moveId, array $body) => $this->actingAs($this->owner)->post(route('devices.pay-outs.decide', $holds[$moveId]->id), $body);

    // (a) As recorded: to Rent, flagged as not a petty expense account.
    $decide($notChosen['move_id'], ['decision' => 'as_recorded'])->assertSessionHasErrors('reason');
    $decide($notChosen['move_id'], ['decision' => 'as_recorded', 'reason' => 'Rent paid from the drawer, agreed'])->assertSessionHasNoErrors();
    // (b) Another account: only one of the petty expense accounts; not as recorded when the account isn't the company's.
    $decide($unknown['move_id'], ['decision' => 'as_recorded', 'reason' => 'Tea'])->assertSessionHasErrors(['decision' => 'The account it recorded isn’t in this company’s chart. Post it to another account, or to Cash short or over.']);
    $decide($unknown['move_id'], ['decision' => 'other_account', 'account_id' => $rent, 'reason' => 'Tea'])->assertSessionHasErrors(['account_id' => 'Choose one of the petty expense accounts.']);
    $decide($unknown['move_id'], ['decision' => 'other_account', 'account_id' => $stationery, 'reason' => 'It was paper, not tea'])->assertSessionHasNoErrors();
    // (c) Cash short or over, to be recovered from the cashier.
    $decide($missing['move_id'], ['decision' => 'short_over', 'reason' => 'No receipt; Ravi repays'])->assertSessionHasNoErrors();
    $decide($missing['move_id'], ['decision' => 'short_over', 'reason' => 'Again'])->assertSessionHasErrors(['decision' => 'This pay-out was already decided.']);

    $decisions = dshIn($this, fn () => ShiftCashMoveDecision::query()->get()->keyBy('hold_id'));
    $voucherOf = fn (string $moveId): Voucher => dshIn($this, fn () => Voucher::query()->findOrFail($decisions[$holds[$moveId]->id]->voucher_id));

    expect($decisions->map(fn (ShiftCashMoveDecision $decision): array => [$decision->decision, $decision->decided_by])->values()->all())
        ->toEqualCanonicalizing([['as_recorded', $this->owner->id], ['other_account', $this->owner->id], ['short_over', $this->owner->id]])
        ->and($decisions[$holds[$notChosen['move_id']]->id]->account_id)->toBe($rent)
        ->and(dshLines($this, $voucherOf($notChosen['move_id'])->id))->toBe([['rent', 40_000, 0], ['cash', 0, 40_000]])
        ->and(dshFlags($this, $voucherOf($notChosen['move_id'])->id))->toBe(['account_not_chosen', 'without_right'])
        ->and(dshLines($this, $voucherOf($unknown['move_id'])->id))->toBe([['stationery', 10_000, 0], ['cash', 0, 10_000]])
        ->and(dshLines($this, $voucherOf($missing['move_id'])->id))->toBe([['cash_short_over', 5_000, 0], ['cash', 0, 5_000]])
        ->and($voucherOf($missing['move_id'])->narration)->toContain('to be recovered from the cashier')
        ->and($voucherOf($missing['move_id'])->posted_by)->toBe($this->owner->id)
        ->and($voucherOf($missing['move_id'])->document_date->toDateString())->toBe('2026-12-10')
        ->and(dshIn($this, fn () => DB::table('audit_log')->where('action', 'shift.pay_decided')->count()))->toBe(3);

    $this->actingAs($this->owner)->get(route('devices.index'))->assertOk()->assertInertia(fn (Assert $page) => $page->has('heldPayOuts', 0));
    $report = dshIn($this, fn () => app(ShiftReport::class)->of(CounterShift::query()->sole()));
    expect(array_column($report['moves'], 'held'))->toBe([null, null, null])
        ->and($report['moves'][0]['flags'])->toEqualCanonicalizing(['account_not_chosen', 'without_right']);
});

it('flags, never refuses, a device’s undo of a director’s cash in that leaves their account in debit', function () {
    $director = dshIn($this, function () {
        app(SettingsService::class)->set($this->owner, 'business.constitution', $this->company, 'private_company');

        return app(CompanyDirectors::class)->add($this->owner, $this->company, 'Vikram Rao', null);
    });
    $named = ['director_id' => $director->id];
    $capital = dshMove($this, 'owner_capital', 100_000, $named);
    $drawings = dshMove($this, 'owner_drawings', 50_000, $named);
    $undo = dshMove($this, 'correction', 1, ['corrects_id' => $capital['move_id']]);

    expect(dshResults(dshPush($this, [['shift_open', dshOpen($this)], ['cash_move', $capital], ['cash_move', $drawings], ['cash_move', $undo]])))->toBe(array_fill(0, 4, 'stored'));

    $reversal = dshIn($this, fn () => Voucher::query()->where('kind', 'reversal')->sole());

    expect(dshFlags($this, $reversal->id))->toBe(['director_loan_debit'])
        ->and(dshIn($this, fn () => VoucherFlag::query()->where('voucher_id', $reversal->id)->value('amount_paise')))->toBe(50_000)
        ->and($reversal->narration)->toBe('Undone at Counter 1: Director’s loan: cash in (Vikram Rao) recorded by mistake');
});

it('undoes a posted pay-out by reversing its voucher, and a held one by settling it, on the device’s correction', function () {
    $stationery = dshAccount($this, 'stationery');
    dshIn($this, fn () => app(SettingsService::class)->set($this->owner, 'shifts.petty_expense_accounts', $this->company, [$stationery]));
    $posted = dshMove($this, 'petty_expense', 30_000, ['account_id' => $stationery]);
    $held = dshMove($this, 'petty_expense', 40_000, ['account_id' => dshAccount($this, 'rent')]);

    expect(dshResults(dshPush($this, [
        ['shift_open', dshOpen($this)], ['cash_move', $posted], ['cash_move', $held],
        ['cash_move', dshMove($this, 'correction', 1, ['corrects_id' => $posted['move_id']])],
        ['cash_move', dshMove($this, 'correction', 1, ['corrects_id' => $held['move_id']])],
    ])))->toBe(array_fill(0, 5, 'stored'));

    dshIn($this, function () use ($posted, $held) {
        $original = Voucher::query()->where('source_type', 'shift_cash_move')->where('kind', 'cash_payment')->sole();
        $reversal = Voucher::query()->where('kind', 'reversal')->sole();
        $hold = ShiftCashMoveHold::query()->where('move_id', $held['move_id'])->sole();

        expect($original->source_id)->toBe($posted['move_id'])
            ->and($reversal->reverses_voucher_id)->toBe($original->id)
            ->and($reversal->posted_by)->toBeNull()
            ->and($reversal->narration)->toBe('Undone at Counter 1: Petty expense recorded by mistake')
            ->and(ShiftCashMove::query()->where('corrects_id', $posted['move_id'])->sole()->voucher_id)->toBe($reversal->id)
            ->and(ShiftCashMoveDecision::query()->where('hold_id', $hold->id)->sole()->only(['decision', 'voucher_id', 'decided_by']))
            ->toBe(['decision' => 'corrected', 'voucher_id' => null, 'decided_by' => null])
            ->and(Voucher::query()->count())->toBe(2);
    });

    $hold = dshIn($this, fn () => ShiftCashMoveHold::query()->sole());
    $this->actingAs($this->owner)->post(route('devices.pay-outs.decide', $hold->id), ['decision' => 'short_over', 'reason' => 'Late'])
        ->assertSessionHasErrors(['decision' => 'The counter corrected this pay-out: nothing is posted.']);
});

it('lists as posted after the close only what posted after the server settled it, at the document’s own amount, and names the device on its vouchers', function () {
    $stationery = dshAccount($this, 'stationery');
    dshIn($this, fn () => app(SettingsService::class)->set($this->owner, 'shifts.petty_expense_accounts', $this->company, [$stationery]));
    $petty = dshMove($this, 'petty_expense', 30_000, ['account_id' => $stationery]);
    $held = dshMove($this, 'petty_expense', 40_000, ['account_id' => dshAccount($this, 'rent')]);
    // ₹2,000 + ₹100 − ₹300 − ₹400. The device's close time (17:30 on 10 Dec) is long before the push.
    $close = dshClose($this, 140_000, 140_000);

    expect(dshResults(dshPush($this, [['shift_open', dshOpen($this)], ['sales_invoice', dshBill($this)], ['cash_move', $petty], ['cash_move', $held], ['shift_close', $close]])))
        ->toBe(array_fill(0, 5, 'stored'));

    $report = fn (): array => dshIn($this, fn () => app(ShiftReport::class)->of(CounterShift::query()->sole()));

    // The bill and the pay-out came in the close's push: they posted before the settlement.
    expect(dshIn($this, fn () => DeviceShiftSettlement::query()->count()))->toBe(1)
        ->and($report()['after_close'])->toBe([]);

    // The Admin decides the held one later (the clock is frozen in these tests).
    $this->travel(10)->minutes();
    $hold = dshIn($this, fn () => ShiftCashMoveHold::query()->sole());
    $this->actingAs($this->owner)->post(route('devices.pay-outs.decide', $hold->id), ['decision' => 'as_recorded', 'reason' => 'Rent paid from the drawer'])->assertSessionHasNoErrors();
    $decided = dshIn($this, fn () => Voucher::query()->findOrFail(ShiftCashMoveDecision::query()->sole()->voucher_id));

    expect($report()['after_close'])->toBe([['number' => $decided->number, 'kind' => 'cash_payment', 'posting_date' => '2026-12-10', 'amount_paise' => 40_000]]);

    // A voucher the device posted names it, its counter and the cashier; one an Admin posted, the Admin.
    $sale = dshIn($this, fn () => Voucher::query()->where('source_type', 'sales_invoice')->sole());
    $pay = dshIn($this, fn () => Voucher::query()->where('source_type', 'shift_cash_move')->where('source_id', $petty['move_id'])->sole());
    $device = ['device' => $this->device->name, 'counter' => 'Counter 1', 'cashier' => 'Ravi Cashier'];

    foreach ([$sale, $pay] as $voucher) {
        $this->actingAs($this->owner)->get(route('vouchers.show', $voucher->id))->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('voucher.posted_by', null)
            ->where('voucher.posted_by_device', $device));
    }

    $this->actingAs($this->owner)->get(route('vouchers.show', $decided->id))->assertOk()->assertInertia(fn (Assert $page) => $page
        ->where('voucher.posted_by', 'Asha Admin')
        ->where('voucher.posted_by_device', null));
});
