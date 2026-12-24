<?php

declare(strict_types=1);

use App\Accounting\AccountService;
use App\Business\CompanyDirectors;
use App\Business\CompanyService;
use App\Models\Account;
use App\Models\AccountGroup;
use App\Models\Company;
use App\Models\CompanyDirector;
use App\Models\User;
use App\Settings\Gstin;
use App\Settings\SettingsService;
use App\Support\FieldErrors;
use App\Tenancy\TenantContext;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;

/*
 * A company's directors (ADR 0044 amendment D2, S7b-3c): each has their
 * own loan account in the built-in group Directors' loan accounts, added,
 * archived and restored on the Companies page with companies.manage at the
 * company. Their account follows them; it is never changed on its own.
 *
 * QA Cutoff Co (Maharashtra, 27) is a private limited company.
 */

beforeEach(function () {
    $this->tenant = tenantWithRoles('Director shop');
    $this->admin = User::factory()->withTwoFactor()->create(['name' => 'Asha Admin']);
    $this->accountant = User::factory()->withTwoFactor()->create(['name' => 'Kiran Accountant']);

    $this->company = cdIn(function (): Company {
        giveRole($this->admin, 'admin', owner: true);
        giveRole($this->accountant, 'accountant');
        $first14 = '27AAACQ9999Q1Z';
        $company = app(CompanyService::class)->create($this->admin, ['name' => 'QA Cutoff Co', 'gstin' => $first14.Gstin::checkCharacter($first14), 'state_code' => '']);
        app(SettingsService::class)->set($this->admin, 'business.constitution', $company, 'private_company');

        return $company;
    });
});

function cdIn(Closure $callback): mixed
{
    return app(TenantContext::class)->run(test()->tenant, $callback);
}

it('adds a director with their own loan account in Directors’ loan accounts, audited without the DIN', function () {
    $this->actingAs($this->admin)->from(route('companies.index'))
        ->post(route('companies.directors.store'), ['company_id' => $this->company->id, 'name' => '  Vikram   Rao ', 'din' => '01234567'])
        ->assertSessionHasNoErrors()
        ->assertRedirect(route('companies.index'));

    cdIn(function () {
        $director = CompanyDirector::query()->sole();
        $account = Account::query()->findOrFail($director->account_id);

        expect($director->only(['company_id', 'name', 'din', 'archived_at']))->toBe(['company_id' => $this->company->id, 'name' => 'Vikram Rao', 'din' => '01234567', 'archived_at' => null])
            ->and($account->name)->toBe('Vikram Rao')
            ->and($account->system_key)->toBeNull()
            ->and($account->group->system_key)->toBe('directors_loans')
            ->and(AccountGroup::query()->findOrFail(AccountGroup::query()->where('company_id', $this->company->id)->where('system_key', 'directors_loans')->value('parent_id'))->system_key)->toBe('unsecured_loans')
            ->and(AccountService::isDirectorAccount($account))->toBeTrue();

        $audit = DB::table('audit_log')->where('action', 'director.added')->sole();
        expect(json_decode($audit->new_values, true))->toEqual(['company_id' => $this->company->id, 'name' => 'Vikram Rao', 'din_given' => true, 'account_id' => $account->id])
            ->and($audit->actor_id)->toBe($this->admin->id)
            ->and((string) $audit->new_values)->not->toContain('01234567');
    });

    $this->actingAs($this->admin)->get(route('companies.index'))->assertOk()->assertInertia(fn (Assert $page) => $page
        ->where('companies.0.by_directors', true)
        ->where('companies.0.can_manage_directors', true)
        ->where('companies.0.shared_loan_paise', 0)
        ->where('companies.0.directors.0.name', 'Vikram Rao')
        ->where('companies.0.directors.0.din', '01234567')
        ->where('companies.0.directors.0.archived', false));
});

it('refuses a director without a name, a DIN that isn’t 8 digits, or a name already taken', function () {
    $store = fn (array $body) => $this->actingAs($this->admin)->from(route('companies.index'))->post(route('companies.directors.store'), ['company_id' => $this->company->id, ...$body]);

    $store(['name' => 'Vikram Rao', 'din' => '1234'])->assertSessionHasErrors(['din' => 'A DIN is 8 digits.']);
    $store(['name' => 'Vikram Rao', 'din' => 'ABCDEFGH'])->assertSessionHasErrors(['din' => 'A DIN is 8 digits.']);
    $store(['name' => 'Vikram Rao'])->assertSessionHasNoErrors();
    $store(['name' => 'vikram rao'])->assertSessionHasErrors(['name' => 'This company already has a director or an account with that name.']);
    // A built-in account's name is taken too.
    $store(['name' => 'Cash-in-hand'])->assertSessionHasErrors('name');

    expect(cdIn(fn () => CompanyDirector::query()->count()))->toBe(1);
});

it('lets only companies.manage at the company add, archive or restore a director', function () {
    $director = cdIn(fn () => app(CompanyDirectors::class)->add($this->admin, $this->company, 'Vikram Rao', null));

    $this->actingAs($this->accountant)->post(route('companies.directors.store'), ['company_id' => $this->company->id, 'name' => 'Meena Rao'])->assertForbidden();
    $this->actingAs($this->accountant)->post(route('companies.directors.archive', $director->id))->assertForbidden();
    expect(fn () => cdIn(fn () => app(CompanyDirectors::class)->add($this->accountant, $this->company, 'Meena Rao', null)))->toThrow(AuthorizationException::class);

    $this->actingAs($this->accountant)->get(route('companies.index'))->assertOk()->assertInertia(fn (Assert $page) => $page
        ->where('companies.0.can_manage_directors', false)
        ->where('companies.0.can_post_journal', true));
});

it('archives a director with their account at nil, keeps the account open while it has a balance, and restores both', function () {
    [$nil, $owed] = cdIn(fn (): array => [
        app(CompanyDirectors::class)->add($this->admin, $this->company, 'Vikram Rao', null),
        app(CompanyDirectors::class)->add($this->admin, $this->company, 'Meena Rao', null),
    ]);
    $cash = cdIn(fn (): string => Account::query()->where('company_id', $this->company->id)->where('system_key', 'cash')->value('id'));
    // ₹1,000 lent by Meena, by journal.
    $this->actingAs($this->admin)->from(route('journals.create'))->post(route('journals.store'), [
        'company_id' => $this->company->id,
        'entry_id' => (string) Str::uuid7(),
        'document_date' => now()->toDateString(),
        'narration' => 'Loan from Meena',
        'lines' => [['account_id' => $cash, 'debit' => '1000'], ['account_id' => $owed->account_id, 'credit' => '1000']],
    ])->assertSessionHasNoErrors();

    $archive = fn (CompanyDirector $director) => $this->actingAs($this->admin)->from(route('companies.index'))->post(route('companies.directors.archive', $director->id));
    $archive($nil)->assertSessionHasNoErrors();
    $archive($owed)->assertSessionHasNoErrors();
    $archive($owed)->assertSessionHasErrors(['director' => 'This director is already archived.']);

    cdIn(function () use ($nil, $owed) {
        expect(CompanyDirector::query()->whereNotNull('archived_at')->count())->toBe(2)
            ->and(Account::query()->findOrFail($nil->account_id)->archived_at)->not->toBeNull()
            ->and(Account::query()->findOrFail($owed->account_id)->archived_at)->toBeNull()
            ->and(app(CompanyDirectors::class)->inUse($this->company, $nil->id))->toBeNull()
            ->and(DB::table('audit_log')->where('action', 'director.archived')->orderBy('seq')->pluck('new_values')->map(fn (string $values) => json_decode($values, true)['account_archived'])->all())->toBe([true, false]);
    });

    $this->actingAs($this->admin)->from(route('companies.index'))->post(route('companies.directors.restore', $nil->id))->assertSessionHasNoErrors();
    $this->actingAs($this->admin)->from(route('companies.index'))->post(route('companies.directors.restore', $nil->id))->assertSessionHasErrors(['director' => 'This director is in use.']);

    cdIn(function () use ($nil) {
        expect(Account::query()->findOrFail($nil->account_id)->archived_at)->toBeNull()
            ->and(app(CompanyDirectors::class)->inUse($this->company, $nil->id)?->id)->toBe($nil->id)
            ->and(app(CompanyDirectors::class)->inUse($this->company, 'not-a-uuid'))->toBeNull();
    });
});

it('keeps a director’s account out of the chart’s own changes: no moving, archiving or restoring it there, and nothing added to the group by hand', function () {
    cdIn(function () {
        $director = app(CompanyDirectors::class)->add($this->admin, $this->company, 'Vikram Rao', null);
        $accounts = app(AccountService::class);
        $account = Account::query()->findOrFail($director->account_id);
        $group = AccountGroup::query()->where('company_id', $this->company->id)->where('system_key', 'directors_loans')->sole();
        $unsecured = AccountGroup::query()->where('company_id', $this->company->id)->where('system_key', 'unsecured_loans')->sole();

        expect(fn () => $accounts->update($this->admin, $account, $unsecured->id, 'Vikram Rao'))->toThrow(FieldErrors::class, 'A director’s loan account stays in Directors’ loan accounts.')
            ->and(fn () => $accounts->archive($this->admin, $account))->toThrow(InvalidArgumentException::class, 'This is a director’s loan account: archive the director on the Companies page.')
            ->and(fn () => $accounts->create($this->admin, $this->company, $group->id, 'Somebody'))->toThrow(FieldErrors::class, 'Add directors on the Companies page: each gets their own account here.');
    });
});
