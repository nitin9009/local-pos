<?php

declare(strict_types=1);

use App\Devices\CounterService;
use App\Models\Branch;
use App\Models\Company;
use App\Models\SettingValue;
use App\Models\User;
use App\Settings\DocumentNumbering;
use App\Settings\Settings;
use App\Settings\SettingsService;
use App\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/*
 * Document numbering (ADR 0025 amendment, CGST Rule 46 (1)(b)): at most 16
 * characters, only A–Z, a–z, 0–9, "-" and "/", consecutive, and unique per
 * company and financial year, which starts again on 1 April. The database
 * enforces the rules as well as the application.
 */

beforeEach(function () {
    $this->tenant = tenantWithRoles('Numbering shop');
    $this->context = app(TenantContext::class);
    $this->context->initialize($this->tenant);

    $this->admin = User::factory()->withTwoFactor()->create();
    giveRole($this->admin, 'admin', owner: true);

    $this->company = Company::factory()->create();
    $this->branch = Branch::factory()->create(['company_id' => $this->company->id, 'code' => 'MAIN']);
    $this->counter = app(CounterService::class)->create($this->admin, $this->branch, 'Counter 1');
    app(SettingsService::class)->set($this->admin, 'billing.series_format', $this->company, '{CTR}/{FY}/{SEQ:5}');

    $this->numbering = app(DocumentNumbering::class);
});

afterEach(fn () => $this->context->end());

function issueOn(string $date): string
{
    return test()->numbering->issue(test()->counter, 'sales_invoice', CarbonImmutable::parse($date));
}

/** Runs a statement in its own savepoint and returns the SQLSTATE it failed with. */
function sqlStateOf(Closure $statement): ?string
{
    try {
        DB::transaction($statement);
    } catch (QueryException $e) {
        return (string) $e->getCode();
    }

    return null;
}

/** @param array<string, mixed> $overrides */
function rawNumber(array $overrides = []): Closure
{
    return fn () => DB::table('document_numbers')->insert([
        'id' => (string) Str::uuid7(),
        'tenant_id' => test()->tenant->id,
        'company_id' => test()->company->id,
        'doc_type' => 'sales_invoice',
        'financial_year' => 2026,
        'number' => 'X/2627/00001',
        'issued_at' => now(),
        'created_at' => now(),
        'updated_at' => now(),
        ...$overrides,
    ]);
}

it('issues consecutive numbers and starts again on 1 April', function () {
    expect(issueOn('2027-03-30'))->toBe('C1/2627/00001')
        ->and(issueOn('2027-03-31'))->toBe('C1/2627/00002')
        ->and(issueOn('2027-04-01'))->toBe('C1/2728/00001')
        ->and(issueOn('2027-04-02'))->toBe('C1/2728/00002')
        // A late document for the old year continues the old year's series.
        ->and(issueOn('2027-03-31'))->toBe('C1/2627/00003');

    expect(DB::table('document_series')->orderBy('financial_year')->pluck('last_number', 'financial_year')->all())
        ->toBe([2026 => 3, 2027 => 2])
        ->and(DB::table('document_numbers')->count())->toBe(5);
});

it('numbers bills of supply in their own series, apart from invoices, by the default format', function () {
    $bill = fn (string $date): string => test()->numbering->issue(test()->counter, 'bill_of_supply', CarbonImmutable::parse($date));

    expect(issueOn('2026-12-06'))->toBe('C1/2627/00001')
        ->and($bill('2026-12-06'))->toBe('C1/B2627/0001')
        ->and($bill('2026-12-07'))->toBe('C1/B2627/0002')
        ->and(issueOn('2026-12-07'))->toBe('C1/2627/00002')
        ->and($bill('2027-04-01'))->toBe('C1/B2728/0001')
        ->and(DB::table('document_series')->where('doc_type', 'bill_of_supply')->orderBy('financial_year')->pluck('last_number', 'financial_year')->all())
        ->toBe([2026 => 2, 2027 => 1]);
});

it('refuses a format that would make numbers longer than 16 characters', function () {
    // Stored before the rule existed, or by hand: the service would refuse it.
    (new SettingValue)->forceFill(['key' => 'billing.series_format', 'scope_type' => 'counter', 'scope_id' => $this->counter->id, 'value' => 'INVOICE/{BR}/{FY:-}/{SEQ:6}'])->save();
    app(Settings::class)->forget();

    expect(fn () => issueOn('2026-12-06'))->toThrow(InvalidArgumentException::class, 'Invoice numbers at Counter 1')
        ->and(DB::table('document_numbers')->count())->toBe(0);

    // A credit note series names its own document.
    (new SettingValue)->forceFill(['key' => 'billing.credit_note_series_format', 'scope_type' => 'counter', 'scope_id' => $this->counter->id, 'value' => 'CREDIT/{BR}/{FY:-}/{SEQ:6}'])->save();
    app(Settings::class)->forget();

    expect(fn () => test()->numbering->issue(test()->counter, 'credit_note', CarbonImmutable::parse('2026-12-06')))
        ->toThrow(InvalidArgumentException::class, 'Credit note numbers at Counter 1')
        ->and(DB::table('document_numbers')->count())->toBe(0);

    // So does a bill of supply series.
    (new SettingValue)->forceFill(['key' => 'billing.bill_of_supply_series_format', 'scope_type' => 'counter', 'scope_id' => $this->counter->id, 'value' => 'SUPPLY/{BR}/{FY:-}/{SEQ:6}'])->save();
    app(Settings::class)->forget();

    expect(fn () => test()->numbering->issue(test()->counter, 'bill_of_supply', CarbonImmutable::parse('2026-12-06')))
        ->toThrow(InvalidArgumentException::class, 'Bill of supply numbers at Counter 1')
        ->and(DB::table('document_numbers')->count())->toBe(0);
});

it('refuses such a format when it is set, too', function () {
    expect(fn () => app(SettingsService::class)->set($this->admin, 'billing.series_format', $this->company, 'INVOICE/{BR}/{FY:-}/{SEQ:6}'))
        ->toThrow(InvalidArgumentException::class)
        ->and(fn () => app(SettingsService::class)->set($this->admin, 'billing.series_format', $this->company, 'INV#{SEQ:5}'))
        ->toThrow(InvalidArgumentException::class);
});

it('stops when the running number would outgrow its width, instead of lengthening the number', function () {
    issueOn('2026-12-06');
    DB::table('document_series')->update(['last_number' => 99999]);

    expect(fn () => issueOn('2026-12-06'))->toThrow(InvalidArgumentException::class, 'run out of numbers');
});

it('makes the database refuse a number over 16 characters or with another character', function () {
    // varchar(16) refuses the length (22001), the CHECK the characters (23514).
    expect(sqlStateOf(rawNumber(['number' => str_repeat('A', 17)])))->toBe('22001')
        ->and(sqlStateOf(rawNumber(['number' => 'INV#00001'])))->toBe('23514')
        ->and(sqlStateOf(rawNumber(['number' => 'INV 00001'])))->toBe('23514')
        ->and(sqlStateOf(rawNumber(['number' => str_repeat('A', 16)])))->toBeNull()
        ->and(sqlStateOf(rawNumber(['number' => 'aZ-09/x'])))->toBeNull();
});

it('makes the database refuse a repeated number in the same company and year, but not in the next year or another company', function () {
    $other = Company::factory()->create();

    expect(sqlStateOf(rawNumber()))->toBeNull()
        ->and(sqlStateOf(rawNumber()))->toBe('23505')
        ->and(sqlStateOf(rawNumber(['financial_year' => 2027])))->toBeNull()
        ->and(sqlStateOf(rawNumber(['company_id' => $other->id])))->toBeNull();
});

it('never lets the runtime user delete an issued number or a series', function () {
    issueOn('2026-12-06');

    expect(sqlStateOf(fn () => DB::table('document_numbers')->delete()))->toBe('42501')
        ->and(sqlStateOf(fn () => DB::table('document_series')->delete()))->toBe('42501');
});

it('never lets the runtime user change an issued number', function () {
    issueOn('2026-12-06');

    expect(DB::selectOne("SELECT has_table_privilege('public.document_numbers', 'UPDATE') AS granted")->granted)->toBeFalse()
        ->and(sqlStateOf(fn () => DB::table('document_numbers')->update(['number' => 'C1/2627/99999'])))->toBe('42501')
        ->and(DB::table('document_numbers')->value('number'))->toBe('C1/2627/00001');
});

it('refuses to change an issued number even while cPanel has re-granted everything', function () {
    $owner = DB::connection('pgsql_owner');
    $group = config()->string('database.cpanel_group_role');
    issueOn('2026-12-06');

    // What cPanel's synchronisation does (ADR 0016), committed so this session sees it.
    $owner->statement("GRANT ALL ON public.document_numbers TO \"{$group}\"");

    $refusal = function (Closure $statement): string {
        try {
            DB::transaction($statement);
        } catch (QueryException $e) {
            return (string) $e->getCode().' '.$e->getMessage();
        }

        return 'not refused';
    };

    try {
        // The grant really is there: only the trigger stands in the way.
        expect(DB::selectOne("SELECT has_table_privilege('public.document_numbers', 'UPDATE') AS granted")->granted)->toBeTrue();

        foreach ([
            'number' => 'C1/2627/99999',
            'financial_year' => 2027,
            'doc_type' => 'sales_invoice ',
            'company_id' => Company::factory()->create()->id,
            'counter_id' => null,
            'issued_at' => now()->subDay(),
        ] as $column => $value) {
            expect($refusal(fn () => DB::table('document_numbers')->update([$column => $value])))
                ->toStartWith('42501')
                ->toContain('issued document numbers never change');
        }

        // Only what was issued is frozen; the row's own bookkeeping isn't.
        expect($refusal(fn () => DB::table('document_numbers')->update(['updated_at' => now()])))->toBe('not refused')
            ->and(DB::table('document_numbers')->value('number'))->toBe('C1/2627/00001');
    } finally {
        $owner->statement("REVOKE ALL ON public.document_numbers FROM \"{$group}\"");
    }
})->skip(fn () => config()->string('database.cpanel_group_role') === '' || DB::selectOne('SELECT 1 AS found FROM pg_catalog.pg_roles WHERE rolname = ?', [config()->string('database.cpanel_group_role')]) === null, 'no cPanel group role in this database');
