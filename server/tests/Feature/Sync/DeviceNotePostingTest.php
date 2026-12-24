<?php

declare(strict_types=1);

use App\Accounting\FinancialYears;
use App\Business\CompanyService;
use App\Devices\CounterService;
use App\Items\ItemService;
use App\Models\DeviceBill;
use App\Models\DeviceBillFigures;
use App\Models\DeviceBillHold;
use App\Models\Item;
use App\Models\ItemVariant;
use App\Models\Membership;
use App\Models\SalesCreditNote;
use App\Models\SalesInvoice;
use App\Models\SalesInvoiceLine;
use App\Models\SalesInvoicePayment;
use App\Models\StockMove;
use App\Models\SyncHeldEntry;
use App\Models\TaxRate;
use App\Models\Unit;
use App\Models\User;
use App\Models\Voucher;
use App\Models\VoucherFlag;
use App\Sales\InvoiceLineInput;
use App\Sales\InvoiceMath;
use App\Sales\ReturnLineTax;
use App\Sales\SalesReturns;
use App\Sales\TaxTerms;
use App\Settings\Gstin;
use App\Stock\Quantity;
use App\Support\FieldErrors;
use App\Sync\Push\DeviceBillHolds;
use App\Sync\Push\PendingCounterBills;
use App\Sync\Push\PushBatch;
use App\Sync\Push\SyncHeldEntries;
use App\Tax\TaxRates;
use App\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Support\DeviceKeyPair;

/*
 * Credit notes and exchanges a counter app printed (ADR 0044 amendment,
 * S7b-2). A note posts as printed, by the device, with its cashier,
 * against the bill it names: it waits while that bill waits, is held
 * while it is held or if it was rejected, and is held if it returns more
 * than is left. A note printed as reducing GST after the s.34(2) cutoff
 * posts without it, flagged. An exchange is one entry: its note, then the
 * new bill the note pays part of.
 *
 * Today is 10 Dec 2026. Asha Stores (Maharashtra, 27) sells soap at ₹100
 * (18%, saved cost ₹40) and rice at ₹80 a kg (5%, ₹60); prices include
 * tax and bills round to the rupee. Counter C1's device numbers its
 * invoices C1/2627/00001 on and its credit notes C1/R2627/0001 on. Soap
 * 2 × ₹100 is ₹169.50 taxable and ₹15.25 each of CGST and SGST; one of
 * the two back is half of each, half up (ReturnMath): ₹84.75 taxable and
 * ₹7.63 each, ₹100.01 on its line, rounded to ₹100 by −1 paisa.
 * After the cutoff its tax goes into its value: ₹100.01.
 */

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-10 12:00', 'Asia/Kolkata'));

    $this->tenant = tenantWithRoles('Device notes shop');
    $this->context = app(TenantContext::class);
    $this->owner = User::factory()->withTwoFactor()->create(['name' => 'Asha Admin']);
    $this->cashier = User::factory()->create(['name' => 'Ravi Cashier']);
    $this->seq = 0;
    $this->invoices = 0;
    $this->notes = 0;

    $set = $this->context->run($this->tenant, function (): array {
        giveRole($this->owner, 'admin', owner: true);
        giveRole($this->cashier, 'cashier');
        $companies = app(CompanyService::class);
        $first14 = '27AAACA1234A1Z';
        $company = $companies->create($this->owner, ['name' => 'Asha Stores', 'gstin' => $first14.Gstin::checkCharacter($first14), 'state_code' => '27']);
        $branch = $companies->createBranch($this->owner, $company, 'Pune', 'PUN');

        return [
            'company' => $company,
            'branch' => $branch,
            'counter' => app(CounterService::class)->create($this->owner, $branch, 'Counter 1', 'C1')->load('branch'),
            'soap' => dnpItem($this->owner, 'Neem soap', 'pcs', 'gst_18', 10_000, 4_000),
            'rice' => dnpItem($this->owner, 'Basmati rice', 'kg', 'gst_5', 8_000, 6_000),
            'membership' => Membership::query()->where('user_id', $this->cashier->id)->value('id'),
        ];
    });

    foreach ($set as $key => $value) {
        $this->{$key} = $value;
    }

    $this->pair = DeviceKeyPair::generate();
    [$this->device, $this->token] = approvedCounterDevice($this->tenant, $this->counter, ['device', 'pin-login', 'sync'], $this->pair);
});

function dnpItem(User $admin, string $name, string $unit, string $rate, int $sale, int $cost): Item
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
 * A bill as the counter app prints it (bill format v1), paid in cash
 * unless $more says otherwise.
 *
 * @param  list<array{0: Item, 1: string}>  $lines
 * @param  array<string, mixed>  $more
 * @return array<string, mixed>
 */
function dnpBill(object $test, array $lines, array $more = []): array
{
    $date = (string) ($more['date'] ?? '2026-12-10');
    $running = (int) ($more['running_number'] ?? ++$test->invoices);

    return $test->context->run($test->tenant, function () use ($lines, $more, $date, $running): array {
        $inputs = [];
        $variants = [];

        foreach ($lines as [$item, $quantity]) {
            $variant = ItemVariant::query()->where('item_id', $item->id)->where('is_default', true)->sole();
            $version = app(TaxRates::class)->on($item->tax_rate_id, $date) ?? throw new LogicException('No rate on the date.');
            $variants[] = $variant;
            $inputs[] = new InvoiceLineInput($quantity, $variant->sale_price_paise, true, TaxTerms::of($version), '1', null, (string) TaxRate::query()->whereKey($item->tax_rate_id)->value('kind'));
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
            'cashier_membership_id' => null,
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
            ...array_diff_key($more, ['running_number' => true]),
        ];
    });
}

/**
 * A credit note as the counter app prints it (credit note format v1):
 * ReturnMath's shares of the bill's lines, with nothing returned before
 * (as a counter that knew of no earlier note), refunded in cash unless
 * $more says otherwise. `gst_reduced` defaults to true.
 *
 * @param  array<string, mixed>  $bill  as dnpBill() printed it
 * @param  list<array{0: int, 1: string}>  $lines  the bill's line number, and how much comes back
 * @param  array<string, mixed>  $more
 * @return array<string, mixed>
 */
function dnpNote(object $test, array $bill, array $lines, array $more = []): array
{
    $running = ++$test->notes;
    $gstReduced = (bool) ($more['gst_reduced'] ?? true);
    $invoice = dnpPrinted($bill);
    $asked = array_map(fn (array $line): array => [$invoice->lines[$line[0] - 1], Quantity::toMilli($line[1])], $lines);
    $tax = SalesReturns::returnTax($invoice, $asked, ['ids' => [], 'returned' => [], 'lines_paise' => 0, 'total_paise' => 0], $gstReduced);
    $date = (string) ($more['date'] ?? '2026-12-10');

    return [
        'v' => 1,
        'id' => (string) Str::uuid7(),
        'number' => 'C1/R2627/'.str_pad((string) $running, 4, '0', STR_PAD_LEFT),
        'prefix' => 'C1/R2627/',
        'running_number' => $running,
        'date' => $date,
        'invoice_id' => $bill['id'],
        'issued_at' => $date.'T12:30:00+05:30',
        'cashier_membership_id' => $test->membership,
        'shift_id' => null,
        'gst_reduced' => $gstReduced,
        'lines' => array_map(fn (ReturnLineTax $line, int $index): array => [
            'invoice_line_no' => $lines[$index][0],
            'quantity' => $line->quantity,
            'gross_paise' => $line->grossPaise,
            'line_discount_paise' => $line->lineDiscountPaise,
            'bill_discount_paise' => $line->billDiscountPaise,
            'taxable_paise' => $line->taxablePaise,
            'cgst_paise' => $line->cgstPaise,
            'sgst_paise' => $line->sgstPaise,
            'igst_paise' => $line->igstPaise,
            'cess_paise' => $line->cessPaise,
            'total_paise' => $line->totalPaise,
        ], $tax->lines, array_keys($tax->lines)),
        'round_off_paise' => $tax->roundOffPaise,
        'total_paise' => $tax->totalPaise,
        'refunds' => [['mode' => 'cash', 'amount_paise' => $tax->totalPaise]],
        'shop' => ['name' => 'Asha Stores', 'legal_name' => 'Asha Stores Pvt Ltd', 'address' => 'FC Road, Pune', 'signatory' => 'Asha'],
        ...array_diff_key($more, ['gst_reduced' => true]),
    ];
}

/**
 * A printed bill shaped as an invoice for ReturnMath: never saved.
 *
 * @param  array<string, mixed>  $bill
 */
function dnpPrinted(array $bill): SalesInvoice
{
    $lines = [];

    foreach ($bill['lines'] as $index => $line) {
        $lines[] = (new SalesInvoiceLine)->forceFill([
            'id' => $bill['id'].':'.($index + 1),
            'line_no' => $index + 1,
            'quantity' => $line['quantity'],
            'tax_kind' => $line['tax_kind'],
            'prices_include_tax' => true,
            ...array_intersect_key($line, array_flip(['gross_paise', 'line_discount_paise', 'bill_discount_paise', 'taxable_paise', 'cgst_paise', 'sgst_paise', 'igst_paise', 'cess_paise', 'total_paise'])),
        ]);
    }

    $invoice = (new SalesInvoice)->forceFill(['id' => $bill['id'], 'rounding' => '1.00', 'total_paise' => $bill['total_paise']]);
    $invoice->setRelation('lines', new Collection($lines));

    return $invoice;
}

/**
 * @param  list<array{0: string, 1: array<string, mixed>}>  $entries  kind, data
 * @return TestResponse<JsonResponse>
 */
function dnpPush(object $test, array $entries): TestResponse
{
    $body = json_encode([
        'v' => 1,
        'tenant_id' => $test->device->tenant_id,
        'device_id' => $test->device->id,
        'entries' => array_map(fn (array $entry): array => [
            'id' => (string) Str::uuid7(),
            'seq' => ++$test->seq,
            'kind' => $entry[0],
            'at' => '2026-12-10T12:30:00+05:30',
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
function dnpIn(object $test, Closure $read): mixed
{
    return $test->context->run($test->tenant, $read);
}

function dnpNoteVoucher(object $test, string $noteId): ?Voucher
{
    return dnpIn($test, fn () => Voucher::query()->where('source_type', 'sales_credit_note')->where('source_id', $noteId)->first());
}

/** @return list<string> */
function dnpFlags(object $test, Voucher $voucher): array
{
    return dnpIn($test, fn () => VoucherFlag::query()->where('voucher_id', $voucher->id)->orderBy('flag')->pluck('flag')->all());
}

function dnpHold(object $test, string $id): ?DeviceBillHold
{
    return dnpIn($test, fn () => DeviceBillHold::query()->where('device_bill_id', $id)->first());
}

/**
 * A held entry as the Devices page shows it.
 *
 * @return array<string, mixed>|null
 */
function dnpOnPage(object $test, string $id): ?array
{
    $bills = $test->actingAs($test->owner)->get(route('devices.index'))->assertOk()->inertiaProps('heldBills');
    $hold = dnpHold($test, $id);

    return collect($bills)->firstWhere('id', $hold?->id);
}

it('posts a counter app’s credit note as printed, by the device, with its cashier and the stock back at the sale’s cost', function () {
    $bill = dnpBill($this, [[$this->soap, '2']]);
    $note = dnpNote($this, $bill, [[1, '1']]);

    dnpPush($this, [['sales_invoice', $bill], ['credit_note', $note]])->assertOk();

    $stored = dnpIn($this, fn () => SalesCreditNote::query()->with('lines')->findOrFail($note['id']));
    expect($stored->number)->toBe('C1/R2627/0001')
        ->and($stored->invoice_id)->toBe($bill['id'])
        ->and($stored->device_id)->toBe($this->device->id)
        ->and($stored->cashier_id)->toBe($this->cashier->id)
        ->and($stored->gst_reduced)->toBeTrue()
        ->and($stored->total_paise)->toBe(10_000)
        ->and($stored->taxable_paise)->toBe(8_475)
        ->and($stored->cgst_paise + $stored->sgst_paise)->toBe(1_526)
        ->and($stored->round_off_paise)->toBe(-1)
        ->and($stored->lines->sole()->cost_paise)->toBe(4_000);

    $voucher = dnpNoteVoucher($this, $note['id']);
    expect($voucher)->not->toBeNull()
        ->and($voucher?->kind)->toBe('sale_return')
        ->and($voucher?->number)->toBe('C1/R2627/0001')
        ->and(dnpFlags($this, $voucher))->toBe([])
        ->and(dnpIn($this, fn () => StockMove::query()->where('voucher_id', $voucher?->id)->sole()->value_paise))->toBe(4_000)
        ->and(dnpIn($this, fn () => app(PendingCounterBills::class)->forCompany($this->company)))->toBe(['waiting' => 0, 'held' => 0]);
});

it('keeps a note waiting while its bill hasn’t come, and posts it when the bill does', function () {
    $bill = dnpBill($this, [[$this->soap, '2']]);
    $note = dnpNote($this, $bill, [[1, '1']]);

    dnpPush($this, [['credit_note', $note]])->assertOk();

    expect(dnpIn($this, fn () => SalesCreditNote::query()->find($note['id'])))->toBeNull()
        ->and(dnpHold($this, $note['id']))->toBeNull()
        ->and(dnpIn($this, fn () => app(PendingCounterBills::class)->forCompany($this->company)))->toBe(['waiting' => 1, 'held' => 0]);

    dnpPush($this, [['sales_invoice', $bill]])->assertOk();

    expect(dnpIn($this, fn () => SalesInvoice::query()->find($bill['id'])))->not->toBeNull()
        ->and(dnpNoteVoucher($this, $note['id']))->not->toBeNull()
        ->and(dnpIn($this, fn () => app(PendingCounterBills::class)->forCompany($this->company)))->toBe(['waiting' => 0, 'held' => 0]);
});

it('holds a note while its bill is held, refuses to accept it until the bill is decided, and only rejects it once the bill is rejected', function () {
    $bill = dnpBill($this, [[$this->soap, '1']], ['total_paise' => 10_100, 'payments' => [['mode' => 'cash', 'amount_paise' => 10_100, 'tendered_paise' => null]]]);
    $note = dnpNote($this, $bill, [[1, '1']]);

    dnpPush($this, [['sales_invoice', $bill], ['credit_note', $note]])->assertOk();

    $billHold = dnpHold($this, $bill['id']);
    $noteHold = dnpHold($this, $note['id']);
    expect($billHold?->reason)->toBe(DeviceBillHold::FIGURES_INCONSISTENT)
        ->and($noteHold?->reason)->toBe(DeviceBillHold::BILL_HELD);

    $holds = app(DeviceBillHolds::class);
    expect(fn () => dnpIn($this, fn () => $holds->accept($this->owner, $noteHold, null)))
        ->toThrow(FieldErrors::class, 'Its bill C1/2627/00001 is held. Decide the bill first, then this credit note.')
        ->and(dnpOnPage($this, $note['id']))->toMatchArray(['reason' => DeviceBillHold::BILL_HELD, 'accept_refusal' => null]);

    dnpIn($this, fn () => $holds->reject($this->owner, $billHold, 'Printed total is wrong.'));

    // The note's hold stays as it was held; the page says what changed, and offers only Reject.
    expect(dnpHold($this, $note['id'])?->reason)->toBe(DeviceBillHold::BILL_HELD)
        ->and(dnpOnPage($this, $note['id']))->toMatchArray([
            'reason' => DeviceBillHold::BILL_REJECTED,
            'detail' => 'Its bill C1/2627/00001 was rejected, so this credit note can only be rejected too.',
            'accept_refusal' => DeviceBillHolds::acceptRefusal(DeviceBillHold::BILL_REJECTED),
        ]);

    expect(fn () => dnpIn($this, fn () => $holds->accept($this->owner, $noteHold->fresh(), null)))
        ->toThrow(FieldErrors::class, 'Its bill C1/2627/00001 was rejected, so this credit note can only be rejected too.');

    dnpIn($this, fn () => $holds->reject($this->owner, $noteHold->fresh(), 'Its bill was rejected.'));

    // A later note against the rejected bill is held at once.
    $again = dnpNote($this, $bill, [[1, '1']]);
    dnpPush($this, [['credit_note', $again]])->assertOk();

    expect(dnpHold($this, $again['id'])?->reason)->toBe(DeviceBillHold::BILL_REJECTED)
        ->and(dnpIn($this, fn () => SalesCreditNote::query()->count()))->toBe(0);
});

it('posts a note against a held bill once an Admin accepts the bill, then the note', function () {
    $bill = dnpBill($this, [[$this->soap, '1']], ['total_paise' => 10_100, 'payments' => [['mode' => 'cash', 'amount_paise' => 10_100, 'tendered_paise' => null]]]);
    $note = dnpNote($this, $bill, [[1, '1']]);

    dnpPush($this, [['sales_invoice', $bill], ['credit_note', $note]])->assertOk();

    $holds = app(DeviceBillHolds::class);
    dnpIn($this, fn () => $holds->accept($this->owner, dnpHold($this, $bill['id']), null));
    // The note stays held until it is decided itself; the page says its bill is in the books.
    expect(dnpNoteVoucher($this, $note['id']))->toBeNull()
        ->and(dnpOnPage($this, $note['id']))->toMatchArray([
            'reason' => DeviceBillHold::BILL_POSTED,
            'detail' => 'Its bill C1/2627/00001 is in the books now. Accept this credit note to post it.',
            'accept_refusal' => null,
        ]);

    dnpIn($this, fn () => $holds->accept($this->owner, dnpHold($this, $note['id']), null));

    expect(dnpIn($this, fn () => SalesCreditNote::query()->findOrFail($note['id'])->total_paise))->toBe(10_100)
        ->and(dnpNoteVoucher($this, $note['id']))->not->toBeNull();
});

it('names the document it accepted or rejected on the Devices page', function () {
    $bill = dnpBill($this, [[$this->soap, '1']], ['total_paise' => 10_100, 'payments' => [['mode' => 'cash', 'amount_paise' => 10_100, 'tendered_paise' => null]]]);
    $note = dnpNote($this, $bill, [[1, '1']]);
    $again = dnpNote($this, $bill, [[1, '1']]);
    dnpPush($this, [['sales_invoice', $bill], ['credit_note', $note], ['credit_note', $again]])->assertOk();
    $toast = fn (): ?string => data_get(session('inertia.flash_data'), 'toast.message');

    $this->actingAs($this->owner)->post(route('devices.bills.accept', dnpHold($this, $bill['id'])?->id))->assertSessionHasNoErrors();
    expect($toast())->toBe('Bill accepted and posted.');

    $this->post(route('devices.bills.accept', dnpHold($this, $note['id'])?->id))->assertSessionHasNoErrors();
    expect($toast())->toBe('Credit note accepted and posted.')
        ->and(dnpNoteVoucher($this, $note['id']))->not->toBeNull();

    // The second note was held with the first, its bill held: nothing is left now.
    $this->post(route('devices.bills.reject', dnpHold($this, $again['id'])?->id), ['reason' => 'Returned already.'])->assertSessionHasNoErrors();
    expect($toast())->toBe('Credit note rejected. The reason is in the audit log.');
});

it('holds a note that returns more than is left of its bill', function () {
    $bill = dnpBill($this, [[$this->soap, '2']]);
    $all = dnpNote($this, $bill, [[1, '2']]);
    // Printed by a counter that knew of no earlier note.
    $more = dnpNote($this, $bill, [[1, '1']]);

    dnpPush($this, [['sales_invoice', $bill], ['credit_note', $all], ['credit_note', $more]])->assertOk();

    $hold = dnpHold($this, $more['id']);
    expect(dnpNoteVoucher($this, $all['id']))->not->toBeNull()
        ->and($hold?->reason)->toBe(DeviceBillHold::RETURN_EXCEEDS_SALE)
        ->and($hold?->detail)->toContain('returns 1 pc of “'.$this->soap->name.'”, but none of it is left on the bill.')
        ->and(dnpIn($this, fn () => app(PendingCounterBills::class)->forCompany($this->company)))->toBe(['waiting' => 0, 'held' => 1]);

    // Nothing brings more of the bill back: only Reject is offered, and Accept is refused with the same sentence.
    $refusal = 'Accepting can’t post it: the bill’s credit notes in the books already return what is left of it. Reject it, with the reason.';
    expect(dnpOnPage($this, $more['id'])['accept_refusal'] ?? null)->toBe($refusal)
        ->and(fn () => dnpIn($this, fn () => app(DeviceBillHolds::class)->accept($this->owner, $hold, null)))->toThrow(FieldErrors::class, $refusal);
});

it('says how much of a line is left when a note returns more', function () {
    $bill = dnpBill($this, [[$this->soap, '3']]);
    $one = dnpNote($this, $bill, [[1, '1']]);
    $three = dnpNote($this, $bill, [[1, '3']]);

    dnpPush($this, [['sales_invoice', $bill], ['credit_note', $one], ['credit_note', $three]])->assertOk();

    expect(dnpHold($this, $three['id'])?->detail)->toContain('returns 3 pcs of “'.$this->soap->name.'”, but only 2 pcs are left on the bill.');
});

it('posts a note printed as reducing GST after the cutoff without it, with the tax in its value, flagged', function () {
    dnpIn($this, fn () => app(FinancialYears::class)->changeBegin($this->owner, $this->company, '2025-04-01'));
    $bill = dnpBill($this, [[$this->soap, '2']], ['date' => '2026-03-20', 'issued_at' => '2026-03-20T11:58:00+05:30', 'prefix' => 'C1/2526/', 'number' => 'C1/2526/00001', 'running_number' => 1]);
    // 30 Nov 2026 was the last day for 2025-26's notes to reduce GST.
    $note = dnpNote($this, $bill, [[1, '1']], ['gst_reduced' => true]);

    dnpPush($this, [['sales_invoice', $bill], ['credit_note', $note]])->assertOk();

    $stored = dnpIn($this, fn () => SalesCreditNote::query()->findOrFail($note['id']));
    $voucher = dnpNoteVoucher($this, $note['id']);
    $figures = dnpIn($this, fn () => DeviceBillFigures::query()->where('credit_note_id', $note['id'])->sole());

    expect($stored->gst_reduced)->toBeFalse()
        ->and($stored->after_cutoff)->toBeTrue()
        ->and($stored->cgst_paise + $stored->sgst_paise)->toBe(0)
        ->and($stored->taxable_paise)->toBe(10_001)
        ->and($stored->total_paise)->toBe(10_000)
        ->and(dnpFlags($this, $voucher))->toBe([VoucherFlag::FIGURES_DIFFER, VoucherFlag::GST_NOT_REDUCED])
        ->and($figures->difference_paise)->toBe(1_526)
        ->and(collect($figures->lines)->firstWhere('field', 'gst_reduced'))->toEqual(['line_no' => 0, 'field' => 'gst_reduced', 'printed' => 'yes', 'server' => 'no']);
});

it('posts an exchange as one entry: its note, then the new bill the note pays part of', function () {
    $bill = dnpBill($this, [[$this->soap, '2']]);
    $note = dnpNote($this, $bill, [[1, '1']]);
    $new = dnpBill($this, [[$this->rice, '1']], ['payments' => [['mode' => 'exchange', 'amount_paise' => 8_000, 'tendered_paise' => null]]]);
    $note['exchange'] = [...$new, 'doc_type' => 'sales_invoice'];
    $note['refunds'] = [['mode' => 'exchange', 'amount_paise' => 8_000], ['mode' => 'cash', 'amount_paise' => 2_000]];

    dnpPush($this, [['sales_invoice', $bill], ['credit_note', $note]])->assertOk();

    $entry = dnpIn($this, fn () => DeviceBill::query()->findOrFail($note['id']));
    $paid = dnpIn($this, fn () => SalesInvoicePayment::query()->where('invoice_id', $new['id'])->sole());

    expect($entry->exchange_bill_id)->toBe($new['id'])
        ->and(dnpIn($this, fn () => DeviceBill::query()->find($new['id'])))->toBeNull()
        ->and(dnpIn($this, fn () => DB::table('document_numbers')->where('number', 'C1/2627/00002')->count()))->toBe(1)
        ->and($paid->mode)->toBe('exchange')
        ->and($paid->credit_note_id)->toBe($note['id'])
        ->and(dnpNoteVoucher($this, $note['id']))->not->toBeNull()
        ->and(dnpIn($this, fn () => Voucher::query()->where('source_type', 'sales_invoice')->where('source_id', $new['id'])->exists()))->toBeTrue();

    // Its page names the new bill; the Devices page counts the entry once.
    $this->actingAs($this->owner)
        ->get(route('devices.index'))
        ->assertInertia(fn (Assert $page) => $page
            ->where('devices.0.sync.posted', 2)
            ->where('devices.0.sync.waiting_to_post', 0)
            ->etc());
});

it('holds an exchange whose new bill’s number is taken, recording neither number, and cancels both on rejection', function () {
    $first = dnpBill($this, [[$this->rice, '1']]);
    $bill = dnpBill($this, [[$this->soap, '2']]);
    $note = dnpNote($this, $bill, [[1, '1']]);
    // The new bill printed C1/2627/00001, which the first bill has.
    $new = dnpBill($this, [[$this->rice, '1']], ['running_number' => 1, 'payments' => [['mode' => 'exchange', 'amount_paise' => 8_000, 'tendered_paise' => null]]]);
    $note['exchange'] = [...$new, 'doc_type' => 'sales_invoice'];
    $note['refunds'] = [['mode' => 'exchange', 'amount_paise' => 8_000], ['mode' => 'cash', 'amount_paise' => 2_000]];

    dnpPush($this, [['sales_invoice', $first], ['sales_invoice', $bill], ['credit_note', $note]])->assertOk();

    $held = dnpIn($this, fn () => SyncHeldEntry::query()->where('kind', 'credit_note')->sole());
    expect($held->reason)->toBe(SyncHeldEntry::NUMBER_REFUSED)
        ->and($held->detail)->toBe('Another bill already has the number of the exchange’s new bill, C1/2627/00001.')
        ->and(dnpIn($this, fn () => DB::table('document_numbers')->where('number', 'C1/R2627/0001')->exists()))->toBeFalse()
        ->and(dnpIn($this, fn () => DeviceBill::query()->find($note['id'])))->toBeNull();

    dnpIn($this, fn () => app(SyncHeldEntries::class)->reject($this->owner, $held, 'Numbered twice.'));

    expect(dnpIn($this, fn () => SalesCreditNote::query()->count()))->toBe(0);
});

it('shows a device note’s figures and its review flag in the back office', function () {
    dnpIn($this, fn () => app(FinancialYears::class)->changeBegin($this->owner, $this->company, '2025-04-01'));
    $bill = dnpBill($this, [[$this->soap, '2']], ['date' => '2026-03-20', 'issued_at' => '2026-03-20T11:58:00+05:30', 'prefix' => 'C1/2526/', 'number' => 'C1/2526/00001', 'running_number' => 1]);
    $note = dnpNote($this, $bill, [[1, '1']]);

    dnpPush($this, [['sales_invoice', $bill], ['credit_note', $note]])->assertOk();

    $this->actingAs($this->owner);

    $this->get(route('bills.credit-note', $note['id']))
        ->assertInertia(fn (Assert $page) => $page
            ->component('bills/credit-note')
            ->where('document.device_figures.reason', 'recomputed')
            ->where('document.device_figures.difference_paise', 1_526)
            ->where('document.flags.0.flag', VoucherFlag::FIGURES_DIFFER)
            ->where('document.issued_by', 'Ravi Cashier on '.$this->device->name)
            ->etc());

    $this->get(route('bills.credit-notes', ['branch' => $this->branch->id, 'from' => '2026-12-01', 'to' => '2026-12-31', 'flag' => VoucherFlag::FIGURES_DIFFER]))
        ->assertInertia(fn (Assert $page) => $page
            ->where('list.rows.0.id', $note['id'])
            ->where('list.rows.0.flags.0.flag', VoucherFlag::FIGURES_DIFFER)
            ->etc());
});
