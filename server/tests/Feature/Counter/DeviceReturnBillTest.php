<?php

declare(strict_types=1);

use App\Authorization\MembershipService;
use App\Authorization\RoleService;
use App\Authorization\TenantAccess;
use App\Business\CompanyService;
use App\Counter\WebCounterReturns;
use App\Counter\WebCounterSales;
use App\Devices\CounterService;
use App\Items\ItemService;
use App\Models\Counter;
use App\Models\Item;
use App\Models\ItemVariant;
use App\Models\Membership;
use App\Models\Party;
use App\Models\Role;
use App\Models\SalesInvoice;
use App\Models\TaxRate;
use App\Models\Unit;
use App\Models\User;
use App\Parties\PartyService;
use App\Pins\CashierPins;
use App\Sales\InvoiceBuilder;
use App\Sales\InvoiceRequest;
use App\Sales\InvoiceRequestLine;
use App\Sales\InvoiceStore;
use App\Sales\Payment;
use App\Sales\Refund;
use App\Sales\ReturnRequest;
use App\Sales\ReturnRequestLine;
use App\Settings\Gstin;
use App\Settings\SettingsService;
use App\Stock\OpeningStock;
use App\Tax\HsnImport;
use App\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;

/*
 * The bill a return is against, found by the counter app online (A7-0):
 * by its number within the counter's company, for a signed-in cashier
 * with sales.return, in the shape the counter works the credit note out
 * from (each line as taxed, what is left, what earlier notes took, what
 * each mode may refund, the year for the s.34(2) cutoff).
 *
 * Gwalior Stores (Madhya Pradesh, 23) sells shirt L at ₹799 (5%, HSN
 * 6109) and toor dal at ₹110 a kg (exempt) at WEB1; the counter app is at
 * DEV1, in the same branch, where Ravi is the Cashier.
 */

const DEVICE_RETURN_HSN_CODES = ['6109'];

beforeEach(function () {
    DB::connection(HsnImport::CONNECTION)->table('hsn_codes')->insertOrIgnore([
        ['code' => '6109', 'kind' => 'hsn', 'description' => 'T-SHIRTS, SINGLETS AND OTHER VESTS, KNITTED OR CROCHETED', 'chapter' => '61', 'heading' => '6109', 'subheading' => null],
    ]);

    $this->travelTo(CarbonImmutable::parse('2026-12-10 12:00', 'Asia/Kolkata'));

    $this->tenant = tenantWithRoles('Counter app returns shop');
    $this->context = app(TenantContext::class);
    $this->owner = User::factory()->withTwoFactor()->create();
    $this->cashier = User::factory()->create(['name' => 'Ravi Cashier']);

    $set = $this->context->run($this->tenant, function (): array {
        giveRole($this->owner, 'admin', owner: true);
        app(SettingsService::class)->set($this->owner, 'shifts.required', null, false);
        $companies = app(CompanyService::class);
        $company = $companies->create($this->owner, ['name' => 'Gwalior Stores', 'gstin' => drbGstin('23AAACG1234A1Z'), 'state_code' => '23']);
        $branch = $companies->createBranch($this->owner, $company, 'Lashkar', 'LSK');
        $web = app(CounterService::class)->create($this->owner, $branch, 'Web counter 1', 'WEB1', Counter::KIND_WEB);
        $device = app(CounterService::class)->create($this->owner, $branch, 'Counter PC 1', 'DEV1');
        $shirt = drbItem($this->owner, 'Shirt L', 'pcs', 'gst_5', 79_900, '6109');
        $dal = drbItem($this->owner, 'Toor dal', 'kg', 'exempt', 11_000, null);
        app(OpeningStock::class)->post($this->owner, $branch, (string) Str::uuid7(), [
            ['variant_id' => drbVariant($shirt), 'quantity' => '10', 'pack_id' => null, 'rate' => '380'],
            ['variant_id' => drbVariant($dal), 'quantity' => '20', 'pack_id' => null, 'rate' => '110'],
        ]);

        return compact('company', 'branch', 'web', 'device', 'shirt', 'dal');
    });

    foreach ($set as $key => $value) {
        $this->{$key} = $value;
    }

    [, $this->token] = approvedCounterDevice($this->tenant, $this->device, ['device', 'pin-login', 'sync']);
    $this->session = drbSignIn($this, $this->cashier, 'cashier');
});

afterEach(function () {
    $runtime = DB::connection();

    while ($runtime->transactionLevel() > 0) {
        $runtime->rollBack();
    }

    DB::connection(HsnImport::CONNECTION)->table('hsn_codes')->whereIn('code', DEVICE_RETURN_HSN_CODES)->delete();
});

function drbGstin(string $first14): string
{
    return $first14.Gstin::checkCharacter($first14);
}

function drbItem(User $admin, string $name, string $unit, string $rate, int $sale, ?string $hsn): Item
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
    ], ['sku' => null, 'options' => [], 'mrp_paise' => null, 'sale_price_paise' => $sale, 'cost_paise' => $sale]);
}

function drbVariant(Item $item): string
{
    return ItemVariant::query()->where('item_id', $item->id)->where('is_default', true)->sole()->id;
}

/**
 * Gives $user $role (a Role, or a system role's key) at the device's
 * counter and signs them in there with a PIN of their own: the session's
 * header value. Roles are the business's rows, so they are read inside it.
 */
function drbSignIn(object $test, User $user, Role|string $role, bool $changePin = true): string
{
    $pin = $test->context->run($test->tenant, function () use ($test, $user, $role): array {
        $found = is_string($role) ? Role::query()->where('system_key', $role)->sole() : $role;
        $membership = Membership::query()->firstOrCreate(['user_id' => $user->id]);
        app(MembershipService::class)->assignRole($test->owner, $membership, $found->load('permissions'), $test->device);

        return [$membership->id, app(CashierPins::class)->issueTemporary($test->owner, $membership)];
    });

    $session = (string) $test->postJson(route('api.v1.counter.sessions.store'), ['membership_id' => $pin[0], 'pin' => $pin[1]], ['Authorization' => "Bearer {$test->token}"])
        ->assertCreated()
        ->json('token');

    if ($changePin) {
        $new = $pin[1] === '284917' ? '993406' : '284917';
        $test->putJson(route('api.v1.counter.pin.update'), ['current_pin' => $pin[1], 'new_pin' => $new], drbHeaders($test, $session))->assertOk();
    }

    return $session;
}

/** @return array<string, string> */
function drbHeaders(object $test, ?string $session = null): array
{
    return ['Authorization' => "Bearer {$test->token}", 'X-Counter-Session' => $session ?? $test->session];
}

/**
 * @return TestResponse<JsonResponse>
 */
function drbFind(object $test, string $number, ?string $session = null): TestResponse
{
    return $test->getJson(route('api.v1.counter.return-bill', ['number' => $number]), drbHeaders($test, $session));
}

/**
 * Bills at WEB1 as the owner, all of it by $mode.
 *
 * @param  list<array{0: Item, 1: string}>  $lines
 */
function drbSell(object $test, array $lines, string $mode = 'cash', ?Party $party = null, ?Counter $counter = null): SalesInvoice
{
    return $test->context->run($test->tenant, function () use ($test, $lines, $mode, $party, $counter): SalesInvoice {
        $request = drbRequest($test, $lines, $party, $counter);
        $total = DB::transaction(fn (): int => app(InvoiceBuilder::class)->build($request)->tax->totalPaise);

        return app(WebCounterSales::class)->save($test->owner, $request, [new Payment($mode, $total)])->load('lines');
    });
}

/**
 * @param  list<array{0: Item, 1: string}>  $lines
 */
function drbRequest(object $test, array $lines, ?Party $party = null, ?Counter $counter = null): InvoiceRequest
{
    return new InvoiceRequest(
        (string) Str::uuid7(),
        $counter ?? $test->web,
        CarbonImmutable::now('Asia/Kolkata')->toDateString(),
        array_map(fn (array $line): InvoiceRequestLine => new InvoiceRequestLine(drbVariant($line[0]), $line[1], null, null), $lines),
        10_000,
        $party?->id,
        null,
    );
}

/** @return list<string> every statement $callback sends to the database */
function drbStatements(Closure $callback): array
{
    $statements = [];
    $listening = true;
    DB::listen(function (QueryExecuted $query) use (&$statements, &$listening): void {
        if ($listening) {
            $statements[] = $query->sql;
        }
    });

    try {
        $callback();
    } finally {
        $listening = false;
    }

    return $statements;
}

it('finds another counter’s bill by its whole number, each line as taxed, with what is left and what each mode may refund', function () {
    $bill = drbSell($this, [[$this->shirt, '1'], [$this->dal, '2']], 'upi');
    expect($bill->number)->toBe('WEB1/2627/00001');

    // Half a kilo of dal came back at WEB1 already.
    $this->context->run($this->tenant, function () use ($bill): void {
        $dal = $bill->lines->firstWhere('line_no', 2);
        app(WebCounterReturns::class)->return($this->owner, new ReturnRequest((string) Str::uuid7(), $this->web, $bill->id, '2026-12-10', [new ReturnRequestLine($dal->id, '0.5')]), [new Refund('upi', 5_500)]);
    });

    $answer = drbFind($this, 'web1/2627/00001')->assertOk()->json('bill');

    expect(collect($answer)->except(['lines', 'refundable'])->all())->toBe([
        'id' => $bill->id,
        'number' => 'WEB1/2627/00001',
        'date' => '2026-12-10',
        'document_kind' => 'invoice_cum_bill_of_supply',
        'place_of_supply' => '23',
        'inter_state' => false,
        'prices_include_tax' => true,
        'rounding' => $bill->rounding,
        'total_paise' => $bill->total_paise,
        'year' => ['ends_on' => '2027-03-31', 'annual_return_filed_on' => null],
        'buyer' => null,
        'party_id' => null,
        'earlier' => ['credited_paise' => 5_500, 'refunded_paise' => 5_500],
    ])
        ->and($answer['refundable'])->toBe(['upi' => $bill->total_paise - 5_500]);

    $shirt = $bill->lines->firstWhere('line_no', 1);
    expect($answer['lines'][0])->toBe([
        'line_no' => 1,
        'item_id' => $this->shirt->id,
        'variant_id' => $shirt->variant_id,
        'name' => 'Shirt L',
        'hsn_code' => '6109',
        'unit_id' => $shirt->unit_id,
        'uqc_code' => $shirt->uqc_code,
        'unit_price_paise' => 79_900,
        'tax_kind' => 'taxable',
        'tax_rate' => '5',
        'cess_rate' => '0',
        'prices_include_tax' => true,
        'sold' => '1',
        'returned' => '0',
        'left' => '1',
        'gross_paise' => $shirt->gross_paise,
        'line_discount_paise' => 0,
        'bill_discount_paise' => 0,
        'taxable_paise' => $shirt->taxable_paise,
        'cgst_paise' => $shirt->cgst_paise,
        'sgst_paise' => $shirt->sgst_paise,
        'igst_paise' => 0,
        'cess_paise' => 0,
        'total_paise' => 79_900,
    ])
        ->and($answer['lines'][1])->toMatchArray(['line_no' => 2, 'name' => 'Toor dal', 'tax_kind' => 'exempt', 'sold' => '2', 'returned' => '0.5', 'left' => '1.5', 'total_paise' => 22_000])
        ->and(json_encode($answer))->not->toContain('cost');
});

it('names a registered buyer with their GSTIN, address and state, and anyone else by name only, never a phone; the customer by ID (A7-2a)', function () {
    $gstin = drbGstin('23AAAPQ1234C1Z');
    [$registered, $consumer] = $this->context->run($this->tenant, fn (): array => [
        app(PartyService::class)->create($this->owner, [
            'name' => 'QA Traders', 'is_customer' => true, 'is_supplier' => false, 'registration_type' => 'regular',
            'gstin' => $gstin, 'phone' => '98123 45621', 'credit_limit_paise' => 1_000_000,
        ]),
        app(PartyService::class)->create($this->owner, [
            'name' => 'Meena Joshi', 'is_customer' => true, 'is_supplier' => false, 'registration_type' => 'consumer',
            'gstin' => null, 'phone' => '98123 45622', 'credit_limit_paise' => 0,
        ]),
    ]);
    $theirs = drbSell($this, [[$this->shirt, '1']], 'cash', $registered);
    $hers = drbSell($this, [[$this->shirt, '1']], 'cash', $consumer);

    $found = drbFind($this, $theirs->number)->assertOk();
    $buyer = $found->json('bill.buyer');
    expect($found->json('bill.party_id'))->toBe($registered->id)
        ->and($buyer)->toMatchArray(['name' => 'QA Traders', 'gstin' => $gstin, 'state_code' => '23'])
        ->and(array_keys($buyer))->toBe(['name', 'gstin', 'address', 'state_code']);

    $answer = drbFind($this, $hers->number)->assertOk();
    expect($answer->json('bill.buyer'))->toBe(['name' => 'Meena Joshi', 'gstin' => null, 'address' => null, 'state_code' => null])
        ->and($answer->json('bill.party_id'))->toBe($consumer->id)
        ->and($answer->getContent())->not->toContain('9812345622')->not->toContain('98123');
});

it('says “not found” for another company’s bill, refuses what isn’t a number, and a bill not yet in the books', function () {
    $theirs = $this->context->run($this->tenant, function () {
        $companies = app(CompanyService::class);
        $other = $companies->create($this->owner, ['name' => 'Indore Traders', 'gstin' => drbGstin('23AAACI1234A1Z'), 'state_code' => '23']);

        return app(CounterService::class)->create($this->owner, $companies->createBranch($this->owner, $other, 'Vijay Nagar', 'VJN'), 'Web counter 9', 'WEB9', Counter::KIND_WEB);
    });
    $bill = drbSell($this, [[$this->shirt, '1']], 'cash', null, $theirs);

    drbFind($this, $bill->number)->assertStatus(422)
        ->assertExactJson(['message' => 'No bill WEB9/2627/00001 was found for this company.', 'errors' => ['number' => ['No bill WEB9/2627/00001 was found for this company.']]]);
    drbFind($this, "2627'00001")->assertStatus(422)->assertJsonPath('errors.number.0', 'Type the bill’s number, as printed on it.');
    drbFind($this, '')->assertStatus(422)->assertJsonValidationErrors('number');

    // Saved and numbered, but not posted (as a counter device's bill waits for S7b).
    $this->context->run($this->tenant, fn () => DB::transaction(function () {
        $draft = app(InvoiceBuilder::class)->build(drbRequest($this, [[$this->shirt, '1']]));
        app(InvoiceStore::class)->insert($draft, 'WEB1/2627/09999', $this->owner, null, CarbonImmutable::now(), [new Payment('cash', $draft->tax->totalPaise)]);
    }));
    drbFind($this, 'WEB1/2627/09999')->assertStatus(422)
        ->assertJsonPath('errors.number.0', 'This bill isn’t in the books yet, so it can’t be returned. Try again once it is posted.');
});

it('needs a signed-in cashier with sales.return here, who has changed a temporary PIN', function () {
    $bill = drbSell($this, [[$this->shirt, '1']]);

    $newcomer = User::factory()->create(['name' => 'Naya Cashier']);
    drbFind($this, $bill->number, drbSignIn($this, $newcomer, 'cashier', changePin: false))
        ->assertForbidden()->assertJsonPath('status', 'pin_change_required');

    // Only the Cashier role opens a counter: an Admin takes returns off it.
    $this->context->run($this->tenant, function (): void {
        $cashier = Role::query()->with('permissions')->where('system_key', 'cashier')->sole();
        app(RoleService::class)->update($this->owner, $cashier, ['sales.bill', 'shifts.own'], $cashier->limits);
        app(TenantAccess::class)->forget();
    });
    drbFind($this, $bill->number)->assertForbidden()
        ->assertExactJson(['message' => 'You need the permission “Accept returns within the role\'s return limit” at this counter.', 'status' => 'not_allowed']);

    drbFind($this, $bill->number, 'not-a-session')->assertUnauthorized();
    $this->getJson(route('api.v1.counter.return-bill', ['number' => $bill->number]))->assertUnauthorized();
});

it('finds a bill in the same number of queries whatever its lines', function () {
    $one = drbSell($this, [[$this->shirt, '1']]);
    $three = drbSell($this, [[$this->shirt, '1'], [$this->shirt, '1'], [$this->dal, '1']]);
    drbFind($this, $one->number)->assertOk();

    $lookUp = fn (SalesInvoice $bill): int => count(drbStatements(fn () => drbFind($this, $bill->number)->assertOk()));

    expect($lookUp($three))->toBe($lookUp($one));
});
