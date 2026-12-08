<?php

declare(strict_types=1);

namespace App\Http\Controllers\People;

use App\Authorization\TenantAccess;
use App\Http\Controllers\Controller;
use App\Invitations\MemberInvitations;
use App\Invitations\OwnerInvitations;
use App\Models\Branch;
use App\Models\Company;
use App\Models\MemberInvitation;
use App\Models\Role;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use InvalidArgumentException;

/**
 * Invitations to join the business (ADR 0020). Behind `tenant` and
 * can:users.manage; each invitation is then checked like assigning its
 * role (Hierarchy), so a Manager who may manage users in one branch can
 * only invite into that branch, below their level.
 */
final class InvitationsController extends Controller
{
    public function __construct(
        private readonly MemberInvitations $invitations,
        private readonly TenantAccess $access,
    ) {}

    public function index(#[CurrentUser] User $user): Response
    {
        $level = $this->access->level($user) ?? TenantAccess::UNASSIGNED_LEVEL;
        $isOwner = $this->access->isOwner($user);

        // Roles this person could give: below their level (the owner may also invite Admins).
        $roles = Role::query()
            ->whereNull('archived_at')
            ->where(fn ($query) => $query->where('level', '>', $level)->when($isOwner, fn ($q) => $q->orWhere('level', 2)))
            ->orderBy('level')
            ->orderBy('name')
            ->get(['id', 'name', 'system_key', 'level', 'scope_type']);

        $invitations = MemberInvitation::query()->with(['role', 'company', 'branch'])->latest()->limit(100)->get();

        return Inertia::render('people/invitations', [
            'roles' => $roles->map(fn (Role $role): array => [
                'id' => $role->id,
                'name' => $role->isSystem() ? __($role->name) : $role->name,
                'scope_type' => $role->scope_type,
            ])->values()->all(),
            'companies' => Company::query()->whereNull('archived_at')->orderBy('name')->get(['id', 'name'])->toArray(),
            'branches' => Branch::query()->whereNull('archived_at')->orderBy('name')->get(['id', 'name', 'company_id'])->toArray(),
            'invitations' => $invitations->map(fn (MemberInvitation $invitation): array => [
                'id' => $invitation->id,
                'email' => $invitation->email,
                'role' => $invitation->role->isSystem() ? __($invitation->role->name) : $invitation->role->name,
                'where' => $invitation->scope()?->name,
                'status' => $invitation->status(),
                'open' => $invitation->isOpen(),
                'expires_at' => $invitation->expires_at?->toIso8601String(),
                'accepted_at' => $invitation->accepted_at?->toIso8601String(),
                'revoked_at' => $invitation->revoked_at?->toIso8601String(),
            ])->values()->all(),
            'validHours' => OwnerInvitations::ttlHours(),
        ]);
    }

    public function store(Request $request, #[CurrentUser] User $user): RedirectResponse
    {
        $validated = $request->validate([
            'email' => ['required', 'string', 'email', 'max:255'],
            'role_id' => ['required', 'uuid', Rule::exists(Role::class, 'id')],
            'company_id' => ['nullable', 'uuid', Rule::exists(Company::class, 'id')],
            'branch_id' => ['nullable', 'uuid', Rule::exists(Branch::class, 'id')],
        ]);

        $role = Role::query()->with('permissions')->findOrFail((string) $validated['role_id']);
        $scope = isset($validated['branch_id'])
            ? Branch::query()->findOrFail((string) $validated['branch_id'])
            : (isset($validated['company_id']) ? Company::query()->findOrFail((string) $validated['company_id']) : null);

        try {
            $this->invitations->invite($user, (string) $validated['email'], $role, $scope);
        } catch (AuthorizationException $e) {
            // Hierarchy's reason, already translated (ADR 0019).
            return back()->withErrors(['role_id' => $e->getMessage()])->withInput();
        } catch (InvalidArgumentException $e) {
            return back()->withErrors(['email' => $e->getMessage()])->withInput();
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Invitation sent.')]);

        return back();
    }

    public function resend(#[CurrentUser] User $user, string $invitation): RedirectResponse
    {
        try {
            $this->invitations->resend($user, $this->find($invitation));
        } catch (AuthorizationException $e) {
            return back()->withErrors(['invitation' => $e->getMessage()]);
        } catch (InvalidArgumentException $e) {
            return back()->withErrors(['invitation' => $e->getMessage()]);
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Invitation sent again. The earlier link no longer works.')]);

        return back();
    }

    public function revoke(#[CurrentUser] User $user, string $invitation): RedirectResponse
    {
        try {
            $this->invitations->revoke($user, $this->find($invitation));
        } catch (AuthorizationException $e) {
            return back()->withErrors(['invitation' => $e->getMessage()]);
        } catch (InvalidArgumentException $e) {
            return back()->withErrors(['invitation' => $e->getMessage()]);
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Invitation revoked.')]);

        return back();
    }

    private function find(string $id): MemberInvitation
    {
        // Row-level security keeps this to the current business.
        return MemberInvitation::query()->with(['role.permissions', 'company', 'branch'])->findOrFail($id);
    }
}
