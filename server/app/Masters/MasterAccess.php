<?php

declare(strict_types=1);

namespace App\Masters;

use App\Authorization\PermissionCatalogue;
use App\Authorization\TenantAccess;
use App\Models\MembershipRole;
use App\Models\User;
use App\SupportAccess\SupportContext;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Auth\Access\Gate;

/**
 * Who may change the business-wide masters: units and tax rates (ADR 0026
 * §4). They apply to every company and branch, so changing them takes a
 * role for the whole business, as for business-wide settings (ADR 0025).
 * A Super Admin in support mode only through an approved elevation
 * (ADR 0024).
 */
final readonly class MasterAccess
{
    public function __construct(
        private TenantAccess $access,
        private PermissionCatalogue $permissions,
        private SupportContext $support,
        private Gate $gate,
    ) {}

    public function canManage(User $actor, string $permission): bool
    {
        if ($this->support->active() && $this->support->isFor($actor)) {
            return $this->gate->forUser($actor)->allows($permission);
        }

        return array_filter(
            $this->access->assignmentsHolding($actor, $permission),
            fn (MembershipRole $assignment): bool => $assignment->isTenantWide(),
        ) !== [];
    }

    /**
     * @throws AuthorizationException with a translated reason
     */
    public function assertCanManage(User $actor, string $permission): void
    {
        if (! $this->canManage($actor, $permission)) {
            throw new AuthorizationException((string) __('You need the permission “:permission” for the whole business to do this.', [
                'permission' => __($this->permissions->tenantPermissions()[$permission] ?? $permission),
            ]));
        }
    }
}
