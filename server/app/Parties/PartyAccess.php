<?php

declare(strict_types=1);

namespace App\Parties;

use App\Authorization\PermissionCatalogue;
use App\Authorization\TenantAccess;
use App\Masters\MasterAccess;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Auth\Access\Gate;

/**
 * Who may change customers and suppliers (ADR 0029 §2, §5).
 *
 *  - parties.manage anywhere adds parties and changes their details, and
 *    sees phone numbers in full; with parties.view only, a phone is masked;
 *  - parties.manage for the whole business (MasterAccess) changes credit
 *    limits and days, archives and restores: parties are shared by every
 *    company and branch;
 *  - only the business's owner anonymises a party.
 */
final readonly class PartyAccess
{
    public const PERMISSION = 'parties.manage';

    public function __construct(
        private Gate $gate,
        private MasterAccess $masters,
        private TenantAccess $access,
        private PermissionCatalogue $permissions,
    ) {}

    /**
     * parties.manage somewhere in the business. The Gate also answers a
     * Super Admin in support mode (ADR 0024).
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
     * The owner's own membership only: never a Super Admin in support
     * mode, who has none.
     */
    public function canAnonymise(User $actor): bool
    {
        return $this->access->isOwner($actor);
    }

    /**
     * @throws AuthorizationException with a translated reason
     */
    public function assertCanManage(User $actor): void
    {
        if (! $this->canManage($actor)) {
            throw new AuthorizationException((string) __('You need the permission “:permission” to do this.', [
                'permission' => $this->permissionName(),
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
    public function assertCanAnonymise(User $actor): void
    {
        if (! $this->canAnonymise($actor)) {
            throw new AuthorizationException((string) __('Only the business’s owner can anonymise a party.'));
        }
    }

    /** The permission's description, translated, for refusals. */
    public function permissionName(): string
    {
        return (string) __($this->permissions->tenantPermissions()[self::PERMISSION] ?? self::PERMISSION);
    }
}
