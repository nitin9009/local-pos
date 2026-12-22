<?php

declare(strict_types=1);

use App\Accounting\AccountService;
use App\Accounting\DraftLine;
use App\Accounting\FinancialYears;
use App\Accounting\Ledgers;
use App\Accounting\PostingConflict;
use App\Accounting\PostingService;
use App\Accounting\VoucherDraft;
use App\Business\CompanyService;
use App\Models\Account;
use App\Models\Company;
use App\Models\FinancialYear;
use App\Models\Party;
use App\Models\SupportElevation;
use App\Models\SupportSession;
use App\Models\User;
use App\Models\Voucher;
use App\Models\VoucherLine;
use App\Parties\PartyService;
use App\Support\FieldErrors;
use App\SupportAccess\SupportContext;
use App\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;

/*
 * The Posting Service and the database's own checks on the books
 * (ADR 0031 §5): balanced, numbered, audited, posted once, into open days
 * only, parties on party lines only, reversed at most once, never changed,
 * and never by support.
 */

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-10 12:00', 'Asia/Kolkata'));

    $this->tenant = tenantWithRoles('Posting shop');
    $this->context = app(TenantContext::class);
    $this->owner = User::factory()->withTwoFactor()->create();
    $this->admin = User::factory()->withTwoFactor()->create();
    $this->accountant = User::factory()->create();
    $this->posting = app(PostingService::class);

    [$this->company, $this->customer] = $this->context->run($this->tenant, function (): array {
        giveRole($this->owner, 'admin', owner: true);
        giveRole($this->admin, 'admin');
        $company = app(CompanyService::class)->create($this->admin, ['name' => 'Asha Stores', 'state_code' => '27']);
        giveRole($this->accountant, 'accountant', $company);
        $customer = app(PartyService::class)->create($this->admin, ['name' => 'Ravi Kumar', 'is_customer' => true, 'is_supplier' => false, 'registration_type' => 'consumer']);

        return [$company, $customer];
    });
});

function ledger(Company $company, string $key): Account
{
    return Account::query()->where('company_id', $company->id)->where('system_key', $key)->firstOrFail();
}

function line(Company $company, string $key, int $debit, int $credit, ?Party $party = null): DraftLine
{
    return new DraftLine(ledger($company, $key)->id, $debit, $credit, $party?->id);
}

/**
 * @param  list<DraftLine>  $lines
 */
function journal(array $lines, string $date = '2026-12-01', ?string $entry = null, bool $late = false, ?string $narration = 'Cash deposited'): VoucherDraft
{
    return new VoucherDraft('journal', 'journal_entry', $entry ?? (string) Str::uuid7(), $date, $lines, $narration, $late);
}

/** Cash to sales, ₹100. */
function cashSale(Company $company, ?string $entry = null, string $date = '2026-12-01', bool $late = false): VoucherDraft
{
    return journal([line($company, 'cash', 10000, 0), line($company, 'sales', 0, 10000)], $date, $entry, $late);
}

/** @return list<string> the fields refused */
function postingRefusals(Closure $change): array
{
    try {
        $change();
    } catch (FieldErrors $e) {
        return array_keys($e->errors);
    }

    return [];
}

/**
 * A voucher written straight into the tables, past the service, as the
 * runtime user: what the database alone allows.
 *
 * @param  list<array{string, int, int, string|null}>  $lines  account ID, debit, credit, party ID
 * @param  array<string, mixed>  $overrides
 */
function rawVoucher(Company $company, array $lines, array $overrides = []): string
{
    $id = (string) Str::uuid7();
    $now = now();
    $total = array_sum(array_map(fn (array $line): int => $line[1], $lines));
    $date = $overrides['posting_date'] ?? '2026-12-01';

    DB::table('vouchers')->insert([
        'id' => $id,
        'tenant_id' => $company->tenant_id,
        'company_id' => $company->id,
        'financial_year_id' => FinancialYear::query()->where('company_id', $company->id)->value('id'),
        'kind' => 'journal',
        'number' => 'T/'.substr($id, -8),
        'document_date' => $date,
        'posting_date' => $date,
        'reported_late' => false,
        'source_type' => 'journal_entry',
        'source_id' => (string) Str::uuid7(),
        'action' => 'post',
        'content_hash' => str_repeat('a', 64),
        'line_count' => count($lines),
        'stock_move_count' => 0,
        'total_paise' => $total,
        'posted_at' => $now,
        'created_at' => $now,
        'updated_at' => $now,
        ...$overrides,
    ]);

    foreach ($lines as $i => [$account, $debit, $credit, $party]) {
        DB::table('voucher_lines')->insert([
            'id' => (string) Str::uuid7(),
            'tenant_id' => $company->tenant_id,
            'company_id' => $company->id,
            'voucher_id' => $id,
            'line_no' => $i + 1,
            'posting_date' => $date,
            'account_id' => $account,
            'party_id' => $party,
            'debit_paise' => $debit,
            'credit_paise' => $credit,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
    }

    return $id;
}

function checkBalancesNow(): void
{
    DB::statement('SET CONSTRAINTS public.vouchers_balanced, public.voucher_lines_balanced IMMEDIATE');
}

it('posts a balanced journal with its number, both dates, its lines and an audit entry', function () {
    $this->context->run($this->tenant, function () {
        $voucher = $this->posting->post($this->accountant, $this->company, cashSale($this->company));
        $second = $this->posting->post($this->accountant, $this->company, cashSale($this->company));

        expect($voucher->number)->toBe('JV/26-27/00001')
            ->and($second->number)->toBe('JV/26-27/00002')
            ->and($voucher->kind)->toBe('journal')
            ->and($voucher->document_date->toDateString())->toBe('2026-12-01')
            ->and($voucher->posting_date->toDateString())->toBe('2026-12-01')
            ->and($voucher->reported_late)->toBeFalse()
            ->and($voucher->line_count)->toBe(2)
            ->and($voucher->total_paise)->toBe(10000)
            ->and($voucher->posted_by)->toBe($this->accountant->id)
            ->and($voucher->lines()->get()->map(fn (VoucherLine $line): array => [$line->line_no, $line->debit_paise, $line->credit_paise, $line->posting_date->toDateString()])->all())
            ->toBe([[1, 10000, 0, '2026-12-01'], [2, 0, 10000, '2026-12-01']])
            ->and(DB::table('document_numbers')->where('doc_type', 'journal_voucher')->orderBy('number')->pluck('number')->all())->toBe(['JV/26-27/00001', 'JV/26-27/00002']);

        $audit = DB::table('audit_log')->where('action', 'voucher.posted')->where('subject_id', $voucher->id)->sole();
        $new = json_decode((string) $audit->new_values, true);
        expect($new['number'])->toBe('JV/26-27/00001')
            ->and($new['lines'])->toHaveCount(2)
            ->and($audit->actor_type)->toBe('user');
    });
});

it('refuses an unbalanced journal, an empty line and a line with both sides, by their fields', function () {
    $this->context->run($this->tenant, function () {
        expect(postingRefusals(fn () => $this->posting->post($this->accountant, $this->company, journal([line($this->company, 'cash', 10000, 0), line($this->company, 'sales', 0, 9000)]))))->toBe(['lines'])
            ->and(postingRefusals(fn () => $this->posting->post($this->accountant, $this->company, journal([line($this->company, 'cash', 10000, 0), new DraftLine('', 0, 0)]))))->toBe(['lines.1.debit'])
            ->and(postingRefusals(fn () => $this->posting->post($this->accountant, $this->company, journal([line($this->company, 'cash', 100, 100), line($this->company, 'sales', 0, 0)]))))->toBe(['lines.0.debit', 'lines.1.debit'])
            ->and(Voucher::query()->count())->toBe(0);
    });
});

it('has the database refuse a voucher that doesn’t balance, or whose line count is wrong', function () {
    $this->context->run($this->tenant, function () {
        $cash = ledger($this->company, 'cash')->id;
        $sales = ledger($this->company, 'sales')->id;

        expectSqlState('23514', function () use ($cash, $sales) {
            rawVoucher($this->company, [[$cash, 10000, 0, null], [$sales, 0, 9000, null]], ['total_paise' => 10000]);
            checkBalancesNow();
        });
        expectSqlState('23514', function () use ($cash, $sales) {
            rawVoucher($this->company, [[$cash, 10000, 0, null], [$sales, 0, 10000, null]], ['line_count' => 3]);
            checkBalancesNow();
        });

        // A balanced one passes the same check.
        DB::transaction(function () use ($cash, $sales) {
            rawVoucher($this->company, [[$cash, 10000, 0, null], [$sales, 0, 10000, null]]);
            checkBalancesNow();
        });
    });
});

it('has the balance check fail closed when no business is set', function () {
    $this->context->run($this->tenant, function () {
        $cash = ledger($this->company, 'cash')->id;
        $sales = ledger($this->company, 'sales')->id;

        expectSqlState('23514', function () use ($cash, $sales) {
            rawVoucher($this->company, [[$cash, 10000, 0, null], [$sales, 0, 10000, null]]);
            // The rows are hidden now: the check can't see them, so it refuses.
            DB::select("SELECT set_config('app.tenant_id', '', true)");
            checkBalancesNow();
        });
    });
});

it('has the database refuse a line on another company’s account, a year of another company, and a line on neither debit nor credit', function () {
    $this->context->run($this->tenant, function () {
        $other = app(CompanyService::class)->create($this->admin, ['name' => 'Other Stores', 'state_code' => '27']);
        $cash = ledger($this->company, 'cash')->id;

        // The triggers look for them in the voucher's own company, find nothing, and refuse.
        expectSqlState('23514', fn () => rawVoucher($this->company, [[$cash, 100, 0, null], [ledger($other, 'sales')->id, 0, 100, null]]));
        expectSqlState('23514', fn () => rawVoucher($this->company, [[$cash, 100, 0, null], [ledger($this->company, 'sales')->id, 0, 100, null]], [
            'financial_year_id' => FinancialYear::query()->where('company_id', $other->id)->value('id'),
        ]));
        expectSqlState('23514', fn () => rawVoucher($this->company, [[$cash, 100, 0, null], [ledger($this->company, 'sales')->id, 0, 0, null]]));
    });
});

it('lets nothing posted change or go, for the runtime user, with the database’s own triggers in place', function () {
    $this->context->run($this->tenant, function () {
        $voucher = $this->posting->post($this->accountant, $this->company, cashSale($this->company));

        expectSqlState('42501', fn () => DB::table('vouchers')->where('id', $voucher->id)->update(['narration' => 'Changed']));
        expectSqlState('42501', fn () => DB::table('voucher_lines')->where('voucher_id', $voucher->id)->update(['debit_paise' => 1]));
        expectSqlState('42501', fn () => DB::table('voucher_lines')->where('voucher_id', $voucher->id)->delete());
        expectSqlState('42501', fn () => DB::table('vouchers')->where('id', $voucher->id)->delete());
        expect(fn () => $voucher->forceFill(['narration' => 'Changed'])->save())->toThrow(LogicException::class);

        $triggers = array_map(fn (object $row): string => (string) $row->tgname, DB::select(<<<'SQL'
            SELECT t.tgname FROM pg_catalog.pg_trigger t
            JOIN pg_catalog.pg_class c ON c.oid = t.tgrelid
            WHERE c.relname IN ('vouchers', 'voucher_lines') AND NOT t.tgisinternal
            SQL));
        sort($triggers);
        expect($triggers)->toBe(['guard_delete', 'guard_delete', 'guard_truncate', 'guard_truncate', 'voucher_lines_balanced', 'voucher_lines_immutable', 'voucher_lines_party', 'vouchers_balanced', 'vouchers_immutable', 'vouchers_open_period', 'vouchers_stock_value']);
    });
});

it('has the database refuse a voucher without its stock move count (contract step, ADR 0032)', function () {
    $this->context->run($this->tenant, function () {
        $cash = ledger($this->company, 'cash')->id;
        $sales = ledger($this->company, 'sales')->id;

        expectSqlState('23502', fn () => rawVoucher($this->company, [[$cash, 100, 0, null], [$sales, 0, 100, null]], ['stock_move_count' => null]));
    });
});

it('posts the same entry once: the same content returns the first voucher, different content is refused and audited', function () {
    $this->context->run($this->tenant, function () {
        $entry = (string) Str::uuid7();
        $first = $this->posting->post($this->accountant, $this->company, cashSale($this->company, $entry));
        $again = $this->posting->post($this->accountant, $this->company, cashSale($this->company, $entry));

        expect($again->id)->toBe($first->id)
            ->and(Voucher::query()->count())->toBe(1)
            ->and(DB::table('audit_log')->where('action', 'voucher.posted')->count())->toBe(1);

        $changed = journal([line($this->company, 'cash', 20000, 0), line($this->company, 'sales', 0, 20000)], entry: $entry);
        expect(fn () => $this->posting->post($this->accountant, $this->company, $changed))
            ->toThrow(PostingConflict::class, 'This entry was posted already, as JV/26-27/00001, with different lines.');
        expect(Voucher::query()->count())->toBe(1)
            ->and(DB::table('audit_log')->where('action', 'voucher.repost_refused')->where('subject_id', $first->id)->count())->toBe(1);

        // The key itself, in the database.
        expectSqlState('23505', fn () => rawVoucher($this->company, [[ledger($this->company, 'cash')->id, 100, 0, null], [ledger($this->company, 'sales')->id, 0, 100, null]], [
            'source_id' => $entry,
        ]));
    });
});

it('refuses a locked day, or posts on the first open day marked as reported late', function () {
    $this->context->run($this->tenant, fn () => app(FinancialYears::class)->lock($this->admin, $this->company, '2026-11-30'));

    $this->context->run($this->tenant, function () {
        $company = Company::query()->findOrFail($this->company->id);

        expect(postingRefusals(fn () => $this->posting->post($this->accountant, $company, cashSale($company, date: '2026-11-15'))))->toBe(['document_date']);

        $late = $this->posting->post($this->accountant, $company, cashSale($company, date: '2026-11-15', late: true));
        expect($late->document_date->toDateString())->toBe('2026-11-15')
            ->and($late->posting_date->toDateString())->toBe('2026-12-01')
            ->and($late->reported_late)->toBeTrue()
            ->and($late->lines()->first()?->posting_date->toDateString())->toBe('2026-12-01');

        // An open day stays as it is, even when late posting is allowed.
        $onTime = $this->posting->post($this->accountant, $company, cashSale($company, date: '2026-12-05', late: true));
        expect($onTime->posting_date->toDateString())->toBe('2026-12-05')
            ->and($onTime->reported_late)->toBeFalse();

        // Before the books begin, or where no year is open: refused, late or not.
        expect(postingRefusals(fn () => $this->posting->post($this->accountant, $company, cashSale($company, date: '2026-03-31', late: true))))->toBe(['document_date'])
            ->and(postingRefusals(fn () => $this->posting->post($this->accountant, $company, cashSale($company, date: '2027-04-01'))))->toBe(['document_date']);

        // The database refuses a locked posting day too, and dates that don't agree with the flag.
        $cash = ledger($company, 'cash')->id;
        $sales = ledger($company, 'sales')->id;
        expectSqlState('23514', fn () => rawVoucher($company, [[$cash, 100, 0, null], [$sales, 0, 100, null]], ['posting_date' => '2026-11-15', 'document_date' => '2026-11-15']));
        expectSqlState('23514', fn () => rawVoucher($company, [[$cash, 100, 0, null], [$sales, 0, 100, null]], ['document_date' => '2026-11-15']));
    });
});

it('names a party on customer and supplier lines, and on no others', function () {
    $this->context->run($this->tenant, function () {
        $receipt = fn (?Party $party, string $key = 'customers') => journal([line($this->company, 'cash', 5000, 0), line($this->company, $key, 0, 5000, $party)]);

        expect(postingRefusals(fn () => $this->posting->post($this->accountant, $this->company, $receipt(null))))->toBe(['lines.1.party_id'])
            ->and(postingRefusals(fn () => $this->posting->post($this->accountant, $this->company, $receipt($this->customer, 'sales'))))->toBe(['lines.1.party_id'])
            ->and(postingRefusals(fn () => $this->posting->post($this->accountant, $this->company, $receipt($this->customer, 'suppliers'))))->toBe(['lines.1.party_id']);

        $voucher = $this->posting->post($this->accountant, $this->company, $receipt($this->customer));
        expect($voucher->lines()->pluck('party_id')->all())->toBe([null, $this->customer->id]);

        $cash = ledger($this->company, 'cash')->id;
        expectSqlState('23514', fn () => rawVoucher($this->company, [[$cash, 100, 0, null], [ledger($this->company, 'customers')->id, 0, 100, null]]));
        expectSqlState('23514', fn () => rawVoucher($this->company, [[$cash, 100, 0, $this->customer->id], [ledger($this->company, 'sales')->id, 0, 100, null]]));
    });
});

it('reverses a voucher once, with its mirror image, and never reverses a reversal', function () {
    $this->context->run($this->tenant, function () {
        $original = $this->posting->post($this->accountant, $this->company, journal([line($this->company, 'cash', 5000, 0), line($this->company, 'customers', 0, 5000, $this->customer)]));
        $reversal = $this->posting->reverse($this->accountant, $original, '2026-12-05', 'Entered twice');

        expect($reversal->number)->toBe('RV/26-27/00001')
            ->and($reversal->kind)->toBe('reversal')
            ->and($reversal->reverses_voucher_id)->toBe($original->id)
            ->and($reversal->narration)->toBe('Entered twice')
            ->and($reversal->lines()->get()->map(fn (VoucherLine $line): array => [$line->debit_paise, $line->credit_paise, $line->party_id])->all())
            ->toBe([[0, 5000, null], [5000, 0, $this->customer->id]])
            ->and(DB::table('audit_log')->where('action', 'voucher.reversed')->where('subject_id', $reversal->id)->count())->toBe(1);

        // Sent again: the same reversal. Anything else: refused.
        expect($this->posting->reverse($this->accountant, $original, '2026-12-05', 'Entered twice')->id)->toBe($reversal->id)
            ->and(fn () => $this->posting->reverse($this->accountant, $original, '2026-12-06', 'Entered twice'))->toThrow(InvalidArgumentException::class, 'This voucher was reversed already, by RV/26-27/00001.')
            ->and(fn () => $this->posting->reverse($this->accountant, $reversal, '2026-12-06', 'Undo'))->toThrow(InvalidArgumentException::class, 'A reversal can’t be reversed.');

        $other = $this->posting->post($this->accountant, $this->company, cashSale($this->company, date: '2026-12-08'));
        expect(postingRefusals(fn () => $this->posting->reverse($this->accountant, $other, '2026-12-07', 'Too early')))->toBe(['date'])
            ->and(postingRefusals(fn () => $this->posting->reverse($this->accountant, $other, '2026-12-08', ' ')))->toBe(['reason']);

        // The database: one reversal per voucher, never of a reversal.
        $cash = ledger($this->company, 'cash')->id;
        $sales = ledger($this->company, 'sales')->id;
        expectSqlState('23505', fn () => rawVoucher($this->company, [[$cash, 100, 0, null], [$sales, 0, 100, null]], ['kind' => 'reversal', 'action' => 'reverse', 'reverses_voucher_id' => $original->id]));
        expectSqlState('23514', fn () => rawVoucher($this->company, [[$cash, 100, 0, null], [$sales, 0, 100, null]], ['kind' => 'reversal', 'action' => 'reverse', 'reverses_voucher_id' => $reversal->id]));
    });
});

it('posts opening balances on the day the books begin, with the difference in the opening difference account', function () {
    $this->context->run($this->tenant, function () {
        $voucher = $this->posting->post($this->accountant, $this->company, new VoucherDraft('opening', 'opening_entry', (string) Str::uuid7(), '', [
            line($this->company, 'cash', 50000, 0),
            line($this->company, 'customers', 12000, 0, $this->customer),
            line($this->company, 'card_clearing', 30000, 0),
        ]));

        $difference = ledger($this->company, 'opening_difference')->id;
        expect($voucher->number)->toBe('OB/26-27/00001')
            ->and($voucher->document_date->toDateString())->toBe('2026-04-01')
            ->and($voucher->posting_date->toDateString())->toBe('2026-04-01')
            ->and($voucher->total_paise)->toBe(92000)
            ->and($voucher->lines()->get()->map(fn (VoucherLine $line): array => [$line->account_id === $difference, $line->debit_paise, $line->credit_paise])->last())
            ->toBe([true, 0, 92000]);

        // Assets and liabilities only, never the difference account itself,
        // and never stock, which comes from the stock ledger.
        expect(postingRefusals(fn () => $this->posting->post($this->accountant, $this->company, new VoucherDraft('opening', 'opening_entry', (string) Str::uuid7(), '', [
            line($this->company, 'sales', 0, 1000),
            line($this->company, 'opening_difference', 1000, 0),
            line($this->company, 'stock', 5000, 0),
        ]))))->toEqualCanonicalizing(['lines.0.account_id', 'lines.1.account_id', 'lines.2.account_id']);

        // The day the books begin is fixed from now on.
        expect(postingRefusals(fn () => app(FinancialYears::class)->changeBegin($this->admin, $this->company, '2026-05-01')))->toBe(['books_begin_on']);
    });
});

it('refuses to archive an account with a balance, and archives it once the balance is zero', function () {
    $this->context->run($this->tenant, function () {
        $accounts = app(AccountService::class);
        $rent = $accounts->create($this->accountant, $this->company, ledger($this->company, 'round_off')->group_id, 'Shop rent');
        $voucher = $this->posting->post($this->accountant, $this->company, journal([new DraftLine($rent->id, 2500000, 0), line($this->company, 'cash', 0, 2500000)]));

        expect(fn () => $accounts->archive($this->accountant, $rent))->toThrow(InvalidArgumentException::class, 'This account has a balance.');

        $this->posting->reverse($this->accountant, $voucher, '2026-12-02', 'Wrong account');
        expect($accounts->archive($this->accountant, Account::query()->findOrFail($rent->id))->isArchived())->toBeTrue();

        // An archived account takes no new postings.
        expect(postingRefusals(fn () => $this->posting->post($this->accountant, $this->company, journal([new DraftLine($rent->id, 100, 0), line($this->company, 'cash', 0, 100)]))))->toBe(['lines.0.account_id']);
    });
});

it('never posts or reverses for support access, even with write access approved and the permission held', function () {
    $superAdmin = User::factory()->superAdmin()->create();

    $this->context->run($this->tenant, function () use ($superAdmin) {
        $voucher = $this->posting->post($this->accountant, $this->company, cashSale($this->company));

        // Even if an elevation listed vouchers.post (boot refuses that allowlist),
        // the Gate gives support no posting permission...
        config(['support.write_permissions' => ['vouchers.post', 'vouchers.reverse']]);
        $session = (new SupportSession)->forceFill(['id' => (string) Str::uuid7(), 'requested_by' => $superAdmin->id]);
        $elevation = (new SupportElevation)->forceFill(['id' => (string) Str::uuid7(), 'permissions' => ['vouchers.post', 'vouchers.reverse']]);
        app(SupportContext::class)->start($session, [$elevation]);
        $posting = app(PostingService::class);

        expect(Gate::forUser($superAdmin)->allows('vouchers.post', [$this->company]))->toBeFalse()
            ->and(Gate::forUser($superAdmin)->allows('vouchers.reverse', [$this->company]))->toBeFalse();

        // ...and the Posting Service refuses any request made in support mode,
        // whoever it names and whatever they hold.
        expect(fn () => $posting->post($this->accountant, $this->company, cashSale($this->company)))
            ->toThrow(AuthorizationException::class, 'Support access never posts to the books')
            ->and(fn () => $posting->reverse($this->accountant, $voucher, '2026-12-05', 'Support fixing it'))
            ->toThrow(AuthorizationException::class, 'Support access never posts to the books')
            ->and(Voucher::query()->count())->toBe(1);

        app(SupportContext::class)->clear();
    });
});

it('refuses posting without the permission at the company', function () {
    $this->context->run($this->tenant, function () {
        $other = app(CompanyService::class)->create($this->admin, ['name' => 'Other Stores', 'state_code' => '27']);

        expect(fn () => $this->posting->post($this->accountant, $other, cashSale($other)))->toThrow(AuthorizationException::class)
            ->and(Voucher::query()->count())->toBe(0);
    });
});

it('reads a party’s statement in three queries, however many lines it has', function () {
    $this->context->run($this->tenant, function () {
        foreach (range(1, 12) as $day) {
            $this->posting->post($this->accountant, $this->company, journal([
                line($this->company, 'customers', 1000 * $day, 0, $this->customer),
                line($this->company, 'sales', 0, 1000 * $day),
            ], sprintf('2026-12-%02d', min($day, 10))));
        }

        $ledgers = app(Ledgers::class);
        $sales = ledger($this->company, 'sales')->id;
        $lines = assertMaxQueries(3, fn () => $ledgers->partyLines($this->company, $this->customer->id));
        $page = $ledgers->partyLines($this->company, $this->customer->id, after: [$lines[4]->posting_date->toDateString(), $lines[4]->id], size: 3);

        expect($lines)->toHaveCount(12)
            ->and($lines->first()?->voucher->number)->toBe('JV/26-27/00001')
            ->and($lines->sum('debit_paise'))->toBe(78000)
            ->and($page->pluck('id')->all())->toBe($lines->slice(5, 3)->pluck('id')->values()->all())
            ->and(assertMaxQueries(3, fn () => $ledgers->accountLines($this->company, $sales))->count())->toBe(12);
    });
});
