<?php

declare(strict_types=1);

namespace App\Stock;

use App\Authorization\PermissionCatalogue;
use App\Authorization\TenantAccess;
use App\Models\Branch;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;

/**
 * Who may change a branch's stock (ADR 0032 §5): holders of stock.adjust
 * at that branch, through a role for the whole business, the branch's
 * company, or the branch itself. Opening stock needs nothing more; typing
 * a rate needs see_cost_and_margin as well (ItemAccess).
 */
final readonly class StockAccess
{
    public const PERMISSION = 'stock.adjust';

    public function __construct(
        private TenantAccess $access,
        private PermissionCatalogue $catalogue,
    ) {}

    public function canAdjust(User $user, Branch $branch): bool
    {
        return $this->access->allows($user, self::PERMISSION, $branch);
    }

    /**
     * @throws AuthorizationException with a translated reason
     */
    public function assertCanAdjust(User $user, Branch $branch): void
    {
        if (! $this->canAdjust($user, $branch)) {
            throw new AuthorizationException((string) __('You need the permission “:permission” at this branch.', [
                'permission' => __($this->catalogue->tenantPermissions()[self::PERMISSION] ?? self::PERMISSION),
            ]));
        }
    }

    /**
     * Branches in use where the user may change the stock, by name, with
     * their companies: two queries.
     *
     * @return list<Branch>
     */
    public function adjustableBranches(User $user): array
    {
        return array_values(Branch::query()
            ->with('company:id,name,archived_at')
            ->whereNull('archived_at')
            ->orderBy('name')
            ->orderBy('id')
            ->get(['id', 'tenant_id', 'company_id', 'name'])
            ->filter(fn (Branch $branch): bool => $branch->company !== null && $branch->company->archived_at === null && $this->canAdjust($user, $branch))
            ->all());
    }
}
