<?php

declare(strict_types=1);

namespace App\Counter;

use App\Authorization\PermissionCatalogue;
use App\Authorization\TenantAccess;
use App\Models\Branch;
use App\Models\Counter;
use App\Models\Membership;
use App\Models\MembershipRole;

/**
 * What a person may do at a counter (ADR 0023 §3): only the counter
 * permissions, and only those their roles hold at that counter. A Manager
 * signing in by PIN gets no back-office access through it.
 *
 * Memberships must come with assignments.role.permissions, .branch and
 * .counter loaded (TenantAccess::load does this).
 */
final readonly class CounterAccess
{
    public const PERMISSIONS = ['sales.bill', 'sales.return', 'sales.void', 'sales.approve', 'shifts.own', 'shifts.approve'];

    public function __construct(
        private TenantAccess $access,
        private PermissionCatalogue $catalogue,
    ) {}

    /**
     * Active assignments that apply at $counter and hold a counter permission.
     *
     * @return list<MembershipRole>
     */
    public function assignmentsAt(Membership $membership, Counter $counter): array
    {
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
     * @return array<string, int|bool>
     */
    public function limitsAt(Membership $membership, Counter $counter): array
    {
        return $this->catalogue->mostGenerous(array_map(
            fn (MembershipRole $assignment): array => $assignment->role->limits,
            $this->assignmentsAt($membership, $counter),
        ));
    }

    /** Whether any active role of $membership holds a counter permission anywhere. */
    public function isCashier(Membership $membership): bool
    {
        foreach (TenantAccess::activeAssignmentsOf($membership) as $assignment) {
            if (array_intersect($assignment->role->permissionKeys(), self::PERMISSIONS) !== []) {
                return true;
            }
        }

        return false;
    }

    /**
     * Branch codes where the cashier's counter roles apply: a PIN may not be
     * one of them (ADR 0023 §2). Counters have no code yet.
     *
     * @param  iterable<Branch>  $branches  the tenant's branches
     * @return list<string>
     */
    public function reservedCodes(Membership $membership, iterable $branches): array
    {
        $codes = [];

        foreach (TenantAccess::activeAssignmentsOf($membership) as $assignment) {
            if (array_intersect($assignment->role->permissionKeys(), self::PERMISSIONS) === []) {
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
