<?php

declare(strict_types=1);

use App\Accounting\FinancialYears;
use App\Business\CompanyService;
use App\Devices\CounterService;
use App\Models\Account;
use App\Models\Branch;
use App\Models\Company;
use App\Models\Counter;
use App\Models\FinancialYear;
use App\Models\Godown;
use App\Models\User;
use App\Settings\DocumentNumbering;
use App\Settings\Gstin;
use App\Settings\Settings;
use App\Settings\SettingsService;
use App\Shifts\PettyExpenseAccounts;
use App\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;

/*
 * Companies and branches (ADR 0045): an Admin adds a company (its chart
 * of accounts and financial years come with it) and branches (with their
 * main godown). A GSTIN decides the state; no new company is in a foreign
 * country (96) or Other Territory (97); one company per GSTIN.
 *
 * Gwalior POS (Madhya Pradesh, 23) is the first company; QA Cutoff Co
 * (Maharashtra, 27) the one added.
 */

beforeEach(function () {
    $this->tenant = tenantWithRoles('Two company shop');
    $this->context = app(TenantContext::class);
    $this->admin = User::factory()->withTwoFactor()->create(['name' => 'Asha Admin']);

    $this->first = $this->context->run($this->tenant, function () {
        giveRole($this->admin, 'admin', owner: true);
        $companies = app(CompanyService::class);
        $company = $companies->create($this->admin, ['name' => 'Gwalior POS', 'gstin' => cpGstin('23ZZZCQ9999Z1Z'), 'state_code' => '23']);
        $companies->createBranch($this->admin, $company, 'Gwalior', 'GWL');

        return $company;
    });
});

/** A GSTIN with its check character. */
function cpGstin(string $first14): string
{
    return $first14.Gstin::checkCharacter($first14);
}

function cpIn(Closure $callback): mixed
{
    return app(TenantContext::class)->run(test()->tenant, $callback);
}

function cpCompany(string $name): Company
{
    return cpIn(fn () => Company::query()->where('name', $name)->sole());
}

/** @return list<string> */
function cpAudit(): array
{
    return cpIn(fn () => DB::table('audit_log')->orderBy('seq')->pluck('action')->all());
}

it('lists each company with its GSTIN, state, books and branches, in a fixed number of queries', function () {
    cpIn(function () {
        $companies = app(CompanyService::class);
        $second = $companies->create($this->admin, ['name' => 'QA Cutoff Co', 'gstin' => cpGstin('27AAACQ9999Q1Z'), 'state_code' => ''], '2025-04-01');
        $companies->createBranch($this->admin, $second, 'Pune', 'PUN');
        $companies->createBranch($this->admin, $second, 'Nashik', 'NSK');
    });

    $response = assertMaxQueries(20, fn () => $this->actingAs($this->admin)->get(route('companies.index')));

    $response->assertOk()->assertInertia(fn (Assert $page) => $page
        ->component('companies/index')
        ->has('companies', 2)
        ->where('companies.0.name', 'Gwalior POS')
        ->where('companies.0.state', 'Madhya Pradesh')
        ->where('companies.0.branches', [['id' => cpIn(fn () => Branch::query()->where('code', 'GWL')->value('id')), 'name' => 'Gwalior', 'code' => 'GWL']])
        ->where('companies.1.name', 'QA Cutoff Co')
        ->where('companies.1.gstin', cpGstin('27AAACQ9999Q1Z'))
        ->where('companies.1.state', 'Maharashtra')
        ->where('companies.1.books_begin_on', '2025-04-01')
        ->where('companies.1.branches.0.code', 'NSK')
        ->where('companies.1.can_add_branch', true)
        ->where('canAdd', true)
        ->where('states', fn ($states) => collect($states)->pluck('code')->intersect(['96', '97'])->isEmpty())
        ->etc());
});

it('adds a company whose state comes from its GSTIN, with its chart of accounts and financial years', function () {
    $gstin = cpGstin('27AAACQ9999Q1Z');

    $this->actingAs($this->admin)->post(route('companies.store'), [
        'name' => 'QA Cutoff Co',
        'gstin' => strtolower($gstin),
        // Ignored: the GSTIN decides the state.
        'state_code' => '09',
        'books_begin_on' => '2025-04-01',
    ])->assertSessionHasNoErrors()->assertRedirect();

    $company = cpCompany('QA Cutoff Co');
    $years = cpIn(fn () => app(FinancialYears::class)->years($company));

    expect($company->gstin)->toBe($gstin)
        ->and($company->state_code)->toBe('27')
        ->and(cpIn(fn () => Account::query()->where('company_id', $company->id)->whereNotNull('system_key')->count()))->toBeGreaterThan(10)
        ->and(app(FinancialYears::class)->beginOf($years))->toBe('2025-04-01')
        ->and($years->map(fn (FinancialYear $year): string => $year->starts_on->toDateString())->all())->toBe(['2025-04-01', '2026-04-01'])
        ->and(cpAudit())->toContain('company.created')
        ->and(data_get(session('inertia.flash_data'), 'toast.message'))->toBe('Company added, with its chart of accounts and financial years.');
});

it('begins a new company’s books on the first day of the current financial year by default, in January too', function () {
    $this->travelTo(CarbonImmutable::parse('2027-01-15 11:00', 'Asia/Kolkata'));

    $this->actingAs($this->admin)->get(route('companies.index'))
        ->assertInertia(fn (Assert $page) => $page->where('defaultBooksBegin', '2026-04-01')->etc());
});

it('takes a chosen state without a GSTIN, but never a foreign country or Other Territory', function () {
    $add = fn (string $state) => $this->actingAs($this->admin)->post(route('companies.store'), ['name' => 'QA Unregistered', 'gstin' => '', 'state_code' => $state, 'books_begin_on' => '2026-04-01']);

    $add('97')->assertSessionHasErrors(['state_code' => 'Choose the company’s state.']);
    $add('96')->assertSessionHasErrors(['state_code' => 'Choose the company’s state.']);
    $add('')->assertSessionHasErrors(['state_code' => 'Choose the company’s state.']);
    expect(cpIn(fn () => Company::query()->where('name', 'QA Unregistered')->exists()))->toBeFalse();

    $add('09')->assertSessionHasNoErrors();
    expect(cpCompany('QA Unregistered')->state_code)->toBe('09')
        ->and(cpCompany('QA Unregistered')->gstin)->toBeNull();
});

it('refuses a GSTIN with a wrong check character, one from Other Territory, or another company’s, under the GSTIN', function () {
    $add = fn (string $gstin) => $this->actingAs($this->admin)->post(route('companies.store'), ['name' => 'QA Second', 'gstin' => $gstin, 'state_code' => '', 'books_begin_on' => '2026-04-01']);
    $wrong = substr(cpGstin('27AAACQ9999Q1Z'), 0, 14).(cpGstin('27AAACQ9999Q1Z')[14] === 'A' ? 'B' : 'A');

    $add($wrong)->assertSessionHasErrors('gstin');
    $add(cpGstin('97AAACQ9999Q1Z'))->assertSessionHasErrors(['gstin' => 'A company’s GSTIN begins with the code of an Indian state or union territory.']);
    $add(cpGstin('23ZZZCQ9999Z1Z'))->assertSessionHasErrors(['gstin' => 'Another company in this business already has the GSTIN '.cpGstin('23ZZZCQ9999Z1Z').'.']);

    expect(cpIn(fn () => Company::query()->count()))->toBe(1);
});

it('adds a branch with its main godown, and refuses a code the company already has', function () {
    $this->actingAs($this->admin)->post(route('companies.branches.store'), ['company_id' => $this->first->id, 'branch_name' => 'Lashkar', 'branch_code' => 'lsk'])
        ->assertSessionHasNoErrors();

    $branch = cpIn(fn () => Branch::query()->where('code', 'LSK')->sole());
    expect($branch->company_id)->toBe($this->first->id)
        ->and(cpIn(fn () => Godown::query()->where('branch_id', $branch->id)->value('code')))->toBe('MAIN')
        ->and(cpAudit())->toContain('branch.created');

    $this->post(route('companies.branches.store'), ['company_id' => $this->first->id, 'branch_name' => 'Lashkar 2', 'branch_code' => 'LSK'])
        ->assertSessionHasErrors(['branch_code' => 'Another branch of this company already has the code LSK.']);
    $this->post(route('companies.branches.store'), ['company_id' => $this->first->id, 'branch_name' => 'Lashkar 3', 'branch_code' => 'A B'])
        ->assertSessionHasErrors(['branch_code' => 'A branch code is up to 10 letters, digits, "-" or "/".']);
});

it('shows an Accountant only their own company, and lets neither them nor a Manager add one', function () {
    $second = cpIn(fn () => app(CompanyService::class)->create($this->admin, ['name' => 'QA Cutoff Co', 'gstin' => cpGstin('27AAACQ9999Q1Z'), 'state_code' => '']));
    $accountant = User::factory()->withTwoFactor()->create();
    $manager = User::factory()->withTwoFactor()->create();
    cpIn(function () use ($accountant, $manager) {
        giveRole($accountant, 'accountant', $this->first);
        giveRole($manager, 'manager', Branch::query()->where('code', 'GWL')->sole());
    });

    $this->actingAs($accountant)->get(route('companies.index'))->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->has('companies', 1)
            ->where('companies.0.name', 'Gwalior POS')
            ->where('companies.0.can_add_branch', false)
            ->where('canAdd', false)
            ->etc());
    $this->post(route('companies.store'), ['name' => 'QA Third', 'state_code' => '09', 'books_begin_on' => '2026-04-01'])->assertForbidden();
    $this->post(route('companies.branches.store'), ['company_id' => $second->id, 'branch_name' => 'Pune', 'branch_code' => 'PUN'])->assertForbidden();

    $this->actingAs($manager)->get(route('companies.index'))->assertOk();
    $this->post(route('companies.store'), ['name' => 'QA Third', 'state_code' => '09', 'books_begin_on' => '2026-04-01'])->assertForbidden();
});

it('gives a new company the business’s settings, none of another company’s, and counters numbering from 00001', function () {
    $petty = cpIn(function () {
        app(SettingsService::class)->set($this->admin, 'billing.rounding', null, '0.50');
        $account = app(PettyExpenseAccounts::class)->eligible($this->first)->first();
        app(SettingsService::class)->set($this->admin, 'shifts.petty_expense_accounts', $this->first, [$account?->id]);

        // Gwalior POS's counter has numbered two bills already.
        $counter = app(CounterService::class)->create($this->admin, Branch::query()->where('code', 'GWL')->sole(), 'Web 1', 'WEB1', Counter::KIND_WEB)->load('branch.company');
        app(DocumentNumbering::class)->issue($counter, 'sales_invoice', CarbonImmutable::now('Asia/Kolkata'));
        app(DocumentNumbering::class)->issue($counter, 'sales_invoice', CarbonImmutable::now('Asia/Kolkata'));

        return $account?->id;
    });

    $this->actingAs($this->admin)->post(route('companies.store'), ['name' => 'QA Cutoff Co', 'gstin' => cpGstin('27AAACQ9999Q1Z'), 'books_begin_on' => '2026-04-01'])->assertSessionHasNoErrors();
    $second = cpCompany('QA Cutoff Co');
    $this->post(route('companies.branches.store'), ['company_id' => $second->id, 'branch_name' => 'Pune', 'branch_code' => 'PUN'])->assertSessionHasNoErrors();

    cpIn(function () use ($second, $petty) {
        $settings = app(Settings::class);
        $counter = app(CounterService::class)->create($this->admin, Branch::query()->where('code', 'PUN')->sole(), 'Test device 2', 'DEV2', Counter::KIND_WEB)->load('branch.company');

        expect($petty)->not->toBeNull()
            ->and($settings->get('shifts.petty_expense_accounts', $this->first))->toBe([$petty])
            ->and($settings->explain('billing.rounding', $second)['source'])->toBe('tenant')
            ->and($settings->get('billing.rounding', $second))->toBe('0.50')
            ->and($settings->get('shifts.petty_expense_accounts', $second))->toBe([])
            ->and(app(DocumentNumbering::class)->issue($counter, 'sales_invoice', CarbonImmutable::now('Asia/Kolkata')))->toMatch('#^DEV2/\d{4}/00001$#');
    });

    // Settings for: the new company is one of the levels.
    $this->get(route('business-settings.index'))
        ->assertInertia(fn (Assert $page) => $page->where('levels', fn ($levels) => collect($levels)->contains('value', 'company:'.$second->id))->etc());
});
