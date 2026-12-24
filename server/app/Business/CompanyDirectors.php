<?php

declare(strict_types=1);

namespace App\Business;

use App\Accounting\AccountService;
use App\Audit\Actor;
use App\Audit\AuditLogger;
use App\Audit\RequestContext;
use App\Authorization\PermissionCatalogue;
use App\Models\Account;
use App\Models\Company;
use App\Models\CompanyDirector;
use App\Models\User;
use App\Support\FieldErrors;
use App\Support\Refusals;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Auth\Access\Gate;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\QueryException;
use Illuminate\Support\Collection;

/**
 * A company's directors (ADR 0044 amendment D2, S7b-3c; provisional until
 * the CA confirms). Each has their own loan account in the built-in group
 * Directors' loan accounts, opened with them through AccountService, so a
 * director's cash at a drawer posts to, and is warned about on, that
 * director's balance.
 *
 * Needs companies.manage at the company, like the company's details.
 * Archived and restored, never deleted; each change audited. Archiving a
 * director archives their account only when its balance is nil.
 */
final readonly class CompanyDirectors
{
    public const PERMISSION = 'companies.manage';

    public function __construct(
        private Gate $gate,
        private PermissionCatalogue $permissions,
        private AccountService $accounts,
        private AuditLogger $audit,
        private DatabaseManager $db,
    ) {}

    /** Whether $user may add, archive and restore $company's directors. */
    public function mayManage(User $user, Company $company): bool
    {
        return $this->gate->forUser($user)->allows(self::PERMISSION, [$company]);
    }

    /**
     * The company's directors, those in use first, then by name. One query.
     *
     * @return Collection<int, CompanyDirector>
     */
    public function of(Company $company, bool $withArchived = false): Collection
    {
        return CompanyDirector::query()
            ->where('company_id', $company->id)
            ->when(! $withArchived, fn ($query) => $query->whereNull('archived_at'))
            ->orderByRaw('archived_at IS NOT NULL')
            ->orderBy('name')
            ->orderBy('id')
            ->get();
    }

    /**
     * A director of $company in use, or null: an unknown ID, another
     * company's, or archived.
     */
    public function inUse(Company $company, ?string $directorId): ?CompanyDirector
    {
        if ($directorId === null || preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $directorId) !== 1) {
            return null;
        }

        return CompanyDirector::query()->where('company_id', $company->id)->whereNull('archived_at')->find($directorId);
    }

    /**
     * @throws AuthorizationException|FieldErrors with translated reasons
     */
    public function add(User $actor, Company $company, string $name, ?string $din): CompanyDirector
    {
        $this->assertMay($actor, $company);
        $refusals = new Refusals;
        $name = (string) preg_replace('/\s+/u', ' ', trim($name));
        $din = $din === null || trim($din) === '' ? null : trim($din);

        if ($name === '' || mb_strlen($name) > CompanyDirector::NAME_MAX) {
            $refusals->add('name', (string) __('Give the director’s name, up to :max characters.', ['max' => CompanyDirector::NAME_MAX]));
        }

        if ($din !== null && preg_match('/^[0-9]{8}$/', $din) !== 1) {
            $refusals->add('din', (string) __('A DIN is 8 digits.'));
        }

        $refusals->throwIfAny();

        try {
            return $this->db->connection()->transaction(function () use ($actor, $company, $name, $din): CompanyDirector {
                $account = $this->accounts->openDirectorAccount($actor, $company, $name);
                $director = (new CompanyDirector)->forceFill([
                    'company_id' => $company->id,
                    'name' => $name,
                    'din' => $din,
                    'account_id' => $account->id,
                ]);
                $director->save();
                // The DIN is public, but kept out of the audit like other identifiers.
                $this->audit->record('director.added', $director, null, [
                    'company_id' => $company->id,
                    'name' => $name,
                    'din_given' => $din !== null,
                    'account_id' => $account->id,
                ], RequestContext::fromRequest(request()), Actor::user($actor->id));

                return $director;
            });
        } catch (FieldErrors $refused) {
            // The account's own name check comes first; say what it means here.
            throw isset($refused->errors['name']) && $refused->errors['name'] === (string) __('This company already has one with that name.')
                ? FieldErrors::of('name', (string) __('This company already has a director or an account with that name.'))
                : $refused;
        } catch (QueryException $e) {
            if ((string) $e->getCode() === '23505') {
                throw FieldErrors::of('name', (string) __('This company already has a director or an account with that name.'));
            }

            throw $e;
        }
    }

    /**
     * @throws AuthorizationException|FieldErrors with translated reasons
     */
    public function archive(User $actor, CompanyDirector $director): CompanyDirector
    {
        $company = Company::query()->findOrFail($director->company_id);
        $this->assertMay($actor, $company);

        if ($director->isArchived()) {
            throw FieldErrors::of('director', (string) __('This director is already archived.'));
        }

        return $this->db->connection()->transaction(function () use ($actor, $director): CompanyDirector {
            $director->forceFill(['archived_at' => now()])->save();
            $closed = $this->accounts->closeDirectorAccount($actor, Account::query()->findOrFail($director->account_id));
            $this->audit->record('director.archived', $director, null, [
                'name' => $director->name,
                'account_archived' => $closed,
            ], RequestContext::fromRequest(request()), Actor::user($actor->id));

            return $director;
        });
    }

    /**
     * @throws AuthorizationException|FieldErrors with translated reasons
     */
    public function restore(User $actor, CompanyDirector $director): CompanyDirector
    {
        $company = Company::query()->findOrFail($director->company_id);
        $this->assertMay($actor, $company);

        if (! $director->isArchived()) {
            throw FieldErrors::of('director', (string) __('This director is in use.'));
        }

        try {
            return $this->db->connection()->transaction(function () use ($actor, $director): CompanyDirector {
                $director->forceFill(['archived_at' => null])->save();
                $this->accounts->reopenDirectorAccount($actor, Account::query()->findOrFail($director->account_id));
                $this->audit->record('director.restored', $director, null, ['name' => $director->name], RequestContext::fromRequest(request()), Actor::user($actor->id));

                return $director;
            });
        } catch (QueryException $e) {
            if ((string) $e->getCode() === '23505') {
                throw FieldErrors::of('director', (string) __('This company already has a director or an account with that name.'));
            }

            throw $e;
        }
    }

    private function assertMay(User $actor, Company $company): void
    {
        if (! $this->mayManage($actor, $company)) {
            throw new AuthorizationException((string) __('You need the permission “:permission” to do this.', [
                'permission' => __($this->permissions->tenantPermissions()[self::PERMISSION] ?? self::PERMISSION),
            ]));
        }
    }
}
