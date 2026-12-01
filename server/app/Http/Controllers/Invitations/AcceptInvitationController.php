<?php

declare(strict_types=1);

namespace App\Http\Controllers\Invitations;

use App\Http\Controllers\Controller;
use App\Http\Middleware\InitializeTenantFromSession;
use App\Invitations\InvalidInvitation;
use App\Invitations\MemberInvitations;
use App\Invitations\OwnerInvitations;
use App\Models\MemberInvitation;
use App\Models\Tenant;
use App\Models\TenantInvitation;
use App\Models\User;
use App\Tenancy\TenantContext;
use Closure;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\DatabaseManager;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Password;
use Inertia\Inertia;
use Inertia\Response;
use InvalidArgumentException;

/**
 * The page an invitation link opens, and accepting it (ADR 0012, ADR 0020).
 * Routes are `signed`: the link can't be altered, and stops working when
 * it expires. The token in it must also be the invitation's current one.
 *
 *  - Someone new sets their name and password; the invitation proves the
 *    email address, so it counts as verified.
 *  - Someone with an account signs in first, then comes back here.
 *  - Signed in as another address: refused.
 */
final class AcceptInvitationController extends Controller
{
    public function __construct(
        private readonly OwnerInvitations $owners,
        private readonly MemberInvitations $members,
        private readonly TenantContext $tenants,
        private readonly DatabaseManager $db,
    ) {}

    public function showOwner(Request $request, string $invitation): Response
    {
        $found = $this->owners->find($invitation, $this->token($request));

        return $this->page($request, $found, $found?->business_name, null);
    }

    public function acceptOwner(Request $request, string $invitation): RedirectResponse
    {
        $found = $this->owners->find($invitation, $this->token($request));

        return $this->accept($request, $found, function (User $user) use ($request, $invitation): string {
            return $this->owners->accept($invitation, $this->token($request), $user)->id;
        });
    }

    public function showMember(Request $request, string $tenant, string $invitation): Response
    {
        $found = $this->inTenant($tenant, fn (): ?MemberInvitation => $this->members->find($invitation, $this->token($request)));

        return $this->page(
            $request,
            $found,
            $found === null ? null : Tenant::query()->find($tenant)?->name,
            $found === null ? null : ($found->role->isSystem() ? (string) __($found->role->name) : $found->role->name),
        );
    }

    public function acceptMember(Request $request, string $tenant, string $invitation): RedirectResponse
    {
        $found = $this->inTenant($tenant, fn (): ?MemberInvitation => $this->members->find($invitation, $this->token($request)));

        return $this->accept($request, $found, function (User $user) use ($request, $tenant, $invitation): string {
            $this->inTenant($tenant, fn () => $this->members->accept($invitation, $this->token($request), $user));

            return $tenant;
        });
    }

    /**
     * @param  (TenantInvitation|MemberInvitation)|null  $invitation
     */
    private function page(Request $request, ?object $invitation, ?string $business, ?string $role): Response
    {
        $signedIn = $request->user();
        $signedIn = $signedIn instanceof User ? $signedIn : null;
        $pending = $invitation !== null && $invitation->isPending();

        $mode = match (true) {
            ! $pending => 'invalid',
            $signedIn !== null && ! $invitation->isFor($signedIn->email) => 'wrong-user',
            $signedIn !== null => 'accept',
            $this->accountExists($invitation->email) => 'sign-in',
            default => 'register',
        };

        if ($mode === 'sign-in') {
            // Back here after signing in (Fortify redirects to the intended URL).
            $request->session()->put('url.intended', $request->fullUrl());
        }

        return Inertia::render('auth/accept-invitation', [
            'mode' => $mode,
            'invitation' => $pending ? [
                'business' => $business,
                'role' => $role,
                'email' => $invitation->email,
            ] : null,
            'acceptUrl' => $request->fullUrl(),
            'passwordRules' => Password::defaults()->toPasswordRulesString(),
        ]);
    }

    /**
     * @param  (TenantInvitation|MemberInvitation)|null  $invitation
     * @param  Closure(User): string  $accept  accepts for the user, returns the tenant ID
     */
    private function accept(Request $request, ?object $invitation, Closure $accept): RedirectResponse
    {
        if ($invitation === null || ! $invitation->isPending()) {
            return back()->withErrors(['invitation' => __('This invitation is no longer valid. Ask for a new one.')]);
        }

        $signedIn = $request->user();

        if ($signedIn instanceof User) {
            return $this->refusalOr(fn (): RedirectResponse => $this->open($request, $accept($signedIn)));
        }

        if ($this->accountExists($invitation->email)) {
            $request->session()->put('url.intended', $request->fullUrl());

            return redirect()->route('login');
        }

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'password' => ['required', 'string', Password::defaults(), 'confirmed'],
        ]);

        return $this->refusalOr(function () use ($request, $invitation, $validated, $accept): RedirectResponse {
            // One transaction: if accepting fails, the new account is not kept.
            [$user, $tenantId] = $this->db->connection()->transaction(function () use ($invitation, $validated, $accept): array {
                $user = User::query()->create([
                    'name' => (string) $validated['name'],
                    'email' => Str::lower($invitation->email),
                    'password' => (string) $validated['password'],
                    'locale' => app()->getLocale(),
                ]);
                // The link reached this address, which proves it.
                $user->forceFill(['email_verified_at' => now()])->save();

                return [$user, $accept($user)];
            });

            Auth::guard('web')->login($user);

            return $this->open($request, $tenantId);
        });
    }

    /**
     * Runs $accepting; a refused invitation becomes a message on the page.
     *
     * @param  Closure(): RedirectResponse  $accepting
     */
    private function refusalOr(Closure $accepting): RedirectResponse
    {
        try {
            return $accepting();
        } catch (InvalidInvitation $e) {
            return back()->withErrors(['invitation' => $e->getMessage()]);
        } catch (InvalidArgumentException|AuthorizationException) {
            // The inviter can no longer give this role, or the membership was deactivated.
            return back()->withErrors(['invitation' => __('This invitation can no longer be accepted. Ask for a new one.')]);
        }
    }

    /**
     * New privileges: a new session ID (ASVS 3.2.1), and the business opens.
     */
    private function open(Request $request, string $tenantId): RedirectResponse
    {
        $request->session()->regenerate();
        InitializeTenantFromSession::forget($request);
        $request->session()->put(InitializeTenantFromSession::SESSION_KEY, $tenantId);

        return redirect()->route('dashboard');
    }

    /**
     * @template T
     *
     * @param  Closure(): T  $callback
     * @return T|null
     */
    private function inTenant(string $tenantId, Closure $callback): mixed
    {
        $tenant = Str::isUuid($tenantId) ? Tenant::query()->find($tenantId) : null;

        if (! $tenant instanceof Tenant || $tenant->status !== Tenant::STATUS_ACTIVE) {
            return null;
        }

        return $this->tenants->run($tenant, fn (): mixed => $callback());
    }

    private function accountExists(string $email): bool
    {
        return User::query()->where('email', Str::lower($email))->exists();
    }

    private function token(Request $request): string
    {
        $token = $request->query('token');

        return is_string($token) ? $token : '';
    }
}
