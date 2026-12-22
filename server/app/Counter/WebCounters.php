<?php

declare(strict_types=1);

namespace App\Counter;

use App\Authorization\TenantAccess;
use App\Models\Counter;
use App\Models\User;
use Illuminate\Support\Facades\Gate;

/**
 * Who bills at the web counter, and where (ADR 0035 §6).
 *
 *  - A web counter (counters.kind = web) is used by anyone whose sales.bill
 *    covers it: a role at the business, its company, its branch or the
 *    counter itself. Unlike a PIN at a device counter, no explicit counter
 *    role is needed: the user signs in with their own account.
 *  - The "POS counter" button shows to anyone holding sales.bill somewhere.
 *  - Someone whose only rights are the counter's (sales.*, shifts.*), a
 *    Cashier, lands on /counter after sign-in.
 *
 * Checked through the Gate, so support mode, which never bills, is refused
 * as everywhere else.
 */
final readonly class WebCounters
{
    public const PERMISSION = 'sales.bill';

    public function __construct(private TenantAccess $access) {}

    public function showsButton(User $user): bool
    {
        return Gate::forUser($user)->allows(self::PERMISSION);
    }

    public function mayBill(User $user, Counter $counter): bool
    {
        $counter->loadMissing('branch.company');

        return $counter->isWeb()
            && $counter->archived_at === null
            && $counter->branch->archived_at === null
            && $counter->branch->company?->archived_at === null
            && Gate::forUser($user)->allows(self::PERMISSION, $counter);
    }

    /**
     * The web counters $user may bill at, by company, branch and name. One
     * query: the rights are already in memory.
     *
     * @return list<Counter>
     */
    public function counters(User $user): array
    {
        $counters = Counter::query()
            ->where('kind', Counter::KIND_WEB)
            ->whereNull('archived_at')
            ->with('branch.company')
            ->get();

        $mine = array_values(array_filter($counters->all(), fn (Counter $counter): bool => $this->mayBill($user, $counter)));
        usort($mine, fn (Counter $a, Counter $b): int => [$a->branch->company->name ?? '', $a->branch->name, $a->name] <=> [$b->branch->company->name ?? '', $b->branch->name, $b->name]);

        return $mine;
    }

    /**
     * Whether everything $user holds is the counter's: they land on /counter.
     */
    public function onlyBills(User $user): bool
    {
        $held = [];

        foreach (TenantAccess::activeAssignmentsOf($this->access->membership($user)) as $assignment) {
            $held = [...$held, ...$assignment->role->permissionKeys()];
        }

        return in_array(self::PERMISSION, $held, true) && array_diff($held, CounterAccess::PERMISSIONS) === [];
    }

    /**
     * The most a line or the bill may be discounted at $counter, in basis
     * points: the most generous limit of $user's roles there.
     */
    public function maxDiscount(User $user, Counter $counter): int
    {
        $limit = $this->access->limits($user, $counter)['max_discount_basis_points'] ?? 0;

        return is_int($limit) ? $limit : 0;
    }
}
