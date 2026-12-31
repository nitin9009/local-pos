<?php

declare(strict_types=1);

namespace App\Counter;

use App\Authorization\PermissionCatalogue;
use App\Authorization\TenantAccess;
use App\Models\Branch;
use App\Models\Counter;
use App\Models\Membership;
use App\Models\MembershipRole;
use App\Models\Role;

/**
 * Who may use a counter, and what they may do there (ADR 0023 §3 and the
 * amendment of 3 Dec 2026):
 *  - only someone with an explicit counter role (Cashier, or a custom role
 *    with the counter scope) given for that counter or its branch may sign
 *    in there. Admins and Managers included: holding sales permissions
 *    elsewhere is not enough;
 *  - once in, the session carries the counter permissions of every role
 *    that applies at that counter, so a Manager who is also a Cashier there
 *    can approve; never any back-office permission.
 *
 * Memberships must come with assignments.role.permissions, .branch and
 * .counter loaded (TenantAccess::load does this).
 */
final readonly class CounterAccess
{
    public const PERMISSIONS = ['sales.bill', 'sales.return', 'sales.void', 'sales.approve', 'shifts.own', 'shifts.approve'];

    /**
     * The pay-outs a counter app's cashier may record (S7b-3b), pulled for
     * the app to offer (A8-0). Not part of a PIN session: the server judges
     * a device's pay-out by the cashier's own rights at the counter, as
     * DeviceShiftEntries does, and flags one without them.
     */
    public const PAY_OUT_PERMISSIONS = ['shifts.pay_expenses', 'shifts.owner_cash'];

    public function __construct(
        private TenantAccess $access,
        private PermissionCatalogue $catalogue,
    ) {}

    /** Whether $membership has an explicit counter role that applies at $counter. */
    public function mayUse(Membership $membership, Counter $counter): bool
    {
        foreach (TenantAccess::activeAssignmentsOf($membership) as $assignment) {
            if (self::isCounterRole($assignment) && $this->access->covers($assignment, $counter)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Active assignments that apply at $counter and hold a counter
     * permission; none at all without an explicit counter role there.
     *
     * @return list<MembershipRole>
     */
    public function assignmentsAt(Membership $membership, Counter $counter): array
    {
        if (! $this->mayUse($membership, $counter)) {
            return [];
        }

        return array_values(array_filter(
            TenantAccess::activeAssignmentsOf($membership),
            fn (MembershipRole $assignment): bool => $this->access->covers($assignment, $counter)
                && array_intersect($assignment->role->permissionKeys(), self::PERMISSIONS) !== [],
        ));
    }

    /**
     * @return list<string>
     */
    public function permissionsAt(Membership $membership, Counter $counter): array
    {
        $held = [];
        foreach ($this->assignmentsAt($membership, $counter) as $assignment) {
            $held = [...$held, ...array_intersect($assignment->role->permissionKeys(), self::PERMISSIONS)];
        }

        return array_values(array_intersect(self::PERMISSIONS, array_unique($held)));
    }

    /**
     * Which PAY_OUT_PERMISSIONS the cashier holds at $counter, as the Gate
     * answers for them there; none without a counter role there.
     *
     * @return list<string>
     */
    public function payOutRightsAt(Membership $membership, Counter $counter): array
    {
        if (! $this->mayUse($membership, $counter)) {
            return [];
        }

        return array_values(array_filter(
            self::PAY_OUT_PERMISSIONS,
            fn (string $permission): bool => $this->access->membershipAllows($membership, $permission, $counter),
        ));
    }

    /**
     * @return array<string, int|bool>
     */
    public function limitsAt(Membership $membership, Counter $counter): array
    {
        return $this->catalogue->mostGenerous(array_map(
            fn (MembershipRole $assignment): array => $assignment->role->limits,
            $this->assignmentsAt($membership, $counter),
        ));
    }

    /** Whether $membership has an explicit counter role anywhere: who may have a PIN. */
    public function isCashier(Membership $membership): bool
    {
        foreach (TenantAccess::activeAssignmentsOf($membership) as $assignment) {
            if (self::isCounterRole($assignment)) {
                return true;
            }
        }

        return false;
    }

    public static function isCounterRole(MembershipRole $assignment): bool
    {
        return $assignment->role->scope_type === Role::SCOPE_COUNTER;
    }

    /**
     * Branch codes where the cashier's counter roles apply: a PIN may not be
     * one of them (ADR 0023 §2). Counter codes (at most 4 characters, ADR
     * 0025) are always shorter than a PIN.
     *
     * @param  iterable<Branch>  $branches  the tenant's branches
     * @return list<string>
     */
    public function reservedCodes(Membership $membership, iterable $branches): array
    {
        $codes = [];

        foreach (TenantAccess::activeAssignmentsOf($membership) as $assignment) {
            if (! self::isCounterRole($assignment)) {
                continue;
            }

            foreach ($branches as $branch) {
                $inScope = $assignment->counter_id !== null
                    ? $assignment->branch_id === $branch->id
                    : $this->access->covers($assignment, $branch);

                if ($inScope) {
                    $codes[] = $branch->code;
                }
            }
        }

        return array_values(array_unique($codes));
    }
}
