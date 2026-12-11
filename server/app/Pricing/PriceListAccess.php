<?php

declare(strict_types=1);

namespace App\Pricing;

use App\Masters\MasterAccess;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Auth\Access\Gate;

/**
 * Who sees and changes price lists (ADR 0030 §6). Every change is a price
 * change for all the customers on the list, at every branch, so it needs
 * price_lists.manage for the whole business, as an item's price does.
 */
final readonly class PriceListAccess
{
    public const VIEW = 'price_lists.view';

    public const MANAGE = 'price_lists.manage';

    public function __construct(
        private Gate $gate,
        private MasterAccess $masters,
    ) {}

    public function canView(User $actor): bool
    {
        return $this->gate->forUser($actor)->allows(self::VIEW);
    }

    public function canManage(User $actor): bool
    {
        return $this->masters->canManage($actor, self::MANAGE);
    }

    /**
     * @throws AuthorizationException with a translated reason
     */
    public function assertCanManage(User $actor): void
    {
        $this->masters->assertCanManage($actor, self::MANAGE);
    }
}
