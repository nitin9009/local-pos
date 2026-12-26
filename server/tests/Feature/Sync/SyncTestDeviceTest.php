<?php

declare(strict_types=1);

use App\Accounting\Ledgers;
use App\Business\CompanyDirectors;
use App\Business\CompanyService;
use App\Console\Commands\SyncTestDeviceCommand;
use App\Devices\CounterService;
use App\Devices\DeviceEnrolments;
use App\Items\ItemService;
use App\Models\Account;
use App\Models\CounterShift;
use App\Models\Device;
use App\Models\DeviceBillHold;
use App\Models\DeviceKeyEscrow;
use App\Models\DeviceShiftSettlement;
use App\Models\SalesCreditNote;
use App\Models\SalesInvoice;
use App\Models\ShiftCount;
use App\Models\TaxRate;
use App\Models\Unit;
use App\Models\User;
use App\Models\VoucherFlag;
use App\Settings\Gstin;
use App\Settings\SettingsService;
use App\Sync\Push\DeviceBillHolds;
use App\Tax\TaxRates;
use App\Tenancy\TenantContext;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\File;

/*
 * The staging test device (ADR 0044): refused in production and without
 * SYNC_TEST_DEVICE; signs up through the real device API, pushes a
 * scenario file signed with its own key, replays its last batch, and
 * forgets its key.
 *
 * No time travel: the sign-up code and the device's challenge expire by
 * the database's clock (pg_catalog.now()), so the test runs on today's
 * date, and finds bills by their totals, not their numbers. The scenario
 * figures-differ sells the QA shirt (L,
 * ₹799, 5%) printed at 12%, and a kilo of toor dal (₹140, exempt) whose
 * total is ₹1 more than its line.
 */

beforeEach(function () {
    config(['sync.test_device' => true]);

    $this->tenant = tenantWithRoles('Test device shop');
    $this->owner = User::factory()->withTwoFactor()->create();
    $this->folders = [];

    app(TenantContext::class)->run($this->tenant, function () {
        giveRole($this->owner, 'admin', owner: true);
        $companies = app(CompanyService::class);
        $first14 = '23ZZZCQ9999Z1Z';
        $company = $companies->create($this->owner, ['name' => 'Gwalior POS', 'gstin' => $first14.Gstin::checkCharacter($first14), 'state_code' => '23']);
        $branch = $companies->createBranch($this->owner, $company, 'Gwalior', 'GWL');
        $this->counter = app(CounterService::class)->create($this->owner, $branch, 'Counter PC 1', 'PC1')->load('branch');

        $item = fn (string $name, string $unit, string $rate, array $options, int $price, int $cost) => app(ItemService::class)->create($this->owner, [
            'name' => $name,
            'kind' => 'goods',
            'category_id' => null,
            'brand_id' => null,
            'hsn_code' => null,
            'tax_rate_id' => TaxRate::query()->where('system_key', $rate)->sole()->id,
            'base_unit_id' => Unit::query()->where('system_key', $unit)->sole()->id,
            'prices_include_tax' => true,
        ], ['sku' => null, 'options' => $options, 'mrp_paise' => null, 'sale_price_paise' => $price, 'cost_paise' => $cost]);

        $item('QA Import Cotton shirt', 'pcs', 'gst_5', ['Size' => 'L'], 79_900, 38_000);
        $item('QA Import Toor dal', 'kg', 'exempt', [], 14_000, 11_000);
        $this->code = app(DeviceEnrolments::class)->createCode($this->owner, $this->counter)['code'];
    });
});

afterEach(function () {
    foreach (glob(storage_path(SyncTestDeviceCommand::FOLDER.'/*')) ?: [] as $folder) {
        if (in_array(basename($folder), $this->folders, true)) {
            File::deleteDirectory($folder);
        }
    }
});

function stdEnrolled(object $test): Device
{
    $status = Artisan::call('sync:test-device', ['action' => 'enrol', 'target' => $test->code]);
    expect($status)->toBe(0, Artisan::output());

    return app(TenantContext::class)->run($test->tenant, function () use ($test): Device {
        $device = Device::query()->where('counter_id', $test->counter->id)->sole();
        $test->folders[] = $device->id;
        // As an Admin approves it on the Devices page.
        $device->forceFill(['status' => Device::STATUS_ACTIVE, 'approved_at' => now(), 'approved_by' => $test->owner->id])->save();

        return $device;
    });
}

it('works only outside production, with SYNC_TEST_DEVICE', function () {
    config(['sync.test_device' => false]);
    $this->artisan('sync:test-device', ['action' => 'enrol', 'target' => $this->code])
        ->expectsOutput('The test device works only outside production, with SYNC_TEST_DEVICE=true in .env.')
        ->assertFailed();

    config(['sync.test_device' => true]);
    $this->app['env'] = 'production';
    $this->artisan('sync:test-device', ['action' => 'enrol', 'target' => $this->code])->assertFailed();
    $this->app['env'] = 'testing';

    expect(app(TenantContext::class)->run($this->tenant, fn () => Device::query()->count()))->toBe(0);
});

it('signs up through the device API, keeping its key to itself', function () {
    $device = stdEnrolled($this);
    $folder = SyncTestDeviceCommand::folder($device->id);

    expect($device->name)->toBe('Staging test device')
        ->and($device->key_protection)->toBe('software')
        ->and(file_get_contents("{$folder}/key.pem"))->toStartWith('-----BEGIN')
        ->and(json_decode((string) file_get_contents("{$folder}/state.json"), true))->toMatchArray(['tenant_id' => $this->tenant->id, 'device_id' => $device->id, 'seq' => 0]);

    if (DIRECTORY_SEPARATOR === '/') {
        expect(fileperms("{$folder}/key.pem") & 0777)->toBe(0600);
    }
});

it('pushes a scenario signed with its key, replays it, and forgets its key', function () {
    $device = stdEnrolled($this);

    $this->artisan('sync:test-device', ['action' => 'push', 'target' => $device->id, 'scenario' => 'figures-differ'])
        ->expectsOutput('Pushing 2 entries.')
        ->expectsOutput('The server answered 200.')
        ->assertSuccessful();

    app(TenantContext::class)->run($this->tenant, function () {
        $shirt = SalesInvoice::query()->where('total_paise', 79_900)->sole();

        // ₹799 at 12%: 79900 × 6% ÷ 112% = 4280.36 → ₹42.80 each, as printed.
        // The flag is the tax off on the line: CGST and SGST, ₹23.78 each.
        expect([$shirt->cgst_paise, $shirt->sgst_paise, $shirt->total_paise])->toBe([4_280, 4_280, 79_900])
            ->and(VoucherFlag::query()->where('flag', VoucherFlag::FIGURES_DIFFER)->sole()->amount_paise)->toBe(2 * (4_280 - 1_902))
            // The dal's bill of supply: ₹141 for a ₹140 line.
            ->and(DeviceBillHold::query()->sole()->reason)->toBe(DeviceBillHold::FIGURES_INCONSISTENT);
    });

    // The same batch again: nothing new is stored or posted.
    $this->artisan('sync:test-device', ['action' => 'push', 'target' => $device->id, '--replay' => true])->assertSuccessful();
    expect(app(TenantContext::class)->run($this->tenant, fn () => [SalesInvoice::query()->count(), DeviceBillHold::query()->count()]))->toBe([1, 1]);

    $this->artisan('sync:test-device', ['action' => 'forget', 'target' => $device->id])
        ->expectsOutput('The test device’s key and state are deleted. Revoke the device on the Devices page too.')
        ->assertSuccessful();
    expect(is_dir(SyncTestDeviceCommand::folder($device->id)))->toBeFalse();

    $this->artisan('sync:test-device', ['action' => 'push', 'target' => $device->id, 'scenario' => 'figures-differ'])
        ->expectsOutput('This server holds no key for that device: enrol a test device first.')
        ->assertFailed();
});

it('sends a key escrow: stored, then already held, and refused while no key is in place (ADR 0047 §7)', function () {
    $device = stdEnrolled($this);

    config(['escrow.current' => null]);
    $this->artisan('sync:test-device', ['action' => 'escrow', 'target' => $device->id])
        ->expectsOutput('The pull names escrow key none and lists 0 of this device’s database keys as held.')
        ->expectsOutputToContain('The server answered 409.')
        ->assertFailed();

    config(['escrow.current' => 'v1', 'escrow.keys' => ['v1' => str_repeat('a', 64)]]);
    $keyOne = SyncTestDeviceCommand::testDbKeyId($device->id, '1');

    $this->artisan('sync:test-device', ['action' => 'escrow', 'target' => $device->id])
        ->expectsOutput('The pull names escrow key v1 and lists 0 of this device’s database keys as held.')
        ->expectsOutput("Database key 1 is {$keyOne}. The server answered 201.")
        ->assertSuccessful();
    $this->artisan('sync:test-device', ['action' => 'escrow', 'target' => $device->id])
        ->expectsOutput('The pull names escrow key v1 and lists 1 of this device’s database keys as held.')
        ->expectsOutput("Database key 1 is {$keyOne}. The server answered 200.")
        ->assertSuccessful();
    $this->artisan('sync:test-device', ['action' => 'escrow', 'target' => $device->id, '--db-key' => '2'])
        ->expectsOutputToContain('The server answered 201.')
        ->assertSuccessful();
    $this->artisan('sync:test-device', ['action' => 'escrow', 'target' => $device->id, '--db-key' => '0'])
        ->expectsOutput('--db-key is a number from 1 to 9999.')
        ->assertFailed();

    expect(app(TenantContext::class)->run($this->tenant, fn () => DeviceKeyEscrow::query()->where('device_id', $device->id)->count()))->toBe(2);
});

it('sends a credit note returning more than is left, which the server holds for Reject only (S7b-2)', function () {
    $device = stdEnrolled($this);

    // A kilo of dal sold, and returned in full by its own note.
    $this->artisan('sync:test-device', ['action' => 'push', 'target' => $device->id, 'scenario' => 'waiting-return'])
        ->expectsOutputToContain(': stored, waiting to post')
        ->assertSuccessful();
    $this->artisan('sync:test-device', ['action' => 'push', 'target' => $device->id, 'scenario' => 'fill'])
        ->expectsOutputToContain(': stored, posted')
        ->assertSuccessful();
    $bill = app(TenantContext::class)->run($this->tenant, fn () => SalesInvoice::query()->sole()->number);

    // A counter that missed that return sends another, signed and numbered as usual.
    $this->artisan('sync:test-device', ['action' => 'push', 'target' => $device->id, 'scenario' => 'over-return', '--var' => ['bill='.$bill]])
        ->expectsOutputToContain(': stored, held (Returns more than is left)')
        ->assertSuccessful();

    $hold = app(TenantContext::class)->run($this->tenant, fn () => DeviceBillHold::query()->with('deviceBill')->sole());
    expect($hold->reason)->toBe(DeviceBillHold::RETURN_EXCEEDS_SALE)
        ->and($hold->detail)->toContain('but none of it is left on the bill.')
        ->and($hold->deviceBill->doc_type)->toBe('credit_note')
        ->and($hold->deviceBill->number)->toMatch('#^PC1/R\d{4}/0002$#')
        ->and(app(TenantContext::class)->run($this->tenant, fn () => SalesCreditNote::query()->count()))->toBe(1);

    $shown = collect($this->actingAs($this->owner)->get(route('devices.index'))->assertOk()->inertiaProps('heldBills'))->sole();
    expect($shown['reason'])->toBe(DeviceBillHold::RETURN_EXCEEDS_SALE)
        ->and($shown['accept_refusal'])->toBe(DeviceBillHolds::acceptRefusal(DeviceBillHold::RETURN_EXCEEDS_SALE))
        ->and($shown['accept_refusal'])->not->toBeNull();
});

it('asks for what a scenario needs filled in', function () {
    $device = stdEnrolled($this);

    $this->artisan('sync:test-device', ['action' => 'push', 'target' => $device->id, 'scenario' => 'plain-bills'])
        ->expectsOutput('This scenario needs --var qa_traders_gstin=<value>.')
        ->assertFailed();
    $this->artisan('sync:test-device', ['action' => 'push', 'target' => $device->id, 'scenario' => '../secrets'])->assertFailed();
});

it('pushes credit notes against the bills a scenario built, in this run or an earlier one (S7b-2)', function () {
    $device = stdEnrolled($this);
    /** @return list<string> the holds' reasons, for one kind of document */
    $reasons = fn (string $docType): array => app(TenantContext::class)->run($this->tenant, fn () => DeviceBillHold::query()
        ->whereHas('deviceBill', fn ($query) => $query->where('doc_type', $docType))->orderBy('reason')->pluck('reason')->all());

    // A held bill, and a note against it: held until the bill is decided.
    $this->artisan('sync:test-device', ['action' => 'push', 'target' => $device->id, 'scenario' => 'held-returns'])->assertSuccessful();

    expect($reasons('bill_of_supply'))->toBe([DeviceBillHold::FIGURES_INCONSISTENT])
        ->and($reasons('credit_note'))->toBe([DeviceBillHold::BILL_HELD]);

    // Rejected, the bill makes a later note against it (by its ref, from the device's state) held at once.
    app(TenantContext::class)->run($this->tenant, fn () => app(DeviceBillHolds::class)->reject($this->owner, DeviceBillHold::query()->where('reason', DeviceBillHold::FIGURES_INCONSISTENT)->sole(), 'Printed total is wrong.'));
    $this->artisan('sync:test-device', ['action' => 'push', 'target' => $device->id, 'scenario' => 'rejected-return'])->assertSuccessful();

    expect($reasons('credit_note'))->toBe([DeviceBillHold::BILL_HELD, DeviceBillHold::BILL_REJECTED]);

    // A note whose bill is held back on the device waits, and posts once fill sends the bill.
    $this->artisan('sync:test-device', ['action' => 'push', 'target' => $device->id, 'scenario' => 'waiting-return'])
        ->expectsOutput('Pushing 1 entries, holding back 1.')
        ->assertSuccessful();
    expect(app(TenantContext::class)->run($this->tenant, fn () => SalesCreditNote::query()->count()))->toBe(0);

    $this->artisan('sync:test-device', ['action' => 'push', 'target' => $device->id, 'scenario' => 'fill'])->assertSuccessful();

    app(TenantContext::class)->run($this->tenant, function () {
        $note = SalesCreditNote::query()->sole();

        expect($note->total_paise)->toBe(14_000)
            ->and($note->gst_reduced)->toBeFalse()
            ->and(SalesInvoice::query()->whereKey($note->invoice_id)->value('total_paise'))->toBe(14_000);
    });
});

it('pushes a shift: its open, cash moves, cleared bill and close, with the bills of the shift (S7b-3a)', function () {
    $device = stdEnrolled($this);

    // ₹2,000 float, the shirt (₹799) in cash, the dal (₹280) by UPI, ₹500 to the safe: ₹2,299 expected, ₹2,289 counted.
    $this->artisan('sync:test-device', ['action' => 'push', 'target' => $device->id, 'scenario' => 'shift', '--cashier' => $this->owner->email])
        ->expectsOutput('Shift open (float ₹2,000.00): stored')
        ->expectsOutput('Cash move safe_drop ₹500.00: stored')
        ->expectsOutput('Cleared bill (2 lines, ₹150.00): stored')
        ->expectsOutput('Shift close (counted ₹2,289.00, the device expected ₹2,299.00): stored, settled; waits for approval')
        ->assertSuccessful();

    app(TenantContext::class)->run($this->tenant, function () {
        $shift = CounterShift::query()->sole();

        expect(SalesInvoice::query()->where('shift_id', $shift->id)->count())->toBe(2)
            ->and(ShiftCount::query()->sole()->only(['cash_paise', 'expected_cash_paise', 'upi_paise', 'difference_paise']))
            ->toBe(['cash_paise' => 228_900, 'expected_cash_paise' => 229_900, 'upi_paise' => 28_000, 'difference_paise' => -1_000])
            ->and(DeviceShiftSettlement::query()->sole()->expected_differs)->toBeFalse();
    });

    // A shift whose bill is held waits for the Admin's decision.
    $this->artisan('sync:test-device', ['action' => 'push', 'target' => $device->id, 'scenario' => 'shift-waiting', '--cashier' => $this->owner->email])
        ->expectsOutput('Shift close (counted ₹1,141.00, the device expected ₹1,141.00): stored, waiting for 1 bill or note')
        ->assertSuccessful();

    app(TenantContext::class)->run($this->tenant, function () {
        app(DeviceBillHolds::class)->reject($this->owner, DeviceBillHold::query()->sole(), 'Printed total is wrong.');

        expect(DeviceShiftSettlement::query()->count())->toBe(2)
            ->and(DeviceShiftSettlement::query()->where('expected_differs', true)->sole()->server_expected_cash_paise)->toBe(100_000);
    });
});

/**
 * Pushes $scenario and returns its document lines, voucher numbers
 * written as "<CP>" or "<CR>": they follow the real date's year.
 *
 * @param  list<string>  $vars
 * @return list<string>
 */
function stdShiftLines(object $test, Device $device, string $scenario, array $vars = []): array
{
    $status = Artisan::call('sync:test-device', ['action' => 'push', 'target' => $device->id, 'scenario' => $scenario, '--cashier' => $test->owner->email, '--var' => $vars]);
    $output = Artisan::output();
    expect($status)->toBe(0, $output);

    $lines = array_values(array_filter(explode("\n", $output), fn (string $line): bool => str_starts_with($line, 'Shift ') || str_starts_with($line, 'Cash move ')));

    return array_map(fn (string $line): string => (string) preg_replace('~\b(CP|CR)/\d{2}-\d{2}/\d{5}\b~', '<$1>', rtrim($line)), $lines);
}

it('pushes pay-outs, printing each one’s voucher, flags or hold (S7b-3b)', function () {
    $device = stdEnrolled($this);
    app(TenantContext::class)->run($this->tenant, function () {
        $company = $this->counter->branch->company;
        $stationery = Account::query()->where('company_id', $company->id)->where('system_key', 'stationery')->value('id');
        app(SettingsService::class)->set($this->owner, 'shifts.petty_expense_accounts', $company, [$stationery]);
    });

    expect(stdShiftLines($this, $device, 'shift-pay'))->toBe([
        'Shift open (float ₹2,000.00): stored',
        'Cash move petty_expense ₹300.00: stored, posted as <CP>',
        'Cash move petty_expense ₹400.00: stored, held for an Admin (account_not_chosen)',
        'Cash move petty_expense ₹150.00: stored, held for an Admin (account_not_chosen)',
        'Cash move petty_expense ₹50.00: stored, held for an Admin (account_not_chosen)',
        'Cash move owner_drawings ₹500.00: stored, posted as <CP>',
        'Cash move owner_capital ₹25,000.00: stored, posted as <CR>',
        'Shift close (counted ₹26,399.00, the device expected ₹26,399.00): stored, settled; nothing to post',
    ]);
});

it('pushes a director’s cash on their own loan account, flagged by what is owed to them (S7b-3c)', function () {
    $device = stdEnrolled($this);
    $director = app(TenantContext::class)->run($this->tenant, function () {
        $company = $this->counter->branch->company;
        app(SettingsService::class)->set($this->owner, 'business.constitution', $company, 'private_company');

        return app(CompanyDirectors::class)->add($this->owner, $company, 'Asha Verma', null);
    });

    expect(stdShiftLines($this, $device, 'shift-directors', ['director=Asha Verma']))->toBe([
        'Shift open (float ₹2,000.00): stored',
        'Cash move owner_capital ₹25,000.00: stored, posted as <CR> (cash_loan_limit)',
        'Cash move owner_drawings ₹500.00: stored, posted as <CP> (cash_repayment_limit)',
        'Cash move owner_drawings ₹20,000.00: stored, posted as <CP> (cash_repayment_limit)',
        'Cash move owner_drawings ₹6,000.00: stored, posted as <CP> (director_loan_debit)',
        'Cash move owner_drawings ₹100.00: stored, held for an Admin (director_not_named)',
        'Shift close (counted ₹400.00, the device expected ₹400.00): stored, settled; nothing to post',
    ]);

    app(TenantContext::class)->run($this->tenant, function () use ($director) {
        expect(VoucherFlag::query()->where('flag', 'director_loan_debit')->value('amount_paise'))->toBe(150_000)
            // Everything posted went to her own account: −25,000 + 500 + 20,000 + 6,000.
            ->and(app(Ledgers::class)->accountBalances($this->counter->branch->company, [$director->account_id], TaxRates::today()->toDateString()))->toBe([$director->account_id => 150_000]);
    });
});
