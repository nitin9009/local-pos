<?php

declare(strict_types=1);

namespace App\Sales;

use App\Models\Branch;
use App\Models\Counter;
use App\Models\User;
use Illuminate\Contracts\Auth\Access\Gate;
use Illuminate\Support\Collection;

/**
 * Who sees and reprints bills and credit notes in the back office (ADR
 * 0043, S8). `sales.view` to see them, `sales.reprint` to print a copy,
 * each checked at the branch: a role for the branch (or its company, or
 * the whole business) covers every counter there; a role for one counter
 * covers that counter's documents only. The Gate also answers a Super
 * Admin in support mode, who may see but never reprint (sales.reprint is
 * in support.excluded_permissions).
 */
final readonly class BillAccess
{
    public const VIEW = 'sales.view';

    public const REPRINT = 'sales.reprint';

    public function __construct(private Gate $gate) {}

    /**
     * The branches where $user holds $ability, at the branch or at one of
     * its counters, by name, with their companies. Two queries.
     *
     * @return Collection<int, Branch>
     */
    public function branches(User $user, string $ability = self::VIEW): Collection
    {
        $gate = $this->gate->forUser($user);
        $counters = Counter::query()->get(['id', 'tenant_id', 'branch_id', 'name', 'code', 'kind', 'archived_at'])->groupBy('branch_id');

        return Branch::query()->with('company')->orderBy('name')->get()
            ->filter(fn (Branch $branch): bool => $gate->allows($ability, $branch)
                || $counters->get($branch->id, collect())->contains(fn (Counter $counter): bool => $gate->allows($ability, $counter->setRelation('branch', $branch))))
            ->values();
    }

    /**
     * The counters at $branch whose documents $user may see with $ability:
     * null for all of them (a role at the branch or above).
     *
     * @param  Collection<int, Counter>  $counters  the branch's counters
     * @return list<string>|null
     */
    public function counterIds(User $user, Branch $branch, Collection $counters, string $ability = self::VIEW): ?array
    {
        $gate = $this->gate->forUser($user);

        if ($gate->allows($ability, $branch)) {
            return null;
        }

        return array_values($counters
            ->filter(fn (Counter $counter): bool => $gate->allows($ability, $counter->setRelation('branch', $branch)))
            ->pluck('id')
            ->all());
    }

    /** Whether $user may $ability a document of $counter at $branch. */
    public function allows(User $user, string $ability, Branch $branch, Counter $counter): bool
    {
        $gate = $this->gate->forUser($user);

        return $gate->allows($ability, $branch) || $gate->allows($ability, $counter->setRelation('branch', $branch));
    }
}
