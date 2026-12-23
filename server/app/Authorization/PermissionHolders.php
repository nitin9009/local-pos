<?php

declare(strict_types=1);

namespace App\Authorization;

use App\Models\Branch;
use App\Models\Membership;
use Illuminate\Database\Eloquent\Builder;

/**
 * Who holds a permission at a branch: active members of the business,
 * with a user who is not deactivated, holding it through a role that is
 * not archived and whose scope covers the branch: the whole business, its
 * company, or the branch itself (not a single counter).
 *
 * Used for notices (Notices::toHoldersAt) and to know whether anyone but
 * the person who closed a shift may approve it (ADR 0042 §6). One query.
 */
final class PermissionHolders
{
    /** @return Builder<Membership> */
    public static function at(string $permission, Branch $branch): Builder
    {
        return Membership::query()
            ->where('status', Membership::STATUS_ACTIVE)
            ->whereHas('user', fn (Builder $query) => $query->whereNull('deactivated_at'))
            ->whereHas('assignments', fn (Builder $query) => $query
                ->whereNull('counter_id')
                ->where(fn (Builder $scope) => $scope
                    ->where(fn (Builder $tenant) => $tenant->whereNull('company_id')->whereNull('branch_id'))
                    ->orWhere('branch_id', $branch->id)
                    ->orWhere(fn (Builder $company) => $company->whereNull('branch_id')->where('company_id', $branch->company_id)))
                ->whereHas('role', fn (Builder $role) => $role
                    ->whereNull('archived_at')
                    ->whereHas('permissions', fn (Builder $held) => $held->where('permission_key', $permission))));
    }
}
