<?php

declare(strict_types=1);

namespace App\Http\Controllers\People;

use App\Authorization\Hierarchy;
use App\Authorization\MembershipService;
use App\Authorization\TenantAccess;
use App\Counter\CounterAccess;
use App\Http\Controllers\Controller;
use App\Models\Branch;
use App\Models\CashierPin;
use App\Models\Company;
use App\Models\Counter;
use App\Models\Membership;
use App\Models\MembershipRole;
use App\Models\Role;
use App\Models\User;
use App\Pins\CashierPins;
use Closure;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use InvalidArgumentException;

/**
 * The People page (ADR 0004, ADR 0018): who belongs to the business, their
 * roles and where they apply. Listing needs users.view; every change needs
 * users.manage and then goes through MembershipService, which applies the
 * hierarchy. A refusal comes back as a translated message on the page.
 *
 * Cashiers (ADR 0023) get their role at a branch or one counter, and their
 * PIN is set, reset or unlocked here. Temporary PINs are shown once.
 */
final class PeopleController extends Controller
{
    public function __construct(
        private readonly MembershipService $memberships,
        private readonly Hierarchy $hierarchy,
        private readonly TenantAccess $access,
        private readonly CashierPins $pins,
        private readonly CounterAccess $counterAccess,
    ) {}

    /** Resetting every PIN needs a password confirmation this recent (seconds). */
    public const CONFIRMATION_WINDOW = 300;

    /**
     * About a dozen queries, however many people the business has.
     */
    public function index(#[CurrentUser] User $user): Response
    {
        $members = Membership::query()
            ->with([
                'user:id,name,email,deactivated_at',
                'assignments.role:id,tenant_id,name,system_key,level,scope_type,archived_at',
                'assignments.role.permissions:id,tenant_id,role_id,permission_key',
                'assignments.company:id,tenant_id,name',
                'assignments.branch:id,tenant_id,name,company_id',
                'assignments.counter:id,tenant_id,name,branch_id',
            ])
            ->get()
            ->sortBy(fn (Membership $membership): string => mb_strtolower($membership->user->name ?? ''))
            ->values();

        $canManageUsers = $this->access->allows($user, 'users.manage');
        $pins = CashierPin::query()->whereIn('membership_id', $members->modelKeys())->get()->keyBy('membership_id');
        $level = $this->access->level($user) ?? TenantAccess::UNASSIGNED_LEVEL;
        $isOwner = $this->access->isOwner($user);

        $roles = Role::query()
            ->whereNull('archived_at')
            ->where(fn ($query) => $query->where('level', '>', $level)->when($isOwner, fn ($q) => $q->orWhere('level', 2)))
            ->orderBy('level')
            ->orderBy('name')
            ->get(['id', 'name', 'system_key', 'level', 'scope_type']);

        return Inertia::render('people/index', [
            'members' => $members->map(fn (Membership $membership): array => [
                'id' => $membership->id,
                'name' => $membership->user->name ?? '',
                'email' => $membership->user->email ?? '',
                'is_you' => $membership->user_id === $user->id,
                'is_owner' => $membership->is_owner,
                'active' => $membership->isActive() && ($membership->user?->isActive() ?? false),
                'roles' => $membership->assignments
                    ->filter(fn (MembershipRole $assignment): bool => ! $assignment->role->isArchived())
                    ->map(fn (MembershipRole $assignment): array => [
                        'id' => $assignment->id,
                        'role' => $this->roleName($assignment->role),
                        'where' => $assignment->counter !== null
                            ? __(':counter at :branch', ['counter' => $assignment->counter->name, 'branch' => $assignment->branch->name ?? ''])
                            : ($assignment->branch->name ?? $assignment->company->name ?? null),
                    ])->values()->all(),
                'can_manage' => $canManageUsers && $this->allowed(fn () => $this->hierarchy->assertCanManageMember($user, $membership)),
                'pin' => $this->counterAccess->isCashier($membership) ? self::pinState($pins->get($membership->id)) : null,
            ])->all(),
            'roles' => $roles->map(fn (Role $role): array => [
                'id' => $role->id,
                'name' => $this->roleName($role),
                'scope_type' => $role->scope_type,
            ])->values()->all(),
            'companies' => Company::query()->whereNull('archived_at')->orderBy('name')->get(['id', 'name'])->toArray(),
            'branches' => Branch::query()->whereNull('archived_at')->orderBy('name')->get(['id', 'name'])->toArray(),
            'counters' => Counter::query()->whereNull('archived_at')->orderBy('name')->get(['id', 'name', 'branch_id'])->toArray(),
            'canManage' => $canManageUsers,
            'canResetAllPins' => $canManageUsers && array_filter(
                $this->access->assignmentsHolding($user, 'users.manage'),
                fn (MembershipRole $assignment): bool => $assignment->isTenantWide(),
            ) !== [],
        ]);
    }

    public function assignRole(Request $request, #[CurrentUser] User $user, string $membership): RedirectResponse
    {
        $validated = $request->validate([
            'role_id' => ['required', 'uuid', Rule::exists(Role::class, 'id')],
            'company_id' => ['nullable', 'uuid', Rule::exists(Company::class, 'id')],
            'branch_id' => ['nullable', 'uuid', Rule::exists(Branch::class, 'id')],
            'counter_id' => ['nullable', 'uuid', Rule::exists(Counter::class, 'id')],
        ]);

        $role = Role::query()->with('permissions')->findOrFail((string) $validated['role_id']);
        $scope = isset($validated['counter_id'])
            ? Counter::query()->with('branch')->findOrFail((string) $validated['counter_id'])
            : (isset($validated['branch_id'])
            ? Branch::query()->findOrFail((string) $validated['branch_id'])
            : (isset($validated['company_id']) ? Company::query()->findOrFail((string) $validated['company_id']) : null));

        return $this->attempt(
            fn () => $this->memberships->assignRole($user, $this->membership($membership), $role, $scope),
            __('Role given.'),
        );
    }

    public function removeRole(#[CurrentUser] User $user, string $membership, string $assignment): RedirectResponse
    {
        $target = $this->membership($membership);
        $found = MembershipRole::query()->where('membership_id', $target->id)->findOrFail($assignment);

        return $this->attempt(fn () => $this->memberships->removeRole($user, $found), __('Role removed.'));
    }

    public function deactivate(Request $request, #[CurrentUser] User $user, string $membership): RedirectResponse
    {
        $reason = (string) $request->validate(['reason' => ['required', 'string', 'max:500']])['reason'];

        return $this->attempt(
            fn () => $this->memberships->deactivate($user, $this->membership($membership), $reason),
            __('Access removed. The change is in the audit log.'),
        );
    }

    public function reactivate(Request $request, #[CurrentUser] User $user, string $membership): RedirectResponse
    {
        $reason = (string) $request->validate(['reason' => ['required', 'string', 'max:500']])['reason'];

        return $this->attempt(
            fn () => $this->memberships->reactivate($user, $this->membership($membership), $reason),
            __('Access restored. The change is in the audit log.'),
        );
    }

    /**
     * A new temporary PIN, shown once on the page this redirects to.
     */
    public function issuePin(#[CurrentUser] User $user, string $membership): RedirectResponse
    {
        $target = $this->membership($membership);

        try {
            $pin = $this->pins->issueTemporary($user, $target);
        } catch (AuthorizationException|InvalidArgumentException $e) {
            return back()->withErrors(['people' => $e->getMessage()]);
        }

        Inertia::flash('temporaryPins', [['name' => $target->user->name ?? '', 'pin' => $pin]]);

        return back();
    }

    public function unlockPin(#[CurrentUser] User $user, string $membership): RedirectResponse
    {
        return $this->attempt(fn () => $this->pins->unlock($user, $this->membership($membership)), __('PIN unlocked. The change is in the audit log.'));
    }

    /**
     * "Reset all PINs" (ADR 0023 §5): needs a password confirmation from the
     * last 5 minutes and a reason. The temporary PINs are shown once.
     */
    public function resetAllPins(Request $request, #[CurrentUser] User $user): RedirectResponse
    {
        $reason = (string) $request->validate(['reason' => ['required', 'string', 'max:500']])['reason'];
        $confirmedAt = (int) $request->session()->get('auth.password_confirmed_at', 0);

        if (time() - $confirmedAt > self::CONFIRMATION_WINDOW) {
            $request->session()->put('url.intended', route('people.index'));

            return redirect()->route('password.confirm')
                ->with('status', __('Confirm your password, then reset all PINs again.'));
        }

        try {
            $issued = $this->pins->resetAll($user, $reason);
        } catch (AuthorizationException|InvalidArgumentException $e) {
            return back()->withErrors(['people' => $e->getMessage()]);
        }

        Inertia::flash('temporaryPins', $issued);

        return back();
    }

    /**
     * What the page may show about a PIN: never the hash.
     *
     * @return array{state: string, locked_until: string|null, expires_at: string|null}
     */
    private static function pinState(?CashierPin $pin): array
    {
        return [
            'state' => match (true) {
                $pin === null => 'none',
                $pin->isLocked() => 'locked',
                $pin->must_change && $pin->isTemporaryExpired() => 'expired',
                $pin->must_change => 'temporary',
                default => 'set',
            },
            'locked_until' => $pin?->isLocked() === true ? $pin->locked_until?->toIso8601String() : null,
            'expires_at' => $pin?->must_change === true ? $pin->temporary_expires_at?->toIso8601String() : null,
        ];
    }

    /**
     * Row-level security keeps this to the current business.
     */
    private function membership(string $id): Membership
    {
        return Membership::query()->with('user:id,name')->findOrFail($id);
    }

    /**
     * @param  Closure(): mixed  $change
     */
    private function attempt(Closure $change, string $done): RedirectResponse
    {
        try {
            $change();
        } catch (AuthorizationException|InvalidArgumentException $e) {
            // Hierarchy and the services give translated reasons (ADR 0019).
            return back()->withErrors(['people' => $e->getMessage()]);
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => $done]);

        return back();
    }

    /**
     * @param  Closure(): void  $check
     */
    private function allowed(Closure $check): bool
    {
        try {
            $check();

            return true;
        } catch (AuthorizationException) {
            return false;
        }
    }

    private function roleName(Role $role): string
    {
        return $role->isSystem() ? (string) __($role->name) : $role->name;
    }
}
