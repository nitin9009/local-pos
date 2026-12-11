<?php

declare(strict_types=1);

use App\Accounting\AccountService;
use App\Accounting\ChartInstaller;
use App\Accounting\ChartOfAccounts;
use App\Accounting\CompanyBooks;
use App\Authorization\RolePermissions;
use App\Business\CompanyService;
use App\Models\Account;
use App\Models\AccountGroup;
use App\Models\Branch;
use App\Models\Company;
use App\Models\Role;
use App\Models\User;
use App\Support\FieldErrors;
use App\Tenancy\TenantContext;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;

/*
 * The chart of accounts (ADR 0031): what every company starts with, the
 * rules for changing it, who may, and what the database refuses.
 */

beforeEach(function () {
    $this->tenant = tenantWithRoles('Books shop');
    $this->context = app(TenantContext::class);
    $this->admin = User::factory()->withTwoFactor()->create();
    $this->accountant = User::factory()->create();
    $this->accounts = app(AccountService::class);
    $this->company = $this->context->run($this->tenant, function (): Company {
        giveRole($this->admin, 'admin', owner: true);
        $company = app(CompanyService::class)->create($this->admin, ['name' => 'Asha Stores', 'state_code' => '27']);
        giveRole($this->accountant, 'accountant', $company);

        return $company;
    });
});

function bookAccount(Company $company, string $key): Account
{
    return Account::query()->where('company_id', $company->id)->where('system_key', $key)->sole();
}

function bookGroup(Company $company, string $key): AccountGroup
{
    return AccountGroup::query()->where('company_id', $company->id)->where('system_key', $key)->sole();
}

/** @return list<string> the fields refused */
function refusedFields(Closure $change): array
{
    try {
        $change();
    } catch (FieldErrors $e) {
        return array_keys($e->errors);
    }

    return [];
}

it('gives each company the 28 groups and the built-in accounts, once, in one audit entry', function () {
    $this->context->run($this->tenant, function () {
        $groups = AccountGroup::query()->where('company_id', $this->company->id)->get()->keyBy('system_key');

        expect($groups)->toHaveCount(28)
            ->and($groups['sundry_debtors']->parent_id)->toBe($groups['current_assets']->id)
            ->and($groups['sundry_debtors']->nature)->toBe('asset')
            ->and(Account::query()->where('company_id', $this->company->id)->pluck('system_key')->all())
            ->toEqualCanonicalizing(array_keys(ChartOfAccounts::accounts()))
            ->and(bookAccount($this->company, 'output_sgst')->name)->toBe('Output SGST')
            ->and(bookAccount($this->company, 'cash')->group->system_key)->toBe('cash_in_hand');

        expect(app(ChartInstaller::class)->install($this->company))->toBe(0);
        app(CompanyBooks::class)->prepareAll();

        $entry = DB::table('audit_log')->where('action', 'chart.installed')->sole();
        expect($entry->subject_id)->toBe($this->company->id)
            ->and(json_decode((string) $entry->new_values, true)['groups'])->toHaveCount(28);
    });
});

it('names UTGST in a union territory that levies it', function () {
    $this->context->run($this->tenant, function () {
        $company = app(CompanyService::class)->create($this->admin, ['name' => 'Chandigarh Stores', 'state_code' => '04']);

        expect(bookAccount($company, 'output_sgst')->name)->toBe('Output UTGST')
            ->and(bookAccount($company, 'rcm_sgst_pending')->name)->toBe('RCM UTGST credit not yet claimable')
            // Each company has its own.
            ->and(bookAccount($this->company, 'output_sgst')->name)->toBe('Output SGST');
    });
});

it('gives an existing company what it lacks, and leaves the business’s own changes', function () {
    $this->context->run($this->tenant, function () {
        $old = Company::factory()->create(['state_code' => '27']);
        $group = (new AccountGroup)->forceFill(['company_id' => $old->id, 'nature' => 'asset', 'name' => 'Fixed Assets', 'system_key' => 'fixed_assets']);
        $group->save();
        (new Account(['company_id' => $old->id, 'group_id' => $group->id, 'name' => 'cash']))->save();

        app(CompanyBooks::class)->prepareAll();

        expect(AccountGroup::query()->where('company_id', $old->id)->count())->toBe(28)
            ->and(bookGroup($old, 'fixed_assets')->id)->toBe($group->id)
            // The business already had a "cash".
            ->and(bookAccount($old, 'cash')->name)->toBe('Cash 2');

        $rent = bookAccount($this->company, 'rent');
        $this->accounts->update($this->admin, $rent, $rent->group_id, 'Shop rent');
        $this->accounts->archive($this->admin, bookAccount($this->company, 'travel'));
        app(CompanyBooks::class)->prepareAll();

        expect($rent->refresh()->name)->toBe('Shop rent')
            ->and(bookAccount($this->company, 'travel')->isArchived())->toBeTrue();
    });
});

it('adds, renames, moves, archives and restores an account, audited', function () {
    $this->context->run($this->tenant, function () {
        $indirect = bookGroup($this->company, 'indirect_expenses');
        $direct = bookGroup($this->company, 'direct_expenses');

        $account = $this->accounts->create($this->accountant, $this->company, $indirect->id, '  Tea   and snacks ');
        expect($account->name)->toBe('Tea and snacks');

        $this->accounts->update($this->accountant, $account, $direct->id, 'Tea');
        $this->accounts->archive($this->accountant, $account);
        // Its name is free while it is archived.
        $again = $this->accounts->create($this->accountant, $this->company, $indirect->id, 'tea');
        expect(refusedFields(fn () => $this->accounts->restore($this->accountant, $account)))->toBe(['name']);
        $this->accounts->archive($this->accountant, $again);
        $this->accounts->restore($this->accountant, $account->refresh());

        expect($account->refresh()->isArchived())->toBeFalse()
            ->and($account->group_id)->toBe($direct->id)
            ->and(DB::table('audit_log')->where('subject_id', $account->id)->orderBy('seq')->pluck('action')->all())
            ->toBe(['account.created', 'account.changed', 'account.archived', 'account.restored']);
    });
});

it('adds a group inside another of its nature, and keeps it until it is empty', function () {
    $this->context->run($this->tenant, function () {
        $group = $this->accounts->createGroup($this->admin, $this->company, bookGroup($this->company, 'indirect_expenses')->id, 'Staff costs');
        $inner = $this->accounts->createGroup($this->admin, $this->company, $group->id, 'Bonuses');
        $account = $this->accounts->create($this->admin, $this->company, $inner->id, 'Diwali bonus');

        expect($inner->nature)->toBe('expense');
        $this->accounts->renameGroup($this->admin, $group, 'Staff');

        expect(fn () => $this->accounts->archiveGroup($this->admin, $inner))->toThrow(InvalidArgumentException::class, 'Move or archive');
        $this->accounts->archive($this->admin, $account);
        $this->accounts->archiveGroup($this->admin, $inner);
        $this->accounts->archiveGroup($this->admin, $group);

        // From the outside in.
        expect(fn () => $this->accounts->restore($this->admin, $account->refresh()))->toThrow(InvalidArgumentException::class, 'Bonuses')
            ->and(fn () => $this->accounts->restoreGroup($this->admin, $inner))->toThrow(InvalidArgumentException::class, 'Staff');

        $this->accounts->restoreGroup($this->admin, $group);
        $this->accounts->restoreGroup($this->admin, $inner);
        $this->accounts->restore($this->admin, $account->refresh());
        expect($account->refresh()->isArchived())->toBeFalse();
    });
});

it('refuses what would break the chart, by field', function () {
    $this->context->run($this->tenant, function () {
        $expenses = bookGroup($this->company, 'indirect_expenses');
        $debtors = bookGroup($this->company, 'sundry_debtors');
        $create = fn (string $group, string $name) => fn () => $this->accounts->create($this->admin, $this->company, $group, $name);

        expect(refusedFields($create($expenses->id, '  ')))->toBe(['name'])
            ->and(refusedFields($create($expenses->id, str_repeat('a', 101))))->toBe(['name'])
            ->and(refusedFields($create($expenses->id, 'RENT')))->toBe(['name'])
            // Customers and suppliers are parties.
            ->and(refusedFields($create($debtors->id, 'Sharma')))->toBe(['account_group_id'])
            ->and(refusedFields($create((string) Str::uuid7(), 'New')))->toBe(['account_group_id'])
            ->and(refusedFields(fn () => $this->accounts->createGroup($this->admin, $this->company, $debtors->id, 'Wholesale debtors')))->toBe(['parent_group_id']);

        // Another company's group is not one to choose.
        $other = app(CompanyService::class)->create($this->admin, ['name' => 'Second', 'state_code' => '27']);
        expect(refusedFields($create(bookGroup($other, 'indirect_expenses')->id, 'New')))->toBe(['account_group_id']);

        // An expense never becomes an asset.
        $rent = bookAccount($this->company, 'rent');
        expect(refusedFields(fn () => $this->accounts->update($this->admin, $rent, bookGroup($this->company, 'fixed_assets')->id, 'Rent')))->toBe(['account_group_id']);

        // What bills post to can be renamed only; built-in groups not even that.
        $sales = bookAccount($this->company, 'sales');
        expect(refusedFields(fn () => $this->accounts->update($this->admin, $sales, bookGroup($this->company, 'direct_incomes')->id, 'Sales')))->toBe(['account_group_id'])
            ->and(fn () => $this->accounts->archive($this->admin, $sales))->toThrow(InvalidArgumentException::class, 'can’t be archived')
            ->and(fn () => $this->accounts->renameGroup($this->admin, $expenses, 'Costs'))->toThrow(InvalidArgumentException::class, 'stays as it is')
            ->and(fn () => $this->accounts->archiveGroup($this->admin, $expenses))->toThrow(InvalidArgumentException::class, 'stays as it is')
            ->and($this->accounts->update($this->admin, $sales, $sales->group_id, 'Shop sales')->name)->toBe('Shop sales');

        // Even the party account, whose group takes no others.
        $customers = bookAccount($this->company, 'customers');
        expect($this->accounts->update($this->admin, $customers, $customers->group_id, 'Our customers')->name)->toBe('Our customers');
    });
});

it('lets an Accountant change only their company’s books', function () {
    $this->context->run($this->tenant, function () {
        $second = app(CompanyService::class)->create($this->admin, ['name' => 'Second', 'state_code' => '27']);
        $group = bookGroup($second, 'indirect_expenses');

        expect(fn () => $this->accounts->create($this->accountant, $second, $group->id, 'Mine'))
            ->toThrow(AuthorizationException::class, 'Add and change accounts');
        expect(fn () => $this->accounts->archive($this->accountant, bookAccount($second, 'rent')))->toThrow(AuthorizationException::class);
    });

    $second = $this->context->run($this->tenant, fn () => Company::query()->where('name', 'Second')->sole());

    $this->actingAs($this->accountant)->get(route('accounts.index'))->assertOk()->assertInertia(fn (Assert $page) => $page
        ->has('companies', 1)
        ->where('company', $this->company->id)
        ->where('canManage', true));
    $this->actingAs($this->accountant)->get(route('accounts.index', ['company' => $second->id]))->assertNotFound();
    $this->actingAs($this->admin)->get(route('accounts.index', ['company' => $second->id]))->assertOk()
        ->assertInertia(fn (Assert $page) => $page->has('companies', 2)->where('company', $second->id));
});

it('shows accounts to those who may see them, and lets only some change them', function () {
    [$viewer, $manager] = [User::factory()->create(), User::factory()->create()];
    $expenses = $this->context->run($this->tenant, function () use ($viewer, $manager) {
        $role = Role::query()->create(['name' => 'Auditor', 'level' => 3, 'scope_type' => Role::SCOPE_COMPANY, 'limits' => roleLimits()]);
        RolePermissions::insert($role, ['accounts.view']);
        giveRole($viewer, $role->load('permissions'), $this->company);
        giveRole($manager, 'manager', Branch::factory()->create(['company_id' => $this->company->id]));

        return bookGroup($this->company, 'indirect_expenses');
    });
    $new = ['company_id' => $this->company->id, 'account_group_id' => $expenses->id, 'name' => 'Tea'];

    $this->actingAs($viewer)->get(route('accounts.index'))->assertOk()->assertInertia(fn (Assert $page) => $page->where('canManage', false));
    $this->actingAs($viewer)->post(route('accounts.store'), $new)->assertForbidden();
    $this->actingAs($manager)->get(route('accounts.index'))->assertForbidden();
    $this->actingAs($manager)->get(route('financial-years.index'))->assertForbidden();

    $this->actingAs($this->accountant)->post(route('accounts.store'), $new)->assertSessionHasNoErrors();
    $this->actingAs($this->accountant)->post(route('accounts.store'), $new)->assertSessionHasErrors('name');
    $this->actingAs($this->accountant)->post(route('accounts.store'), [...$new, 'name' => ''])->assertSessionHasErrors('name');
});

it('shows the groups as a tree, built-in ones in their order and with plain words', function () {
    $this->context->run($this->tenant, function () {
        $group = $this->accounts->createGroup($this->admin, $this->company, bookGroup($this->company, 'bank_accounts')->id, 'Old banks');
        $this->accounts->create($this->admin, $this->company, $group->id, 'Canara Bank');
        $this->accounts->archive($this->admin, bookAccount($this->company, 'travel'));
    });

    $this->actingAs($this->admin)->get(route('accounts.index'))->assertOk()->assertInertia(fn (Assert $page) => $page
        ->component('accounting/accounts')
        ->where('natures.0.key', 'asset')
        ->where('natures.0.groups', function ($groups): bool {
            $rows = collect($groups)->map(fn ($group): array => [$group['name'], $group['depth']])->take(5)->all();
            $debtors = collect($groups)->firstWhere('name', 'Sundry Debtors');
            $old = collect($groups)->firstWhere('name', 'Old banks');

            return $rows === [['Fixed Assets', 0], ['Investments', 0], ['Current Assets', 0], ['Bank Accounts', 1], ['Old banks', 2]]
                && $debtors['takes_accounts'] === false
                && $debtors['plainly'] === 'Customers who owe you'
                && $debtors['accounts'][0]['required'] === true
                && $old['built_in'] === false
                && $old['accounts'][0]['name'] === 'Canara Bank';
        })
        ->where('archivedAccounts.0.name', 'Travel and conveyance'));
});

it('shows built-in names in Hindi, but gives the form the stored name', function () {
    $this->admin->forceFill(['locale' => 'hi'])->save();

    $this->actingAs($this->admin)->get(route('accounts.index'))->assertInertia(fn (Assert $page) => $page
        ->where('natures.0.groups', function ($groups): bool {
            $cash = collect($groups)->firstWhere('name', 'कैश-इन-हैंड');

            return $cash['accounts'][0]['name'] === 'कैश' && $cash['accounts'][0]['stored_name'] === 'Cash';
        }));
});

it('loads the page in the same number of queries however many accounts there are', function () {
    $count = function (): int {
        $queries = 0;
        $counting = true;
        DB::listen(function (QueryExecuted $query) use (&$queries, &$counting): void {
            $queries += $counting ? 1 : 0;
        });
        $this->actingAs($this->admin)->get(route('accounts.index'))->assertOk();
        $counting = false;

        return $queries;
    };

    // The first request of a test signs the user in.
    $count();
    $few = assertMaxQueries(30, $count);

    $this->context->run($this->tenant, function () {
        $group = bookGroup($this->company, 'indirect_expenses');
        foreach (range(1, 10) as $number) {
            $inner = $this->accounts->createGroup($this->admin, $this->company, $group->id, "Group {$number}");
            $this->accounts->create($this->admin, $this->company, $inner->id, "Expense {$number}");
        }
    });

    expect($count())->toBe($few);
});

it('keeps the chart sound in the database itself', function () {
    $other = tenantWithRoles('Other shop');

    $this->context->run($this->tenant, function () {
        $second = app(CompanyService::class)->create($this->admin, ['name' => 'Second', 'state_code' => '27']);
        $assets = bookGroup($this->company, 'fixed_assets');

        foreach (['accounts', 'account_groups', 'financial_years', 'branches', 'companies'] as $table) {
            expectSqlState('42501', fn () => DB::delete("DELETE FROM public.{$table}"));
        }
        expect(fn () => bookAccount($this->company, 'rent')->delete())->toThrow(LogicException::class, 'never deleted');

        // An account's group, and a group's parent, are its company's.
        expectSqlState('23503', fn () => (new Account(['company_id' => $second->id, 'group_id' => $assets->id, 'name' => 'Wrong']))->save());
        expectSqlState('23503', fn () => (new AccountGroup(['company_id' => $second->id, 'parent_id' => $assets->id, 'nature' => 'asset', 'name' => 'Wrong']))->save());
        // And of its nature.
        expectSqlState('23503', fn () => (new AccountGroup(['company_id' => $this->company->id, 'parent_id' => $assets->id, 'nature' => 'expense', 'name' => 'Wrong']))->save());
        // The business's own group has a parent.
        expectSqlState('23514', fn () => (new AccountGroup(['company_id' => $this->company->id, 'nature' => 'asset', 'name' => 'Wrong']))->save());
        expectSqlState('23505', fn () => (new Account(['company_id' => $this->company->id, 'group_id' => $assets->id, 'name' => 'RENT']))->save());
    });

    $this->context->run($other, function () {
        expect(Account::query()->count())->toBe(0)->and(AccountGroup::query()->count())->toBe(0);
        expectSqlState('23503', fn () => (new AccountGroup(['company_id' => $this->company->id, 'parent_id' => (string) Str::uuid7(), 'nature' => 'asset', 'name' => 'Wrong']))->save());
    });
});
