<?php

declare(strict_types=1);

namespace App\Authorization;

use App\Models\Membership;
use App\Models\MembershipRole;
use App\Models\Role;
use App\Models\User;
use App\Settings\Settings;

/**
 * Who must use two-factor sign-in (ADR 0027 and its amendment).
 *
 *  - A Super Admin, always.
 *  - In a business that turned on `security.require_two_factor`: anyone
 *    holding its Admin or Accountant role. The owner only once their
 *    two-factor is confirmed, so turning the setting on never shuts the
 *    owner out; from then on they can't turn it off either.
 *  - Everyone else chooses for themselves.
 *
 * Checked per business, because one person can be an Admin in one business
 * and a Cashier in another (ADR 0007). Stateless: the membership and the
 * settings are memoised by TenantAccess and Settings for the request.
 */
final readonly class TwoFactorRule
{
    public const SETTING = 'security.require_two_factor';

    /** System roles the business setting applies to. */
    public const ROLES = [Role::ADMIN, Role::ACCOUNTANT];

    public const BY_PLATFORM = 'platform';

    public const BY_BUSINESS = 'business';

    /** A dismissed suggestion to set it up comes back after this many days. */
    public const PROMPT_AGAIN_AFTER_DAYS = 30;

    public function __construct(
        private TenantAccess $access,
        private Settings $settings,
    ) {}

    /**
     * Why $user must use two-factor sign-in, or null when it's their choice.
     *
     * @return self::BY_*|null
     */
    public function requiredBy(User $user): ?string
    {
        if ($user->is_super_admin === true) {
            return self::BY_PLATFORM;
        }

        $membership = $this->access->membership($user);

        if ($membership === null || ! self::holdsCoveredRole($membership)) {
            return null;
        }

        // Never shuts the owner out: it binds them once they have set it up.
        if ($membership->is_owner && ! $user->hasConfirmedTwoFactor()) {
            return null;
        }

        return $this->settings->get(self::SETTING) === true ? self::BY_BUSINESS : null;
    }

    /**
     * Whether $user should be shown the suggestion to set up two-factor
     * sign-in: an owner or Admin of the current business, without it.
     */
    public function shouldSuggest(User $user): bool
    {
        if ($user->hasConfirmedTwoFactor()) {
            return false;
        }

        $membership = $this->access->membership($user);

        return $membership !== null && ($membership->is_owner || self::holdsRole($membership, [Role::ADMIN]));
    }

    private static function holdsCoveredRole(Membership $membership): bool
    {
        return self::holdsRole($membership, self::ROLES);
    }

    /**
     * @param  list<string>  $systemKeys
     */
    private static function holdsRole(Membership $membership, array $systemKeys): bool
    {
        foreach (TenantAccess::activeAssignmentsOf($membership) as $assignment) {
            /** @var MembershipRole $assignment */
            if (in_array($assignment->role->system_key, $systemKeys, true)) {
                return true;
            }
        }

        return false;
    }
}
