<?php

declare(strict_types=1);

namespace App\Http\Controllers\Tenancy;

use App\Http\Controllers\Controller;
use App\Http\Middleware\InitializeTenantFromSession;
use App\Models\User;
use App\Tenancy\TenantContext;
use App\Tenancy\UserTenants;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * The tenant picker (ADR 0019): the signed-in user's own active
 * memberships, and switching between them. Self-service: a user can only
 * ever choose among tenants they belong to.
 */
final class TenantSelectionController extends Controller
{
    public function __construct(private readonly UserTenants $userTenants) {}

    public function index(#[CurrentUser] User $user, TenantContext $tenants): Response
    {
        return Inertia::render('tenants/select', [
            'tenants' => $this->userTenants->forSignedInUser($user),
            'currentTenantId' => $tenants->id(),
        ]);
    }

    public function store(Request $request, #[CurrentUser] User $user, string $tenantId): RedirectResponse
    {
        if (! $this->userTenants->includes($user, $tenantId)) {
            abort(403, __('You don\'t belong to this business.'));
        }

        // A new tenant is a change of privilege: new session ID (ASVS 3.2.1).
        $request->session()->regenerate();
        // Choosing a business the normal way leaves support mode (ADR 0024).
        $request->session()->forget(InitializeTenantFromSession::SUPPORT_KEY);
        $request->session()->put(InitializeTenantFromSession::SESSION_KEY, $tenantId);

        return redirect()->route('dashboard');
    }
}
