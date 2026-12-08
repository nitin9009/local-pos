<?php

declare(strict_types=1);

namespace App\Http\Controllers\Platform;

use App\Http\Controllers\Controller;
use App\Invitations\OwnerInvitations;
use App\Models\Tenant;
use App\Models\TenantInvitation;
use App\Models\User;
use App\SupportAccess\PlatformSupportStatus;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use InvalidArgumentException;

/**
 * The Super Admin's Tenants page (ADR 0012, ADR 0020): the businesses, and
 * invitations to own a new one. Behind can:platform.tenants.manage. Super
 * Admins see a business's name and status here, and whether its owner uses
 * two-factor sign-in (ADR 0027), never its data.
 */
final class TenantsController extends Controller
{
    public function __construct(
        private readonly OwnerInvitations $invitations,
        private readonly PlatformSupportStatus $support,
    ) {}

    public function index(): Response
    {
        // Support status from the platform audit chain only (ADR 0024).
        $support = $this->support->all();

        $rows = Tenant::query()->orderBy('name')->limit(500)->get(['id', 'name', 'status', 'created_at', 'data']);

        // Whether each owner uses two-factor sign-in (ADR 0027 amendment): the
        // owner noted on the tenant, read from users in one query. Never the
        // secret, only whether it was confirmed.
        $ownerIds = $rows->map(fn (mixed $tenant): mixed => $tenant instanceof Tenant ? $tenant->getAttribute('owner_user_id') : null)->filter()->unique()->values()->all();
        $confirmed = User::query()->whereIn('id', $ownerIds)->pluck('two_factor_confirmed_at', 'id');

        $tenants = [];
        foreach ($rows as $tenant) {
            if (! $tenant instanceof Tenant) {
                continue;
            }

            $ownerId = $tenant->getAttribute('owner_user_id');
            $tenants[] = [
                'id' => $tenant->id,
                'name' => $tenant->name,
                'status' => $tenant->status,
                'created_at' => $tenant->created_at?->toIso8601String(),
                'support' => $support[$tenant->id] ?? null,
                'owner_two_factor' => is_string($ownerId) && $confirmed->has($ownerId) ? $confirmed->get($ownerId) !== null : null,
            ];
        }
        $invitations = TenantInvitation::query()->latest()->limit(100)->get();

        return Inertia::render('platform/tenants', [
            'tenants' => $tenants,
            'invitations' => $invitations->map(fn (TenantInvitation $invitation): array => [
                'id' => $invitation->id,
                'business_name' => $invitation->business_name,
                'email' => $invitation->email,
                'status' => $invitation->status(),
                'open' => $invitation->isOpen(),
                'expires_at' => $invitation->expires_at?->toIso8601String(),
                'accepted_at' => $invitation->accepted_at?->toIso8601String(),
                'revoked_at' => $invitation->revoked_at?->toIso8601String(),
                'send_count' => $invitation->send_count,
            ])->values()->all(),
            'validHours' => OwnerInvitations::ttlHours(),
        ]);
    }

    public function store(Request $request, #[CurrentUser] User $user): RedirectResponse
    {
        $validated = $request->validate([
            'business_name' => ['required', 'string', 'max:150'],
            'email' => ['required', 'string', 'email', 'max:255'],
        ]);

        try {
            $this->invitations->invite($user, (string) $validated['business_name'], (string) $validated['email']);
        } catch (InvalidArgumentException $e) {
            return back()->withErrors(['email' => $e->getMessage()])->withInput();
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Invitation sent.')]);

        return back();
    }

    public function resend(#[CurrentUser] User $user, string $invitation): RedirectResponse
    {
        try {
            $this->invitations->resend($user, TenantInvitation::query()->findOrFail($invitation));
        } catch (InvalidArgumentException $e) {
            return back()->withErrors(['invitation' => $e->getMessage()]);
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Invitation sent again. The earlier link no longer works.')]);

        return back();
    }

    public function revoke(#[CurrentUser] User $user, string $invitation): RedirectResponse
    {
        try {
            $this->invitations->revoke($user, TenantInvitation::query()->findOrFail($invitation));
        } catch (InvalidArgumentException $e) {
            return back()->withErrors(['invitation' => $e->getMessage()]);
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Invitation revoked.')]);

        return back();
    }
}
