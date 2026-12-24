<?php

declare(strict_types=1);

namespace App\Accounting;

use App\Audit\Actor;
use App\Audit\AuditLogger;
use App\Audit\RequestContext;
use App\Models\Account;
use App\Models\AccountGroup;
use App\Models\Company;
use App\Models\CompanyDirector;
use App\Models\User;
use App\Support\FieldErrors;
use Closure;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\QueryException;
use InvalidArgumentException;

/**
 * Adds, renames, moves, archives and restores a company's accounts and
 * account groups (ADR 0031). Every change needs accounts.manage at the
 * company and is audited. Nothing is deleted.
 *
 *  - Built-in groups stay as they are: accountants know their names, and
 *    the Tally export uses them.
 *  - Built-in accounts the application posts to can be renamed only.
 *  - No account is added under Sundry Debtors or Sundry Creditors: a
 *    customer or supplier is a party, named on each voucher line.
 *  - An account moves only between groups of the same nature: an expense
 *    never becomes an asset.
 *  - Directors' loan accounts (ADR 0044 D2) are opened, archived and
 *    restored only with their director, through App\Business\CompanyDirectors:
 *    nothing else is added to or moved into or out of their group.
 */
final readonly class AccountService
{
    public const NAME_MAX = 100;

    public const GROUP_NAME_MAX = 80;

    /** The built-in group holding one loan account per director (ADR 0044 D2). */
    public const DIRECTORS_GROUP = 'directors_loans';

    public function __construct(
        private AccountingAccess $access,
        private AuditLogger $audit,
        private DatabaseManager $db,
    ) {}

    /**
     * @throws AuthorizationException|InvalidArgumentException with a translated reason
     */
    public function create(User $actor, Company $company, string $groupId, string $name): Account
    {
        $this->access->assertCan($actor, 'accounts.manage', $company);
        $name = $this->validName($name, self::NAME_MAX);
        $group = $this->groupForAccounts($company, $groupId);

        return $this->saving(function () use ($actor, $company, $group, $name): Account {
            $account = new Account(['company_id' => $company->id, 'group_id' => $group->id, 'name' => $name]);
            $account->save();
            $this->record('account.created', $account, $actor, ['company_id' => $company->id, 'group_id' => $group->id, 'name' => $name]);

            return $account;
        });
    }

    /**
     * @throws AuthorizationException|InvalidArgumentException with a translated reason
     */
    public function update(User $actor, Account $account, string $groupId, string $name): Account
    {
        $company = $this->companyOf($account->company_id);
        $this->access->assertCan($actor, 'accounts.manage', $company);
        $this->assertInUse($account);
        $name = $this->validName($name, self::NAME_MAX);

        if ($groupId !== $account->group_id) {
            if (self::isDirectorAccount($account)) {
                throw FieldErrors::of('account_group_id', (string) __('A director’s loan account stays in Directors’ loan accounts.'));
            }

            if (ChartOfAccounts::isRequired($account->system_key)) {
                throw FieldErrors::of('account_group_id', (string) __('This account stays in its group: bills and purchases post to it.'));
            }

            $group = $this->groupForAccounts($company, $groupId);

            if ($group->nature !== $account->group->nature) {
                throw FieldErrors::of('account_group_id', (string) __('Choose a group of the same kind: an asset, liability, income or expense account stays one.'));
            }
        }

        return $this->saving(function () use ($actor, $account, $groupId, $name): Account {
            $account->fill(['group_id' => $groupId, 'name' => $name]);

            if ($account->isDirty()) {
                $account->save();
                $this->recordChange('account.changed', $account, $actor);
            }

            return $account;
        });
    }

    /**
     * @throws AuthorizationException|InvalidArgumentException with a translated reason
     */
    public function archive(User $actor, Account $account): Account
    {
        $this->access->assertCan($actor, 'accounts.manage', $this->companyOf($account->company_id));
        $this->assertInUse($account);

        if (ChartOfAccounts::isRequired($account->system_key)) {
            throw new InvalidArgumentException((string) __('This account can’t be archived: bills and purchases post to it.'));
        }

        if (self::isDirectorAccount($account)) {
            throw new InvalidArgumentException((string) __('This is a director’s loan account: archive the director on the Companies page.'));
        }

        return $this->saving(function () use ($actor, $account): Account {
            // Locked, so nothing is posted to it between the check and the archive.
            Account::query()->whereKey($account->id)->lockForUpdate()->first();

            if (PostingService::balanceOf($account) !== 0) {
                throw new InvalidArgumentException((string) __('This account has a balance. Bring it to zero with a journal before archiving it.'));
            }

            $account->archived_at = now();
            $account->save();
            $this->recordChange('account.archived', $account, $actor);

            return $account;
        });
    }

    /**
     * @throws AuthorizationException|InvalidArgumentException with a translated reason
     */
    public function restore(User $actor, Account $account): Account
    {
        $this->access->assertCan($actor, 'accounts.manage', $this->companyOf($account->company_id));

        if (! $account->isArchived()) {
            throw new InvalidArgumentException((string) __('This account is in use.'));
        }

        if (self::isDirectorAccount($account)) {
            throw new InvalidArgumentException((string) __('This is a director’s loan account: restore the director on the Companies page.'));
        }

        if ($account->group->isArchived()) {
            throw new InvalidArgumentException((string) __('Restore the group “:name” first.', ['name' => $account->group->name]));
        }

        return $this->saving(function () use ($actor, $account): Account {
            $account->archived_at = null;
            $account->save();
            $this->recordChange('account.restored', $account, $actor);

            return $account;
        });
    }

    /**
     * A group of the business's own, under another, of the same nature.
     *
     * @throws AuthorizationException|InvalidArgumentException with a translated reason
     */
    public function createGroup(User $actor, Company $company, string $parentId, string $name): AccountGroup
    {
        $this->access->assertCan($actor, 'accounts.manage', $company);
        $name = $this->validName($name, self::GROUP_NAME_MAX);
        $parent = $this->groupForAccounts($company, $parentId, 'parent_group_id');

        return $this->saving(function () use ($actor, $company, $parent, $name): AccountGroup {
            $group = new AccountGroup(['company_id' => $company->id, 'parent_id' => $parent->id, 'nature' => $parent->nature, 'name' => $name]);
            $group->save();
            $this->record('account_group.created', $group, $actor, ['company_id' => $company->id, 'parent_id' => $parent->id, 'nature' => $parent->nature, 'name' => $name]);

            return $group;
        });
    }

    /**
     * @throws AuthorizationException|InvalidArgumentException with a translated reason
     */
    public function renameGroup(User $actor, AccountGroup $group, string $name): AccountGroup
    {
        $this->assertCanChangeGroup($actor, $group);
        $name = $this->validName($name, self::GROUP_NAME_MAX);

        return $this->saving(function () use ($actor, $group, $name): AccountGroup {
            $group->name = $name;

            if ($group->isDirty()) {
                $group->save();
                $this->recordChange('account_group.changed', $group, $actor);
            }

            return $group;
        });
    }

    /**
     * @throws AuthorizationException|InvalidArgumentException with a translated reason
     */
    public function archiveGroup(User $actor, AccountGroup $group): AccountGroup
    {
        $this->assertCanChangeGroup($actor, $group);

        return $this->saving(function () use ($actor, $group): AccountGroup {
            $holds = Account::query()->where('company_id', $group->company_id)->where('group_id', $group->id)->whereNull('archived_at')->exists()
                || AccountGroup::query()->where('company_id', $group->company_id)->where('parent_id', $group->id)->whereNull('archived_at')->exists();

            if ($holds) {
                throw new InvalidArgumentException((string) __('Move or archive the accounts and groups in this group first.'));
            }

            $group->archived_at = now();
            $group->save();
            $this->recordChange('account_group.archived', $group, $actor);

            return $group;
        });
    }

    /**
     * @throws AuthorizationException|InvalidArgumentException with a translated reason
     */
    public function restoreGroup(User $actor, AccountGroup $group): AccountGroup
    {
        $this->access->assertCan($actor, 'accounts.manage', $this->companyOf($group->company_id));

        if (! $group->isArchived()) {
            throw new InvalidArgumentException((string) __('This group is in use.'));
        }

        $parent = AccountGroup::query()->findOrFail((string) $group->parent_id);

        if ($parent->isArchived()) {
            throw new InvalidArgumentException((string) __('Restore the group “:name” first.', ['name' => $parent->name]));
        }

        return $this->saving(function () use ($actor, $group): AccountGroup {
            $group->archived_at = null;
            $group->save();
            $this->recordChange('account_group.restored', $group, $actor);

            return $group;
        });
    }

    /**
     * Opens a director's loan account in Directors' loan accounts, inside
     * CompanyDirectors' transaction. The caller has checked
     * companies.manage at the company; this checks nothing else.
     *
     * @throws FieldErrors when the company already has an account of that name
     */
    public function openDirectorAccount(User $actor, Company $company, string $name): Account
    {
        $group = AccountGroup::query()->where('company_id', $company->id)->where('system_key', self::DIRECTORS_GROUP)->first();

        if (! $group instanceof AccountGroup) {
            throw new \LogicException('Every company has the Directors’ loan accounts group (permissions:sync).');
        }

        $name = $this->validName($name, self::NAME_MAX);

        return $this->saving(function () use ($actor, $company, $group, $name): Account {
            $account = new Account(['company_id' => $company->id, 'group_id' => $group->id, 'name' => $name]);
            $account->save();
            $this->record('account.created', $account, $actor, ['company_id' => $company->id, 'group_id' => $group->id, 'name' => $name]);

            return $account;
        });
    }

    /**
     * Archives a director's loan account with its director, only when its
     * balance is nil (D2); otherwise it stays open, so the balance shows.
     * Whether it was archived.
     */
    public function closeDirectorAccount(User $actor, Account $account): bool
    {
        if ($account->isArchived()) {
            return true;
        }

        Account::query()->whereKey($account->id)->lockForUpdate()->first();

        if (PostingService::balanceOf($account) !== 0) {
            return false;
        }

        $account->archived_at = now();
        $account->save();
        $this->recordChange('account.archived', $account, $actor);

        return true;
    }

    /** Restores a director's loan account with its director. */
    public function reopenDirectorAccount(User $actor, Account $account): void
    {
        if (! $account->isArchived()) {
            return;
        }

        $account->archived_at = null;
        $account->save();
        $this->recordChange('account.restored', $account, $actor);
    }

    /** Whether $account is a director's loan account. */
    public static function isDirectorAccount(Account $account): bool
    {
        return CompanyDirector::query()->where('company_id', $account->company_id)->where('account_id', $account->id)->exists();
    }

    /** A group in use in $company that accounts and groups may be added to. */
    private function groupForAccounts(Company $company, string $groupId, string $field = 'account_group_id'): AccountGroup
    {
        $group = AccountGroup::query()->where('company_id', $company->id)->whereNull('archived_at')->find($groupId);

        if (! $group instanceof AccountGroup) {
            throw FieldErrors::of($field, (string) __('Choose a group from the list.'));
        }

        if (in_array($group->system_key, ChartOfAccounts::PARTY_GROUPS, true)) {
            throw FieldErrors::of($field, (string) __('Add customers and suppliers under Customers and suppliers. Each gets its own ledger.'));
        }

        if ($group->system_key === self::DIRECTORS_GROUP) {
            throw FieldErrors::of($field, (string) __('Add directors on the Companies page: each gets their own account here.'));
        }

        return $group;
    }

    private function assertCanChangeGroup(User $actor, AccountGroup $group): void
    {
        $this->access->assertCan($actor, 'accounts.manage', $this->companyOf($group->company_id));
        $this->assertInUse($group);

        if ($group->isBuiltIn()) {
            throw new InvalidArgumentException((string) __('This group comes with the chart of accounts and stays as it is.'));
        }
    }

    private function assertInUse(Account|AccountGroup $row): void
    {
        if ($row->isArchived()) {
            throw new InvalidArgumentException((string) __('This is archived. Restore it first.'));
        }
    }

    private function companyOf(string $companyId): Company
    {
        return Company::query()->findOrFail($companyId);
    }

    private function validName(string $name, int $max): string
    {
        $name = (string) preg_replace('/\s+/u', ' ', trim($name));

        if ($name === '' || mb_strlen($name) > $max) {
            throw FieldErrors::of('name', (string) __('Give it a name of up to :max characters.', ['max' => $max]));
        }

        return $name;
    }

    /** @param array<string, mixed> $values */
    private function record(string $action, Model $subject, User $actor, array $values): void
    {
        $this->audit->record($action, $subject, null, $values, RequestContext::fromRequest(request()), Actor::user($actor->id));
    }

    private function recordChange(string $action, Model $subject, User $actor): void
    {
        $this->audit->recordChange($action, $subject, RequestContext::fromRequest(request()), Actor::user($actor->id));
    }

    /**
     * The database allows a name once among those in use in a company.
     *
     * @template T
     *
     * @param  Closure(): T  $change
     * @return T
     */
    private function saving(Closure $change): mixed
    {
        try {
            return $this->db->connection()->transaction($change);
        } catch (QueryException $e) {
            if ((string) $e->getCode() === '23505') {
                throw FieldErrors::of('name', (string) __('This company already has one with that name.'));
            }

            throw $e;
        }
    }
}
