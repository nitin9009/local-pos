<?php

declare(strict_types=1);

namespace App\Devices;

use App\Authorization\PermissionCatalogue;
use App\Authorization\TenantAccess;
use App\Models\Branch;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;

/**
 * Who may manage a branch's counters and devices (ADR 0022): holders of
 * devices.manage at that branch, through a role for the whole business,
 * the branch's company, or the branch itself.
 */
final readonly class DeviceAuthorization
{
    public const PERMISSION = 'devices.manage';

    public function __construct(
        private TenantAccess $access,
        private PermissionCatalogue $catalogue,
    ) {}

    public function canManage(User $user, Branch $branch): bool
    {
        return $this->access->allows($user, self::PERMISSION, $branch);
    }

    /**
     * @throws AuthorizationException with a translated reason
     */
    public function assertCanManage(User $user, Branch $branch): void
    {
        if (! $this->canManage($user, $branch)) {
            throw new AuthorizationException((string) __('You need the permission “:permission” at this branch.', [
                'permission' => __($this->catalogue->tenantPermissions()[self::PERMISSION] ?? self::PERMISSION),
            ]));
        }
    }

    /**
     * Branches (not archived) where the user may manage counters and devices.
     *
     * @return list<Branch>
     */
    public function manageableBranches(User $user): array
    {
        return array_values(Branch::query()
            ->whereNull('archived_at')
            ->orderBy('name')
            ->get(['id', 'tenant_id', 'company_id', 'name'])
            ->filter(fn (Branch $branch): bool => $this->canManage($user, $branch))
            ->all());
    }
}
