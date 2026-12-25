<?php

declare(strict_types=1);

use App\Authorization\RoleService;
use App\Authorization\TenantAccess;
use App\Business\CompanyService;
use App\Counter\WebCounterSales;
use App\Devices\CounterService;
use App\Items\ItemService;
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
use App\Sales\InvoiceBuilder;
use App\Sales\InvoiceRequest;
use App\Sales\InvoiceRequestLine;
use App\Sales\InvoiceStore;
use App\Sales\Payment;
use App\Settings\Gstin;
use App\Settings\SettingsService;
use App\Stock\OpeningStock;
use App\Tax\HsnImport;
use App\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;

/*
 * Returns at the web counter (W2b-1, ADR 0041): the bill is found by its
 * number within the counter's company, the note is worked out by a
 * preview that writes nothing, and saved once, by the UUID the screen
 * made.
 *
 * Gwalior Stores (Madhya Pradesh, 23) sells shirt L at ₹799 (5%, HSN
 * 6109) and toor dal at ₹110 a kg (exempt) at WEB1. The Cashier there may
 * return up to ₹2,000.
 */

const WEB_RETURNS_HSN_CODES = ['6109'];

beforeEach(function () {
    DB::connection(HsnImport::CONNECTION)->table('hsn_codes')->insertOrIgnore([
        ['code' => '6109', 'kind' => 'hsn', 'description' => 'T-SHIRTS, SINGLETS AND OTHER VESTS, KNITTED OR CROCHETED', 'chapter' => '61', 'heading' => '6109', 'subheading' => null],
    ]);

    $this->travelTo(CarbonImmutable::parse('2026-12-10 12:00', 'Asia/Kolkata'));

    $this->tenant = tenantWithRoles('Counter returns shop');
    $this->context = app(TenantContext::class);
    $this->owner = User::factory()->withTwoFactor()->create();
    $this->cashier = User::factory()->create(['name' => 'Ravi Cashier']);

    $set = $this->context->run($this->tenant, function (): array {
        giveRole($this->owner, 'admin', owner: true);
        // Shifts (ADR 0042) have their own tests: here documents are saved outside them.
        app(SettingsService::class)->set($this->owner, 'shifts.required', null, false);
        $companies = app(CompanyService::class);
        $company = $companies->create($this->owner, ['name' => 'Gwalior Stores', 'gstin' => wrGstin('23AAACG1234A1Z'), 'state_code' => '23']);
        $branch = $companies->createBranch($this->owner, $company, 'Lashkar', 'LSK');
        $web = app(CounterService::class)->create($this->owner, $branch, 'Web counter 1', 'WEB1', Counter::KIND_WEB);
        $shirt = wrItem($this->owner, 'Shirt L', 'pcs', 'gst_5', 79_900, 38_000, '6109');
        $dal = wrItem($this->owner, 'Toor dal', 'kg', 'exempt', 11_000, 11_000, null);
        wrRoleAt($this->cashier, Role::query()->where('system_key', 'cashier')->sole(), $web);
        app(OpeningStock::class)->post($this->owner, $branch, (string) Str::uuid7(), [
            ['variant_id' => wrVariant($shirt), 'quantity' => '10', 'pack_id' => null, 'rate' => '380'],
            ['variant_id' => wrVariant($dal), 'quantity' => '20', 'pack_id' => null, 'rate' => '110'],
        ]);

        return compact('company', 'branch', 'web', 'shirt', 'dal');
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

    DB::connection(HsnImport::CONNECTION)->table('hsn_codes')->whereIn('code', WEB_RETURNS_HSN_CODES)->delete();
});

function wrGstin(string $first14): string
{
    return $first14.Gstin::checkCharacter($first14);
}

function wrItem(User $admin, string $name, string $unit, string $rate, int $sale, int $cost, ?string $hsn): Item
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

function wrVariant(Item $item): string
{
    return ItemVariant::query()->where('item_id', $item->id)->where('is_default', true)->sole()->id;
}

/** A role at one counter only, as an Admin would give it. */
function wrRoleAt(User $user, Role $role, Counter $counter): void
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
 * @param  list<array{0: Item, 1: string}>  $lines
 */
function wrRequest(object $test, array $lines, ?Party $party = null, ?Counter $counter = null): InvoiceRequest
{
    return new InvoiceRequest(
        (string) Str::uuid7(),
        $counter ?? $test->web,
        CarbonImmutable::now('Asia/Kolkata')->toDateString(),
        array_map(fn (array $line): InvoiceRequestLine => new InvoiceRequestLine(wrVariant($line[0]), $line[1], null, null), $lines),
        10_000,
        $party?->id,
        null,
    );
}

/**
 * Bills at the web counter as the owner, all of it by $mode.
 *
 * @param  list<array{0: Item, 1: string}>  $lines
 */
function wrSell(object $test, array $lines, string $mode = 'cash', ?Party $party = null, ?Counter $counter = null): SalesInvoice
{
    return $test->context->run($test->tenant, function () use ($test, $lines, $mode, $party, $counter): SalesInvoice {
        $request = wrRequest($test, $lines, $party, $counter);
        $total = DB::transaction(fn (): int => app(InvoiceBuilder::class)->build($request)->tax->totalPaise);

        return app(WebCounterSales::class)->save($test->owner, $request, [new Payment($mode, $total)])->load('lines');
    });
}

/** @return list<array{invoice_line_id: string, quantity: string}> */
function wrLines(SalesInvoice $invoice, string $quantity = '1'): array
{
    return $invoice->lines->sortBy('line_no')->values()->map(fn ($line): array => ['invoice_line_id' => $line->id, 'quantity' => $quantity])->all();
}

/** @param  list<array{invoice_line_id: string, quantity: string}>  $lines */
function wrPreview(object $test, SalesInvoice $invoice, array $lines): array
{
    return ['counter_id' => $test->web->id, 'seq' => 4, 'invoice_id' => $invoice->id, 'lines' => $lines];
}

/** @return list<string> every statement $callback sends to the database */
function wrStatements(Closure $callback): array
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

it('finds the bill and shows what is left of each line and what each mode may refund', function () {
    $shirt = wrSell($this, [[$this->shirt, '1']]);
    $dal = wrSell($this, [[$this->dal, '1']], 'upi');

    expect($shirt->number)->toBe('WEB1/2627/00001')
        ->and($dal->number)->toBe('WEB1/B2627/0001');

    $this->actingAs($this->cashier);

    foreach (['WEB1/2627/00001', 'web1/2627/00001', '2627/00001', ' 2627/ 00001 '] as $typed) {
        $this->getJson(route('counter.returns.bill', ['counter' => $this->web->id, 'number' => $typed]))
            ->assertOk()
            ->assertJsonPath('bill.id', $shirt->id)
            ->assertJsonPath('bill.number', 'WEB1/2627/00001')
            ->assertJsonPath('bill.document_kind', 'tax_invoice');
    }

    $this->getJson(route('counter.returns.bill', ['counter' => $this->web->id, 'number' => 'b2627/0001']))
        ->assertOk()
        ->assertJsonPath('bill.number', 'WEB1/B2627/0001')
        ->assertJsonPath('bill.document_kind', 'bill_of_supply')
        ->assertJsonPath('bill.customer', null)
        ->assertJsonPath('bill.lines.0.name', 'Toor dal')
        ->assertJsonPath('bill.lines.0.decimals', 3)
        ->assertJsonPath('bill.lines.0.sold', '1')
        ->assertJsonPath('bill.lines.0.returned', '0')
        ->assertJsonPath('bill.lines.0.left', '1')
        ->assertJsonPath('bill.refundable.upi', 11_000);

    // Half a kilo back: half is left.
    $this->postJson(route('counter.returns.store'), [
        ...wrPreview($this, $dal, wrLines($dal, '0.5')),
        'id' => (string) Str::uuid7(),
        'refunds' => [['mode' => 'upi', 'amount_paise' => 5_500]],
    ])->assertOk();

    $this->getJson(route('counter.returns.bill', ['counter' => $this->web->id, 'number' => 'WEB1/B2627/0001']))
        ->assertOk()
        ->assertJsonPath('bill.lines.0.returned', '0.5')
        ->assertJsonPath('bill.lines.0.left', '0.5')
        ->assertJsonPath('bill.refundable.upi', 5_500);
});

it('says “not found” for a number that isn’t this company’s, and refuses one that isn’t a number', function () {
    $theirs = $this->context->run($this->tenant, function () {
        $companies = app(CompanyService::class);
        $other = $companies->create($this->owner, ['name' => 'Indore Traders', 'gstin' => wrGstin('23AAACI1234A1Z'), 'state_code' => '23']);
        $otherBranch = $companies->createBranch($this->owner, $other, 'Vijay Nagar', 'VJN');

        return app(CounterService::class)->create($this->owner, $otherBranch, 'Web counter 9', 'WEB9', Counter::KIND_WEB);
    });
    $bill = wrSell($this, [[$this->shirt, '1']], 'cash', null, $theirs);

    expect($bill->number)->toBe('WEB9/2627/00001');

    $this->actingAs($this->owner)
        ->getJson(route('counter.returns.bill', ['counter' => $this->web->id, 'number' => 'web9/2627/00001']))
        ->assertStatus(422)
        ->assertExactJson(['errors' => ['number' => 'No bill WEB9/2627/00001 was found for this company.']]);

    $this->getJson(route('counter.returns.bill', ['counter' => $this->web->id, 'number' => "2627'00001"]))
        ->assertStatus(422)
        ->assertJsonPath('errors.number', 'Type the bill’s number, as printed on it.');
});

it('refuses a bill not yet in the books with S4’s reason, instead of its lines', function () {
    // Saved and numbered, but not posted (as a counter device's bill waits for S7b).
    $this->context->run($this->tenant, fn () => DB::transaction(function () {
        $draft = app(InvoiceBuilder::class)->build(wrRequest($this, [[$this->shirt, '1']]));
        app(InvoiceStore::class)->insert($draft, 'WEB1/2627/09999', $this->owner, null, CarbonImmutable::now(), [new Payment('cash', $draft->tax->totalPaise)]);
    }));

    $this->actingAs($this->cashier)
        ->getJson(route('counter.returns.bill', ['counter' => $this->web->id, 'number' => '2627/09999']))
        ->assertStatus(422)
        ->assertExactJson(['errors' => ['number' => 'This bill isn’t in the books yet, so it can’t be returned. Try again once it is posted.']]);
});

it('names the bill’s customer, never their phone or GSTIN', function () {
    $gstin = wrGstin('23AAAPQ1234C1Z');
    $party = $this->context->run($this->tenant, fn (): Party => app(PartyService::class)->create($this->owner, [
        'name' => 'QA Traders',
        'is_customer' => true,
        'is_supplier' => false,
        'registration_type' => 'regular',
        'gstin' => $gstin,
        'phone' => '98123 45621',
        'credit_limit_paise' => 1_000_000,
    ]));
    $bill = wrSell($this, [[$this->shirt, '1']], 'credit', $party);

    $answer = $this->actingAs($this->cashier)
        ->getJson(route('counter.returns.bill', ['counter' => $this->web->id, 'number' => $bill->number]))
        ->assertOk()
        ->assertJsonPath('bill.customer', ['name' => 'QA Traders'])
        ->assertJsonPath('bill.refundable.credit', 79_900);

    expect($answer->getContent())->not->toContain($gstin)
        ->not->toContain('9812345621')
        ->not->toContain('98123');
});

it('previews the credit note without writing anything: no insert, update, lock or sequence', function () {
    $bill = wrSell($this, [[$this->shirt, '1']]);
    $this->actingAs($this->cashier);
    $request = wrPreview($this, $bill, wrLines($bill));
    $this->postJson(route('counter.returns.preview'), $request)->assertOk();

    $answer = null;
    $statements = wrStatements(function () use ($request, &$answer) {
        $answer = $this->postJson(route('counter.returns.preview'), $request);
    });

    $answer->assertOk()
        ->assertJsonPath('seq', 4)
        ->assertJsonPath('note.number', null)
        ->assertJsonPath('note.original.number', 'WEB1/2627/00001')
        ->assertJsonPath('note.original.bill_of_supply', false)
        ->assertJsonPath('note.gst_reduced', true)
        ->assertJsonPath('note.lines.0.uqc', 'PCS')
        ->assertJsonPath('note.lines.0.price_paise', 79_900)
        ->assertJsonPath('note.totals.total_paise', 79_900)
        ->assertJsonPath('note.refunds', [])
        ->assertJsonPath('refundable.cash', 79_900);

    $writes = array_values(array_filter($statements, fn (string $sql): bool => preg_match('/^\s*(insert|update|delete|truncate|merge|lock)\b|nextval|setval|pg_advisory|for\s+(update|share|no\s+key\s+update|key\s+share)\b/i', $sql) === 1));

    expect($statements)->not->toBeEmpty()
        ->and($writes)->toBe([])
        ->and($this->context->run($this->tenant, fn (): int => SalesCreditNote::query()->count()))->toBe(0);
});

it('answers an empty preview with no note, and a refused one with its reasons by field', function () {
    $bill = wrSell($this, [[$this->shirt, '1'], [$this->shirt, '1'], [$this->shirt, '1']]);
    $this->actingAs($this->cashier);

    $this->postJson(route('counter.returns.preview'), wrPreview($this, $bill, []))
        ->assertOk()
        ->assertExactJson(['seq' => 4, 'note' => null]);

    $this->postJson(route('counter.returns.preview'), wrPreview($this, $bill, [['invoice_line_id' => $bill->lines->firstWhere('line_no', 1)?->id, 'quantity' => '2']]))
        ->assertStatus(422)
        ->assertJsonPath('seq', 4)
        ->assertJsonPath('errors', fn (array $errors): bool => str_contains((string) ($errors['lines.0.quantity'] ?? ''), 'of this line is left to return'));

    // ₹2,397 is above the Cashier's ₹2,000.
    $this->postJson(route('counter.returns.preview'), wrPreview($this, $bill, wrLines($bill)))
        ->assertStatus(422)
        ->assertJsonPath('errors', fn (array $errors): bool => str_contains((string) ($errors['lines'] ?? ''), 'above your limit of ₹2,000'));
});

it('saves the return once by its UUID, numbered in the counter’s credit note series and posted', function () {
    $bill = wrSell($this, [[$this->shirt, '1']]);
    $id = (string) Str::uuid7();
    $body = [...wrPreview($this, $bill, wrLines($bill)), 'id' => $id, 'refunds' => [['mode' => 'cash', 'amount_paise' => 79_900]]];
    $this->actingAs($this->cashier);

    $first = $this->postJson(route('counter.returns.store'), $body)
        ->assertOk()
        ->assertJsonPath('note.id', $id)
        ->assertJsonPath('note.number', 'WEB1/R2627/0001')
        ->assertJsonPath('note.original.number', 'WEB1/2627/00001')
        ->assertJsonPath('note.refunds', [['mode' => 'cash', 'amount_paise' => 79_900]]);
    $again = $this->postJson(route('counter.returns.store'), $body)->assertOk();

    expect($again->json('note'))->toBe($first->json('note'))
        ->and($this->context->run($this->tenant, fn (): array => [
            SalesCreditNote::query()->count(),
            Voucher::query()->where('kind', 'sale_return')->count(),
        ]))->toBe([1, 1]);
});

it('refuses on the server what the refund panel refuses: a mode above its cap', function () {
    $bill = wrSell($this, [[$this->shirt, '1']], 'upi');
    $this->actingAs($this->cashier);

    $this->postJson(route('counter.returns.store'), [
        ...wrPreview($this, $bill, wrLines($bill)),
        'id' => (string) Str::uuid7(),
        'refunds' => [['mode' => 'cash', 'amount_paise' => 79_900]],
    ])->assertStatus(422)
        ->assertJsonPath('errors.refunds', 'This bill can be refunded ₹0 at most by Cash. Refund the rest another way, or ask someone who approves returns.');

    expect($this->context->run($this->tenant, fn (): int => SalesCreditNote::query()->count()))->toBe(0);
});

it('gives the till its return limit and caps, or nothing without sales.return', function () {
    $this->actingAs($this->cashier)->get(route('counter.show'))
        ->assertInertia(fn (Assert $page) => $page
            ->where('till.returns.max_return_paise', 200_000)
            ->where('till.returns.may_exceed_mode_caps', false));

    $this->actingAs($this->owner)->get(route('counter.show', ['counter' => $this->web->id]))
        ->assertInertia(fn (Assert $page) => $page->where('till.returns.may_exceed_mode_caps', true));

    $biller = User::factory()->create();
    $this->context->run($this->tenant, function () use ($biller) {
        $role = app(RoleService::class)->create($this->owner, 'Biller', 4, Role::SCOPE_BRANCH, ['sales.bill'], roleLimits());
        wrRoleAt($biller, $role, $this->web);
    });
    $bill = wrSell($this, [[$this->shirt, '1']]);

    $this->actingAs($biller)->get(route('counter.show'))
        ->assertInertia(fn (Assert $page) => $page->where('till.id', $this->web->id)->where('till.returns', null));
    $this->getJson(route('counter.returns.bill', ['counter' => $this->web->id, 'number' => $bill->number]))->assertForbidden();
    $this->postJson(route('counter.returns.preview'), wrPreview($this, $bill, wrLines($bill)))->assertForbidden();
    $this->postJson(route('counter.returns.store'), [...wrPreview($this, $bill, wrLines($bill)), 'id' => (string) Str::uuid7(), 'refunds' => []])->assertForbidden();
});

it('looks up and previews in the same number of queries whatever the bill’s lines', function () {
    $one = wrSell($this, [[$this->shirt, '1']]);
    $three = wrSell($this, [[$this->shirt, '1'], [$this->shirt, '1'], [$this->dal, '1']]);
    $this->actingAs($this->owner);
    $this->postJson(route('counter.returns.preview'), wrPreview($this, $one, wrLines($one)))->assertOk();

    $lookUp = fn (SalesInvoice $bill): int => count(wrStatements(fn () => $this->getJson(route('counter.returns.bill', ['counter' => $this->web->id, 'number' => $bill->number]))->assertOk()));
    $preview = fn (SalesInvoice $bill): int => count(wrStatements(fn () => $this->postJson(route('counter.returns.preview'), wrPreview($this, $bill, wrLines($bill)))->assertOk()));

    expect($lookUp($three))->toBe($lookUp($one))
        ->and($preview($three))->toBe($preview($one));
});

it('records a reprint of the credit note just saved, only for the user who saved it', function () {
    $bill = wrSell($this, [[$this->shirt, '1']]);
    $id = (string) Str::uuid7();
    $this->actingAs($this->cashier)->postJson(route('counter.returns.store'), [
        ...wrPreview($this, $bill, wrLines($bill)), 'id' => $id, 'refunds' => [['mode' => 'cash', 'amount_paise' => 79_900]],
    ])->assertOk();

    $this->postJson(route('counter.copies.store'), ['counter_id' => $this->web->id, 'document' => 'credit_note', 'id' => $id])
        ->assertOk()->assertJsonPath('prints', 2);
    // The bill was saved by the owner, not the Cashier.
    $this->postJson(route('counter.copies.store'), ['counter_id' => $this->web->id, 'document' => 'invoice', 'id' => $bill->id])->assertNotFound();
    $this->actingAs($this->owner)->postJson(route('counter.copies.store'), ['counter_id' => $this->web->id, 'document' => 'credit_note', 'id' => $id])->assertNotFound();

    $entries = $this->context->run($this->tenant, fn () => DB::table('audit_log')->where('action', 'sales_credit_note.copy_printed')->pluck('new_values'));
    expect($entries)->toHaveCount(1)
        ->and(json_decode((string) $entries->first(), true))->toEqual(['number' => 'WEB1/R2627/0001', 'copy' => 'copy', 'paper' => '80mm']);
});
