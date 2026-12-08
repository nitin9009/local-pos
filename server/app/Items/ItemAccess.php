<?php

declare(strict_types=1);

namespace App\Items;

use App\Authorization\PermissionCatalogue;
use App\Authorization\TenantAccess;
use App\Masters\MasterAccess;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Auth\Access\Gate;

/**
 * Who may change items, and who sees cost (ADR 0028 §3, §4).
 *
 *  - items.manage anywhere adds items, variants, packs and barcodes, and
 *    changes names, SKUs and options;
 *  - items.manage for the whole business (MasterAccess) changes an
 *    existing price, MRP, cost, tax rate or HSN code, and archives;
 *  - cost is shown and accepted only when see_cost_and_margin allows it.
 */
final readonly class ItemAccess
{
    public const PERMISSION = 'items.manage';

    public function __construct(
        private Gate $gate,
        private MasterAccess $masters,
        private TenantAccess $access,
        private PermissionCatalogue $permissions,
    ) {}

    /**
     * items.manage somewhere in the business. The Gate also answers a Super
     * Admin in support mode (ADR 0024).
     */
    public function canManage(User $actor): bool
    {
        return $this->gate->forUser($actor)->allows(self::PERMISSION);
    }

    public function canManageWholeBusiness(User $actor): bool
    {
        return $this->masters->canManage($actor, self::PERMISSION);
    }

    /**
     * The most generous of the user's roles. Items are shared by every
     * company and branch, so every role counts.
     */
    public function canSeeCost(User $actor): bool
    {
        return ($this->access->limits($actor)['see_cost_and_margin'] ?? false) === true;
    }

    /**
     * @throws AuthorizationException with a translated reason
     */
    public function assertCanManage(User $actor): void
    {
        if (! $this->canManage($actor)) {
            throw new AuthorizationException((string) __('You need the permission “:permission” to do this.', [
                'permission' => __($this->permissions->tenantPermissions()[self::PERMISSION] ?? self::PERMISSION),
            ]));
        }
    }

    /**
     * @throws AuthorizationException with a translated reason
     */
    public function assertCanManageWholeBusiness(User $actor): void
    {
        $this->masters->assertCanManage($actor, self::PERMISSION);
    }

    /**
     * @throws AuthorizationException with a translated reason
     */
    public function assertCanSeeCost(User $actor): void
    {
        if (! $this->canSeeCost($actor)) {
            throw new AuthorizationException((string) __('Your role doesn’t allow “:limit”, so you can’t set a cost price.', [
                'limit' => __((string) config('permissions.limits.see_cost_and_margin.label')),
            ]));
        }
    }
}
