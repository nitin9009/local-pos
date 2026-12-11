<?php

declare(strict_types=1);

namespace App\Accounting;

use App\Authorization\PermissionCatalogue;
use App\Models\Company;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Auth\Access\Gate;

/**
 * Who may see and change a company's books (ADR 0031): each permission is
 * checked against the company, so an Accountant of one company sees and
 * changes only its accounts.
 */
final readonly class AccountingAccess
{
    public function __construct(
        private PermissionCatalogue $permissions,
        private Gate $gate,
    ) {}

    /**
     * The companies in use where $user holds $permission, by name: one query.
     *
     * @return list<Company>
     */
    public function companies(User $user, string $permission = 'accounts.view'): array
    {
        return array_values(Company::query()
            ->whereNull('archived_at')
            ->orderBy('name')
            ->orderBy('id')
            ->get()
            ->filter(fn (Company $company): bool => $this->can($user, $permission, $company))
            ->all());
    }

    /**
     * The company a page shows: the one asked for, else the first; null
     * when the user sees the books of none.
     *
     * @param  list<Company>  $companies
     */
    public function pick(array $companies, ?string $companyId): ?Company
    {
        if ($companyId === null) {
            return $companies[0] ?? null;
        }

        foreach ($companies as $company) {
            if ($company->id === $companyId) {
                return $company;
            }
        }

        abort(404);
    }

    public function can(User $user, string $permission, Company $company): bool
    {
        return $this->gate->forUser($user)->allows($permission, [$company]);
    }

    /**
     * @throws AuthorizationException with a translated reason
     */
    public function assertCan(User $user, string $permission, Company $company): void
    {
        if (! $this->can($user, $permission, $company)) {
            throw new AuthorizationException((string) __('You need the permission “:permission” to do this.', [
                'permission' => __($this->permissions->tenantPermissions()[$permission] ?? $permission),
            ]));
        }
    }
}
