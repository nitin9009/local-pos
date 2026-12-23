<?php

declare(strict_types=1);

use App\Accounting\FinancialYears;
use App\Accounting\PostingService;
use App\Accounting\VoucherFlags;
use App\Business\CompanyService;
use App\Devices\CounterService;
use App\Items\ItemService;
use App\Models\Account;
use App\Models\Device;
use App\Models\Item;
use App\Models\ItemVariant;
use App\Models\Membership;
use App\Models\Notice;
use App\Models\Party;
use App\Models\SalesInvoice;
use App\Models\SalesInvoicePayment;
use App\Models\StockMove;
use App\Models\SupportElevation;
use App\Models\SupportSession;
use App\Models\TaxRate;
use App\Models\Unit;
use App\Models\User;
use App\Models\Voucher;
use App\Models\VoucherFlag;
use App\Models\VoucherLine;
use App\Notices\Notices;
use App\Parties\PartyService;
use App\Sales\InvoiceBuilder;
use App\Sales\InvoiceRequest;
use App\Sales\InvoiceRequestLine;
use App\Sales\InvoiceStore;
use App\Sales\Payment;
use App\Settings\Gstin;
use App\Settings\Settings;
use App\Stock\OpeningStock;
use App\Stock\StockAdjustments;
use App\Stock\StockLedger;
use App\Support\FieldErrors;
use App\SupportAccess\SupportContext;
use App\Tax\HsnImport;
use App\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;

/*
 * Posting a sale (ADR 0040): payments by mode, sales by kind and rate,
 * output tax by rate, round-off, and the cost moved from Stock to Cost of
 * goods sold; then the correction when stock coming in fills a hole below
 * zero that sales left at a wrong or missing cost.
 *
 * Today is 10 Dec 2026. Asha Stores (Maharashtra, 27) sells soap at ₹100
 * (18%, saved cost ₹40), rice at ₹80 a kg (5%, ₹60), fresh milk at ₹50
 * (exempt, ₹30), and steel bolts (18%) and cotton towels (5%) with no
 * saved cost. Every price includes tax; the bill rounds to the rupee.
 * Expected figures are worked out from the rules: each of CGST and SGST
 * is net × half the rate ÷ (100% + rate), half up.
 */

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-10 12:00', 'Asia/Kolkata'));

    $this->tenant = tenantWithRoles('Selling shop');
    $this->context = app(TenantContext::class);
    $this->owner = User::factory()->withTwoFactor()->create();
    $this->accountant = User::factory()->create();
    $this->bills = 0;

    $set = $this->context->run($this->tenant, function (): array {
        giveRole($this->owner, 'admin', owner: true);
        $companies = app(CompanyService::class);
        $company = $companies->create($this->owner, ['name' => 'Asha Stores', 'gstin' => spoGstin('27AAACA1234A1Z'), 'state_code' => '27']);
        $branch = $companies->createBranch($this->owner, $company, 'Pune', 'PUN');
        giveRole($this->accountant, 'accountant', $company);

        return [
            'company' => $company,
            'branch' => $branch,
            'counter' => app(CounterService::class)->create($this->owner, $branch, 'Counter 1', 'C1'),
            'soap' => spoItem($this->owner, 'Neem soap', 'pcs', 'gst_18', 10_000, 4_000),
            'rice' => spoItem($this->owner, 'Basmati rice', 'kg', 'gst_5', 8_000, 6_000),
            'milk' => spoItem($this->owner, 'Fresh milk', 'pcs', 'exempt', 5_000, 3_000),
            'bolt' => spoItem($this->owner, 'Steel bolt', 'pcs', 'gst_18', 15_000, null),
            'towel' => spoItem($this->owner, 'Cotton towel', 'pcs', 'gst_5', 12_000, null),
        ];
    });

    foreach ($set as $key => $value) {
        $this->{$key} = $value;
    }
});

const SALE_POSTING_HSN_CODES = ['3401'];

afterEach(function () {
    // The HSN library is a platform table only the owner role writes: a code
    // one test commits is removed once the test's own transaction is gone
    // (as InvoiceBuilderTest).
    $runtime = DB::connection();

    while ($runtime->transactionLevel() > 0) {
        $runtime->rollBack();
    }

    DB::connection(HsnImport::CONNECTION)->table('hsn_codes')->whereIn('code', SALE_POSTING_HSN_CODES)->delete();
});

function spoGstin(string $first14): string
{
    return $first14.Gstin::checkCharacter($first14);
}

function spoItem(User $admin, string $name, string $unit, string $rate, int $sale, ?int $cost): Item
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

function spoVariant(Item $item): string
{
    return ItemVariant::query()->where('item_id', $item->id)->where('is_default', true)->sole()->id;
}

function spoCustomer(User $owner, string $name, ?string $gstin = null, ?int $creditLimit = null): Party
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
 * Builds, saves and posts a bill in one transaction, as the web counter
 * will: by the owner, or by $device. Paid in cash unless $payments says
 * otherwise (given the bill's total).
 *
 * @param  list<array{0: Item, 1: string}>  $lines  item and quantity
 * @param  (Closure(int): list<Payment>)|null  $payments
 * @return array{0: SalesInvoice, 1: Voucher}
 */
function spoSell(object $test, array $lines, ?Closure $payments = null, ?Party $party = null, string $date = '2026-12-10', ?Device $device = null): array
{
    $number = sprintf('C1/26-27/%05d', ++$test->bills);

    return DB::transaction(function () use ($test, $lines, $payments, $party, $date, $device, $number): array {
        $invoice = spoSave($test, $lines, $payments, $party, $date, $device, $number);

        return [$invoice, app(PostingService::class)->postSale($invoice, $device === null ? $test->owner : null, $device)];
    });
}

/**
 * Builds and saves a bill without posting it.
 *
 * @param  list<array{0: Item, 1: string}>  $lines
 * @param  (Closure(int): list<Payment>)|null  $payments
 */
function spoSave(object $test, array $lines, ?Closure $payments = null, ?Party $party = null, string $date = '2026-12-10', ?Device $device = null, ?string $number = null): SalesInvoice
{
    $number ??= sprintf('C1/26-27/%05d', ++$test->bills);
    $draft = app(InvoiceBuilder::class)->build(new InvoiceRequest(
        (string) Str::uuid7(),
        $test->counter,
        $date,
        array_map(fn (array $line): InvoiceRequestLine => new InvoiceRequestLine(spoVariant($line[0]), $line[1]), $lines),
        10_000,
        $party?->id,
    ));
    $paid = ($payments ?? fn (int $total): array => [new Payment('cash', $total)])($draft->tax->totalPaise);

    return app(InvoiceStore::class)->insert($draft, $number, $device === null ? $test->owner : null, $device, CarbonImmutable::now(), $paid);
}

/**
 * A voucher's lines as [account key, debit, credit, party, rate, supply
 * type, supply to, place of supply].
 *
 * @return list<list<int|string|null>>
 */
function spoLines(Voucher $voucher): array
{
    $keys = Account::query()->where('company_id', $voucher->company_id)->pluck('system_key', 'id');

    return $voucher->lines()->get()->map(fn (VoucherLine $line): array => [
        $keys[$line->account_id], $line->debit_paise, $line->credit_paise, $line->party_id,
        $line->tax_rate, $line->supply_type, $line->supply_to, $line->place_of_supply,
    ])->all();
}

/** @return list<array{0: string, 1: string, 2: int}> a voucher's moves: variant, quantity, value */
function spoMoves(Voucher $voucher): array
{
    return $voucher->stockMoves()->get()->map(fn (StockMove $move): array => [$move->variant_id, $move->quantity, $move->value_paise])->all();
}

function spoBalance(object $test, string $key): int
{
    return PostingService::balanceOf(Account::query()->where('company_id', $test->company->id)->where('system_key', $key)->sole());
}

/** @return array{quantity: int, value_paise: int} what the branch has of the item, as on $date */
function spoOnHand(object $test, Item $item, string $date = '2026-12-31'): array
{
    $row = app(StockLedger::class)->onHandAt([spoVariant($item)], [$test->branch], $date)[0] ?? ['quantity' => 0, 'value_paise' => 0];

    return ['quantity' => $row['quantity'], 'value_paise' => $row['value_paise']];
}

/** @param list<array{0: Item, 1: string, 2: string}> $rows item, quantity, rate */
function spoOpening(object $test, array $rows): Voucher
{
    return app(OpeningStock::class)->post($test->owner, $test->branch, (string) Str::uuid7(),
        array_map(fn (array $row): array => ['variant_id' => spoVariant($row[0]), 'quantity' => $row[1], 'pack_id' => null, 'rate' => $row[2]], $rows));
}

/** @param list<array{0: Item, 1: string, 2: string}> $rows item, quantity, rate */
function spoFound(object $test, array $rows, string $date): Voucher
{
    return app(StockAdjustments::class)->post($test->owner, $test->branch, (string) Str::uuid7(), 'found', null, $date, false,
        array_map(fn (array $row): array => ['variant_id' => spoVariant($row[0]), 'quantity' => $row[1], 'pack_id' => null, 'rate' => $row[2]], $rows));
}

it('posts a cash sale: payments by mode, sales by kind and rate, output tax by rate, round-off, and its cost from Stock', function () {
    $this->context->run($this->tenant, function () {
        // Soap: 2 × ₹100 = ₹200 at 18%: 20000 × 9% ÷ 118% = 1525.42 → 1525 each; ₹169.50 taxable.
        // Rice: 1.333 kg × ₹80 = ₹106.64 at 5%: 10664 × 2.5% ÷ 105% = 253.90 → 254 each; ₹101.56 taxable.
        // Milk: ₹50, exempt. ₹356.64 in all, rounded up to ₹357: 36 paise to Round-off.
        // Paid ₹200 in cash (₹500 handed over, ₹300 change) and ₹157 by UPI.
        [$invoice, $voucher] = spoSell($this, [[$this->soap, '2'], [$this->rice, '1.333'], [$this->milk, '1']],
            fn (int $total): array => [new Payment('cash', 20_000, 50_000), new Payment('upi', $total - 20_000)]);

        // The cost at the saved costs, with nothing on hand: 2 × ₹40 + 1.333 × ₹60 + ₹30 = ₹189.98.
        expect($invoice->total_paise)->toBe(35_700)
            ->and($invoice->round_off_paise)->toBe(36)
            ->and($voucher->kind)->toBe('sale')
            ->and($voucher->number)->toBe('C1/26-27/00001')
            ->and($voucher->source_type)->toBe('sales_invoice')
            ->and($voucher->source_id)->toBe($invoice->id)
            ->and($voucher->posted_by)->toBe($this->owner->id)
            ->and($voucher->document_date->toDateString())->toBe('2026-12-10')
            ->and($voucher->posting_date->toDateString())->toBe('2026-12-10')
            ->and($voucher->reported_late)->toBeFalse()
            ->and($voucher->stock_move_count)->toBe(3)
            ->and(spoLines($voucher))->toBe([
                ['cash', 20_000, 0, null, null, null, null, null],
                ['upi_clearing', 15_700, 0, null, null, null, null, null],
                ['cost_of_goods_sold', 18_998, 0, null, null, null, null, null],
                ['sales', 0, 5_000, null, null, 'exempt', 'b2c', '27'],
                ['sales', 0, 16_950, null, '18.00', 'taxable', 'b2c', '27'],
                ['sales', 0, 10_156, null, '5.00', 'taxable', 'b2c', '27'],
                ['output_cgst', 0, 1_525, null, '18.00', 'taxable', 'b2c', '27'],
                ['output_sgst', 0, 1_525, null, '18.00', 'taxable', 'b2c', '27'],
                ['output_cgst', 0, 254, null, '5.00', 'taxable', 'b2c', '27'],
                ['output_sgst', 0, 254, null, '5.00', 'taxable', 'b2c', '27'],
                ['round_off', 0, 36, null, null, null, null, null],
                ['stock', 0, 18_998, null, null, null, null, null],
            ])
            ->and(spoMoves($voucher))->toBe([
                [spoVariant($this->soap), '-2.000', -8_000],
                [spoVariant($this->rice), '-1.333', -7_998],
                [spoVariant($this->milk), '-1.000', -3_000],
            ])
            ->and(spoOnHand($this, $this->soap))->toBe(['quantity' => -2_000, 'value_paise' => -8_000]);

        // The payments are kept with the bill; the change is never posted.
        expect($invoice->payments->map(fn (SalesInvoicePayment $payment): array => [$payment->line_no, $payment->mode, $payment->amount_paise, $payment->tendered_paise, $payment->party_id])->all())
            ->toBe([[1, 'cash', 20_000, 50_000, null], [2, 'upi', 15_700, null, null]])
            ->and(spoBalance($this, 'cash'))->toBe(20_000)
            ->and(VoucherFlag::query()->count())->toBe(0);

        $audit = DB::table('audit_log')->where('action', 'voucher.posted')->where('subject_id', $voucher->id)->sole();
        expect($audit->actor_type)->toBe('user')
            ->and($audit->actor_id)->toBe($this->owner->id);
    });
});

it('balances every sale, whatever its lines, quantities and payments', function () {
    $this->context->run($this->tenant, function () {
        mt_srand(40);
        $items = [$this->soap, $this->rice, $this->milk, $this->bolt, $this->towel];

        for ($i = 0; $i < 25; $i++) {
            $lines = [];

            foreach ((array) array_rand($items, mt_rand(1, 5)) as $index) {
                $grams = mt_rand(100, 4_000);
                $lines[] = [$items[(int) $index], $items[(int) $index]->is($this->rice)
                    ? intdiv($grams, 1000).'.'.str_pad((string) ($grams % 1000), 3, '0', STR_PAD_LEFT)
                    : (string) mt_rand(1, 6)];
            }

            [, $voucher] = spoSell($this, $lines, function (int $total): array {
                $cash = mt_rand(0, $total);
                $card = mt_rand(0, $total - $cash);

                return array_values(array_filter([
                    new Payment('cash', $cash),
                    new Payment('card', $card),
                    new Payment('upi', $total - $cash - $card),
                ], fn (Payment $payment): bool => $payment->amountPaise > 0));
            });

            $lines = $voucher->lines()->get();
            $stock = Account::query()->where('company_id', $this->company->id)->where('system_key', 'stock')->sole()->id;
            $moves = $voucher->stockMoves()->get();

            expect($lines->sum('debit_paise'))->toBe($lines->sum('credit_paise'))
                ->and($lines->sum('debit_paise'))->toBe($voucher->total_paise)
                ->and((int) $moves->sum('value_paise'))->toBe((int) $lines->where('account_id', $stock)->sum(fn (VoucherLine $line): int => $line->debit_paise - $line->credit_paise))
                ->and($moves->count())->toBe($voucher->stock_move_count);
        }

        expect(Voucher::query()->where('kind', 'sale')->count())->toBe(25);
    });
});

it('posts a credit sale to its customer, and flags one that takes them over their limit instead of refusing it', function () {
    $manager = User::factory()->create();
    $elsewhere = User::factory()->create();

    $meena = $this->context->run($this->tenant, function () use ($manager, $elsewhere) {
        // Those who approve sales at the bill's branch hear of it: the Admin
        // and this branch's Manager, not another branch's nor the Accountant.
        giveRole($manager, 'manager', $this->branch);
        giveRole($elsewhere, 'manager', app(CompanyService::class)->createBranch($this->owner, $this->company, 'Nashik', 'NSK'));
        $meena = spoCustomer($this->owner, 'Meena Joshi', creditLimit: 15_000);

        // ₹100 on credit: within the ₹150 limit.
        [, $first] = spoSell($this, [[$this->soap, '1']], fn (int $total): array => [new Payment('credit', $total)], $meena);
        // ₹200, half in cash: ₹100 more on credit takes Meena ₹50 over.
        [$invoice, $second] = spoSell($this, [[$this->soap, '2']], fn (int $total): array => [new Payment('cash', 10_000), new Payment('credit', $total - 10_000)], $meena);

        expect(spoLines($first)[0])->toBe(['customers', 10_000, 0, $meena->id, null, null, null, null])
            ->and(VoucherFlag::query()->where('voucher_id', $first->id)->count())->toBe(0)
            ->and(array_slice(spoLines($second), 0, 2))->toBe([
                ['cash', 10_000, 0, null, null, null, null, null],
                ['customers', 10_000, 0, $meena->id, null, null, null, null],
            ])
            ->and($invoice->payments->pluck('party_id')->all())->toBe([null, $meena->id])
            ->and(VoucherFlag::query()->where('voucher_id', $second->id)->get(['flag', 'amount_paise', 'variant_id'])->toArray())
            ->toBe([['flag' => 'over_credit_limit', 'amount_paise' => 5_000, 'variant_id' => null]])
            ->and(app(VoucherFlags::class)->forVouchers([$second->id])[$second->id][0]['flag'])->toBe('over_credit_limit');

        // The notice names the bill, and the customer by ID only.
        $notices = Notice::query()->where('kind', Notices::SALES_OVER_CREDIT_LIMIT)->get();
        $told = Membership::query()->whereIn('user_id', [$this->owner->id, $manager->id])->pluck('id')->sort()->values()->all();
        expect($notices->pluck('membership_id')->sort()->values()->all())->toBe($told)
            ->and($notices->first()?->data)->toBe([
                'number' => $invoice->number,
                'company' => 'Asha Stores',
                'party_id' => $meena->id,
                'invoice_id' => $invoice->id,
                'over_paise' => 5_000,
            ]);

        return $meena;
    });

    // The Notices page names the customer as they are now.
    $this->actingAs($manager)->get(route('notices.index'))->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('notices.0.kind', 'sales.over_credit_limit')
            ->where('notices.0.data.party', 'Meena Joshi')
            ->where('notices.0.data.party_id', $meena->id)
            ->where('notices.0.data.over_paise', 5_000));
});

it('marks a registered buyer’s sale B2B with its place of supply, and taxes it IGST between states', function () {
    $this->context->run($this->tenant, function () {
        $buyer = spoCustomer($this->owner, 'Bengaluru Traders', spoGstin('29AABCB1234L1Z'));
        // A registered buyer's bill needs each line's HSN code (W2a-2).
        DB::connection(HsnImport::CONNECTION)->table('hsn_codes')->insertOrIgnore(
            ['code' => '3401', 'kind' => 'hsn', 'description' => 'SOAP', 'chapter' => '34', 'heading' => '3401', 'subheading' => null],
        );
        DB::table('items')->where('id', $this->soap->id)->update(['hsn_code' => '3401']);

        // ₹100 at 18% to Karnataka: 10000 × 18% ÷ 118% = 1525.42 → 1525 IGST.
        [$invoice, $voucher] = spoSell($this, [[$this->soap, '1']], fn (int $total): array => [new Payment('credit', $total)], $buyer);

        expect($invoice->place_of_supply)->toBe('29')
            ->and(spoLines($voucher))->toBe([
                ['customers', 10_000, 0, $buyer->id, null, null, null, null],
                ['cost_of_goods_sold', 4_000, 0, null, null, null, null, null],
                ['sales', 0, 8_475, null, '18.00', 'taxable', 'b2b', '29'],
                ['output_igst', 0, 1_525, null, '18.00', 'taxable', 'b2b', '29'],
                ['stock', 0, 4_000, null, null, null, null, null],
            ]);
    });
});

it('refuses payments that don’t come to the bill exactly, in the store and in the database', function () {
    $this->context->run($this->tenant, function () {
        $refusals = function (Closure $payments, ?Party $party = null): array {
            try {
                DB::transaction(fn () => spoSave($this, [[$this->soap, '2']], $payments, $party));
            } catch (FieldErrors $e) {
                return array_map(fn (array|string $messages): string => is_array($messages) ? (string) $messages[0] : $messages, $e->errors);
            }

            return [];
        };

        expect($refusals(fn (): array => [new Payment('cash', 10_000)])['payments'] ?? '')->toContain('They must match exactly')
            ->and($refusals(fn (int $total): array => [new Payment('credit', $total)]))->toBe(['payments' => 'Choose the customer to sell on credit.'])
            ->and($refusals(fn (int $total): array => [new Payment('upi', $total, $total)]))->toHaveKey('payments')
            ->and($refusals(fn (int $total): array => [new Payment('cash', $total, $total - 1)]))->toBe(['payments' => 'Cash handed over can’t be less than the amount it pays.'])
            ->and(SalesInvoice::query()->count())->toBe(0);

        $meena = spoCustomer($this->owner, 'Meena Joshi');
        $ravi = spoCustomer($this->owner, 'Ravi Kumar');
        $invoice = DB::transaction(fn () => spoSave($this, [[$this->soap, '2']], fn (int $total): array => [new Payment('credit', $total)], $meena));
        $checkNow = 'SET CONSTRAINTS public.sales_invoices_paid, public.sales_invoice_payments_paid';
        $payment = fn (string $invoiceId, string $mode, int $amount, ?string $partyId, int $lineNo = 1): array => [
            'id' => (string) Str::uuid7(), 'tenant_id' => $this->tenant->id, 'invoice_id' => $invoiceId, 'line_no' => $lineNo,
            'mode' => $mode, 'amount_paise' => $amount, 'tendered_paise' => null, 'party_id' => $partyId,
            'created_at' => now(), 'updated_at' => now(),
        ];
        // The same bill again, as another number, to pay it some other way.
        $copy = function (string $number) use ($invoice): string {
            $row = (array) DB::table('sales_invoices')->where('id', $invoice->id)->first();
            $row['id'] = (string) Str::uuid7();
            $row['number'] = $number;
            DB::table('sales_invoices')->insert($row);

            return $row['id'];
        };

        // One more rupee on a paid bill.
        expectSqlState('23514', function () use ($invoice, $payment, $checkNow) {
            DB::table('sales_invoice_payments')->insert($payment($invoice->id, 'cash', 100, null, 2));
            DB::statement("{$checkNow} IMMEDIATE");
        });
        // A bill paid a rupee short.
        expectSqlState('23514', function () use ($copy, $payment, $checkNow) {
            DB::table('sales_invoice_payments')->insert($payment($copy('C1/26-27/00098'), 'cash', 19_900, null));
            DB::statement("{$checkNow} IMMEDIATE");
        });
        // Paid in full, but on someone else's credit.
        expectSqlState('23514', function () use ($copy, $payment, $checkNow, $ravi) {
            DB::table('sales_invoice_payments')->insert($payment($copy('C1/26-27/00099'), 'credit', 20_000, $ravi->id));
            DB::statement("{$checkNow} IMMEDIATE");
        });
        // Credit without a customer, change on a UPI payment, nothing paid, and any change.
        expectSqlState('23514', fn () => DB::table('sales_invoice_payments')->insert($payment($invoice->id, 'credit', 100, null, 3)));
        expectSqlState('23514', fn () => DB::table('sales_invoice_payments')->insert([...$payment($invoice->id, 'upi', 100, null, 3), 'tendered_paise' => 200]));
        expectSqlState('23514', fn () => DB::table('sales_invoice_payments')->insert($payment($invoice->id, 'cash', 0, null, 3)));
        expectSqlState('42501', fn () => DB::table('sales_invoice_payments')->where('invoice_id', $invoice->id)->update(['amount_paise' => 1]));
        expectSqlState('42501', fn () => DB::table('sales_invoice_payments')->where('invoice_id', $invoice->id)->delete());
        DB::statement("{$checkNow} DEFERRED");
    });
});

it('posts the same invoice once, only for whoever issued it, never for support access, and never reverses a sale', function () {
    $this->context->run($this->tenant, function () {
        [$invoice, $voucher] = spoSell($this, [[$this->bolt, '1']]);
        $posting = app(PostingService::class);

        $again = DB::transaction(fn () => $posting->postSale($invoice, $this->owner, null));
        expect($again->id)->toBe($voucher->id)
            ->and(Voucher::query()->count())->toBe(1)
            ->and(VoucherFlag::query()->where('flag', 'sold_without_cost')->count())->toBe(1)
            ->and(fn () => DB::transaction(fn () => $posting->postSale($invoice, $this->accountant, null)))
            ->toThrow(LogicException::class, 'A sale is posted by the user or the device that issued its invoice.')
            ->and(fn () => $posting->reverse($this->owner, $voucher, '2026-12-10', 'Wrong bill'))
            ->toThrow(InvalidArgumentException::class, 'A sale isn’t reversed: issue a credit note against its bill instead.');

        $superAdmin = User::factory()->superAdmin()->create();
        $session = (new SupportSession)->forceFill(['id' => (string) Str::uuid7(), 'requested_by' => $superAdmin->id]);
        $elevation = (new SupportElevation)->forceFill(['id' => (string) Str::uuid7(), 'permissions' => ['sales.bill']]);
        $other = DB::transaction(fn () => spoSave($this, [[$this->soap, '1']]));
        app(SupportContext::class)->start($session, [$elevation]);

        try {
            expect(fn () => DB::transaction(fn () => $posting->postSale($other, $this->owner, null)))
                ->toThrow(AuthorizationException::class, 'Support access never posts to the books');
        } finally {
            app(SupportContext::class)->clear();
        }

        expect(Voucher::query()->count())->toBe(1);
    });
});

it('posts a counter’s bill with the device as the actor, and nobody as the poster', function () {
    [$device] = approvedCounterDevice($this->tenant, $this->counter);

    $this->context->run($this->tenant, function () use ($device) {
        [$invoice, $voucher] = spoSell($this, [[$this->soap, '1']], device: $device);

        expect($invoice->device_id)->toBe($device->id)
            ->and($invoice->created_by)->toBeNull()
            ->and($voucher->posted_by)->toBeNull();

        $audit = DB::table('audit_log')->where('action', 'voucher.posted')->where('subject_id', $voucher->id)->sole();
        expect($audit->actor_type)->toBe('device')
            ->and($audit->actor_id)->toBeNull()
            ->and($audit->device_id)->toBe($device->id)
            ->and(fn () => DB::transaction(fn () => app(PostingService::class)->postSale(DB::transaction(fn () => spoSave($this, [[$this->soap, '1']], device: $device)), $this->owner, null)))
            ->toThrow(LogicException::class, 'A sale is posted by the user or the device that issued its invoice.');
    });
});

it('posts a bill dated in a locked period on the first open day, reported late, and tells the owner and Accountants its number and period', function () {
    $this->context->run($this->tenant, function () {
        spoSell($this, [[$this->soap, '1']], date: '2026-12-01');
        app(FinancialYears::class)->lock($this->owner, $this->company->fresh(), '2026-12-05');

        [$invoice, $voucher] = spoSell($this, [[$this->soap, '1']], date: '2026-12-03');

        expect($voucher->document_date->toDateString())->toBe('2026-12-03')
            ->and($voucher->posting_date->toDateString())->toBe('2026-12-06')
            ->and($voucher->reported_late)->toBeTrue()
            ->and($voucher->number)->toBe($invoice->number);

        $notices = Notice::query()->where('kind', Notices::SALES_REPORTED_LATE)->get();
        expect($notices)->toHaveCount(2)
            ->and($notices[0]->data)->toEqual([
                'invoice_id' => $invoice->id,
                'number' => 'C1/26-27/00002',
                'company' => 'Asha Stores',
                'document_date' => '2026-12-03',
                'period' => '2026-12',
                'posting_date' => '2026-12-06',
            ]);
    });
});

it('sells without a cost at nil, flags it, and corrects Cost of goods sold when stock coming in fills the hole', function (string $coming) {
    $sale = $this->context->run($this->tenant, function () use ($coming): Voucher {
        // Two bolts sold with no cost known: nothing to move from Stock.
        [, $sale] = spoSell($this, [[$this->bolt, '2']]);

        expect(spoLines($sale))->toBe([
            ['cash', 30_000, 0, null, null, null, null, null],
            ['sales', 0, 25_424, null, '18.00', 'taxable', 'b2c', '27'],
            ['output_cgst', 0, 2_288, null, '18.00', 'taxable', 'b2c', '27'],
            ['output_sgst', 0, 2_288, null, '18.00', 'taxable', 'b2c', '27'],
        ])
            ->and(spoMoves($sale))->toBe([[spoVariant($this->bolt), '-2.000', 0]])
            ->and(app(VoucherFlags::class)->forVouchers([$sale->id])[$sale->id])->toBe([[
                'flag' => 'sold_without_cost', 'variant_id' => spoVariant($this->bolt), 'branch_id' => $this->branch->id, 'amount_paise' => null, 'corrected_on' => null,
            ]]);

        // Two days later, five come in at ₹100: the two sold cost ₹200.
        $this->travelTo(CarbonImmutable::parse('2026-12-12 10:00', 'Asia/Kolkata'));
        $in = $coming === 'opening stock' ? spoOpening($this, [[$this->bolt, '5', '100']]) : spoFound($this, [[$this->bolt, '5', '100']], '2026-12-12');

        expect(spoLines($in))->toBe([
            ['stock', 30_000, 0, null, null, null, null, null],
            ['cost_of_goods_sold', 20_000, 0, null, null, null, null, null],
            [$coming === 'opening stock' ? 'opening_difference' : 'stock_found', 0, 50_000, null, null, null, null, null],
        ])
            ->and(spoMoves($in))->toBe([[spoVariant($this->bolt), '5.000', 30_000]])
            ->and(spoOnHand($this, $this->bolt))->toBe(['quantity' => 3_000, 'value_paise' => 30_000])
            ->and(spoBalance($this, 'cost_of_goods_sold'))->toBe(20_000)
            ->and(VoucherFlag::query()->where('voucher_id', $in->id)->get(['flag', 'variant_id', 'branch_id', 'amount_paise'])->toArray())
            ->toBe([['flag' => 'cost_corrected', 'variant_id' => spoVariant($this->bolt), 'branch_id' => $this->branch->id, 'amount_paise' => 20_000]])
            ->and(app(VoucherFlags::class)->forVouchers([$sale->id])[$sale->id][0]['corrected_on'])->toBe('2026-12-12')
            ->and(app(StockLedger::class)->leftovers('2026-12-31'))->toBe([]);

        return $sale;
    });

    expect($sale->id)->not->toBeEmpty();
    $this->artisan('books:check')
        ->expectsOutputToContain('Checked 1 company trial balance(s) in 1 business(es); 0 problem(s).')
        ->assertSuccessful();
})->with(['opening stock', 'stock found']);

it('corrects a stale average when stock coming in fills the hole', function (string $coming) {
    $this->context->run($this->tenant, function () use ($coming) {
        // One towel at ₹50, then four sold at that average: ₹200, leaving −3 worth −₹150.
        spoOpening($this, [[$this->towel, '1', '50']]);
        [, $sale] = spoSell($this, [[$this->towel, '4']]);

        expect(spoMoves($sale))->toBe([[spoVariant($this->towel), '-4.000', -20_000]])
            ->and(spoOnHand($this, $this->towel))->toBe(['quantity' => -3_000, 'value_paise' => -15_000])
            ->and(VoucherFlag::query()->where('voucher_id', $sale->id)->count())->toBe(0);

        // Five come in at ₹80: the three in the hole cost ₹240, not ₹150, so ₹90 more.
        $in = $coming === 'opening stock' ? spoOpening($this, [[$this->towel, '5', '80']]) : spoFound($this, [[$this->towel, '5', '80']], '2026-12-10');

        expect(spoLines($in))->toBe([
            ['stock', 31_000, 0, null, null, null, null, null],
            ['cost_of_goods_sold', 9_000, 0, null, null, null, null, null],
            [$coming === 'opening stock' ? 'opening_difference' : 'stock_found', 0, 40_000, null, null, null, null, null],
        ])
            ->and(spoOnHand($this, $this->towel))->toBe(['quantity' => 2_000, 'value_paise' => 16_000])
            ->and(spoBalance($this, 'cost_of_goods_sold'))->toBe(29_000)
            ->and(VoucherFlag::query()->where('voucher_id', $in->id)->value('amount_paise'))->toBe(9_000)
            ->and(app(StockLedger::class)->leftovers('2026-12-31'))->toBe([]);
    });

    $this->artisan('books:check')
        ->expectsOutputToContain('0 problem(s).')
        ->assertSuccessful();
})->with(['opening stock', 'stock found']);

it('posts a sale in the same number of queries however many lines it has', function () {
    $this->context->run($this->tenant, function () {
        $posting = app(PostingService::class);
        // The first posting fixes the day the books begin.
        spoSell($this, [[$this->soap, '1']]);

        $count = function (array $lines) use ($posting): int {
            $invoice = spoSave($this, $lines);
            app(Settings::class)->forget();
            DB::flushQueryLog();
            DB::enableQueryLog();
            $posting->postSale($invoice, $this->owner, null);
            DB::disableQueryLog();

            return count(DB::getQueryLog());
        };

        $few = $count([[$this->soap, '1']]);
        $many = $count([[$this->soap, '2'], [$this->rice, '1.5'], [$this->milk, '3']]);

        expect($many)->toBe($few)
            ->and($few)->toBeLessThanOrEqual(40);
    });
});
