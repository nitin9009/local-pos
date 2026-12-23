<?php

declare(strict_types=1);

use App\Business\CompanyService;
use App\Devices\CounterService;
use App\Items\ItemService;
use App\Models\Device;
use App\Models\DeviceBill;
use App\Models\DeviceBillFigures;
use App\Models\DeviceBillHold;
use App\Models\DeviceBillHoldDecision;
use App\Models\Item;
use App\Models\ItemVariant;
use App\Models\Membership;
use App\Models\Notice;
use App\Models\SalesInvoice;
use App\Models\TaxRate;
use App\Models\Unit;
use App\Models\User;
use App\Models\Voucher;
use App\Models\VoucherFlag;
use App\Notices\Notices;
use App\Sales\InvoiceLineInput;
use App\Sales\InvoiceMath;
use App\Sales\TaxTerms;
use App\Settings\Gstin;
use App\Settings\SettingsService;
use App\Sync\Push\BillPoster;
use App\Sync\Push\BillPosting;
use App\Sync\Push\DeviceBillHolds;
use App\Sync\Push\DeviceBillPoster;
use App\Sync\Push\PendingCounterBills;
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
 * Posting what a counter app printed (ADR 0044). A bill is stored and
 * numbered on receipt (ADR 0039), then posted as printed by the device,
 * with its cashier; the server works it out again and flags figures that
 * differ beyond the business's tolerance. A bill it can't post is held for
 * an Admin, never refused.
 *
 * Today is 10 Dec 2026. Asha Stores (Maharashtra, 27) sells soap at ₹100
 * (18%, saved cost ₹40), rice at ₹80 a kg (5%, ₹60) and fresh milk at
 * ₹50 (exempt, ₹30); prices
 * include tax and bills round to the rupee. Counter C1's device numbers
 * its invoices C1/2627/00001 on. A printed bill's figures are worked out
 * here by InvoiceMath, as the counter app does: soap 2 × ₹100 at 18% is
 * ₹15.25 each of CGST and SGST and ₹169.50 taxable (20000 × 9% ÷ 118% =
 * 1525.42, half up).
 */

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-10 12:00', 'Asia/Kolkata'));

    $this->tenant = tenantWithRoles('Device bills shop');
    $this->context = app(TenantContext::class);
    $this->owner = User::factory()->withTwoFactor()->create(['name' => 'Asha Admin']);
    $this->cashier = User::factory()->create(['name' => 'Ravi Cashier']);
    $this->seq = 0;
    $this->running = 0;

    $set = $this->context->run($this->tenant, function (): array {
        giveRole($this->owner, 'admin', owner: true);
        giveRole($this->cashier, 'cashier');
        $companies = app(CompanyService::class);
        $company = $companies->create($this->owner, ['name' => 'Asha Stores', 'gstin' => dbpGstin('27AAACA1234A1Z'), 'state_code' => '27']);
        $branch = $companies->createBranch($this->owner, $company, 'Pune', 'PUN');

        return [
            'company' => $company,
            'branch' => $branch,
            'counter' => app(CounterService::class)->create($this->owner, $branch, 'Counter 1', 'C1')->load('branch'),
            'soap' => dbpItem($this->owner, 'Neem soap', 'pcs', 'gst_18', 10_000, 4_000),
            'rice' => dbpItem($this->owner, 'Basmati rice', 'kg', 'gst_5', 8_000, 6_000),
            'milk' => dbpItem($this->owner, 'Fresh milk', 'pcs', 'exempt', 5_000, 3_000),
            'membership' => Membership::query()->where('user_id', $this->cashier->id)->value('id'),
        ];
    });

    foreach ($set as $key => $value) {
        $this->{$key} = $value;
    }

    $this->pair = DeviceKeyPair::generate();
    [$this->device, $this->token] = approvedCounterDevice($this->tenant, $this->counter, ['device', 'pin-login', 'sync'], $this->pair);
});

function dbpGstin(string $first14): string
{
    return $first14.Gstin::checkCharacter($first14);
}

function dbpItem(User $admin, string $name, string $unit, string $rate, int $sale, int $cost): Item
{
    return app(ItemService::class)->create($admin, [
        'name' => $name,
        'kind' => 'goods',
        'category_id' => null,
        'brand_id' => null,
        'hsn_code' => null,
        'tax_rate_id' => TaxRate::query()->where('system_key', $rate)->sole()->id,
        'base_unit_id' => Unit::query()->where('system_key', $unit)->sole()->id,
        'prices_include_tax' => true,
    ], ['sku' => null, 'options' => [], 'mrp_paise' => null, 'sale_price_paise' => $sale, 'cost_paise' => $cost]);
}

/**
 * A bill as the counter app prints it (entry format v1): its lines worked
 * out by InvoiceMath, at each item's rate on the date unless a line names
 * the rate it printed (a stale rate), paid in cash unless $more says
 * otherwise. $more replaces top-level fields.
 *
 * @param  list<array{0: Item, 1: string, 2?: string}>  $lines  item, quantity, printed rate
 * @param  array<string, mixed>  $more
 * @return array<string, mixed>
 */
function dbpBill(object $test, array $lines, array $more = []): array
{
    $date = (string) ($more['date'] ?? '2026-12-10');
    $running = ++$test->running;
    $rates = app(TaxRates::class);

    return $test->context->run($test->tenant, function () use ($test, $lines, $more, $date, $running, $rates): array {
        $inputs = [];
        $variants = [];

        foreach ($lines as $line) {
            $item = $line[0];
            $variant = ItemVariant::query()->where('item_id', $item->id)->where('is_default', true)->sole();
            $version = $rates->on($item->tax_rate_id, $date) ?? throw new LogicException('No rate on the date.');
            $variants[] = $variant;
            $inputs[] = new InvoiceLineInput(
                $line[1],
                $variant->sale_price_paise,
                true,
                isset($line[2]) ? new TaxTerms($line[2]) : TaxTerms::of($version),
                '1',
                null,
                (string) TaxRate::query()->whereKey($item->tax_rate_id)->value('kind'),
            );
        }

        $tax = InvoiceMath::calculate($inputs, false, null, '1.00');

        return [
            'v' => 1,
            'id' => (string) Str::uuid7(),
            'number' => 'C1/2627/'.str_pad((string) $running, 5, '0', STR_PAD_LEFT),
            'prefix' => 'C1/2627/',
            'running_number' => $running,
            'date' => $date,
            'issued_at' => $date.'T11:58:00+05:30',
            'cashier_membership_id' => $test->membership,
            'shift_id' => null,
            'customer' => null,
            'buyer_gstin' => null,
            'buyer' => null,
            'place_of_supply' => '27',
            'inter_state' => false,
            'prices_include_tax' => true,
            'rounding' => '1.00',
            'price_list_id' => null,
            'bill_discount_basis_points' => null,
            'lines' => array_map(fn (int $index): array => [
                'variant_id' => $variants[$index]->id,
                'pack_id' => null,
                'quantity' => $inputs[$index]->quantity,
                'factor' => '1',
                'unit_price_paise' => $inputs[$index]->unitPricePaise,
                'price_source' => 'item_price',
                'tax_kind' => $tax->lines[$index]->taxKind,
                'tax_rate' => $tax->lines[$index]->rate,
                'cess_rate' => $tax->lines[$index]->cessRate,
                'discount_basis_points' => null,
                'gross_paise' => $tax->lines[$index]->grossPaise,
                'line_discount_paise' => $tax->lines[$index]->lineDiscountPaise,
                'bill_discount_paise' => $tax->lines[$index]->billDiscountPaise,
                'taxable_paise' => $tax->lines[$index]->taxablePaise,
                'cgst_paise' => $tax->lines[$index]->cgstPaise,
                'sgst_paise' => $tax->lines[$index]->sgstPaise,
                'igst_paise' => $tax->lines[$index]->igstPaise,
                'cess_paise' => $tax->lines[$index]->cessPaise,
                'total_paise' => $tax->lines[$index]->totalPaise,
            ], array_keys($inputs)),
            'round_off_paise' => $tax->roundOffPaise,
            'total_paise' => $tax->totalPaise,
            'payments' => [['mode' => 'cash', 'amount_paise' => $tax->totalPaise, 'tendered_paise' => null]],
            'copy' => 'original',
            'shop' => ['name' => 'Asha Stores', 'legal_name' => 'Asha Stores Pvt Ltd', 'address' => 'FC Road, Pune', 'signatory' => 'Asha'],
            ...$more,
        ];
    });
}

/**
 * Pushes the entries, signed by the test device's key, each in the
 * device's next place in its sequence.
 *
 * @param  list<array{0: string, 1: array<string, mixed>}>  $entries  kind, data
 * @return TestResponse<JsonResponse>
 */
function dbpPush(object $test, array $entries): TestResponse
{
    $test->withoutExceptionHandling();
    $body = json_encode([
        'v' => 1,
        'tenant_id' => $test->device->tenant_id,
        'device_id' => $test->device->id,
        'entries' => array_map(fn (array $entry): array => [
            'id' => (string) Str::uuid7(),
            'seq' => ++$test->seq,
            'kind' => $entry[0],
            'at' => '2026-12-10T11:58:00+05:30',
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
function dbpIn(object $test, Closure $read): mixed
{
    return $test->context->run($test->tenant, $read);
}

function dbpVoucher(object $test, string $billId): Voucher
{
    return dbpIn($test, fn () => Voucher::query()->where('source_type', 'sales_invoice')->where('source_id', $billId)->sole());
}

/** @return list<array{0: string, 1: int|null}> the voucher's flags: flag and amount */
function dbpFlags(object $test, Voucher $voucher): array
{
    return dbpIn($test, fn () => VoucherFlag::query()->where('voucher_id', $voucher->id)->orderBy('flag')->get()
        ->map(fn (VoucherFlag $flag): array => [$flag->flag, $flag->amount_paise])->all());
}

it('posts a counter app’s bill as printed, by the device, with its cashier', function () {
    $bill = dbpBill($this, [[$this->soap, '2'], [$this->milk, '1']]);
    dbpPush($this, [['sales_invoice', $bill]])->assertOk();

    dbpIn($this, function () use ($bill) {
        $invoice = SalesInvoice::query()->with('lines')->findOrFail($bill['id']);
        $voucher = dbpVoucher($this, $bill['id']);

        // Soap: ₹15.25 each of CGST and SGST, ₹169.50 taxable; milk ₹50 exempt.
        expect($invoice->number)->toBe('C1/2627/00001')
            ->and($invoice->device_id)->toBe($this->device->id)
            ->and($invoice->created_by)->toBeNull()
            ->and($invoice->cashier_id)->toBe($this->cashier->id)
            // As the device printed it.
            ->and($invoice->issued_at->equalTo(CarbonImmutable::parse('2026-12-10T11:58:00+05:30')))->toBeTrue()
            ->and([$invoice->taxable_paise, $invoice->exempt_paise, $invoice->cgst_paise, $invoice->sgst_paise, $invoice->round_off_paise, $invoice->total_paise])
            ->toBe([16_950, 5_000, 1_525, 1_525, 0, 25_000])
            ->and($invoice->shop_name)->toBe('Asha Stores')
            ->and($invoice->signatory_name)->toBe('Asha')
            ->and($invoice->lines->pluck('tax_rate')->all())->toBe(['18.0000', '0.0000'])
            ->and($voucher->kind)->toBe('sale')
            ->and($voucher->number)->toBe('C1/2627/00001')
            ->and($voucher->posted_by)->toBeNull()
            ->and($voucher->reported_late)->toBeFalse()
            ->and(dbpFlags($this, $voucher))->toBe([])
            ->and(DeviceBillFigures::query()->count())->toBe(0)
            ->and(DeviceBillHold::query()->count())->toBe(0)
            ->and(app(PendingCounterBills::class)->forCompany($this->company))->toBe(['waiting' => 0, 'held' => 0]);

        $audit = DB::table('audit_log')->where('action', 'voucher.posted')->where('subject_id', $voucher->id)->sole();
        expect($audit->actor_type)->toBe('device')
            ->and($audit->device_id)->toBe($this->device->id);
    });

    $this->actingAs($this->owner)->get(route('devices.index'))->assertOk()->assertInertia(fn (Assert $page) => $page
        ->where('devices.0.sync.posted', 1)
        ->where('devices.0.sync.waiting_to_post', 0)
        ->where('devices.0.sync.bills_held', 0)
        ->where('devices.0.sync.figures_differ', 0)
        ->where('devices.0.sync.counter_id', $this->counter->id)
        ->where('heldBills', [])
        ->where('canViewBills', true));
});

it('posts a bill printed at a stale rate as printed, keeps the server’s figures, and flags the difference', function () {
    // Printed at 12%: 20000 × 6% ÷ 112% = 1071.43 → ₹10.71 each; the
    // server's 18% gives ₹15.25 each. 4 × 454 = ₹9.08 apart; the total is the same.
    $bill = dbpBill($this, [[$this->soap, '2', '12']]);
    dbpPush($this, [['sales_invoice', $bill]])->assertOk();

    dbpIn($this, function () use ($bill) {
        $invoice = SalesInvoice::query()->with('lines')->findOrFail($bill['id']);
        $figures = DeviceBillFigures::query()->where('invoice_id', $invoice->id)->sole();

        expect([$invoice->cgst_paise, $invoice->sgst_paise, $invoice->taxable_paise, $invoice->total_paise])->toBe([1_071, 1_071, 17_858, 20_000])
            ->and($invoice->lines[0]->tax_rate)->toBe('12.0000')
            ->and([$figures->printed_total_paise, $figures->server_total_paise, $figures->difference_paise, $figures->reason])->toBe([20_000, 20_000, 908, 'recomputed'])
            // jsonb keeps keys in its own order.
            ->and($figures->lines)->toEqual([
                ['line_no' => 1, 'field' => 'cgst_paise', 'printed' => 1_071, 'server' => 1_525],
                ['line_no' => 1, 'field' => 'sgst_paise', 'printed' => 1_071, 'server' => 1_525],
                ['line_no' => 1, 'field' => 'tax_rate', 'printed' => '12', 'server' => '18'],
            ])
            ->and(dbpFlags($this, dbpVoucher($this, $bill['id'])))->toBe([[VoucherFlag::FIGURES_DIFFER, 908]]);
    });
});

it('flags figures that differ only beyond the business’s tolerance', function () {
    dbpIn($this, fn () => app(SettingsService::class)->set($this->owner, 'sync.figures_tolerance_paise', $this->company, 908));
    $within = dbpBill($this, [[$this->soap, '2', '12']]);
    dbpPush($this, [['sales_invoice', $within]])->assertOk();

    dbpIn($this, fn () => app(SettingsService::class)->set($this->owner, 'sync.figures_tolerance_paise', $this->company, 907));
    $beyond = dbpBill($this, [[$this->soap, '2', '12']]);
    dbpPush($this, [['sales_invoice', $beyond]])->assertOk();

    expect(dbpFlags($this, dbpVoucher($this, $within['id'])))->toBe([])
        ->and(dbpFlags($this, dbpVoucher($this, $beyond['id'])))->toBe([[VoucherFlag::FIGURES_DIFFER, 908]])
        ->and(dbpIn($this, fn () => DeviceBillFigures::query()->count()))->toBe(1);
});

it('holds a bill whose printed figures don’t add up, and tells the Admins', function () {
    // The lines come to ₹200, but the bill says ₹201, paid in full.
    $bill = dbpBill($this, [[$this->soap, '2']], ['total_paise' => 20_100, 'payments' => [['mode' => 'cash', 'amount_paise' => 20_100]]]);
    dbpPush($this, [['sales_invoice', $bill]])->assertOk();

    dbpIn($this, function () use ($bill) {
        $hold = DeviceBillHold::query()->sole();

        expect($hold->device_bill_id)->toBe($bill['id'])
            ->and($hold->reason)->toBe(DeviceBillHold::FIGURES_INCONSISTENT)
            ->and($hold->detail)->toBe('The lines and round-off come to ₹200, but the bill’s total is ₹201.')
            ->and(SalesInvoice::query()->count())->toBe(0)
            ->and(DeviceBill::query()->whereKey($bill['id'])->exists())->toBeTrue()
            ->and(Notice::query()->where('kind', Notices::SYNC_BILL_HELD)->sole()->data)
            ->toMatchArray(['counter' => 'Counter 1', 'device' => $this->device->name, 'number' => 'C1/2627/00001', 'reason' => 'figures_inconsistent'])
            ->and(app(PendingCounterBills::class)->forCompany($this->company))->toBe(['waiting' => 0, 'held' => 1]);

        // Posting again changes nothing: it stays held.
        expect(DB::transaction(fn () => app(BillPoster::class)->post(DeviceBill::query()->findOrFail($bill['id']))))
            ->toEqual(new BillPosting(BillPosting::HELD, null, DeviceBillHold::FIGURES_INCONSISTENT))
            ->and(DeviceBillHold::query()->count())->toBe(1);
    });

    $this->actingAs($this->owner)->get(route('devices.index'))->assertOk()->assertInertia(fn (Assert $page) => $page
        ->where('devices.0.sync.bills_held', 1)
        ->has('heldBills', 1)
        ->where('heldBills.0.number', 'C1/2627/00001')
        ->where('heldBills.0.kind', 'sales_invoice')
        ->where('heldBills.0.reason', 'figures_inconsistent')
        ->where('heldBills.0.can_decide', true)
        ->missing('heldBills.0.payload'));
});

it('posts an accepted bill as printed, with the gap to Round-off; a gap above ₹1 needs a reason', function () {
    // ₹1 apart: accepted without a reason. ₹2 apart: a reason.
    $one = dbpBill($this, [[$this->soap, '2']], ['total_paise' => 20_100, 'payments' => [['mode' => 'cash', 'amount_paise' => 20_100]]]);
    $two = dbpBill($this, [[$this->soap, '2']], ['total_paise' => 20_200, 'payments' => [['mode' => 'cash', 'amount_paise' => 20_200]]]);
    dbpPush($this, [['sales_invoice', $one], ['sales_invoice', $two]])->assertOk();
    $holds = dbpIn($this, fn () => DeviceBillHold::query()->get()->keyBy('device_bill_id'));
    $this->withExceptionHandling();

    $this->actingAs($this->owner)->post(route('devices.bills.accept', $holds[$one['id']]->id))->assertSessionHasNoErrors();
    $this->actingAs($this->owner)->post(route('devices.bills.accept', $holds[$two['id']]->id))
        ->assertSessionHasErrors(['reason' => 'The printed figures are ₹2 from adding up. Give a reason to accept them; it is recorded in the audit log.']);
    $this->actingAs($this->owner)->post(route('devices.bills.accept', $holds[$two['id']]->id), ['reason' => 'Customer paid ₹202; receipt checked'])->assertSessionHasNoErrors();

    dbpIn($this, function () use ($one, $two) {
        $first = SalesInvoice::query()->findOrFail($one['id']);
        $second = SalesInvoice::query()->findOrFail($two['id']);

        expect([$first->round_off_paise, $first->total_paise, $second->round_off_paise, $second->total_paise])->toBe([100, 20_100, 200, 20_200])
            ->and(DeviceBillFigures::query()->where('invoice_id', $second->id)->sole()->only(['difference_paise', 'reason']))->toBe(['difference_paise' => 200, 'reason' => 'accepted'])
            ->and(dbpFlags($this, dbpVoucher($this, $two['id'])))->toBe([[VoucherFlag::FIGURES_DIFFER, 200]])
            ->and(DeviceBillHoldDecision::query()->where('decision', 'accepted')->count())->toBe(2)
            ->and(app(PendingCounterBills::class)->forCompany($this->company))->toBe(['waiting' => 0, 'held' => 0]);

        $audit = DB::table('audit_log')->where('action', 'sync.bill_accepted')->orderBy('id')->get();
        expect($audit)->toHaveCount(2)
            ->and($audit[1]->subject_id)->toBe($this->device->id)
            ->and(json_decode((string) $audit[1]->new_values, true))->toBe(['reason' => 'Customer paid ₹202; receipt checked', 'gap_paise' => 200]);
    });

    // A decision is final.
    $this->actingAs($this->owner)->post(route('devices.bills.reject', $holds[$one['id']]->id), ['reason' => 'Twice'])
        ->assertSessionHasErrors(['devices' => 'This bill was already decided.']);
});

it('holds a bill naming an item the server doesn’t have, and lets an Admin reject it with a reason', function () {
    $bill = dbpBill($this, [[$this->soap, '1'], [$this->milk, '1']]);
    $bill['lines'][1]['variant_id'] = (string) Str::uuid7();
    dbpPush($this, [['sales_invoice', $bill]])->assertOk();
    $hold = dbpIn($this, fn () => DeviceBillHold::query()->sole());

    expect($hold->reason)->toBe(DeviceBillHold::UNKNOWN_ITEM)
        ->and($hold->detail)->toBe('Line 2 names an item or pack this server doesn’t have.');

    $this->withExceptionHandling();
    $this->actingAs($this->owner)->post(route('devices.bills.accept', $hold->id))
        ->assertSessionHasErrors(['hold' => 'Line 2 names an item or pack this server doesn’t have.']);
    $this->actingAs($this->owner)->post(route('devices.bills.reject', $hold->id), ['reason' => ''])->assertSessionHasErrors(['reason']);
    $this->actingAs($this->owner)->post(route('devices.bills.reject', $hold->id), ['reason' => 'Test item, never sold'])->assertSessionHasNoErrors();

    dbpIn($this, function () use ($hold) {
        expect(DeviceBillHoldDecision::query()->where('hold_id', $hold->id)->sole()->only(['decision', 'reason', 'decided_by']))
            ->toBe(['decision' => 'rejected', 'reason' => 'Test item, never sold', 'decided_by' => $this->owner->id])
            ->and(SalesInvoice::query()->count())->toBe(0)
            // Neither waiting nor held: rejected, its number counted as cancelled.
            ->and(app(PendingCounterBills::class)->forCompany($this->company))->toBe(['waiting' => 0, 'held' => 0])
            ->and(json_decode((string) DB::table('audit_log')->where('action', 'sync.bill_rejected')->sole()->context, true))
            ->toMatchArray(['number' => 'C1/2627/00001', 'held_reason' => 'unknown_item']);
    });
});

it('lets only an Admin decide a held bill', function () {
    $bill = dbpBill($this, [[$this->soap, '2']], ['total_paise' => 20_100, 'payments' => [['mode' => 'cash', 'amount_paise' => 20_100]]]);
    dbpPush($this, [['sales_invoice', $bill]])->assertOk();
    $hold = dbpIn($this, fn () => DeviceBillHold::query()->sole());

    $manager = User::factory()->create();
    dbpIn($this, fn () => giveRole($manager, 'manager', $this->branch));

    expect(fn () => dbpIn($this, fn () => app(DeviceBillHolds::class)->reject($manager, $hold, 'Not mine to decide')))
        ->toThrow(AuthorizationException::class);
});

it('holds a credit or B2B bill whose customer isn’t found, and posts a cash bill without one', function () {
    $credit = dbpBill($this, [[$this->soap, '1']], ['customer' => ['counter_id' => (string) Str::uuid7()]]);
    $credit['payments'] = [['mode' => 'credit', 'amount_paise' => $credit['total_paise']]];
    $cash = dbpBill($this, [[$this->soap, '1']], ['customer' => ['counter_id' => (string) Str::uuid7()], 'buyer' => ['name' => 'Walk-in Ravi']]);
    dbpPush($this, [['sales_invoice', $credit], ['sales_invoice', $cash]])->assertOk();

    dbpIn($this, function () use ($credit, $cash) {
        expect(DeviceBillHold::query()->sole()->only(['device_bill_id', 'reason', 'detail']))->toBe([
            'device_bill_id' => $credit['id'],
            'reason' => 'customer_refused',
            'detail' => 'The bill’s customer isn’t on the server, and a bill to a GST-registered buyer or on credit needs one.',
        ])
            ->and(SalesInvoice::query()->findOrFail($cash['id'])->only(['party_id', 'buyer_name']))->toBe(['party_id' => null, 'buyer_name' => 'Walk-in Ravi']);
    });
});

it('sells on credit to a customer the counter added, by its link', function () {
    $customerId = (string) Str::uuid7();
    $bill = dbpBill($this, [[$this->soap, '1']], ['customer' => ['counter_id' => $customerId]]);
    $bill['payments'] = [['mode' => 'credit', 'amount_paise' => $bill['total_paise']]];
    dbpPush($this, [
        ['customer', ['id' => $customerId, 'name' => 'Meera Kulkarni', 'phone' => '+919822012345']],
        ['sales_invoice', $bill],
    ])->assertOk();

    dbpIn($this, function () use ($bill) {
        $invoice = SalesInvoice::query()->with('payments')->findOrFail($bill['id']);

        expect($invoice->party_id)->not->toBeNull()
            ->and($invoice->buyer_name)->toBe('Meera Kulkarni')
            ->and($invoice->payments[0]->party_id)->toBe($invoice->party_id)
            ->and(DeviceBillHold::query()->count())->toBe(0);
    });
});

it('posts ₹2,00,000 or more in cash on a printed bill, flagged for review (s.269ST)', function () {
    // 2,000 soaps at ₹100: ₹2,00,000, all in cash.
    $bill = dbpBill($this, [[$this->soap, '2000']]);
    dbpPush($this, [['sales_invoice', $bill]])->assertOk();

    expect($bill['total_paise'])->toBe(20_000_000)
        ->and(dbpFlags($this, dbpVoucher($this, $bill['id'])))->toBe([[VoucherFlag::CASH_RECEIPT_LIMIT, 20_000_000]]);
});

it('holds a bill dated where the company has no financial year', function () {
    $bill = dbpBill($this, [[$this->soap, '1']], ['date' => '2025-06-02', 'number' => 'C1/2526/00001', 'prefix' => 'C1/2526/', 'running_number' => 1, 'issued_at' => '2025-06-02T11:58:00+05:30']);
    dbpPush($this, [['sales_invoice', $bill]])->assertOk();

    expect(dbpIn($this, fn () => DeviceBillHold::query()->sole()->reason))->toBe(DeviceBillHold::NO_OPEN_YEAR);
});

it('posts the bills that waited, once, under the bill’s lock', function () {
    // Received while nothing posted (as under S7a).
    app()->instance(BillPoster::class, new class implements BillPoster
    {
        public function post(DeviceBill $bill): BillPosting
        {
            return new BillPosting(BillPosting::WAITING);
        }
    });
    $bill = dbpBill($this, [[$this->soap, '2']]);
    dbpPush($this, [['sales_invoice', $bill]])->assertOk();
    app()->forgetInstance(BillPoster::class);

    expect(dbpIn($this, fn () => app(PendingCounterBills::class)->forCompany($this->company)))->toBe(['waiting' => 1, 'held' => 0])
        ->and(app(BillPoster::class))->toBeInstanceOf(DeviceBillPoster::class);

    $locks = [];
    DB::listen(function ($query) use (&$locks): void {
        if (str_contains($query->sql, 'pg_advisory_xact_lock')) {
            $locks[] = $query->bindings;
        }
    });

    $this->artisan('sync:post-waiting', ['tenant' => $this->tenant->id])->expectsOutput('Posted 1, held 0, still waiting 0.')->assertSuccessful();
    $this->artisan('sync:post-waiting', ['tenant' => $this->tenant->id])->expectsOutput('Posted 1, held 0, still waiting 0.')->assertSuccessful();

    expect($locks)->toContain([DeviceBillPoster::LOCK_CLASS, $bill['id']])
        ->and(dbpIn($this, fn () => Voucher::query()->where('source_id', $bill['id'])->count()))->toBe(1)
        ->and(dbpIn($this, fn () => app(PendingCounterBills::class)->forCompany($this->company)))->toBe(['waiting' => 0, 'held' => 0]);
});

it('shows a device bill in the back office: its cashier, figures, review flag and the marking it printed', function () {
    $bill = dbpBill($this, [[$this->soap, '2', '12']]);
    dbpPush($this, [['sales_invoice', $bill]])->assertOk();

    $this->actingAs($this->owner)->get(route('bills.index', ['branch' => $this->branch->id, 'from' => '2026-12-10', 'to' => '2026-12-10', 'flag' => 'figures_differ']))
        ->assertOk()->assertInertia(fn (Assert $page) => $page
        ->has('list.rows', 1)
        ->where('list.rows.0.id', $bill['id'])
        ->where('list.rows.0.cashier', 'Ravi Cashier')
        ->where('list.rows.0.flags', [['flag' => 'figures_differ', 'corrected_on' => null]]));

    $this->actingAs($this->owner)->get(route('bills.invoice', $bill['id']))
        ->assertOk()->assertInertia(fn (Assert $page) => $page
        ->where('document.issued_by', 'Ravi Cashier on '.$this->device->name)
        ->where('document.printed_original', true)
        ->where('document.device_figures.difference_paise', 908)
        ->where('document.device_figures.reason', 'recomputed'));
});
