<?php

declare(strict_types=1);

use App\Accounting\PostingService;
use App\Authorization\RoleService;
use App\Authorization\TenantAccess;
use App\Business\CompanyService;
use App\Counter\WebCounterReturns;
use App\Counter\WebCounterSales;
use App\Devices\CounterService;
use App\Items\ItemService;
use App\Models\Account;
use App\Models\Counter;
use App\Models\Item;
use App\Models\ItemVariant;
use App\Models\Membership;
use App\Models\MembershipRole;
use App\Models\Party;
use App\Models\Role;
use App\Models\SalesCreditNote;
use App\Models\SalesInvoice;
use App\Models\TaxRate;
use App\Models\Unit;
use App\Models\User;
use App\Models\Voucher;
use App\Parties\PartyService;
use App\Sales\Discount;
use App\Sales\InvoiceRequest;
use App\Sales\InvoiceRequestLine;
use App\Sales\Payment;
use App\Sales\ReturnRequest;
use App\Sales\ReturnRequestLine;
use App\Settings\Gstin;
use App\Settings\SettingsService;
use App\Stock\OpeningStock;
use App\Support\FieldErrors;
use App\Tax\HsnImport;
use App\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/*
 * An exchange at the web counter (W2b-2, ADR 0041): the return and the new
 * bill are saved in one transaction, keyed by the note's UUID; the note's
 * whole value is set against the new bill through Exchange adjustments,
 * which nets to nil; the balance is refunded or paid once, or neither when
 * they are even. The new bill's customer is the returned bill's, and it
 * follows every rule of a sale.
 *
 * Gwalior Stores (Madhya Pradesh, 23) sells shirt L at ₹799 (5%, HSN 6109,
 * cost ₹380), toor dal at ₹140 a kg (exempt, HSN 0713) and a cap at ₹199
 * (5%, no HSN) at WEB1. The Cashier there may bill and return up to ₹2,000.
 */

const WEB_EXCHANGE_HSN_CODES = ['6109', '0713'];

beforeEach(function () {
    DB::connection(HsnImport::CONNECTION)->table('hsn_codes')->insertOrIgnore([
        ['code' => '6109', 'kind' => 'hsn', 'description' => 'T-SHIRTS, SINGLETS AND OTHER VESTS, KNITTED OR CROCHETED', 'chapter' => '61', 'heading' => '6109', 'subheading' => null],
        ['code' => '0713', 'kind' => 'hsn', 'description' => 'DRIED LEGUMINOUS VEGETABLES, SHELLED', 'chapter' => '07', 'heading' => '0713', 'subheading' => null],
    ]);

    $this->travelTo(CarbonImmutable::parse('2026-12-10 12:00', 'Asia/Kolkata'));

    $this->tenant = tenantWithRoles('Counter exchange shop');
    $this->context = app(TenantContext::class);
    $this->owner = User::factory()->withTwoFactor()->create();
    $this->cashier = User::factory()->create(['name' => 'Ravi Cashier']);

    $set = $this->context->run($this->tenant, function (): array {
        giveRole($this->owner, 'admin', owner: true);
        // Shifts (ADR 0042) have their own tests: here documents are saved outside them.
        app(SettingsService::class)->set($this->owner, 'shifts.required', null, false);
        $companies = app(CompanyService::class);
        $company = $companies->create($this->owner, ['name' => 'Gwalior Stores', 'gstin' => wxGstin('23AAACG1234A1Z'), 'state_code' => '23']);
        $branch = $companies->createBranch($this->owner, $company, 'Lashkar', 'LSK');
        $web = app(CounterService::class)->create($this->owner, $branch, 'Web counter 1', 'WEB1', Counter::KIND_WEB);
        $shirt = wxItem($this->owner, 'Shirt L', 'pcs', 'gst_5', 79_900, 38_000, '6109');
        $dal = wxItem($this->owner, 'Toor dal', 'kg', 'exempt', 14_000, 11_000, '0713');
        $cap = wxItem($this->owner, 'Cap', 'pcs', 'gst_5', 19_900, 9_000, null);
        wxRoleAt($this->cashier, Role::query()->where('system_key', 'cashier')->sole(), $web);
        app(OpeningStock::class)->post($this->owner, $branch, (string) Str::uuid7(), [
            ['variant_id' => wxVariant($shirt), 'quantity' => '10', 'pack_id' => null, 'rate' => '380'],
            ['variant_id' => wxVariant($dal), 'quantity' => '20', 'pack_id' => null, 'rate' => '110'],
        ]);
        $traders = app(PartyService::class)->create($this->owner, [
            'name' => 'QA Traders',
            'is_customer' => true,
            'is_supplier' => false,
            'registration_type' => 'regular',
            'gstin' => wxGstin('23AAAPQ1234C1Z'),
            'phone' => '98123 45621',
            'credit_limit_paise' => 1_000_000,
        ]);

        return compact('company', 'branch', 'web', 'shirt', 'dal', 'cap', 'traders');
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

    DB::connection(HsnImport::CONNECTION)->table('hsn_codes')->whereIn('code', WEB_EXCHANGE_HSN_CODES)->delete();
});

function wxGstin(string $first14): string
{
    return $first14.Gstin::checkCharacter($first14);
}

function wxItem(User $admin, string $name, string $unit, string $rate, int $sale, int $cost, ?string $hsn): Item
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

function wxVariant(Item $item): string
{
    return ItemVariant::query()->where('item_id', $item->id)->where('is_default', true)->sole()->id;
}

/** A role at one counter only, as an Admin would give it. */
function wxRoleAt(User $user, Role $role, Counter $counter): void
{
    $membership = Membership::query()->firstOrCreate(['user_id' => $user->id]);
    MembershipRole::query()->create([
        'membership_id' => $membership->id,
        'role_id' => $role->id,
        'branch_id' => $counter->branch_id,
        'counter_id' => $counter->id,
    ]);
    app(TenantAccess::class)->forget();
}

/**
 * Bills at WEB1 as the owner, paid as given.
 *
 * @param  list<array{0: Item, 1: string}>  $lines
 * @param  list<Payment>  $payments
 */
function wxSell(object $test, array $lines, array $payments, ?Party $party = null, ?Discount $discount = null): SalesInvoice
{
    return $test->context->run($test->tenant, fn (): SalesInvoice => app(WebCounterSales::class)->save($test->owner, new InvoiceRequest(
        (string) Str::uuid7(),
        $test->web,
        CarbonImmutable::now('Asia/Kolkata')->toDateString(),
        array_map(fn (array $line): InvoiceRequestLine => new InvoiceRequestLine(wxVariant($line[0]), $line[1], null, $discount), $lines),
        10_000,
        $party?->id,
        null,
    ), $payments)->load('lines'));
}

/**
 * The screen's exchange: the bill's first line back, the new bill's lines,
 * and the balance refunded or paid.
 *
 * @param  list<array{0: Item, 1: string}>  $newLines
 * @param  list<array{mode: string, amount_paise: int}>  $refunds
 * @param  list<array{mode: string, amount_paise: int, tendered_paise: int|null}>  $payments
 * @return array<string, mixed>
 */
function wxBody(object $test, SalesInvoice $bill, array $newLines, array $refunds = [], array $payments = [], ?string $id = null): array
{
    // Variants are tenant rows: read under the business's context.
    $variants = $test->context->run($test->tenant, fn (): array => array_map(fn (array $line): string => wxVariant($line[0]), $newLines));

    return [
        'counter_id' => $test->web->id,
        'id' => $id ?? (string) Str::uuid7(),
        'bill_id' => (string) Str::uuid7(),
        'invoice_id' => $bill->id,
        'lines' => [['invoice_line_id' => $bill->lines->sortBy('line_no')->first()?->id, 'quantity' => '1']],
        'sale' => [
            'lines' => array_map(fn (array $line, string $variant): array => [
                'variant_id' => $variant,
                'quantity' => $line[1],
                'pack_id' => null,
                'discount_basis_points' => null,
                'discount_paise' => null,
            ], $newLines, $variants),
            'bill_discount_basis_points' => null,
            'bill_discount_paise' => null,
            'party_id' => null,
            'buyer' => null,
        ],
        'refunds' => $refunds,
        'payments' => $payments,
    ];
}

function wxBalance(object $test, string $key): int
{
    return $test->context->run($test->tenant, fn (): int => PostingService::balanceOf(
        Account::query()->where('company_id', $test->company->id)->where('system_key', $key)->sole(),
    ));
}

/** @return array{notes: int, invoices: int, vouchers: int} */
function wxCounts(object $test): array
{
    return $test->context->run($test->tenant, fn (): array => [
        'notes' => SalesCreditNote::query()->count(),
        'invoices' => SalesInvoice::query()->count(),
        'vouchers' => Voucher::query()->count(),
    ]);
}

it('saves the note and the new bill together, refunds the difference once, and a resend finds the same pair', function () {
    // Staging step 1: the shirt (₹799) for 2 kg of dal (₹280): we refund ₹519.
    $bill = wxSell($this, [[$this->shirt, '1']], [new Payment('cash', 79_900)]);
    $body = wxBody($this, $bill, [[$this->dal, '2']], refunds: [['mode' => 'cash', 'amount_paise' => 51_900]]);
    $before = wxCounts($this);
    $this->actingAs($this->cashier);

    $first = $this->postJson(route('counter.returns.exchange'), $body)
        ->assertOk()
        ->assertJsonPath('note.id', $body['id'])
        ->assertJsonPath('note.number', 'WEB1/R2627/0001')
        ->assertJsonPath('note.totals.total_paise', 79_900)
        ->assertJsonPath('note.refunds', [['mode' => 'exchange', 'amount_paise' => 28_000], ['mode' => 'cash', 'amount_paise' => 51_900]])
        ->assertJsonPath('note.exchanged_for', 'WEB1/B2627/0001')
        ->assertJsonPath('invoice.id', $body['bill_id'])
        ->assertJsonPath('invoice.number', 'WEB1/B2627/0001')
        ->assertJsonPath('invoice.bill.totals.total_paise', 28_000)
        ->assertJsonPath('invoice.payments', [['mode' => 'exchange', 'amount_paise' => 28_000, 'tendered_paise' => null, 'credit_note_number' => 'WEB1/R2627/0001']]);
    $again = $this->postJson(route('counter.returns.exchange'), $body)->assertOk();

    expect($again->json())->toBe($first->json())
        // One note, one bill and their two vouchers, once.
        ->and(wxCounts($this))->toBe(['notes' => $before['notes'] + 1, 'invoices' => $before['invoices'] + 1, 'vouchers' => $before['vouchers'] + 2])
        ->and(wxBalance($this, 'exchange_clearing'))->toBe(0)
        ->and(wxBalance($this, 'cash'))->toBe(79_900 - 51_900);
});

it('takes the payment once when the new bill is more, and leaves the original’s credit part owed', function () {
    // Staging step 2: QA Traders' shirt (paid Cash 598 + Credit 201) for two
    // shirts (₹1,598): the customer pays ₹799. The note's whole ₹799 is set
    // against the new bill, so the ₹201 owed on the original stays owed.
    $bill = wxSell($this, [[$this->shirt, '1']], [new Payment('cash', 59_800), new Payment('credit', 20_100)], $this->traders);
    $this->actingAs($this->cashier);

    $this->postJson(route('counter.returns.exchange'), wxBody($this, $bill, [[$this->shirt, '2']], payments: [['mode' => 'cash', 'amount_paise' => 79_900, 'tendered_paise' => null]]))
        ->assertOk()
        ->assertJsonPath('note.refunds', [['mode' => 'exchange', 'amount_paise' => 79_900]])
        ->assertJsonPath('invoice.bill.totals.total_paise', 159_800)
        ->assertJsonPath('invoice.bill.buyer.gstin', $this->traders->gstin)
        ->assertJsonPath('invoice.payments.0.mode', 'exchange')
        ->assertJsonPath('invoice.payments.0.amount_paise', 79_900)
        ->assertJsonPath('invoice.payments.1', ['mode' => 'cash', 'amount_paise' => 79_900, 'tendered_paise' => null, 'credit_note_number' => null]);

    expect(wxBalance($this, 'exchange_clearing'))->toBe(0)
        ->and(wxBalance($this, 'customers'))->toBe(20_100)
        ->and(wxBalance($this, 'cash'))->toBe(59_800 + 79_900);
});

it('saves an even exchange with nothing to pay or refund: only the exchange pair, netting to nil', function () {
    // A size swap: the shirt for the same shirt.
    $bill = wxSell($this, [[$this->shirt, '1']], [new Payment('cash', 79_900)]);
    $cash = wxBalance($this, 'cash');
    $this->actingAs($this->cashier);

    $this->postJson(route('counter.returns.exchange'), wxBody($this, $bill, [[$this->shirt, '1']]))
        ->assertOk()
        ->assertJsonPath('note.refunds', [['mode' => 'exchange', 'amount_paise' => 79_900]])
        ->assertJsonPath('invoice.payments', [['mode' => 'exchange', 'amount_paise' => 79_900, 'tendered_paise' => null, 'credit_note_number' => 'WEB1/R2627/0001']]);

    expect(wxBalance($this, 'exchange_clearing'))->toBe(0)
        ->and(wxBalance($this, 'cash'))->toBe($cash);
});

it('bills the returned bill’s customer whatever is sent, and the service refuses any other', function () {
    $walkIn = wxSell($this, [[$this->shirt, '1']], [new Payment('cash', 79_900)]);
    $body = wxBody($this, $walkIn, [[$this->shirt, '1']]);
    $body['sale']['party_id'] = $this->traders->id;

    $saved = $this->actingAs($this->cashier)->postJson(route('counter.returns.exchange'), $body)->assertOk();

    expect($saved->json('invoice.bill.buyer'))->toBeNull()
        ->and($this->context->run($this->tenant, fn (): ?string => SalesInvoice::query()->whereKey($body['bill_id'])->value('party_id')))->toBeNull();

    // The service's own guard, for any other caller.
    $other = wxSell($this, [[$this->shirt, '1']], [new Payment('cash', 79_900)]);
    $refused = $this->context->run($this->tenant, function () use ($other): array {
        try {
            app(WebCounterReturns::class)->exchange(
                $this->owner,
                new ReturnRequest((string) Str::uuid7(), $this->web, $other->id, CarbonImmutable::now('Asia/Kolkata')->toDateString(), [new ReturnRequestLine($other->lines->first()->id, '1')]),
                new InvoiceRequest((string) Str::uuid7(), $this->web, CarbonImmutable::now('Asia/Kolkata')->toDateString(), [new InvoiceRequestLine(wxVariant($this->shirt), '1', null, null)], 10_000, $this->traders->id, null),
                [],
                [],
            );
        } catch (FieldErrors $refusals) {
            return $refusals->errors;
        }

        return [];
    });

    expect($refused)->toBe(['party_id' => 'An exchange bills the customer of the bill returned. To bill anyone else, take a return, then a new sale.']);
});

it('holds the new bill to every rule of a sale: B2B HSN, the mixed bill and Rule 46(f)', function () {
    $traders = wxSell($this, [[$this->shirt, '1']], [new Payment('credit', 79_900)], $this->traders);
    $walkIn = wxSell($this, [[$this->shirt, '1']], [new Payment('cash', 79_900)]);
    $before = wxCounts($this);
    $this->actingAs($this->cashier);

    // To a registered buyer: no exempt dal beside the shirt.
    $this->postJson(route('counter.returns.exchange'), wxBody($this, $traders, [[$this->shirt, '1'], [$this->dal, '1']], payments: [['mode' => 'cash', 'amount_paise' => 14_000, 'tendered_paise' => null]]))
        ->assertStatus(422)
        ->assertJsonPath('errors.lines', 'For a GST-registered buyer, bill exempt items separately.');

    // To a registered buyer: every item with its HSN code.
    $noHsn = $this->postJson(route('counter.returns.exchange'), wxBody($this, $traders, [[$this->shirt, '1'], [$this->cap, '1']], payments: [['mode' => 'cash', 'amount_paise' => 19_900, 'tendered_paise' => null]]))
        ->assertStatus(422);

    expect($noHsn->json('errors'))->toBe(['lines.1.variant_id' => 'A bill to a GST-registered buyer needs each item’s HSN code, at least 4 digits. Set it on the item.']);

    // ₹50,337 to a walk-in: the buyer's details first.
    $big = $this->postJson(route('counter.returns.exchange'), wxBody($this, $walkIn, [[$this->shirt, '63']], payments: [['mode' => 'cash', 'amount_paise' => 63 * 79_900 - 79_900, 'tendered_paise' => null]]))
        ->assertStatus(422);
    $errors = (array) $big->json('errors');

    expect(array_keys($errors))->toContain('buyer.name', 'buyer.address', 'buyer.delivery_address')
        ->and($errors['buyer.name'] ?? null)->toBe('A bill of ₹50,000 or more needs the buyer’s name.');

    // Refused before anything was numbered or saved.
    expect(wxCounts($this))->toBe($before);
});

it('keys the return’s refusals under "return.", the new bill’s by its own', function () {
    $bill = wxSell($this, [[$this->shirt, '1']], [new Payment('cash', 79_900)]);
    $this->actingAs($this->cashier);

    $tooMany = wxBody($this, $bill, [[$this->shirt, '1']]);
    $tooMany['lines'][0]['quantity'] = '2';
    $refused = $this->postJson(route('counter.returns.exchange'), $tooMany)->assertStatus(422);

    expect(array_keys((array) $refused->json('errors')))->toBe(['return.lines.0.quantity']);

    $empty = wxBody($this, $bill, []);
    $empty['lines'] = [];
    $answer = $this->postJson(route('counter.returns.exchange'), $empty)->assertStatus(422);

    expect(array_keys((array) $answer->json('errors')))->toContain('return.lines', 'lines');
});

it('refuses the refund the balance doesn’t call for, and a payment when the return covers the bill', function () {
    $bill = wxSell($this, [[$this->shirt, '1']], [new Payment('cash', 79_900)]);
    $this->actingAs($this->cashier);

    $this->postJson(route('counter.returns.exchange'), wxBody($this, $bill, [[$this->dal, '2']], payments: [['mode' => 'cash', 'amount_paise' => 51_900, 'tendered_paise' => null]]))
        ->assertStatus(422)
        ->assertJsonPath('errors.payments', 'The return covers the new bill, so nothing is paid: refund the difference instead.');
});

it('needs sales.bill as well as sales.return at the counter, for the exchange and its customer', function () {
    $bill = wxSell($this, [[$this->shirt, '1']], [new Payment('cash', 79_900)], $this->traders);
    [$returnsOnly, $billsOnly] = $this->context->run($this->tenant, function (): array {
        $returner = User::factory()->create();
        $biller = User::factory()->create();
        $roles = app(RoleService::class);
        wxRoleAt($returner, $roles->create($this->owner, 'Returns desk', 4, Role::SCOPE_BRANCH, ['sales.return'], roleLimits(['max_return_paise' => 500_000])), $this->web);
        wxRoleAt($biller, $roles->create($this->owner, 'Biller', 4, Role::SCOPE_BRANCH, ['sales.bill'], roleLimits()), $this->web);

        return [$returner, $biller];
    });
    $customer = route('counter.returns.customer', ['counter' => $this->web->id, 'invoice' => $bill->id]);

    foreach ([$returnsOnly, $billsOnly] as $user) {
        $this->actingAs($user)->getJson($customer)->assertForbidden();
        $this->postJson(route('counter.returns.exchange'), wxBody($this, $bill, [[$this->shirt, '1']]))->assertForbidden();
    }

    expect(wxCounts($this)['notes'])->toBe(0);
});

it('gives the exchange the returned bill’s customer with GSTIN and state, never the phone', function () {
    $bill = wxSell($this, [[$this->shirt, '1']], [new Payment('credit', 79_900)], $this->traders);
    $walkIn = wxSell($this, [[$this->shirt, '1']], [new Payment('cash', 79_900)]);
    $this->actingAs($this->cashier);

    $answer = $this->getJson(route('counter.returns.customer', ['counter' => $this->web->id, 'invoice' => $bill->id]))
        ->assertOk()
        ->assertJsonPath('customer', [
            'id' => $this->traders->id,
            'name' => 'QA Traders',
            'gstin' => $this->traders->gstin,
            'phone' => null,
            'state' => ['code' => '23', 'name' => 'Madhya Pradesh'],
        ]);

    expect($answer->getContent())->not->toContain('9812345621')->not->toContain('98123');
    $this->getJson(route('counter.returns.customer', ['counter' => $this->web->id, 'invoice' => $walkIn->id]))
        ->assertOk()
        ->assertJsonPath('customer', null);
    $this->getJson(route('counter.returns.customer', ['counter' => $this->web->id, 'invoice' => (string) Str::uuid7()]))
        ->assertNotFound();
});

it('prints each note line’s gross and discount share, so the line adds up', function () {
    // 5% off the shirt: ₹799 less ₹39.95.
    // The bill rounds to the rupee: ₹759.05 is paid as ₹759.
    $bill = wxSell($this, [[$this->shirt, '1']], [new Payment('cash', 75_900)], discount: Discount::percent(500));
    $this->actingAs($this->cashier);

    $this->postJson(route('counter.returns.preview'), [
        'counter_id' => $this->web->id,
        'seq' => 1,
        'invoice_id' => $bill->id,
        'lines' => [['invoice_line_id' => $bill->lines->first()?->id, 'quantity' => '1']],
    ])->assertOk()
        ->assertJsonPath('note.lines.0.price_paise', 79_900)
        ->assertJsonPath('note.lines.0.gross_paise', 79_900)
        ->assertJsonPath('note.lines.0.discount_paise', 3_995)
        ->assertJsonPath('note.exchanged_for', null);
});

it('refuses cash of ₹2,00,000 or more on the balance the customer pays, and takes it split with UPI', function () {
    // The old Income-tax Act's s.269ST: no cash of ₹2 lakh or more from one person for one transaction.
    // A registered buyer's bill needs an HSN code on every line.
    $tray = $this->context->run($this->tenant, fn (): Item => wxItem($this->owner, 'Silver tray', 'pcs', 'exempt', 20_000_000, 15_000_000, '0713'));
    $bill = wxSell($this, [[$this->dal, '1']], [new Payment('cash', 14_000)], $this->traders);
    $this->actingAs($this->cashier);

    // ₹2,00,140 less the note's ₹140: ₹2,00,000 to pay.
    $this->postJson(route('counter.returns.exchange'), wxBody($this, $bill, [[$tray, '1'], [$this->dal, '1']], payments: [['mode' => 'cash', 'amount_paise' => 20_000_000, 'tendered_paise' => null]]))
        ->assertUnprocessable()
        // The whole answer shows on a failure.
        ->assertExactJson(['errors' => ['payments' => 'Cash of ₹2,00,000 or more can’t be taken from one person. Take the rest by UPI or card.']]);

    $this->postJson(route('counter.returns.exchange'), wxBody($this, $bill, [[$tray, '1'], [$this->dal, '1']], payments: [
        ['mode' => 'cash', 'amount_paise' => 19_999_900, 'tendered_paise' => null],
        ['mode' => 'upi', 'amount_paise' => 100, 'tendered_paise' => null],
    ]))->assertOk();
});
