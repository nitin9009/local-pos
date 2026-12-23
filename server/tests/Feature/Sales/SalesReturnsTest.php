<?php

declare(strict_types=1);

use App\Accounting\DraftLine as VoucherDraftLine;
use App\Accounting\FinancialYears;
use App\Accounting\PostingService;
use App\Accounting\VoucherDraft;
use App\Audit\Actor;
use App\Authorization\TenantAccess;
use App\Business\CompanyService;
use App\Counter\WebCounterReturns;
use App\Counter\WebCounterSales;
use App\Devices\CounterService;
use App\Items\ItemService;
use App\Models\Account;
use App\Models\Branch;
use App\Models\Counter;
use App\Models\FinancialYear;
use App\Models\Item;
use App\Models\ItemVariant;
use App\Models\Membership;
use App\Models\MembershipRole;
use App\Models\Party;
use App\Models\Role;
use App\Models\SalesCreditNote;
use App\Models\SalesCreditNoteRefund;
use App\Models\SalesInvoice;
use App\Models\SalesInvoicePayment;
use App\Models\StockMove;
use App\Models\TaxRate;
use App\Models\Unit;
use App\Models\User;
use App\Models\Voucher;
use App\Models\VoucherFlag;
use App\Models\VoucherLine;
use App\Parties\PartyService;
use App\Sales\CreditNoteDocument;
use App\Sales\Discount;
use App\Sales\Exchanges;
use App\Sales\InvoiceBuilder;
use App\Sales\InvoiceRequest;
use App\Sales\InvoiceRequestLine;
use App\Sales\InvoiceStore;
use App\Sales\Payment;
use App\Sales\Refund;
use App\Sales\ReturnRequest;
use App\Sales\ReturnRequestLine;
use App\Sales\SalesReturns;
use App\Settings\Gstin;
use App\Settings\Settings;
use App\Settings\SettingsService;
use App\Stock\OpeningStock;
use App\Stock\StockLedger;
use App\Support\FieldErrors;
use App\Tax\HsnImport;
use App\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/*
 * Returns and credit notes (ADR 0041, S4), at a web counter.
 *
 * Today is 10 Dec 2026. Gwalior Stores (Madhya Pradesh, 23) sells shirt L
 * at ₹799 (5%, HSN 6109) and toor dal at ₹110 a kg (exempt); every price
 * includes tax and bills round to the rupee. The branch at Lashkar opened
 * with 10 shirts at ₹380 and 20 kg of dal at ₹110. Bill A is staging's
 * WEB1/2627/00005 with the dal at ₹110 instead of ₹140: a shirt with 5%
 * off (₹759.05), a shirt (₹799) and a kg of dal.
 *
 * Expected figures are worked out from the rules (tests/Fixtures/
 * credit-note-tax.json shows the working): each amount of a line is
 * shared by running total, half up; the refund is the bill's rounding of
 * everything credited so far, less what was refunded before.
 */

const SALES_RETURNS_HSN_CODES = ['6109', '0713', '4901'];

beforeEach(function () {
    DB::connection(HsnImport::CONNECTION)->table('hsn_codes')->insertOrIgnore([
        ['code' => '6109', 'kind' => 'hsn', 'description' => 'T-SHIRTS, SINGLETS AND OTHER VESTS, KNITTED OR CROCHETED', 'chapter' => '61', 'heading' => '6109', 'subheading' => null],
    ]);

    $this->travelTo(CarbonImmutable::parse('2026-12-10 12:00', 'Asia/Kolkata'));

    $this->tenant = tenantWithRoles('Returns shop');
    $this->context = app(TenantContext::class);
    $this->owner = User::factory()->withTwoFactor()->create();
    $this->cashier = User::factory()->create(['name' => 'Ravi Cashier']);

    $set = $this->context->run($this->tenant, function (): array {
        giveRole($this->owner, 'admin', owner: true);
        // Shifts (ADR 0042) have their own tests: here documents are saved outside them.
        app(SettingsService::class)->set($this->owner, 'shifts.required', null, false);
        $companies = app(CompanyService::class);
        $company = $companies->create($this->owner, ['name' => 'Gwalior Stores', 'gstin' => cnGstin('23AAACG1234A1Z'), 'state_code' => '23']);
        $branch = $companies->createBranch($this->owner, $company, 'Lashkar', 'LSK');
        $morar = $companies->createBranch($this->owner, $company, 'Morar', 'MOR');
        $counters = app(CounterService::class);
        $web = $counters->create($this->owner, $branch, 'Web counter 1', 'WEB1', Counter::KIND_WEB);
        $web2 = $counters->create($this->owner, $morar, 'Web counter 2', 'WEB2', Counter::KIND_WEB);
        $shirt = cnItem($this->owner, 'Shirt L', 'pcs', 'gst_5', 79_900, 38_000, '6109');
        $dal = cnItem($this->owner, 'Toor dal', 'kg', 'exempt', 11_000, 11_000, null);
        cnCashierAt($this->cashier, $web);
        app(OpeningStock::class)->post($this->owner, $branch, (string) Str::uuid7(), [
            ['variant_id' => cnVariant($shirt), 'quantity' => '10', 'pack_id' => null, 'rate' => '380'],
            ['variant_id' => cnVariant($dal), 'quantity' => '20', 'pack_id' => null, 'rate' => '110'],
        ]);

        return compact('company', 'branch', 'morar', 'web', 'web2', 'shirt', 'dal');
    });

    foreach ($set as $key => $value) {
        $this->{$key} = $value;
    }
});

afterEach(function () {
    $runtime = DB::connection();

    while ($runtime->transactionLevel() > 0) {
        $runtime->rollBack();
    }

    DB::connection(HsnImport::CONNECTION)->table('hsn_codes')->whereIn('code', SALES_RETURNS_HSN_CODES)->delete();
});

function cnGstin(string $first14): string
{
    return $first14.Gstin::checkCharacter($first14);
}

function cnItem(User $admin, string $name, string $unit, string $rate, int $sale, int $cost, ?string $hsn): Item
{
    return app(ItemService::class)->create($admin, [
        'name' => $name,
        'kind' => 'goods',
        'category_id' => null,
        'brand_id' => null,
        'hsn_code' => $hsn,
        'tax_rate_id' => TaxRate::query()->where('system_key', $rate)->sole()->id,
        'base_unit_id' => Unit::query()->where('system_key', $unit)->sole()->id,
        'prices_include_tax' => true,
    ], ['sku' => null, 'options' => [], 'mrp_paise' => null, 'sale_price_paise' => $sale, 'cost_paise' => $cost]);
}

function cnVariant(Item $item): string
{
    return ItemVariant::query()->where('item_id', $item->id)->where('is_default', true)->sole()->id;
}

/** The Cashier role at one counter only, as an Admin would give it. */
function cnCashierAt(User $user, Counter $counter): void
{
    $membership = Membership::query()->firstOrCreate(['user_id' => $user->id]);
    MembershipRole::query()->create([
        'membership_id' => $membership->id,
        'role_id' => Role::query()->where('system_key', 'cashier')->sole()->id,
        'branch_id' => $counter->branch_id,
        'counter_id' => $counter->id,
    ]);
    app(TenantAccess::class)->forget();
}

function cnCustomer(User $owner, string $name, ?string $gstin = null, ?int $creditLimit = null): Party
{
    return app(PartyService::class)->create($owner, [
        'name' => $name,
        'is_customer' => true,
        'is_supplier' => false,
        'registration_type' => $gstin === null ? 'consumer' : 'regular',
        'gstin' => $gstin,
        'credit_limit_paise' => $creditLimit,
    ]);
}

/**
 * @param  list<array{0: Item, 1: string, 2?: Discount}>  $lines
 */
function cnRequest(object $test, array $lines, ?Party $party = null, ?Discount $billDiscount = null, ?Counter $counter = null): InvoiceRequest
{
    return new InvoiceRequest(
        (string) Str::uuid7(),
        $counter ?? $test->web,
        CarbonImmutable::now('Asia/Kolkata')->toDateString(),
        array_map(fn (array $line): InvoiceRequestLine => new InvoiceRequestLine(cnVariant($line[0]), $line[1], null, $line[2] ?? null), $lines),
        10_000,
        $party?->id,
        $billDiscount,
    );
}

/**
 * Bills at the web counter as the owner, paid in cash unless $payments
 * says otherwise (given the bill's total).
 *
 * @param  list<array{0: Item, 1: string, 2?: Discount}>  $lines
 * @param  (Closure(int): list<Payment>)|null  $payments
 */
function cnSell(object $test, array $lines, ?Closure $payments = null, ?Party $party = null, ?Discount $billDiscount = null, ?Counter $counter = null): SalesInvoice
{
    $request = cnRequest($test, $lines, $party, $billDiscount, $counter);
    $total = DB::transaction(fn (): int => app(InvoiceBuilder::class)->build($request)->tax->totalPaise);

    return app(WebCounterSales::class)->save($test->owner, $request, ($payments ?? fn (int $all): array => [new Payment('cash', $all)])($total));
}

/**
 * A return of lines of $invoice, by line number and quantity.
 *
 * @param  list<array{0: int, 1: string}>  $lines
 */
function cnReturnRequest(object $test, SalesInvoice $invoice, array $lines, ?Counter $counter = null, ?string $date = null, ?string $id = null): ReturnRequest
{
    return new ReturnRequest(
        $id ?? (string) Str::uuid7(),
        $counter ?? $test->web,
        $invoice->id,
        $date ?? CarbonImmutable::now('Asia/Kolkata')->toDateString(),
        array_map(fn (array $line): ReturnRequestLine => new ReturnRequestLine((string) $invoice->lines->firstWhere('line_no', $line[0])?->id, $line[1]), $lines),
    );
}

/** What a return would come to, worked out and not saved. */
/** The note's total, worked out with the owner's limits, so the save itself decides what the user may do. */
function cnTotal(object $test, ReturnRequest $request): int
{
    $returns = app(WebCounterReturns::class);

    return DB::transaction(fn (): int => app(SalesReturns::class)->build($request, $returns->limits($test->owner, $request->counter))->tax->totalPaise);
}

/**
 * Takes a return as $user (the owner), refunded in cash unless $refunds
 * says otherwise (given the note's total).
 *
 * @param  list<array{0: int, 1: string}>  $lines
 * @param  (Closure(int): list<Refund>)|null  $refunds
 */
function cnReturn(object $test, SalesInvoice $invoice, array $lines, ?Closure $refunds = null, ?User $user = null, ?Counter $counter = null, ?string $date = null): SalesCreditNote
{
    $request = cnReturnRequest($test, $invoice, $lines, $counter, $date);
    $total = cnTotal($test, $request);

    return app(WebCounterReturns::class)->return($user ?? $test->owner, $request, ($refunds ?? fn (int $all): array => [new Refund('cash', $all)])($total));
}

/** @return array<string, string> a refused return's reasons, by field */
function cnRefusals(Closure $attempt): array
{
    try {
        $attempt();
    } catch (FieldErrors $e) {
        return $e->errors;
    }

    return [];
}

function cnVoucher(SalesCreditNote $note): Voucher
{
    return Voucher::query()->where('source_type', 'sales_credit_note')->where('source_id', $note->id)->where('action', 'post')->sole();
}

/** @return list<list<int|string|null>> [account key, debit, credit, party, rate, supply type, supply to, place] */
function cnLines(Voucher $voucher): array
{
    $keys = Account::query()->where('company_id', $voucher->company_id)->pluck('system_key', 'id');

    return $voucher->lines()->get()->map(fn (VoucherLine $line): array => [
        $keys[$line->account_id], $line->debit_paise, $line->credit_paise, $line->party_id,
        $line->tax_rate, $line->supply_type, $line->supply_to, $line->place_of_supply,
    ])->all();
}

/** @return list<string> */
function cnFlags(Voucher $voucher): array
{
    return VoucherFlag::query()->where('voucher_id', $voucher->id)->orderBy('flag')->pluck('flag')->all();
}

function cnBalance(object $test, string $key): int
{
    return PostingService::balanceOf(Account::query()->where('company_id', $test->company->id)->where('system_key', $key)->sole());
}

/** @return array{quantity: int, value_paise: int} */
function cnOnHand(Item $item, Branch $branch): array
{
    $row = app(StockLedger::class)->onHandAt([cnVariant($item)], [$branch], '9999-12-31')[0] ?? ['quantity' => 0, 'value_paise' => 0];

    return ['quantity' => $row['quantity'], 'value_paise' => $row['value_paise']];
}

/** Bill A, staging's WEB1/2627/00005 with the dal at ₹110: ₹1,668.05, rounded to ₹1,668. */
function cnBillA(object $test): SalesInvoice
{
    return cnSell($test, [[$test->shirt, '1', Discount::percent(500)], [$test->shirt, '1'], [$test->dal, '1']]);
}

it('credits the discounted shirt of WEB1/2627/00005: its own share, the bill’s rounding, the stock back at the sale’s cost', function () {
    $this->context->run($this->tenant, function () {
        $invoice = cnBillA($this);
        // Shirt with 5% off: ₹759.05, CGST and SGST 75905 × 2.5 ÷ 105 = 1807.26 → 18.07 each; taxable ₹722.91.
        // Shirt: ₹799, 19.02 each; taxable ₹760.96. Dal ₹110, exempt. ₹1,668.05 → ₹1,668.
        expect($invoice->number)->toBe('WEB1/2627/00001')
            ->and($invoice->total_paise)->toBe(166_800)
            ->and($invoice->round_off_paise)->toBe(-5);

        $note = cnReturn($this, $invoice, [[1, '1']]);
        $voucher = cnVoucher($note);

        // ₹759.05 credited, rounded to ₹759 by the bill's rule: −5 paise.
        expect($note->number)->toBe('WEB1/R2627/0001')
            ->and($note->invoice_id)->toBe($invoice->id)
            ->and($note->company_id)->toBe($this->company->id)
            ->and($note->branch_id)->toBe($this->branch->id)
            ->and($note->place_of_supply)->toBe('23')
            ->and($note->rounding)->toBe('1.00')
            ->and($note->gst_reduced)->toBeTrue()
            ->and($note->after_cutoff)->toBeFalse()
            ->and($note->awaits_recipient_reversal)->toBeFalse()
            ->and([$note->gross_paise, $note->discount_paise, $note->taxable_paise, $note->cgst_paise, $note->sgst_paise, $note->round_off_paise, $note->total_paise, $note->cost_paise])
            ->toBe([79_900, 3_995, 72_291, 1_807, 1_807, -5, 75_900, 38_000])
            ->and($note->lines->map(fn ($line): array => [$line->quantity, $line->base_quantity, $line->taxable_paise, $line->total_paise, $line->cost_paise])->all())
            ->toBe([['1.000', '1.000', 72_291, 75_905, 38_000]])
            ->and($voucher->kind)->toBe('sale_return')
            ->and($voucher->number)->toBe('WEB1/R2627/0001')
            ->and($voucher->posted_by)->toBe($this->owner->id)
            ->and($voucher->reported_late)->toBeFalse()
            ->and($voucher->narration)->toBe('Web counter 1 · Return of WEB1/2627/00001 · Cash ₹759')
            ->and(cnLines($voucher))->toBe([
                ['sales_returns', 72_291, 0, null, '5.00', 'taxable', 'b2c', '23'],
                ['output_cgst', 1_807, 0, null, '5.00', 'taxable', 'b2c', '23'],
                ['output_sgst', 1_807, 0, null, '5.00', 'taxable', 'b2c', '23'],
                ['stock', 38_000, 0, null, null, null, null, null],
                ['cash', 0, 75_900, null, null, null, null, null],
                ['round_off', 0, 5, null, null, null, null, null],
                ['cost_of_goods_sold', 0, 38_000, null, null, null, null, null],
            ])
            ->and($voucher->stockMoves()->get()->map(fn (StockMove $move): array => [$move->variant_id, $move->quantity, $move->value_paise])->all())
            ->toBe([[cnVariant($this->shirt), '1.000', 38_000]])
            // 10 − 2 + 1 shirts, all at ₹380.
            ->and(cnOnHand($this->shirt, $this->branch))->toBe(['quantity' => 9_000, 'value_paise' => 342_000])
            ->and(cnFlags($voucher))->toBe([]);
    });
});

it('nets a full return to nil, round-off included, in consecutive credit notes, and refuses more', function () {
    $this->context->run($this->tenant, function () {
        $invoice = cnBillA($this);
        $first = cnReturn($this, $invoice, [[1, '1']]);
        // ₹1,558.05 credited so far rounds to ₹1,558: ₹799 more.
        $second = cnReturn($this, $invoice, [[2, '1']]);
        // The dal completes the bill: the refunds come to its ₹1,668.
        $third = cnReturn($this, $invoice, [[3, '1']]);

        expect([$first->number, $second->number, $third->number])->toBe(['WEB1/R2627/0001', 'WEB1/R2627/0002', 'WEB1/R2627/0003'])
            ->and([$first->total_paise, $second->total_paise, $third->total_paise])->toBe([75_900, 79_900, 11_000])
            ->and([$first->round_off_paise, $second->round_off_paise, $third->round_off_paise])->toBe([-5, 0, 0])
            ->and($first->total_paise + $second->total_paise + $third->total_paise)->toBe($invoice->total_paise)
            ->and($third->exempt_paise)->toBe(11_000)
            // The sale and its returns net to nil, account by account.
            ->and(cnBalance($this, 'sales') + cnBalance($this, 'sales_returns'))->toBe(0)
            ->and(cnBalance($this, 'output_cgst'))->toBe(0)
            ->and(cnBalance($this, 'output_sgst'))->toBe(0)
            ->and(cnBalance($this, 'round_off'))->toBe(0)
            ->and(cnBalance($this, 'cash'))->toBe(0)
            ->and(cnBalance($this, 'cost_of_goods_sold'))->toBe(0)
            ->and(cnOnHand($this->shirt, $this->branch))->toBe(['quantity' => 10_000, 'value_paise' => 380_000])
            ->and(cnOnHand($this->dal, $this->branch))->toBe(['quantity' => 20_000, 'value_paise' => 220_000]);

        expect(cnRefusals(fn () => cnReturn($this, $invoice, [[1, '1']])))->toBe(['lines.0.quantity' => 'All of this line has come back already.']);
    });
});

it('shares a discounted line unit by unit, the last taking the remainder (three shirts, 5% off and ₹10 off the bill)', function () {
    $this->context->run($this->tenant, function () {
        $invoice = cnSell($this, [[$this->shirt, '3', Discount::percent(500)]], null, null, Discount::amount(1_000));
        // ₹2,397 less 5% (₹119.85) and ₹10: ₹2,267.15; CGST 226715 × 2.5 ÷ 105 = 5397.98 → 53.98 each. → ₹2,267.
        expect($invoice->total_paise)->toBe(226_700)
            ->and($invoice->round_off_paise)->toBe(-15);

        $notes = [cnReturn($this, $invoice, [[1, '1']]), cnReturn($this, $invoice, [[1, '1']]), cnReturn($this, $invoice, [[1, '1']])];

        expect(array_map(fn (SalesCreditNote $note): array => [$note->gross_paise, $note->discount_paise, $note->taxable_paise, $note->cgst_paise, $note->round_off_paise, $note->total_paise, $note->cost_paise], $notes))
            ->toBe([
                [79_899, 4_328, 71_973, 1_799, 29, 75_600, 38_000],
                [79_902, 4_329, 71_973, 1_800, -73, 75_500, 38_000],
                [79_899, 4_328, 71_973, 1_799, 29, 75_600, 38_000],
            ])
            ->and(array_sum(array_map(fn (SalesCreditNote $note): int => $note->total_paise, $notes)))->toBe(226_700)
            ->and(array_sum(array_map(fn (SalesCreditNote $note): int => $note->taxable_paise, $notes)))->toBe(215_919)
            ->and(cnBalance($this, 'round_off'))->toBe(0)
            ->and(cnBalance($this, 'output_cgst'))->toBe(0);
    });
});

it('rounds by the invoice’s own rule, whatever billing.rounding says on the day of the return', function () {
    $this->context->run($this->tenant, function () {
        $invoice = cnBillA($this);
        app(SettingsService::class)->set($this->owner, 'billing.rounding', $this->company, 'none');

        expect(app(Settings::class)->get('billing.rounding', $this->web))->toBe('none');

        $note = cnReturn($this, $invoice, [[1, '1']]);

        expect($note->rounding)->toBe('1.00')
            ->and($note->round_off_paise)->toBe(-5)
            ->and($note->total_paise)->toBe(75_900);
    });
});

it('reduces GST through 30 November after the invoice’s year, and is a financial credit note from 1 December (s.34(2))', function () {
    $invoice = $this->context->run($this->tenant, fn (): SalesInvoice => cnSell($this, [[$this->shirt, '3']]));

    $this->travelTo(CarbonImmutable::parse('2027-11-30 12:00', 'Asia/Kolkata'));
    $onTime = $this->context->run($this->tenant, function () use ($invoice): SalesCreditNote {
        app(FinancialYears::class)->ensureOpen($this->company, Actor::system());

        return cnReturn($this, $invoice, [[1, '1']]);
    });

    $this->travelTo(CarbonImmutable::parse('2027-12-01 12:00', 'Asia/Kolkata'));
    $this->context->run($this->tenant, function () use ($invoice, $onTime) {
        $late = cnReturn($this, $invoice, [[1, '1']]);
        $voucher = cnVoucher($late);

        // On 30 November: a third of each amount, GST reduced. ₹798.99 → ₹799.
        expect($onTime->number)->toBe('WEB1/R2728/0001')
            ->and($onTime->gst_reduced)->toBeTrue()
            ->and([$onTime->taxable_paise, $onTime->cgst_paise, $onTime->round_off_paise, $onTime->total_paise])->toBe([76_095, 1_902, 1, 79_900])
            ->and(cnFlags(cnVoucher($onTime)))->toBe([]);

        // On 1 December: two-thirds less one-third, its tax (2 × 19.03) credited as value. ₹1,598.01 → ₹1,598: ₹799.
        expect($late->number)->toBe('WEB1/R2728/0002')
            ->and($late->gst_reduced)->toBeFalse()
            ->and($late->after_cutoff)->toBeTrue()
            ->and($late->awaits_recipient_reversal)->toBeFalse()
            ->and([$late->taxable_paise, $late->cgst_paise, $late->sgst_paise, $late->round_off_paise, $late->total_paise])->toBe([79_902, 0, 0, -2, 79_900])
            ->and(cnLines($voucher))->toBe([
                ['sales_returns', 79_902, 0, null, '5.00', 'taxable', 'b2c', '23'],
                ['stock', 38_000, 0, null, null, null, null, null],
                ['cash', 0, 79_900, null, null, null, null, null],
                ['round_off', 0, 2, null, null, null, null, null],
                ['cost_of_goods_sold', 0, 38_000, null, null, null, null, null],
            ])
            ->and(cnFlags($voucher))->toBe([VoucherFlag::GST_NOT_REDUCED])
            ->and(app(CreditNoteDocument::class)->of($late)['notes'])->toBe(['GST can’t be reduced: this credit note is after the time allowed by section 34(2) of the CGST Act.']);
    });
});

it('ends GST credit notes on the annual return’s date when it is before 30 November', function () {
    $invoice = $this->context->run($this->tenant, fn (): SalesInvoice => cnSell($this, [[$this->shirt, '3']]));

    $this->travelTo(CarbonImmutable::parse('2027-09-15 12:00', 'Asia/Kolkata'));
    $onTheDay = $this->context->run($this->tenant, function () use ($invoice): SalesCreditNote {
        app(FinancialYears::class)->ensureOpen($this->company, Actor::system());
        $year = FinancialYear::query()->where('company_id', $this->company->id)->where('starts_on', '2026-04-01')->sole();
        app(FinancialYears::class)->recordAnnualReturn($this->owner, $this->company, $year->id, '2027-09-15');

        return cnReturn($this, $invoice, [[1, '1']]);
    });

    $this->travelTo(CarbonImmutable::parse('2027-09-16 12:00', 'Asia/Kolkata'));
    $this->context->run($this->tenant, function () use ($invoice, $onTheDay) {
        $after = cnReturn($this, $invoice, [[1, '1']]);

        expect($onTheDay->gst_reduced)->toBeTrue()
            ->and($onTheDay->cgst_paise)->toBe(1_902)
            ->and($after->gst_reduced)->toBeFalse()
            ->and($after->after_cutoff)->toBeTrue()
            ->and($after->cgst_paise)->toBe(0);
    });
});

it('records the annual return’s date only after its year ends and not after today, audited', function () {
    $this->context->run($this->tenant, function () {
        $years = app(FinancialYears::class);
        $year = FinancialYear::query()->where('company_id', $this->company->id)->where('starts_on', '2026-04-01')->sole();
        $refused = fn (string $date): array => cnRefusals(fn () => $years->recordAnnualReturn($this->owner, $this->company, $year->id, $date));

        expect($refused('2027-03-31'))->toBe(['annual_return_filed_on' => 'An annual return is filed after its year ends. Choose a later day.']);

        $this->travelTo(CarbonImmutable::parse('2027-06-01 12:00', 'Asia/Kolkata'));
        expect($refused('2027-06-02'))->toBe(['annual_return_filed_on' => 'Choose the day it was filed: today or earlier.']);

        $years->recordAnnualReturn($this->owner, $this->company, $year->id, '2027-05-20');
        $audit = DB::table('audit_log')->where('action', 'books.annual_return_recorded')->sole();

        expect($year->fresh()?->annual_return_filed_on?->toDateString())->toBe('2027-05-20')
            ->and(json_decode((string) $audit->new_values, true))->toBe(['annual_return_filed_on' => '2027-05-20'])
            ->and(fn () => $years->recordAnnualReturn($this->cashier, $this->company, $year->id, '2027-05-21'))->toThrow(AuthorizationException::class);
    });
});

it('credits a bill of supply in the same credit note series, with no GST, left out of GSTR-1 by its flag', function () {
    $this->context->run($this->tenant, function () {
        $invoice = cnSell($this, [[$this->dal, '2']]);
        $note = cnReturn($this, $invoice, [[1, '1']]);
        $voucher = cnVoucher($note);
        $document = app(CreditNoteDocument::class)->of($note);

        expect($invoice->number)->toBe('WEB1/B2627/0001')
            ->and($note->number)->toBe('WEB1/R2627/0001')
            ->and($note->gst_reduced)->toBeFalse()
            ->and($note->after_cutoff)->toBeFalse()
            ->and([$note->exempt_paise, $note->total_paise, $note->cost_paise])->toBe([11_000, 11_000, 11_000])
            ->and(cnLines($voucher))->toBe([
                ['sales_returns', 11_000, 0, null, null, 'exempt', 'b2c', '23'],
                ['stock', 11_000, 0, null, null, null, null, null],
                ['cash', 0, 11_000, null, null, null, null, null],
                ['cost_of_goods_sold', 0, 11_000, null, null, null, null, null],
            ])
            ->and(cnFlags($voucher))->toBe([VoucherFlag::GST_NOT_REDUCED])
            ->and($document['title'])->toBe('Credit note')
            ->and($document['notes'])->toBe(['No GST: against bill of supply WEB1/B2627/0001.'])
            ->and($document['original'])->toBe(['number' => 'WEB1/B2627/0001', 'date' => '2026-12-10', 'bill_of_supply' => true]);
    });
});

it('marks a registered buyer’s credit note as awaiting their reversal only when it carries tax', function () {
    DB::connection(HsnImport::CONNECTION)->table('hsn_codes')->insertOrIgnore([
        ['code' => '0713', 'kind' => 'hsn', 'description' => 'DRIED LEGUMINOUS VEGETABLES, SHELLED', 'chapter' => '07', 'heading' => '0713', 'subheading' => null],
        ['code' => '4901', 'kind' => 'hsn', 'description' => 'PRINTED BOOKS, BROCHURES, LEAFLETS AND SIMILAR PRINTED MATTER', 'chapter' => '49', 'heading' => '4901', 'subheading' => null],
    ]);

    $this->context->run($this->tenant, function () {
        $buyer = cnCustomer($this->owner, 'QA Traders', cnGstin('23AAACQ1234A1Z'));
        $pulses = cnItem($this->owner, 'Chana dal', 'kg', 'exempt', 9_000, 8_000, '0713');
        $books = cnItem($this->owner, 'Printed book', 'pcs', 'gst_0', 5_000, 4_000, '4901');

        // Exempt goods only: a bill of supply, whose note never reduces GST.
        $exempt = cnReturn($this, cnSell($this, [[$pulses, '1']], null, $buyer), [[1, '1']]);
        // A tax invoice at 0%: GST reduced on ₹50 taxable, with no tax on it,
        // so no input tax credit for the buyer to reverse (s.34(2) proviso).
        $zero = cnReturn($this, cnSell($this, [[$books, '1']], null, $buyer), [[1, '1']]);

        expect($exempt->gst_reduced)->toBeFalse()
            ->and($exempt->buyer_gstin)->toBe($buyer->gstin)
            ->and($exempt->awaits_recipient_reversal)->toBeFalse()
            ->and(cnFlags(cnVoucher($exempt)))->not->toContain(VoucherFlag::ITC_REVERSAL_PENDING)
            ->and($zero->gst_reduced)->toBeTrue()
            ->and($zero->buyer_gstin)->toBe($buyer->gstin)
            ->and([$zero->taxable_paise, $zero->cgst_paise, $zero->sgst_paise, $zero->total_paise])->toBe([5_000, 0, 0, 5_000])
            ->and($zero->awaits_recipient_reversal)->toBeFalse()
            ->and(cnFlags(cnVoucher($zero)))->not->toContain(VoucherFlag::ITC_REVERSAL_PENDING);
    });
});

it('marks a GST credit note to a registered buyer as awaiting their reversal of the credit, and prints Rule 53(1A)’s particulars', function () {
    $this->context->run($this->tenant, function () {
        $buyer = cnCustomer($this->owner, 'QA Traders', cnGstin('23AAACQ1234A1Z'));
        $invoice = cnSell($this, [[$this->shirt, '1']], null, $buyer);
        $note = cnReturn($this, $invoice, [[1, '1']]);
        $voucher = cnVoucher($note);
        $document = app(CreditNoteDocument::class)->of($note);

        // ₹799: CGST and SGST 19.02 each, taxable ₹760.96.
        expect($note->awaits_recipient_reversal)->toBeTrue()
            ->and($note->buyer_gstin)->toBe($buyer->gstin)
            ->and(cnFlags($voucher))->toBe([VoucherFlag::ITC_REVERSAL_PENDING])
            ->and(cnLines($voucher)[0])->toBe(['sales_returns', 76_096, 0, null, '5.00', 'taxable', 'b2b', '23'])
            ->and($document)->toMatchArray([
                'title' => 'Credit note',
                'number' => 'WEB1/R2627/0001',
                'date' => '2026-12-10',
                'original' => ['number' => $invoice->number, 'date' => '2026-12-10', 'bill_of_supply' => false],
                'place_of_supply' => ['code' => '23', 'name' => 'Madhya Pradesh'],
                'gst_reduced' => true,
                'notes' => [],
                'signatory' => '',
            ])
            ->and($document['supplier'])->toMatchArray(['name' => 'Gwalior Stores', 'gstin' => $this->company->gstin])
            ->and($document['recipient'])->toMatchArray(['name' => 'QA Traders', 'gstin' => $buyer->gstin])
            ->and($document['tax_summary'])->toBe([[
                'rate' => '5', 'cess_rate' => '0', 'tax_kind' => 'taxable',
                'taxable_paise' => 76_096, 'cgst_paise' => 1_902, 'sgst_paise' => 1_902, 'igst_paise' => 0, 'cess_paise' => 0,
            ]])
            ->and($document['lines'][0])->toMatchArray(['name' => 'Shirt L', 'hsn' => '6109', 'quantity' => '1', 'rate' => '5', 'taxable_paise' => 76_096, 'tax_paise' => 3_804]);
    });
});

it('refunds no mode beyond what the bill took in it, unless the person approves returns', function () {
    $this->context->run($this->tenant, function () {
        $split = fn (int $total): array => [new Payment('upi', 50_000), new Payment('cash', $total - 50_000)];
        $invoice = cnSell($this, [[$this->shirt, '1']], $split);

        expect(cnRefusals(fn () => cnReturn($this, $invoice, [[1, '1']], fn (int $total): array => [new Refund('cash', $total)], $this->cashier)))
            ->toBe(['refunds' => 'This bill can be refunded ₹299 at most by Cash. Refund the rest another way, or ask someone who approves returns.']);

        $note = cnReturn($this, $invoice, [[1, '1']], fn (int $total): array => [new Refund('cash', 29_900), new Refund('upi', $total - 29_900)], $this->cashier);

        expect($note->refunds->map(fn (SalesCreditNoteRefund $refund): array => [$refund->mode, $refund->amount_paise])->all())->toBe([['cash', 29_900], ['upi', 50_000]])
            ->and($note->created_by)->toBe($this->cashier->id);

        // The owner holds sales.approve: all of it in cash.
        $other = cnSell($this, [[$this->shirt, '1']], $split);
        expect(cnReturn($this, $other, [[1, '1']])->refunds->pluck('mode')->all())->toBe(['cash']);
    });
});

it('holds the return limit of the person’s roles at the counter', function () {
    $this->context->run($this->tenant, function () {
        $invoice = cnSell($this, [[$this->shirt, '3']]);

        // A Cashier's limit is ₹2,000; three shirts come to ₹2,397.
        expect(cnRefusals(fn () => cnReturn($this, $invoice, [[1, '3']], null, $this->cashier)))
            ->toBe(['lines' => 'This return is above your limit of ₹2,000. Ask someone with a higher return limit.'])
            ->and(cnReturn($this, $invoice, [[1, '2']], null, $this->cashier)->total_paise)->toBe(159_800);
    });
});

it('refunds a credit bill to the customer’s account, which frees their credit; never a walk-in’s', function () {
    $this->context->run($this->tenant, function () {
        $customer = cnCustomer($this->owner, 'Mehta Kirana', null, 100_000);
        $invoice = cnSell($this, [[$this->shirt, '1']], fn (int $total): array => [new Payment('credit', $total)], $customer);

        expect(cnBalance($this, 'customers'))->toBe(79_900);

        $note = cnReturn($this, $invoice, [[1, '1']], fn (int $total): array => [new Refund('credit', $total)]);

        expect(cnLines(cnVoucher($note))[4])->toBe(['customers', 0, 79_900, $customer->id, null, null, null, null])
            ->and(cnBalance($this, 'customers'))->toBe(0)
            ->and($note->refunds->sole()->party_id)->toBe($customer->id);

        $walkIn = cnSell($this, [[$this->shirt, '1']]);

        expect(cnRefusals(fn () => cnReturn($this, $walkIn, [[1, '1']], fn (int $total): array => [new Refund('credit', $total)])))
            ->toBe(['refunds' => 'Only a bill with a customer can be refunded to the customer’s account.']);
    });
});

it('brings stock back at the sale’s own cost, and the average moves as for any stock coming in', function () {
    $this->context->run($this->tenant, function () {
        $invoice = cnSell($this, [[$this->shirt, '1']]);
        // 9 at ₹380; then 2 more opening stock at ₹500: 11 worth ₹4,420.
        // (Stock found takes no typed rate while there is stock on hand.)
        app(OpeningStock::class)->post($this->owner, $this->branch, (string) Str::uuid7(), [
            ['variant_id' => cnVariant($this->shirt), 'quantity' => '2', 'pack_id' => null, 'rate' => '500'],
        ]);

        $note = cnReturn($this, $invoice, [[1, '1']]);

        // Back at ₹380, not today's ₹401.82: 12 worth ₹4,800.
        expect($note->cost_paise)->toBe(38_000)
            ->and(cnOnHand($this->shirt, $this->branch))->toBe(['quantity' => 12_000, 'value_paise' => 480_000]);
    });
});

it('takes an exchange as a credit note and a new bill, the balance refunded or paid once', function () {
    $this->context->run($this->tenant, function () {
        $returns = app(WebCounterReturns::class);

        // A shirt (₹799) back for 2 kg of dal (₹220): ₹579 back in cash.
        $first = cnSell($this, [[$this->shirt, '1']]);
        [$note, $bill] = $returns->exchange($this->owner, cnReturnRequest($this, $first, [[1, '1']]), cnRequest($this, [[$this->dal, '2']]), [new Refund('cash', 57_900)], []);

        expect($note->refunds->map(fn (SalesCreditNoteRefund $refund): array => [$refund->mode, $refund->amount_paise])->all())->toBe([['exchange', 22_000], ['cash', 57_900]])
            ->and($bill->number)->toBe('WEB1/B2627/0001')
            ->and($bill->payments->map(fn (SalesInvoicePayment $payment): array => [$payment->mode, $payment->amount_paise, $payment->credit_note_id])->all())->toBe([['exchange', 22_000, $note->id]])
            ->and(array_slice(cnLines(cnVoucher($note)), 4, 2))->toBe([
                ['cash', 0, 57_900, null, null, null, null, null],
                ['exchange_clearing', 0, 22_000, null, null, null, null, null],
            ])
            ->and(cnBalance($this, 'exchange_clearing'))->toBe(0)
            ->and(cnBalance($this, 'cash'))->toBe(79_900 - 57_900);

        // A shirt back for three: ₹1,598 more by UPI.
        $second = cnSell($this, [[$this->shirt, '1']]);
        [, $bigger] = $returns->exchange($this->owner, cnReturnRequest($this, $second, [[1, '1']]), cnRequest($this, [[$this->shirt, '3']]), [], [new Payment('upi', 159_800)]);

        expect($bigger->payments->map(fn (SalesInvoicePayment $payment): array => [$payment->mode, $payment->amount_paise])->all())->toBe([['exchange', 79_900], ['upi', 159_800]])
            ->and(cnBalance($this, 'exchange_clearing'))->toBe(0)
            ->and(app(Exchanges::class)->unsettled())->toBe([]);

        // The new bill is more: nothing is refunded.
        $third = cnSell($this, [[$this->dal, '1']]);
        expect(cnRefusals(fn () => $returns->exchange($this->owner, cnReturnRequest($this, $third, [[1, '1']]), cnRequest($this, [[$this->shirt, '1']]), [new Refund('cash', 100)], [new Payment('cash', 68_900)])))
            ->toBe(['refunds' => 'The new bill is more than the return, so nothing is refunded: take the difference as payment instead.']);
    });
});

it('keeps Exchange adjustments out of journals', function () {
    $this->context->run($this->tenant, function () {
        $accounts = Account::query()->where('company_id', $this->company->id)->whereIn('system_key', ['exchange_clearing', 'cash'])->pluck('id', 'system_key');
        $draft = new VoucherDraft('journal', 'journal', (string) Str::uuid7(), '2026-12-10', [
            new VoucherDraftLine((string) $accounts['exchange_clearing'], 10_000, 0),
            new VoucherDraftLine((string) $accounts['cash'], 0, 10_000),
        ]);

        expect(cnRefusals(fn () => app(PostingService::class)->post($this->owner, $this->company, $draft)))
            ->toBe(['lines.0.account_id' => 'Exchange adjustments changes only with exchanges at the counter. Choose another account.']);
    });
});

it('takes a return at another branch of the company, in that counter’s series, with the stock back there', function () {
    $this->context->run($this->tenant, function () {
        $invoice = cnSell($this, [[$this->shirt, '1']]);
        $note = cnReturn($this, $invoice, [[1, '1']], null, null, $this->web2);

        expect($note->number)->toBe('WEB2/R2627/0001')
            ->and($note->branch_id)->toBe($this->morar->id)
            ->and($note->company_id)->toBe($this->company->id)
            ->and(cnVoucher($note)->company_id)->toBe($this->company->id)
            ->and(cnOnHand($this->shirt, $this->morar))->toBe(['quantity' => 1_000, 'value_paise' => 38_000]);
    });
});

it('refuses another company’s bill, a note dated before its bill, a bill not yet in the books, and more than was sold', function () {
    $this->context->run($this->tenant, function () {
        $companies = app(CompanyService::class);
        $other = $companies->create($this->owner, ['name' => 'Indore Traders', 'gstin' => cnGstin('23AAACI1234A1Z'), 'state_code' => '23']);
        $otherBranch = $companies->createBranch($this->owner, $other, 'Vijay Nagar', 'VJN');
        $otherCounter = app(CounterService::class)->create($this->owner, $otherBranch, 'Web counter 9', 'WEB9', Counter::KIND_WEB);
        $theirs = cnSell($this, [[$this->shirt, '1']], null, null, null, $otherCounter);
        $ours = cnSell($this, [[$this->shirt, '1']]);
        $returns = app(WebCounterReturns::class);

        expect(cnRefusals(fn () => $returns->return($this->owner, cnReturnRequest($this, $theirs, [[1, '1']]), [new Refund('cash', 79_900)])))
            ->toBe(['invoice_id' => 'This bill was issued by another company (GSTIN), so it can’t be returned here. Take the return at one of that company’s counters.'])
            ->and(cnRefusals(fn () => $returns->return($this->owner, cnReturnRequest($this, $ours, [[1, '1']], null, '2026-12-09'), [new Refund('cash', 79_900)])))
            ->toBe(['document_date' => 'A credit note can’t be dated before its bill.'])
            ->and(cnRefusals(fn () => $returns->return($this->owner, cnReturnRequest($this, $ours, [[1, '2']]), [new Refund('cash', 159_800)]))['lines.0.quantity'] ?? '')
            ->toContain('of this line is left to return');

        // Saved and numbered, but not posted (as a counter device's bill waits for S7b).
        $unposted = cnRefusals(fn () => DB::transaction(function () {
            $draft = app(InvoiceBuilder::class)->build(cnRequest($this, [[$this->shirt, '1']]));
            $invoice = app(InvoiceStore::class)->insert($draft, 'WEB1/2627/09999', $this->owner, null, CarbonImmutable::now(), [new Payment('cash', $draft->tax->totalPaise)]);

            app(WebCounterReturns::class)->return($this->owner, cnReturnRequest($this, $invoice, [[1, '1']]), [new Refund('cash', 79_900)]);
        }));

        expect($unposted)->toBe(['invoice_id' => 'This bill isn’t in the books yet, so it can’t be returned. Try again once it is posted.'])
            ->and(SalesCreditNote::query()->count())->toBe(0);
    });
});

it('returns the first note for a return sent again, and refuses it from someone else', function () {
    $this->context->run($this->tenant, function () {
        $invoice = cnSell($this, [[$this->shirt, '1']]);
        $request = cnReturnRequest($this, $invoice, [[1, '1']]);
        $returns = app(WebCounterReturns::class);
        $first = $returns->return($this->owner, $request, [new Refund('cash', 79_900)]);
        $again = $returns->return($this->owner, $request, [new Refund('cash', 79_900)]);

        expect($again->id)->toBe($first->id)
            ->and(SalesCreditNote::query()->count())->toBe(1)
            ->and(Voucher::query()->where('kind', 'sale_return')->count())->toBe(1)
            ->and(cnRefusals(fn () => $returns->return($this->cashier, $request, [new Refund('cash', 79_900)])))
            ->toBe(['id' => 'This return was saved by someone else or at another counter. Start a new return.']);
    });
});

it('refuses a return to someone without sales.return at the counter', function () {
    $this->context->run($this->tenant, function () {
        $invoice = cnSell($this, [[$this->shirt, '1']]);

        // The Cashier's role is at WEB1 only.
        expect(fn () => cnReturn($this, $invoice, [[1, '1']], null, $this->cashier, $this->web2))->toThrow(AuthorizationException::class);
    });
});

it('takes a return in the same number of queries whatever its lines', function () {
    $this->context->run($this->tenant, function () {
        $one = cnBillA($this);
        $three = cnBillA($this);
        $count = function (Closure $return): int {
            $queries = 0;
            DB::listen(function (QueryExecuted $query) use (&$queries): void {
                $queries++;
            });
            $return();

            return $queries;
        };
        $returns = app(WebCounterReturns::class);
        $single = cnReturnRequest($this, $one, [[1, '1']]);
        $all = cnReturnRequest($this, $three, [[1, '1'], [2, '1'], [3, '1']]);
        $singleTotal = cnTotal($this, $single);
        $allTotal = cnTotal($this, $all);

        $forOne = $count(fn () => $returns->return($this->owner, $single, [new Refund('cash', $singleTotal)]));
        $forThree = $count(fn () => $returns->return($this->owner, $all, [new Refund('cash', $allTotal)]));

        expect($forThree)->toBe($forOne);
    });
});
