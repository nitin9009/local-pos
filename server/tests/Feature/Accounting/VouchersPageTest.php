<?php

declare(strict_types=1);

use App\Accounting\DraftLine;
use App\Accounting\FinancialYears;
use App\Accounting\PostingService;
use App\Accounting\VoucherDraft;
use App\Business\CompanyService;
use App\Models\Account;
use App\Models\Company;
use App\Models\User;
use App\Models\Voucher;
use App\Parties\PartyService;
use App\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;

/*
 * Accounts → Vouchers (ADR 0031 §5): the list, one voucher, a journal,
 * opening balances and a reversal, through the pages.
 */

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-10 12:00', 'Asia/Kolkata'));

    $this->tenant = tenantWithRoles('Voucher shop');
    $this->context = app(TenantContext::class);
    $this->owner = User::factory()->withTwoFactor()->create();
    $this->accountant = User::factory()->create(['name' => 'Kiran Accountant']);
    $this->cashier = User::factory()->create();

    [$this->company, $this->customer] = $this->context->run($this->tenant, function (): array {
        giveRole($this->owner, 'admin', owner: true);
        $company = app(CompanyService::class)->create($this->owner, ['name' => 'Asha Stores', 'state_code' => '27']);
        giveRole($this->accountant, 'accountant', $company);
        giveRole($this->cashier, 'cashier', $company);
        $customer = app(PartyService::class)->create($this->owner, ['name' => 'Ravi Kumar', 'is_customer' => true, 'is_supplier' => false, 'registration_type' => 'consumer']);

        return [$company, $customer];
    });
});

function pageAccount(Company $company, string $key): string
{
    return app(TenantContext::class)->run(test()->tenant, fn (): string => Account::query()->where('company_id', $company->id)->where('system_key', $key)->value('id'));
}

/** @return array<string, mixed> */
function journalForm(Company $company, array $lines, array $overrides = []): array
{
    return [
        'company_id' => $company->id,
        'entry_id' => (string) Str::uuid7(),
        'document_date' => '2026-12-01',
        'narration' => 'Cash deposited',
        'lines' => $lines,
        ...$overrides,
    ];
}

it('posts a journal from the page, shows it, lists it and reverses it', function () {
    $cash = pageAccount($this->company, 'cash');
    $customers = pageAccount($this->company, 'customers');

    $this->actingAs($this->accountant)->get(route('journals.create'))->assertOk()->assertInertia(fn (Assert $page) => $page
        ->component('accounting/voucher-form')
        ->where('kind', 'journal')
        ->where('book.company_id', $this->company->id)
        ->where('book.begin_on', '2026-04-01')
        ->where('book.accounts', fn ($accounts) => collect($accounts)->contains(fn (array $account): bool => $account['id'] === $customers && $account['party'] === 'customer'))
        ->has('entryId')
        ->missing('partyLookup'));

    $form = journalForm($this->company, [
        ['account_id' => $cash, 'debit' => '1,250.50', 'credit' => ''],
        ['account_id' => $customers, 'party_id' => $this->customer->id, 'debit' => '', 'credit' => '1250.5'],
    ]);
    $response = $this->from(route('journals.create'))->post(route('journals.store'), $form);
    $voucher = $this->context->run($this->tenant, fn (): Voucher => Voucher::query()->sole());

    $response->assertSessionHasNoErrors()->assertRedirect(route('vouchers.show', $voucher->id));
    expect($voucher->total_paise)->toBe(125050)
        ->and($voucher->source_id)->toBe($form['entry_id']);

    // Sent twice: posted once, and the same voucher shown.
    $this->from(route('journals.create'))->post(route('journals.store'), $form)->assertRedirect(route('vouchers.show', $voucher->id));
    expect($this->context->run($this->tenant, fn (): int => Voucher::query()->count()))->toBe(1);

    $this->get(route('vouchers.show', $voucher->id))->assertOk()->assertInertia(fn (Assert $page) => $page
        ->component('accounting/voucher')
        ->where('voucher.number', 'JV/26-27/00001')
        ->where('voucher.posted_by', 'Kiran Accountant')
        ->where('voucher.lines.1.party', 'Ravi Kumar')
        ->where('voucher.lines.0.debit_paise', 125050)
        ->where('canReverse', true)
        // Reversed in its own period: the day it was posted, which is open.
        ->where('reverseDefaults', ['date' => '2026-12-01', 'first_open_day' => false, 'locked_through' => null]));

    $this->get(route('vouchers.index'))->assertOk()->assertInertia(fn (Assert $page) => $page
        ->component('accounting/vouchers')
        ->where('book.canPost', true)
        ->has('book.vouchers', 1)
        ->where('book.vouchers.0.reversed', false));

    $this->from(route('vouchers.show', $voucher->id))->post(route('vouchers.reverse', $voucher->id), ['date' => '2026-12-05', 'reason' => 'Wrong customer'])
        ->assertSessionHasNoErrors();
    $this->get(route('vouchers.index'))->assertInertia(fn (Assert $page) => $page
        ->has('book.vouchers', 2)
        ->where('book.vouchers.0.kind', 'reversal')
        ->where('book.vouchers.1.reversed', true));
    $this->get(route('vouchers.show', $voucher->id))->assertInertia(fn (Assert $page) => $page
        ->where('voucher.reversal.number', 'RV/26-27/00001')
        ->where('canReverse', false));
});

it('shows each refusal by its field', function () {
    $cash = pageAccount($this->company, 'cash');
    $customers = pageAccount($this->company, 'customers');

    $this->actingAs($this->accountant)->from(route('journals.create'))->post(route('journals.store'), journalForm($this->company, [
        ['account_id' => $cash, 'debit' => '12.345'],
        ['account_id' => $customers, 'credit' => '100'],
    ]))->assertSessionHasErrors(['lines.0.debit']);

    $this->from(route('journals.create'))->post(route('journals.store'), journalForm($this->company, [
        ['account_id' => $cash, 'debit' => '100'],
        ['account_id' => $customers, 'credit' => '100'],
    ]))->assertSessionHasErrors(['lines.1.party_id']);
    expect(sessionError('lines.1.party_id'))->toBe('Choose the customer.');

    $this->from(route('journals.create'))->post(route('journals.store'), journalForm($this->company, [
        ['account_id' => $cash, 'debit' => '100'],
        ['account_id' => pageAccount($this->company, 'sales'), 'credit' => '90'],
    ]))->assertSessionHasErrors(['lines']);
    expect(sessionError('lines'))->toBe('Debits and credits must be equal. They differ by ₹10.');

    expect($this->context->run($this->tenant, fn (): int => Voucher::query()->count()))->toBe(0);
});

it('posts opening balances from the page', function () {
    $this->actingAs($this->accountant)->get(route('opening-balances.create'))->assertOk()->assertInertia(fn (Assert $page) => $page
        ->where('kind', 'opening')
        // No income or expenses, and no stock: opening stock comes from the stock ledger.
        ->where('book.accounts', fn ($accounts) => ! collect($accounts)->contains(fn (array $account): bool => in_array($account['id'], [pageAccount($this->company, 'sales'), pageAccount($this->company, 'stock')], true))));

    $this->from(route('opening-balances.create'))->post(route('opening-balances.store'), [
        'company_id' => $this->company->id,
        'entry_id' => (string) Str::uuid7(),
        'lines' => [['account_id' => pageAccount($this->company, 'cash'), 'debit' => '5000']],
    ])->assertSessionHasNoErrors();

    $voucher = $this->context->run($this->tenant, fn (): Voucher => Voucher::query()->sole());
    expect($voucher->kind)->toBe('opening')
        ->and($voucher->number)->toBe('OB/26-27/00001')
        ->and($voucher->line_count)->toBe(2);
});

it('finds customers for a line by a partial reload', function () {
    $version = $this->actingAs($this->accountant)->get(route('journals.create'))->viewData('page')['version'];

    $this->withHeaders([
        'X-Inertia' => 'true',
        'X-Inertia-Version' => (string) $version,
        'X-Inertia-Partial-Component' => 'accounting/voucher-form',
        'X-Inertia-Partial-Data' => 'partyLookup',
    ])
        ->get(route('journals.create', ['party_search' => 'ravi', 'party_kind' => 'customer']))
        ->assertOk()
        ->assertJsonPath('props.partyLookup.parties.0.name', 'Ravi Kumar')
        ->assertJsonPath('props.partyLookup.parties.0.id', $this->customer->id)
        ->assertJsonMissingPath('props.partyLookup.parties.0.phone');
});

it('keeps the pages to those who may see or post to the books', function () {
    $this->actingAs($this->cashier)->get(route('vouchers.index'))->assertForbidden();
    $this->actingAs($this->cashier)->get(route('journals.create'))->assertForbidden();
    $this->actingAs($this->cashier)->post(route('journals.store'), journalForm($this->company, []))->assertForbidden();

    // An Accountant of one company sees no voucher of another.
    $voucher = $this->context->run($this->tenant, function (): Voucher {
        $other = app(CompanyService::class)->create($this->owner, ['name' => 'Other Stores', 'state_code' => '27']);
        $cash = Account::query()->where('company_id', $other->id)->where('system_key', 'cash')->value('id');
        $sales = Account::query()->where('company_id', $other->id)->where('system_key', 'sales')->value('id');

        return app(PostingService::class)->post($this->owner, $other, new VoucherDraft('journal', 'journal_entry', (string) Str::uuid7(), '2026-12-01', [
            new DraftLine($cash, 100, 0),
            new DraftLine($sales, 0, 100),
        ]));
    });

    $this->actingAs($this->accountant)->get(route('vouchers.show', $voucher->id))->assertForbidden();
    $this->actingAs($this->accountant)->post(route('vouchers.reverse', $voucher->id), ['date' => '2026-12-05', 'reason' => 'Not mine'])->assertSessionHasErrors('reversal');
    expect($this->context->run($this->tenant, fn (): int => Voucher::query()->where('kind', 'reversal')->count()))->toBe(0);
});

it('lists a page of vouchers in a fixed number of queries', function () {
    $this->context->run($this->tenant, function () {
        $cash = Account::query()->where('company_id', $this->company->id)->where('system_key', 'cash')->value('id');
        $sales = Account::query()->where('company_id', $this->company->id)->where('system_key', 'sales')->value('id');

        foreach (range(1, 6) as $i) {
            app(PostingService::class)->post($this->accountant, $this->company, new VoucherDraft('journal', 'journal_entry', (string) Str::uuid7(), '2026-12-01', [
                new DraftLine($cash, 100 * $i, 0),
                new DraftLine($sales, 0, 100 * $i),
            ]));
        }
    });

    $this->actingAs($this->accountant)->get(route('vouchers.index'))->assertOk();
    $count = function (): int {
        $queries = 0;
        DB::listen(function () use (&$queries): void {
            $queries++;
        });
        $this->get(route('vouchers.index'))->assertOk();

        return $queries;
    };
    $before = $count();

    $this->context->run($this->tenant, function () {
        $cash = Account::query()->where('company_id', $this->company->id)->where('system_key', 'cash')->value('id');
        $sales = Account::query()->where('company_id', $this->company->id)->where('system_key', 'sales')->value('id');
        app(PostingService::class)->post($this->accountant, $this->company, new VoucherDraft('journal', 'journal_entry', (string) Str::uuid7(), '2026-12-02', [
            new DraftLine($cash, 100, 0),
            new DraftLine($sales, 0, 100),
        ]));
    });

    expect($count())->toBe($before);
});

it('never names a party in the audit log', function () {
    $this->actingAs($this->accountant)->from(route('journals.create'))->post(route('journals.store'), journalForm($this->company, [
        ['account_id' => pageAccount($this->company, 'cash'), 'debit' => '10'],
        ['account_id' => pageAccount($this->company, 'customers'), 'party_id' => $this->customer->id, 'credit' => '10'],
    ]))->assertSessionHasNoErrors();

    $values = $this->context->run($this->tenant, fn () => DB::table('audit_log')->where('action', 'voucher.posted')->value('new_values'));
    expect((string) $values)->not->toContain('Ravi')
        ->and((string) $values)->toContain($this->customer->id);
});

it('keeps a reversal on the voucher’s own date, with the first-open-day box ticked, when that day is locked', function () {
    $voucher = $this->context->run($this->tenant, function (): Voucher {
        $voucher = app(PostingService::class)->post($this->accountant, $this->company, new VoucherDraft('journal', 'journal_entry', (string) Str::uuid7(), '2026-12-01', [
            new DraftLine(pageAccount($this->company, 'cash'), 100, 0),
            new DraftLine(pageAccount($this->company, 'sales'), 0, 100),
        ]));
        app(FinancialYears::class)->lock($this->owner, $this->company, '2026-12-05');

        return $voucher;
    });

    $this->actingAs($this->accountant)->get(route('vouchers.show', $voucher->id))->assertInertia(fn (Assert $page) => $page
        ->where('reverseDefaults', ['date' => '2026-12-01', 'first_open_day' => true, 'locked_through' => '2026-12-05']));

    // Sent as offered: dated in the corrected period, entered on the first open day.
    $this->post(route('vouchers.reverse', $voucher->id), ['date' => '2026-12-01', 'reason' => 'Wrong account', 'first_open_day' => '1'])->assertSessionHasNoErrors();
    $reversal = $this->context->run($this->tenant, fn (): Voucher => Voucher::query()->where('kind', 'reversal')->sole());
    expect($reversal->document_date->toDateString())->toBe('2026-12-01')
        ->and($reversal->posting_date->toDateString())->toBe('2026-12-06')
        ->and($reversal->reported_late)->toBeTrue();
});

it('shows built-in account and group names in the reader’s language', function () {
    $this->accountant->forceFill(['locale' => 'hi'])->save();
    $voucher = $this->context->run($this->tenant, fn (): Voucher => app(PostingService::class)->post($this->accountant, $this->company, new VoucherDraft('journal', 'journal_entry', (string) Str::uuid7(), '2026-12-01', [
        new DraftLine(pageAccount($this->company, 'cash'), 100, 0),
        new DraftLine(pageAccount($this->company, 'sales'), 0, 100),
    ])));
    $hindi = json_decode((string) file_get_contents(lang_path('hi.json')), true);

    $this->actingAs($this->accountant)->get(route('vouchers.show', $voucher->id))->assertInertia(fn (Assert $page) => $page
        ->where('voucher.lines.0.account', $hindi['Cash'])
        ->where('voucher.lines.1.account', $hindi['Sales']));
    $this->get(route('journals.create'))->assertInertia(fn (Assert $page) => $page
        ->where('book.accounts', fn ($accounts) => collect($accounts)->contains(fn (array $account): bool => $account['name'] === $hindi['Sales'] && $account['group'] === $hindi['Sales Accounts'])));
});
