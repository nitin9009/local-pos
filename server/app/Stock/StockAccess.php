<?php

declare(strict_types=1);

namespace App\Stock;

use App\Authorization\PermissionCatalogue;
use App\Authorization\TenantAccess;
use App\Models\Branch;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Auth\Access\Gate;

/**
 * Who may change a branch's stock (ADR 0032 §5): holders of stock.adjust
 * at that branch, through a role for the whole business, the branch's
 * company, or the branch itself. Opening stock needs nothing more; typing
 * a rate needs see_cost_and_margin as well (ItemAccess).
 *
 * Who may see it: stock.view at the branch, through the Gate, so support
 * mode reads it as it reads any *.view (ADR 0024).
 */
final readonly class StockAccess
{
    public const PERMISSION = 'stock.adjust';

    public const VIEW = 'stock.view';

    public function __construct(
        private TenantAccess $access,
        private PermissionCatalogue $catalogue,
        private Gate $gate,
    ) {}

    public function canView(User $user, Branch $branch): bool
    {
        return $this->gate->forUser($user)->allows(self::VIEW, [$branch]);
    }

    /**
     * Branches in use whose stock the user may see, by name, with their
     * companies: two queries.
     *
     * @return list<Branch>
     */
    public function viewableBranches(User $user): array
    {
        return $this->branches(fn (Branch $branch): bool => $this->canView($user, $branch));
    }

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
        return $this->branches(fn (Branch $branch): bool => $this->canAdjust($user, $branch));
    }

    /**
     * @param  \Closure(Branch): bool  $allowed
     * @return list<Branch>
     */
    private function branches(\Closure $allowed): array
    {
        return array_values(Branch::query()
            ->with('company:id,name,archived_at')
            ->whereNull('archived_at')
            ->orderBy('name')
            ->orderBy('id')
            ->get(['id', 'tenant_id', 'company_id', 'name'])
            ->filter(fn (Branch $branch): bool => $branch->company !== null && $branch->company->archived_at === null && $allowed($branch))
            ->all());
    }
}
