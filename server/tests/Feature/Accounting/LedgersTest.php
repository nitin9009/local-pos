<?php

declare(strict_types=1);

use App\Accounting\DraftLine;
use App\Accounting\FinancialYears;
use App\Accounting\Ledgers;
use App\Accounting\PostingService;
use App\Accounting\TrialBalance;
use App\Accounting\VoucherDraft;
use App\Business\CompanyService;
use App\Models\Account;
use App\Models\Company;
use App\Models\Party;
use App\Models\User;
use App\Models\Voucher;
use App\Parties\PartyBalances;
use App\Parties\PartyService;
use App\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Stancl\Tenancy\Bootstrappers\QueueTenancyBootstrapper;

/*
 * The ledgers of an account and of a party, the trial balance, the nightly
 * books:check, and the refusal to anonymise a party with a balance
 * (ADR 0031, ADR 0029 §5). Everything by posting date.
 *
 * The books begin on 1 Apr 2025, so there is an earlier year:
 *   2025-04-01 opening  Cash Dr 50,000; Owner's capital Cr 50,000
 *   2025-06-15 journal  Customers (Ravi) Dr 10,000; Sales Cr 10,000
 *   2025-09-01 journal  Rent Dr 2,000; Cash Cr 2,000
 *   2026-05-10 journal  Cash Dr 3,000; Customers (Ravi) Cr 3,000
 *   2026-06-01 journal  Customers (Ravi) Dr 4,000; Sales Cr 4,000
 *   2026-12-01 journal  Rent Dr 1,000; Cash Cr 1,000
 */

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-10 12:00', 'Asia/Kolkata'));

    $this->tenant = tenantWithRoles('Ledger shop');
    $this->context = app(TenantContext::class);
    $this->owner = User::factory()->withTwoFactor()->create();
    $this->accountant = User::factory()->create();
    $this->cashier = User::factory()->create();

    [$this->company, $this->customer] = $this->context->run($this->tenant, function (): array {
        giveRole($this->owner, 'admin', owner: true);
        $company = app(CompanyService::class)->create($this->owner, ['name' => 'Asha Stores', 'state_code' => '27']);
        giveRole($this->accountant, 'accountant', $company);
        giveRole($this->cashier, 'cashier', $company);
        app(FinancialYears::class)->changeBegin($this->owner, $company, '2025-04-01');
        $customer = app(PartyService::class)->create($this->owner, ['name' => 'Ravi Kumar', 'is_customer' => true, 'is_supplier' => false, 'registration_type' => 'consumer']);

        return [$company, $customer];
    });
});

function tbAccount(Company $company, string $key): Account
{
    return Account::query()->where('company_id', $company->id)->where('system_key', $key)->firstOrFail();
}

function tbLine(Company $company, string $key, int $debit, int $credit, ?Party $party = null): DraftLine
{
    return new DraftLine(tbAccount($company, $key)->id, $debit, $credit, $party?->id);
}

/** Posts the vouchers in the comment at the top. */
function tbPostTheBooks(): void
{
    $test = test();
    $test->context->run($test->tenant, function () use ($test): void {
        $company = $test->company;
        $post = fn (string $kind, string $date, array $lines, ?string $narration = null) => app(PostingService::class)->post(
            $test->accountant,
            $company,
            new VoucherDraft($kind, $kind === 'opening' ? 'opening_entry' : 'journal_entry', (string) Str::uuid7(), $date, $lines, $narration, false),
        );

        $post('opening', '', [tbLine($company, 'cash', 5_000_000, 0), tbLine($company, 'capital', 0, 5_000_000)]);
        $post('journal', '2025-06-15', [tbLine($company, 'customers', 1_000_000, 0, $test->customer), tbLine($company, 'sales', 0, 1_000_000)], 'Wholesale order');
        $post('journal', '2025-09-01', [tbLine($company, 'rent', 200_000, 0), tbLine($company, 'cash', 0, 200_000)]);
        $post('journal', '2026-05-10', [tbLine($company, 'cash', 300_000, 0), tbLine($company, 'customers', 0, 300_000, $test->customer)], 'Ravi paid in cash');
        $post('journal', '2026-06-01', [tbLine($company, 'customers', 400_000, 0, $test->customer), tbLine($company, 'sales', 0, 400_000)]);
        $post('journal', '2026-12-01', [tbLine($company, 'rent', 100_000, 0), tbLine($company, 'cash', 0, 100_000)]);
    });
}

function tbAccountId(string $key): string
{
    $test = test();

    return $test->context->run($test->tenant, fn (): string => tbAccount($test->company, $key)->id);
}

it('shows an account’s ledger for the financial year so far: opening balance, running balance, totals', function () {
    tbPostTheBooks();
    $cash = tbAccountId('cash');

    $response = assertMaxQueries(25, fn () => $this->actingAs($this->accountant)->get(route('ledgers.account', $cash)));

    $response->assertOk()->assertInertia(fn (Assert $page) => $page
        ->component('accounting/ledger')
        ->where('subject.kind', 'account')
        ->where('subject.name', 'Cash')
        ->where('subject.group', 'Cash-in-hand')
        ->where('subject.resets_yearly', false)
        ->where('statement.from', '2026-04-01')
        ->where('statement.to', '2026-12-10')
        // 50,000 less the 2,000 rent paid last year.
        ->where('statement.opening_paise', 4_800_000)
        ->where('statement.brought_forward_paise', null)
        ->where('statement.debits_paise', 300_000)
        ->where('statement.credits_paise', 100_000)
        ->where('statement.closing_paise', 5_000_000)
        ->has('statement.lines', 2)
        ->where('statement.lines.0.posting_date', '2026-05-10')
        ->where('statement.lines.0.particulars', ['name' => 'Ravi Kumar', 'several' => false])
        ->where('statement.lines.0.narration', 'Ravi paid in cash')
        ->where('statement.lines.0.balance_paise', 5_100_000)
        ->where('statement.lines.1.particulars', ['name' => 'Rent', 'several' => false])
        ->where('statement.lines.1.balance_paise', 5_000_000)
        ->where('statement.next', null));
});

it('starts an income or expense account at nil each financial year', function () {
    tbPostTheBooks();
    $sales = tbAccountId('sales');

    $this->actingAs($this->accountant)->get(route('ledgers.account', $sales))->assertInertia(fn (Assert $page) => $page
        ->where('subject.resets_yearly', true)
        ->where('statement.opening_paise', 0)
        ->where('statement.credits_paise', 400_000)
        ->where('statement.closing_paise', -400_000)
        ->has('statement.lines', 1)
        ->where('statement.lines.0.own', null)
        ->where('statement.lines.0.particulars.name', 'Ravi Kumar'));

    // From mid-year: the year's earlier sales are the opening balance.
    $this->actingAs($this->accountant)->get(route('ledgers.account', [$sales, 'from' => '2026-07-01']))->assertInertia(fn (Assert $page) => $page
        ->where('statement.opening_paise', -400_000)
        ->where('statement.credits_paise', 0)
        ->has('statement.lines', 0));

    // Across two years, everything in them.
    $this->actingAs($this->accountant)->get(route('ledgers.account', [$sales, 'from' => '2025-04-01']))->assertInertia(fn (Assert $page) => $page
        ->where('statement.opening_paise', 0)
        ->where('statement.closing_paise', -1_400_000)
        ->has('statement.lines', 2));
});

it('carries the balance to the next page of a ledger', function () {
    tbPostTheBooks();
    $cash = tbAccountId('cash');
    $first = $this->context->run($this->tenant, fn () => app(Ledgers::class)->accountLines($this->company, $cash, '2026-04-01', '2026-12-10')->first());

    $this->actingAs($this->accountant)
        ->get(route('ledgers.account', [$cash, 'after_date' => '2026-05-10', 'after' => $first?->id]))
        ->assertInertia(fn (Assert $page) => $page
            ->where('statement.opening_paise', 4_800_000)
            ->where('statement.brought_forward_paise', 5_100_000)
            ->has('statement.lines', 1)
            ->where('statement.lines.0.posting_date', '2026-12-01')
            ->where('statement.lines.0.balance_paise', 5_000_000)
            ->where('statement.closing_paise', 5_000_000));
});

it('shows the party on each line of Customers, and a party’s own ledger in a company', function () {
    tbPostTheBooks();

    $this->actingAs($this->accountant)->get(route('ledgers.account', tbAccountId('customers')))->assertInertia(fn (Assert $page) => $page
        ->where('statement.lines.0.own', 'Ravi Kumar')
        ->where('statement.lines.0.particulars.name', 'Cash'));

    $response = assertMaxQueries(25, fn () => $this->actingAs($this->accountant)->get(route('ledgers.party', $this->customer->id)));

    $response->assertOk()->assertInertia(fn (Assert $page) => $page
        ->component('accounting/ledger')
        ->where('subject.kind', 'party')
        ->where('subject.name', 'Ravi Kumar')
        ->where('subject.company_id', $this->company->id)
        ->has('companies', 1)
        ->where('statement.opening_paise', 1_000_000)
        ->where('statement.debits_paise', 400_000)
        ->where('statement.credits_paise', 300_000)
        ->where('statement.closing_paise', 1_100_000)
        ->where('statement.lines.0.own', 'Customers')
        ->where('statement.lines.0.balance_paise', 700_000)
        ->where('statement.lines.1.balance_paise', 1_100_000));
});

it('names built-in accounts in the reader’s language on the ledger and the trial balance', function () {
    tbPostTheBooks();
    $hindi = User::factory()->create(['locale' => 'hi']);
    $this->context->run($this->tenant, fn () => giveRole($hindi, 'accountant', $this->company));
    $words = json_decode((string) file_get_contents(lang_path('hi.json')), true);

    $this->actingAs($hindi)->get(route('ledgers.account', tbAccountId('sales')))->assertInertia(fn (Assert $page) => $page
        ->where('subject.name', $words['Sales'])
        ->where('subject.group', $words['Sales Accounts'])
        ->where('statement.lines.0.particulars.name', 'Ravi Kumar'));

    $this->actingAs($hindi)->get(route('trial-balance.index'))->assertInertia(fn (Assert $page) => $page
        ->where('book.natures.0.groups', fn ($groups) => collect($groups)->contains(
            fn (array $group): bool => collect($group['accounts'])->contains(fn (array $account): bool => $account['name'] === $words['Cash']),
        )));
});

it('refuses days the wrong way round, a day that isn’t one, and another company’s account', function () {
    $cash = tbAccountId('cash');

    $this->actingAs($this->accountant)->from(route('ledgers.account', $cash))
        ->get(route('ledgers.account', [$cash, 'from' => '2026-12-01', 'to' => '2026-11-01']))
        ->assertRedirect(route('ledgers.account', $cash));
    expect(sessionError('to'))->toBe('Choose an end date on or after the start date.');

    $this->actingAs($this->accountant)->from(route('ledgers.account', $cash))
        ->get(route('ledgers.account', [$cash, 'from' => '1/12/2026']))
        ->assertRedirect();
    expect(sessionError('from'))->toBe('Choose the start date from the calendar.');

    // Accounts held at another company only: not this one's books.
    $other = User::factory()->create();
    $this->context->run($this->tenant, function () use ($other): void {
        $second = app(CompanyService::class)->create($this->owner, ['name' => 'Asha Wholesale', 'state_code' => '27']);
        giveRole($other, 'accountant', $second);
    });

    $this->actingAs($other)->get(route('ledgers.account', $cash))->assertForbidden();
    $this->actingAs($other)->get(route('ledgers.party', [$this->customer->id, 'company' => $this->company->id]))->assertNotFound();
    $this->actingAs($this->cashier)->get(route('ledgers.account', $cash))->assertForbidden();
    $this->actingAs($this->cashier)->get(route('trial-balance.index'))->assertForbidden();
});

it('balances the trial balance, with last year’s profit as one row', function () {
    tbPostTheBooks();

    $response = assertMaxQueries(25, fn () => $this->actingAs($this->accountant)->get(route('trial-balance.index')));

    $response->assertOk()->assertInertia(function (Assert $page) {
        $page->component('accounting/trial-balance')
            ->where('book.as_on', '2026-12-10')
            ->where('book.year_start', '2026-04-01')
            // Sales 10,000 less rent 2,000 in 2025-26: a profit, a credit.
            ->where('book.earlier_profit', -800_000)
            ->where('book.debits', 6_200_000)
            ->where('book.credits', 6_200_000)
            ->where('book.balanced', true);

        $natures = collect($page->toArray()['props']['book']['natures'])->keyBy('key');
        $groups = fn (string $nature) => collect($natures[$nature]['groups'])->keyBy('name');

        expect($groups('asset')['Current Assets']['balance'])->toBe(6_100_000)
            ->and($groups('asset')['Current Assets']['depth'])->toBe(0)
            ->and($groups('asset')['Cash-in-hand']['depth'])->toBe(1)
            ->and($groups('asset')['Cash-in-hand']['accounts'])->toBe([['id' => tbAccountId('cash'), 'name' => 'Cash', 'balance' => 5_000_000]])
            ->and($groups('asset')['Sundry Debtors']['balance'])->toBe(1_100_000)
            ->and($groups('liability')['Capital Account']['balance'])->toBe(-5_000_000)
            ->and($groups('income')['Sales Accounts']['balance'])->toBe(-400_000)
            ->and($groups('expense')['Indirect Expenses']['balance'])->toBe(100_000);
    });

    // As on a day last year: no earlier year, and last year's sales.
    $this->actingAs($this->accountant)->get(route('trial-balance.index', ['as_on' => '2026-03-31']))->assertInertia(fn (Assert $page) => $page
        ->where('book.year_start', '2025-04-01')
        ->where('book.earlier_profit', 0)
        ->where('book.debits', 6_000_000)
        ->where('book.balanced', true));
});

it('checks every business’s companies at night, as each business, as the runtime role under FORCE row-level security', function () {
    // The runtime role: no superuser, no BYPASSRLS, not the owner of
    // companies, which has row-level security FORCEd. Without a business
    // on the session, it sees no company at all.
    $role = DB::selectOne('SELECT rolsuper, rolbypassrls FROM pg_catalog.pg_roles WHERE rolname = current_user');
    $table = DB::selectOne("SELECT c.relrowsecurity, c.relforcerowsecurity, pg_catalog.pg_get_userbyid(c.relowner) = current_user AS owned
        FROM pg_catalog.pg_class c WHERE c.oid = 'public.companies'::regclass");
    expect($role->rolsuper)->toBeFalse()
        ->and($role->rolbypassrls)->toBeFalse()
        ->and($table->relrowsecurity)->toBeTrue()
        ->and($table->relforcerowsecurity)->toBeTrue()
        ->and($table->owned)->toBeFalse();

    tbPostTheBooks();

    // A second business with two companies, one with a journal.
    $other = tenantWithRoles('Second shop');
    $admin = User::factory()->withTwoFactor()->create();
    $this->context->run($other, function () use ($admin): void {
        giveRole($admin, 'admin', owner: true);
        $first = app(CompanyService::class)->create($admin, ['name' => 'Gwalior Stores', 'state_code' => '23']);
        app(CompanyService::class)->create($admin, ['name' => 'Indore Stores', 'state_code' => '23']);
        app(PostingService::class)->post($admin, $first, new VoucherDraft('journal', 'journal_entry', (string) Str::uuid7(), '2026-12-05', [
            tbLine($first, 'rent', 50_000, 0),
            tbLine($first, 'cash', 0, 50_000),
        ], null, false));
    });

    expect($this->context->isInitialized())->toBeFalse()
        ->and(Company::query()->count())->toBe(0);
    Log::spy();

    $this->artisan('books:check')
        ->expectsOutputToContain('Checked 3 company trial balance(s) in 2 business(es); 0 problem(s).')
        ->assertSuccessful();

    Log::shouldNotHaveReceived('error');
    Log::shouldNotHaveReceived('critical');
    expect(TrialBalance::check(['debits' => 5, 'credits' => 4]))->toBeFalse();
});

it('fails at CRITICAL when it can’t put a business on the database session', function () {
    tbPostTheBooks();
    // As if nothing set app.tenant_id: row-level security would hide every
    // company, and a check that counted none would pass.
    config(['tenancy.bootstrappers' => [QueueTenancyBootstrapper::class]]);
    Log::spy();

    $this->artisan('books:check')
        ->expectsOutputToContain('Checked 0 company trial balance(s) in 1 business(es); 1 problem(s).')
        ->assertFailed();

    Log::shouldHaveReceived('critical')->once()
        ->withArgs(fn (string $message, array $context): bool => $context === ['tenant_id' => $this->tenant->id]);
});

it('refuses to anonymise a party with a balance, until it is settled', function () {
    tbPostTheBooks();
    $service = app(PartyService::class);

    $this->context->run($this->tenant, function () use ($service): void {
        expect(app(PartyBalances::class)->hasOpenBalance($this->customer))->toBeTrue()
            ->and(fn () => $service->anonymise($this->owner, $this->customer))->toThrow(InvalidArgumentException::class, 'This party has a balance.');

        // Ravi pays the 11,000 he owes.
        app(PostingService::class)->post($this->accountant, $this->company, new VoucherDraft('journal', 'journal_entry', (string) Str::uuid7(), '2026-12-09', [
            tbLine($this->company, 'cash', 1_100_000, 0),
            tbLine($this->company, 'customers', 0, 1_100_000, $this->customer),
        ], null, false));

        expect(app(PartyBalances::class)->hasOpenBalance($this->customer))->toBeFalse()
            ->and($service->anonymise($this->owner, $this->customer)->isAnonymised())->toBeTrue()
            ->and(Voucher::query()->count())->toBe(7);
    });
});

it('counts each company’s balance with a party on its own', function () {
    tbPostTheBooks();

    $this->context->run($this->tenant, function (): void {
        $second = app(CompanyService::class)->create($this->owner, ['name' => 'Asha Wholesale', 'state_code' => '27']);
        giveRole($this->accountant, 'accountant', $second);

        // Settled here, owed there: still a balance.
        app(PostingService::class)->post($this->accountant, $this->company, new VoucherDraft('journal', 'journal_entry', (string) Str::uuid7(), '2026-12-09', [
            tbLine($this->company, 'cash', 1_100_000, 0),
            tbLine($this->company, 'customers', 0, 1_100_000, $this->customer),
        ], null, false));
        app(PostingService::class)->post($this->accountant, $second, new VoucherDraft('journal', 'journal_entry', (string) Str::uuid7(), '2026-12-09', [
            tbLine($second, 'customers', 50_000, 0, $this->customer),
            tbLine($second, 'sales', 0, 50_000),
        ], null, false));

        expect(app(PartyBalances::class)->hasOpenBalance($this->customer))->toBeTrue();
    });
});
