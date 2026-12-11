<?php

declare(strict_types=1);

namespace App\Http\Controllers\Accounting;

use App\Accounting\AccountingAccess;
use App\Accounting\AccountService;
use App\Accounting\ChartOfAccounts;
use App\Http\Controllers\Concerns\AttemptsChanges;
use App\Http\Controllers\Controller;
use App\Models\Account;
use App\Models\AccountGroup;
use App\Models\Company;
use App\Models\User;
use Closure;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Accounts → Chart of accounts (ADR 0031), one company at a time. The
 * page needs accounts.view at the company; changes need accounts.manage
 * there, which AccountService asks for.
 */
final class AccountsController extends Controller
{
    use AttemptsChanges;

    public function __construct(
        private readonly AccountService $accounts,
        private readonly AccountingAccess $access,
    ) {}

    /** Three queries, however many accounts: companies, groups, accounts. */
    public function index(Request $request, #[CurrentUser] User $user): Response
    {
        $input = $request->validate(['company' => ['nullable', 'uuid']]);
        $companies = $this->access->companies($user);
        $company = $this->access->pick($companies, isset($input['company']) ? (string) $input['company'] : null);

        $groups = $company === null ? new Collection : AccountGroup::query()->where('company_id', $company->id)->orderByRaw('lower(name)')->get();
        $accounts = $company === null ? new Collection : Account::query()->where('company_id', $company->id)->orderByRaw('lower(name)')->get();

        return Inertia::render('accounting/accounts', [
            'companies' => array_map(fn (Company $one): array => ['id' => $one->id, 'name' => $one->name], $companies),
            'company' => $company?->id,
            'natures' => array_map(fn (string $nature): array => ['key' => $nature, 'groups' => self::tree($groups, $accounts, $nature)], ChartOfAccounts::NATURES),
            'archivedAccounts' => $accounts->whereNotNull('archived_at')->map(fn (Account $account): array => [
                'id' => $account->id,
                'name' => ChartOfAccounts::accountName($account->system_key, $account->name),
            ])->values()->all(),
            'archivedGroups' => $groups->whereNotNull('archived_at')->map(fn (AccountGroup $group): array => [
                'id' => $group->id,
                'name' => $group->name,
            ])->values()->all(),
            'canManage' => $company !== null && $this->access->can($user, 'accounts.manage', $company),
        ]);
    }

    public function store(Request $request, #[CurrentUser] User $user): RedirectResponse
    {
        $input = $request->validate([
            'company_id' => ['required', 'uuid'],
            'account_group_id' => ['required', 'uuid'],
            'name' => ['required', 'string', 'max:'.AccountService::NAME_MAX],
        ]);
        $company = Company::query()->findOrFail((string) $input['company_id']);

        return $this->attempt(fn () => $this->accounts->create($user, $company, (string) $input['account_group_id'], (string) $input['name']), __('Account added.'));
    }

    public function update(Request $request, #[CurrentUser] User $user, string $account): RedirectResponse
    {
        $input = $request->validate([
            'account_group_id' => ['required', 'uuid'],
            'name' => ['required', 'string', 'max:'.AccountService::NAME_MAX],
        ]);
        $found = Account::query()->findOrFail($account);

        return $this->attempt(fn () => $this->accounts->update($user, $found, (string) $input['account_group_id'], (string) $input['name']), __('Account saved.'));
    }

    public function archive(#[CurrentUser] User $user, string $account): RedirectResponse
    {
        $found = Account::query()->findOrFail($account);

        return $this->attempt(fn () => $this->accounts->archive($user, $found), __('Account archived.'));
    }

    public function restore(#[CurrentUser] User $user, string $account): RedirectResponse
    {
        $found = Account::query()->findOrFail($account);

        return $this->attempt(fn () => $this->accounts->restore($user, $found), __('Account restored.'));
    }

    public function storeGroup(Request $request, #[CurrentUser] User $user): RedirectResponse
    {
        $input = $request->validate([
            'company_id' => ['required', 'uuid'],
            'parent_group_id' => ['required', 'uuid'],
            'name' => ['required', 'string', 'max:'.AccountService::GROUP_NAME_MAX],
        ]);
        $company = Company::query()->findOrFail((string) $input['company_id']);

        return $this->attempt(fn () => $this->accounts->createGroup($user, $company, (string) $input['parent_group_id'], (string) $input['name']), __('Group added.'));
    }

    public function renameGroup(Request $request, #[CurrentUser] User $user, string $group): RedirectResponse
    {
        $input = $request->validate(['name' => ['required', 'string', 'max:'.AccountService::GROUP_NAME_MAX]]);
        $found = AccountGroup::query()->findOrFail($group);

        return $this->attempt(fn () => $this->accounts->renameGroup($user, $found, (string) $input['name']), __('Group saved.'));
    }

    public function archiveGroup(#[CurrentUser] User $user, string $group): RedirectResponse
    {
        $found = AccountGroup::query()->findOrFail($group);

        return $this->attempt(fn () => $this->accounts->archiveGroup($user, $found), __('Group archived.'));
    }

    public function restoreGroup(#[CurrentUser] User $user, string $group): RedirectResponse
    {
        $found = AccountGroup::query()->findOrFail($group);

        return $this->attempt(fn () => $this->accounts->restoreGroup($user, $found), __('Group restored.'));
    }

    /**
     * The groups of one nature as a flat list, each after its parent, with
     * its depth and accounts. Built-in groups come in the chart's order,
     * the business's own after them by name.
     *
     * @param  Collection<int, AccountGroup>  $groups
     * @param  Collection<int, Account>  $accounts
     * @return list<array<string, mixed>>
     */
    private static function tree(Collection $groups, Collection $accounts, string $nature): array
    {
        $order = array_flip(array_keys(ChartOfAccounts::GROUPS));
        $children = [];

        foreach ($groups->where('nature', $nature)->whereNull('archived_at') as $group) {
            $children[$group->parent_id ?? ''][] = $group;
        }

        foreach ($children as &$siblings) {
            // Stable: the business's own stay in name order.
            usort($siblings, fn (AccountGroup $a, AccountGroup $b): int => ($order[$a->system_key] ?? PHP_INT_MAX) <=> ($order[$b->system_key] ?? PHP_INT_MAX));
        }
        unset($siblings);

        $byGroup = $accounts->whereNull('archived_at')->groupBy('group_id');
        $rows = [];
        $add = function (string $parent, int $depth) use (&$add, &$rows, $children, $byGroup): void {
            foreach ($children[$parent] ?? [] as $group) {
                $party = in_array($group->system_key, ChartOfAccounts::PARTY_GROUPS, true);
                $rows[] = [
                    'id' => $group->id,
                    'name' => ChartOfAccounts::groupName($group->system_key, $group->name),
                    'plainly' => ChartOfAccounts::plainly($group->system_key),
                    'depth' => $depth,
                    'built_in' => $group->isBuiltIn(),
                    // Customers and suppliers are added as parties.
                    'takes_accounts' => ! $party,
                    'accounts' => ($byGroup->get($group->id) ?? new Collection)->map(fn (Account $account): array => [
                        'id' => $account->id,
                        'name' => ChartOfAccounts::accountName($account->system_key, $account->name),
                        // For the form that saves it: as it is stored.
                        'stored_name' => $account->name,
                        'required' => ChartOfAccounts::isRequired($account->system_key),
                    ])->values()->all(),
                ];
                $add($group->id, $depth + 1);
            }
        };
        $add('', 0);

        return $rows;
    }

    /**
     * @param  Closure(): mixed  $change
     */
    private function attempt(Closure $change, string $done): RedirectResponse
    {
        return $this->attemptChange($change, $done, 'accounts');
    }
}
