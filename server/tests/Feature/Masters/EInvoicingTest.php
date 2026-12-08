<?php

declare(strict_types=1);

use App\Authorization\RolePermissions;
use App\EInvoicing\DeclarationRefused;
use App\EInvoicing\EInvoicing;
use App\Models\Branch;
use App\Models\Company;
use App\Models\EinvoiceCoverage;
use App\Models\EinvoiceCoverageWithdrawal;
use App\Models\Role;
use App\Models\TurnoverDeclaration;
use App\Models\User;
use App\Settings\Settings;
use App\Settings\SettingsService;
use App\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;

/*
 * E-invoicing coverage by PAN (ADR 0026 §6): aggregate turnover declared
 * per PAN and financial year; covered from 1 April after the first year
 * that exceeds the threshold (₹5 crore by default), and it stays covered.
 * The clock is fixed in 2026-27, so the current financial year is 2026.
 */

const EINVOICE_PAN = 'AABCU9603R';

/** ₹5 crore, the default threshold, in paise. */
const FIVE_CRORE_PAISE = 5_000_000_000;

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-08 12:00', 'Asia/Kolkata'));

    $this->tenant = tenantWithRoles('E-invoicing shop');
    $this->context = app(TenantContext::class);
    $this->admin = User::factory()->withTwoFactor()->create();

    [$this->maharashtra, $this->karnataka] = $this->context->run($this->tenant, function () {
        giveRole($this->admin, 'admin', owner: true);

        // One PAN, two registrations: e-invoicing is decided for the PAN.
        return [
            Company::factory()->withGstin('27'.EINVOICE_PAN.'1Z5')->create(['name' => 'Asha Traders Mumbai', 'state_code' => '27']),
            Company::factory()->withGstin('29'.EINVOICE_PAN.'1Z1')->create(['name' => 'Asha Traders Bengaluru', 'state_code' => '29']),
        ];
    });
});

/** A role for a company that may see tax rates, not change them. */
function taxReader(): Role
{
    $role = Role::query()->create(['name' => 'Tax reader', 'level' => 3, 'scope_type' => Role::SCOPE_COMPANY, 'limits' => roleLimits()]);
    RolePermissions::insert($role, ['taxes.view']);

    return $role;
}

function einvoicing(): EInvoicing
{
    return app(EInvoicing::class);
}

it('reads the PAN, the financial year and its label', function () {
    $this->context->run($this->tenant, function () {
        expect(EInvoicing::panOf($this->maharashtra))->toBe(EINVOICE_PAN)
            ->and(EInvoicing::panOf(Company::factory()->create()))->toBeNull()
            ->and(EInvoicing::financialYearOf('2025-03-31'))->toBe(2024)
            ->and(EInvoicing::financialYearOf('2025-04-01'))->toBe(2025)
            // Midnight in India is 18:30 the evening before in UTC.
            ->and(EInvoicing::financialYearOf(CarbonImmutable::parse('2025-03-31 18:30:00', 'UTC')))->toBe(2025)
            ->and(EInvoicing::currentFinancialYear())->toBe(2026)
            ->and(EInvoicing::yearLabel(2024))->toBe('2024-25')
            ->and(EInvoicing::yearLabel(2099))->toBe('2099-00')
            ->and(EInvoicing::coveredFromYear(2024))->toBe('2025-04-01');
    });
});

it('covers a PAN from 1 April after the first year over the threshold', function () {
    $this->context->run($this->tenant, function () {
        // Exactly at the threshold doesn't exceed it.
        einvoicing()->declare($this->admin, $this->maharashtra, 2023, FIVE_CRORE_PAISE);
        expect(einvoicing()->coverage([EINVOICE_PAN]))->toBe([EINVOICE_PAN => null])
            ->and(einvoicing()->applies($this->maharashtra, '2026-12-08'))->toBeFalse();

        einvoicing()->declare($this->admin, $this->maharashtra, 2024, FIVE_CRORE_PAISE + 1);
        expect(einvoicing()->coverage([EINVOICE_PAN]))->toBe([EINVOICE_PAN => '2025-04-01'])
            ->and(einvoicing()->applies($this->maharashtra, '2025-03-31'))->toBeFalse()
            ->and(einvoicing()->applies($this->maharashtra, '2025-04-01'))->toBeTrue()
            // The other registration of the same PAN is covered too.
            ->and(einvoicing()->applies($this->karnataka, '2025-04-01'))->toBeTrue()
            ->and(EinvoiceCoverage::query()->count())->toBe(1);

        // A correction below the threshold withdraws coverage while it is provisional (below).
        einvoicing()->declare($this->admin, $this->karnataka, 2024, 100, 'Typed paise as rupees');
        expect(einvoicing()->coverage([EINVOICE_PAN]))->toBe([EINVOICE_PAN => null]);

        // An earlier year over the threshold covers from its next April; a later one doesn't add a row.
        einvoicing()->declare($this->admin, $this->maharashtra, 2022, 6 * FIVE_CRORE_PAISE);
        einvoicing()->declare($this->admin, $this->maharashtra, 2025, 9 * FIVE_CRORE_PAISE);
        expect(einvoicing()->coverage([EINVOICE_PAN]))->toBe([EINVOICE_PAN => '2023-04-01'])
            ->and(EinvoiceCoverage::query()->orderBy('covered_from')->get()->map(fn (EinvoiceCoverage $row): string => $row->covered_from->toDateString())->all())
            ->toBe(['2023-04-01', '2025-04-01'])
            ->and(EinvoiceCoverageWithdrawal::query()->count())->toBe(1)
            ->and(TurnoverDeclaration::query()->count())->toBe(5);
    });
});

it('audits each declaration with who made it and what it replaced', function () {
    $this->context->run($this->tenant, function () {
        $first = einvoicing()->declare($this->admin, $this->maharashtra, 2024, FIVE_CRORE_PAISE + 1);
        $second = einvoicing()->declare($this->admin, $this->maharashtra, 2024, 7, 'Typed paise as rupees');

        $entries = DB::table('audit_log')->whereIn('action', ['turnover.declared', 'einvoice.covered'])->orderBy('seq')->get();

        expect($entries->pluck('action')->all())->toBe(['turnover.declared', 'einvoice.covered', 'turnover.declared'])
            ->and($entries->pluck('actor_type')->unique()->all())->toBe(['user'])
            ->and($entries->pluck('actor_id')->unique()->all())->toBe([$this->admin->id])
            ->and($entries[2]->subject_type)->toBe('turnover_declaration')
            ->and($entries[2]->subject_id)->toBe($second->id)
            ->and(json_decode((string) $entries[2]->old_values, true))->toEqual(['turnover_paise' => FIVE_CRORE_PAISE + 1, 'declaration_id' => $first->id])
            ->and(json_decode((string) $entries[1]->new_values, true))->toMatchArray(['pan' => EINVOICE_PAN, 'covered_from' => '2025-04-01', 'threshold_paise' => FIVE_CRORE_PAISE]);
    });
});

it('checks the latest declarations against today\'s threshold', function () {
    $superAdmin = User::factory()->superAdmin()->withTwoFactor()->create();

    $this->context->run($this->tenant, fn () => einvoicing()->declare($this->admin, $this->maharashtra, 2024, 3_000_000_000));

    $setThreshold = function (int $paise) use ($superAdmin): void {
        app(SettingsService::class)->setPlatform($superAdmin, 'einvoice.threshold_paise', $paise);
        app(Settings::class)->forget();
    };

    $this->context->run($this->tenant, function () use ($setThreshold) {
        expect(einvoicing()->coverage([EINVOICE_PAN]))->toBe([EINVOICE_PAN => null]);

        // A lower limit covers the PAN without a new declaration.
        $setThreshold(2_000_000_000);
        expect(einvoicing()->coverage([EINVOICE_PAN]))->toBe([EINVOICE_PAN => '2025-04-01'])
            ->and(EinvoiceCoverage::query()->count())->toBe(0);
    });
});

it('uses only the latest declaration for a year: a correction below the threshold before coverage was recorded uncovers the PAN', function () {
    $superAdmin = User::factory()->superAdmin()->withTwoFactor()->create();

    // ₹3 crore is under ₹5 crore: nothing is recorded.
    $this->context->run($this->tenant, fn () => einvoicing()->declare($this->admin, $this->maharashtra, 2024, 3_000_000_000));

    // At ₹2 crore the PAN is covered by the check alone; still nothing recorded.
    app(SettingsService::class)->setPlatform($superAdmin, 'einvoice.threshold_paise', 2_000_000_000);
    app(Settings::class)->forget();

    $this->context->run($this->tenant, function () {
        expect(einvoicing()->applies($this->maharashtra, '2025-04-01'))->toBeTrue()
            ->and(EinvoiceCoverage::query()->count())->toBe(0);

        // The correction to ₹1 crore is the one in force: the earlier ₹3 crore no longer counts.
        $this->travel(5)->seconds();
        einvoicing()->declare($this->admin, $this->maharashtra, 2024, 1_000_000_000, 'Audited figure');

        expect(einvoicing()->latestDeclarations([EINVOICE_PAN])[EINVOICE_PAN][2024]->turnover_paise)->toBe(1_000_000_000)
            ->and(einvoicing()->coverage([EINVOICE_PAN]))->toBe([EINVOICE_PAN => null])
            ->and(einvoicing()->applies($this->maharashtra, '2025-04-01'))->toBeFalse()
            ->and(einvoicing()->applies($this->karnataka, '2026-12-08'))->toBeFalse()
            ->and(EinvoiceCoverage::query()->count())->toBe(0)
            ->and(TurnoverDeclaration::query()->count())->toBe(2);
    });
});

it('withdraws provisional coverage when a mistyped past year is corrected, while no documents exist', function () {
    $this->context->run($this->tenant, function () {
        // ₹50 crore typed for ₹50 lakh.
        $typo = einvoicing()->declare($this->admin, $this->maharashtra, 2023, 50_00_00_000_00);
        expect(einvoicing()->coverage([EINVOICE_PAN]))->toBe([EINVOICE_PAN => '2024-04-01']);
        $coverage = EinvoiceCoverage::query()->sole();
        expect($coverage->threshold_paise)->toBe(FIVE_CRORE_PAISE);

        // A correction needs a reason.
        expect(fn () => einvoicing()->declare($this->admin, $this->maharashtra, 2023, 50_00_000_00, ' '))
            ->toThrow(DeclarationRefused::class, 'Give a reason for the correction: it replaces the turnover already declared for 2023-24.');

        $this->travel(5)->seconds();
        $correction = einvoicing()->declare($this->admin, $this->maharashtra, 2023, 50_00_000_00, 'Typed ₹50 crore for ₹50 lakh');

        // Withdrawn by a row of its own: the coverage row is kept as it was.
        expect(einvoicing()->coverage([EINVOICE_PAN]))->toBe([EINVOICE_PAN => null])
            ->and(einvoicing()->applies($this->maharashtra, '2026-12-08'))->toBeFalse()
            ->and(EinvoiceCoverage::query()->sole()->covered_from->toDateString())->toBe('2024-04-01')
            ->and($coverage->fresh()?->updated_at?->eq($coverage->updated_at))->toBeTrue();

        $withdrawal = EinvoiceCoverageWithdrawal::query()->sole();
        expect($withdrawal->einvoice_coverage_id)->toBe($coverage->id)
            ->and($withdrawal->turnover_declaration_id)->toBe($correction->id)
            ->and($withdrawal->reason)->toBe('Typed ₹50 crore for ₹50 lakh')
            ->and($withdrawal->withdrawn_by)->toBe($this->admin->id);

        // Audited with both declarations.
        $entry = DB::table('audit_log')->where('action', 'einvoice.coverage_withdrawn')->sole();
        expect($entry->subject_type)->toBe('einvoice_coverage_withdrawal')
            ->and($entry->actor_id)->toBe($this->admin->id)
            ->and(json_decode((string) $entry->old_values, true))->toMatchArray([
                'covered_from' => '2024-04-01',
                'coverage_id' => $coverage->id,
                'declaration_id' => $typo->id,
                'turnover_paise' => 50_00_00_000_00,
            ])
            ->and(json_decode((string) $entry->new_values, true))->toMatchArray([
                'pan' => EINVOICE_PAN,
                'financial_year' => 2023,
                'declaration_id' => $correction->id,
                'turnover_paise' => 50_00_000_00,
                'reason' => 'Typed ₹50 crore for ₹50 lakh',
            ]);

        // If the year really was over the threshold, coverage is recorded afresh.
        $this->travel(5)->seconds();
        einvoicing()->declare($this->admin, $this->maharashtra, 2023, 6 * FIVE_CRORE_PAISE, 'The ₹50 lakh was one GSTIN only');
        expect(einvoicing()->coverage([EINVOICE_PAN]))->toBe([EINVOICE_PAN => '2024-04-01'])
            ->and(EinvoiceCoverage::query()->count())->toBe(2)
            ->and(EinvoiceCoverageWithdrawal::query()->count())->toBe(1);
    });
});

it('falls back to the next year that still shows coverage when one is withdrawn', function () {
    $this->context->run($this->tenant, function () {
        einvoicing()->declare($this->admin, $this->maharashtra, 2022, 6 * FIVE_CRORE_PAISE);
        $later = einvoicing()->declare($this->admin, $this->maharashtra, 2024, 7 * FIVE_CRORE_PAISE);
        expect(EinvoiceCoverage::query()->count())->toBe(1);

        $this->travel(5)->seconds();
        einvoicing()->declare($this->admin, $this->maharashtra, 2022, FIVE_CRORE_PAISE / 2, 'Included a sister concern');

        $recorded = EinvoiceCoverage::query()->whereDoesntHave('withdrawal')->sole();
        expect(einvoicing()->coverage([EINVOICE_PAN]))->toBe([EINVOICE_PAN => '2025-04-01'])
            ->and($recorded->covered_from->toDateString())->toBe('2025-04-01')
            ->and($recorded->turnover_declaration_id)->toBe($later->id);
    });
});

it('keeps coverage recorded under a lower threshold when the threshold rises', function () {
    $superAdmin = User::factory()->superAdmin()->withTwoFactor()->create();

    $this->context->run($this->tenant, fn () => einvoicing()->declare($this->admin, $this->maharashtra, 2024, 6 * FIVE_CRORE_PAISE / 5));

    app(SettingsService::class)->setPlatform($superAdmin, 'einvoice.threshold_paise', 2 * FIVE_CRORE_PAISE);
    app(Settings::class)->forget();

    $this->context->run($this->tenant, function () {
        // ₹5.5 crore is under today's ₹10 crore, but over the ₹5 crore the coverage was recorded under.
        $this->travel(5)->seconds();
        einvoicing()->declare($this->admin, $this->maharashtra, 2024, 11 * FIVE_CRORE_PAISE / 10, 'Audited figure');

        expect(einvoicing()->coverage([EINVOICE_PAN]))->toBe([EINVOICE_PAN => '2025-04-01'])
            ->and(EinvoiceCoverageWithdrawal::query()->count())->toBe(0);
    });
});

it('saves a correction after coverage is final, keeps the coverage, and audits einvoice.correction_after_final', function () {
    // Once a document dated on or after the coverage start exists
    // (EInvoicing::isFinal()), a correction below the threshold is saved,
    // the coverage stays, the audit log has einvoice.correction_after_final
    // with both declarations, and the page shows "Coverage stays because
    // documents were issued under it" against that year.
})->skip('Needs issued documents: written in the first invoice PR, with EInvoicing::isFinal() (ADR 0026 amendment).');

it('keeps the threshold on every coverage row, with the threshold in force as the default for the previous release', function () {
    $column = DB::selectOne(<<<'SQL'
        SELECT a.attnotnull AS not_null, pg_catalog.pg_get_expr(d.adbin, d.adrelid) AS default_value
        FROM pg_catalog.pg_attribute a
        LEFT JOIN pg_catalog.pg_attrdef d ON d.adrelid = a.attrelid AND d.adnum = a.attnum
        WHERE a.attrelid = 'public.einvoice_coverage'::regclass AND a.attname = 'threshold_paise'
        SQL);

    expect($column?->not_null)->toBeTrue()
        ->and((string) $column?->default_value)->toContain((string) FIVE_CRORE_PAISE);
});

it('lists each year\'s declaration in force, with the corrections it replaced, who made them and when', function () {
    $accountant = User::factory()->withTwoFactor()->create(['name' => 'Meera Accountant']);

    $this->context->run($this->tenant, function () use ($accountant) {
        giveRole($accountant, 'accountant', $this->maharashtra);

        einvoicing()->declare($this->admin, $this->maharashtra, 2024, 6_000_000_000);
        $this->travel(5)->seconds();
        einvoicing()->declare($accountant, $this->maharashtra, 2024, 4_000_000_000, 'Added a GSTIN twice');
        $this->travel(5)->seconds();
        einvoicing()->declare($accountant, $this->maharashtra, 2024, 4_500_000_000, 'Audited figure');
        einvoicing()->declare($this->admin, $this->maharashtra, 2023, 1_00);
    });

    $response = assertMaxQueries(25, fn () => $this->actingAs($this->admin)->get(route('einvoicing.index')));

    $response->assertOk()->assertInertia(fn (Assert $page) => $page
        ->has('pans.0.declarations', 2)
        ->where('pans.0.declarations.0.label', '2024-25')
        ->where('pans.0.declarations.0.turnover_paise', 4_500_000_000)
        ->where('pans.0.declarations.0.declared_by', 'Meera Accountant')
        ->where('pans.0.declarations.0.reason', 'Audited figure')
        ->where('pans.0.declarations.0.declared_at', '2026-12-08T06:30:10+00:00')
        ->has('pans.0.declarations.0.replaced', 2)
        ->where('pans.0.declarations.0.replaced.0', [
            'financial_year' => 2024,
            'label' => '2024-25',
            'turnover_paise' => 4_000_000_000,
            'reason' => 'Added a GSTIN twice',
            'declared_by' => 'Meera Accountant',
            'declared_at' => '2026-12-08T06:30:05+00:00',
        ])
        ->where('pans.0.declarations.0.replaced.1.turnover_paise', 6_000_000_000)
        ->where('pans.0.declarations.0.replaced.1.declared_by', $this->admin->name)
        ->where('pans.0.declarations.0.replaced.1.reason', null)
        ->where('pans.0.declarations.1.label', '2023-24')
        ->where('pans.0.declarations.1.replaced', [])
        ->where('pans.0.declarations.0.coverage_held_from', null)
        // The first ₹6 crore recorded coverage; the correction below ₹5 crore withdrew it.
        ->where('pans.0.covered_from', null));
});

it('refuses a declaration it can\'t accept, saying why', function () {
    $reader = User::factory()->create();

    $this->context->run($this->tenant, function () use ($reader) {
        $noGstin = Company::factory()->create();
        giveRole($reader, taxReader(), $this->maharashtra);

        expect(fn () => einvoicing()->declare($this->admin, $this->maharashtra, 2027, 1))
            ->toThrow(InvalidArgumentException::class, 'Choose a financial year from 2017-18 to this one.')
            ->and(fn () => einvoicing()->declare($this->admin, $this->maharashtra, 2016, 1))
            ->toThrow(InvalidArgumentException::class, 'Choose a financial year from 2017-18 to this one.')
            ->and(fn () => einvoicing()->declare($this->admin, $this->maharashtra, 2024, -1))
            ->toThrow(InvalidArgumentException::class, 'Enter the turnover in whole rupees.')
            ->and(fn () => einvoicing()->declare($this->admin, $noGstin, 2024, 1))
            ->toThrow(InvalidArgumentException::class, 'Add the company’s GSTIN first')
            ->and(fn () => einvoicing()->declare($reader, $this->maharashtra, 2024, 1))
            ->toThrow(AuthorizationException::class, 'Change tax rates and HSN/SAC codes')
            ->and(TurnoverDeclaration::query()->count())->toBe(0);
    });
});

it('lets an Accountant declare for their own company only', function () {
    $accountant = User::factory()->withTwoFactor()->create();

    $this->context->run($this->tenant, function () use ($accountant) {
        $other = Company::factory()->withGstin('27AAACR5055K1Z7')->create(['state_code' => '27']);
        giveRole($accountant, 'accountant', $this->maharashtra);

        expect(einvoicing()->declare($accountant, $this->maharashtra, 2024, 1)->declared_by)->toBe($accountant->id)
            ->and(fn () => einvoicing()->declare($accountant, $other, 2024, 1))->toThrow(AuthorizationException::class);
    });
});

it('shows each PAN with its companies, declarations and coverage, in a few queries', function () {
    $this->context->run($this->tenant, function () {
        Company::factory()->create(['name' => 'No GSTIN']);
        Company::factory()->withGstin('27AAACR5055K1Z7')->create(['name' => 'Archived', 'archived_at' => now()]);
        einvoicing()->declare($this->admin, $this->maharashtra, 2023, 1_00);
        einvoicing()->declare($this->admin, $this->maharashtra, 2024, FIVE_CRORE_PAISE + 1);
    });

    $response = assertMaxQueries(25, fn () => $this->actingAs($this->admin)->get(route('einvoicing.index')));

    $response->assertOk()->assertInertia(fn (Assert $page) => $page
        ->component('masters/einvoicing')
        ->where('thresholdPaise', FIVE_CRORE_PAISE)
        ->has('years', 10)
        ->where('years.0', ['value' => 2026, 'label' => '2026-27'])
        ->where('years.9', ['value' => 2017, 'label' => '2017-18'])
        ->has('pans', 1)
        ->where('pans.0.pan', EINVOICE_PAN)
        ->where('pans.0.companies.0.name', 'Asha Traders Bengaluru')
        ->has('pans.0.companies', 2)
        ->where('pans.0.covered_from', '2025-04-01')
        ->where('pans.0.can_declare', true)
        ->where('pans.0.declarations.0.label', '2024-25')
        ->where('pans.0.declarations.0.turnover_paise', FIVE_CRORE_PAISE + 1)
        ->where('pans.0.declarations.0.declared_by', $this->admin->name)
        ->where('pans.0.declarations.1.label', '2023-24'));
});

it('takes turnover typed in rupees with Indian grouping', function () {
    $this->actingAs($this->admin)->post(route('einvoicing.declare'), [
        'company_id' => $this->karnataka->id,
        'financial_year' => 2024,
        'turnover' => '₹6,00,00,000',
    ])->assertSessionHasNoErrors();

    $this->actingAs($this->admin)->post(route('einvoicing.declare'), ['company_id' => $this->karnataka->id, 'financial_year' => 2024, 'turnover' => '6.5 crore']);
    expect(sessionError('turnover'))->toBe('Enter the turnover in whole rupees.');

    $this->actingAs($this->admin)->post(route('einvoicing.declare'), ['company_id' => $this->karnataka->id, 'financial_year' => 2030, 'turnover' => '1']);
    expect(sessionError('turnover'))->toBe('Choose a financial year from 2017-18 to this one.');

    // A correction without a reason: the error is on the reason field.
    $this->actingAs($this->admin)->post(route('einvoicing.declare'), ['company_id' => $this->karnataka->id, 'financial_year' => 2024, 'turnover' => '1', 'reason' => '  ']);
    expect(sessionError('reason'))->toBe('Give a reason for the correction: it replaces the turnover already declared for 2024-25.');

    $this->context->run($this->tenant, function () {
        expect(TurnoverDeclaration::query()->sole()->turnover_paise)->toBe(6_000_000_000)
            ->and(einvoicing()->coverage([EINVOICE_PAN]))->toBe([EINVOICE_PAN => '2025-04-01']);
    });
});

it('shows the page to those who may see tax rates, and the form only to those who may change them', function () {
    $reader = User::factory()->create();
    $cashier = User::factory()->create();

    $this->context->run($this->tenant, fn () => giveRole($reader, taxReader(), $this->maharashtra));

    $this->actingAs($reader)->get(route('einvoicing.index'))->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->has('pans.0.companies', 1)
            ->where('pans.0.can_declare', false));

    $this->actingAs($reader)->post(route('einvoicing.declare'), ['company_id' => $this->maharashtra->id, 'financial_year' => 2024, 'turnover' => '1'])
        ->assertForbidden();

    $this->context->run($this->tenant, fn () => giveRole($cashier, 'cashier', Branch::factory()->create(['company_id' => $this->maharashtra->id])));
    $this->actingAs($cashier)->get(route('einvoicing.index'))->assertForbidden();
});

it('lets the runtime role add declarations but never change or delete them', function () {
    $this->context->run($this->tenant, function () {
        einvoicing()->declare($this->admin, $this->maharashtra, 2024, FIVE_CRORE_PAISE + 1);

        expectSqlState('42501', fn () => DB::table('turnover_declarations')->update(['turnover_paise' => 1]));
        expectSqlState('42501', fn () => DB::table('turnover_declarations')->delete());
        expectSqlState('42501', fn () => DB::table('einvoice_coverage')->update(['covered_from' => '2030-04-01']));
        expectSqlState('42501', fn () => DB::table('einvoice_coverage')->delete());

        einvoicing()->declare($this->admin, $this->maharashtra, 2024, 1, 'Typed paise as rupees');

        expectSqlState('42501', fn () => DB::table('einvoice_coverage_withdrawals')->update(['reason' => 'x']));
        expectSqlState('42501', fn () => DB::table('einvoice_coverage_withdrawals')->delete());
    });
});
