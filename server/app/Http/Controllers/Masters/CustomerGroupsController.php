<?php

declare(strict_types=1);

namespace App\Http\Controllers\Masters;

use App\Http\Controllers\Concerns\AttemptsChanges;
use App\Http\Controllers\Controller;
use App\Models\CustomerGroup;
use App\Models\User;
use App\Parties\CustomerGroupService;
use App\Parties\PartyAccess;
use App\Pricing\PriceListAccess;
use Closure;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Masters → Customer groups (ADR 0029 §3). The page needs parties.view;
 * adding needs parties.manage anywhere, renaming, archiving and restoring
 * need it for the whole business (CustomerGroupService).
 */
final class CustomerGroupsController extends Controller
{
    use AttemptsChanges;

    public function __construct(
        private readonly CustomerGroupService $groups,
        private readonly PartyAccess $access,
    ) {}

    /** Three queries: the groups, their customer counts and their price lists. */
    public function index(#[CurrentUser] User $user, PriceListAccess $priceLists): Response
    {
        $counts = $this->groups->customerCounts();
        $all = CustomerGroup::query()->with('priceList:id,name')->orderBy('name')->get(['id', 'name', 'price_list_id', 'archived_at']);

        return Inertia::render('masters/customer-groups', [
            'groups' => $all->whereNull('archived_at')->map(fn (CustomerGroup $group): array => [
                'id' => $group->id,
                'name' => $group->name,
                'customers' => $counts[$group->id] ?? 0,
                'price_list' => $group->priceList === null ? null : ['id' => $group->priceList->id, 'name' => $group->priceList->name],
            ])->values()->all(),
            'archivedGroups' => $all->whereNotNull('archived_at')->map(fn (CustomerGroup $group): array => [
                'id' => $group->id,
                'name' => $group->name,
            ])->values()->all(),
            'nameMax' => CustomerGroupService::NAME_MAX,
            'canManage' => $this->access->canManage($user),
            'canManageWholeBusiness' => $this->access->canManageWholeBusiness($user),
            'canSeePriceLists' => $priceLists->canView($user),
        ]);
    }

    public function store(Request $request, #[CurrentUser] User $user): RedirectResponse
    {
        $input = $request->validate(['name' => ['required', 'string', 'max:'.CustomerGroupService::NAME_MAX]]);

        return $this->attempt(fn () => $this->groups->create($user, (string) $input['name']), __('Customer group added.'));
    }

    public function update(Request $request, #[CurrentUser] User $user, string $group): RedirectResponse
    {
        $input = $request->validate(['name' => ['required', 'string', 'max:'.CustomerGroupService::NAME_MAX]]);
        $found = CustomerGroup::query()->findOrFail($group);

        return $this->attempt(fn () => $this->groups->rename($user, $found, (string) $input['name']), __('Customer group saved.'));
    }

    public function archive(#[CurrentUser] User $user, string $group): RedirectResponse
    {
        $found = CustomerGroup::query()->findOrFail($group);

        return $this->attempt(fn () => $this->groups->archive($user, $found), __('Customer group archived.'));
    }

    public function restore(#[CurrentUser] User $user, string $group): RedirectResponse
    {
        $found = CustomerGroup::query()->findOrFail($group);

        return $this->attempt(fn () => $this->groups->restore($user, $found), __('Customer group restored.'));
    }

    /**
     * @param  Closure(): mixed  $change
     */
    private function attempt(Closure $change, string $done): RedirectResponse
    {
        return $this->attemptChange($change, $done, 'group');
    }
}
