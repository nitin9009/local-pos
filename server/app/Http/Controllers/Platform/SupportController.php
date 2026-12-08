<?php

declare(strict_types=1);

namespace App\Http\Controllers\Platform;

use App\Authorization\PermissionCatalogue;
use App\Http\Controllers\Controller;
use App\Http\Middleware\InitializeTenantFromSession;
use App\Models\SupportElevation;
use App\Models\SupportSession;
use App\Models\Tenant;
use App\Models\User;
use App\SupportAccess\StepUp;
use App\SupportAccess\SupportAccess;
use App\SupportAccess\SupportContext;
use App\SupportAccess\SupportPermissions;
use App\Tenancy\TenantContext;
use Closure;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use InvalidArgumentException;

/**
 * The Super Admin's side of support access (ADR 0024): request access to
 * one business, step up, enter, leave, end, and ask for write access.
 * Behind can:platform.support.access.
 */
final class SupportController extends Controller
{
    public function __construct(
        private readonly SupportAccess $support,
        private readonly TenantContext $tenants,
        private readonly StepUp $stepUp,
        private readonly SupportContext $context,
    ) {}

    /**
     * One business's support sessions, newest first.
     */
    public function show(Request $request, #[CurrentUser] User $user, string $tenant): Response
    {
        $found = $this->tenant($tenant);

        $sessions = $this->tenants->run($found, fn () => SupportSession::query()
            ->with(['approver:id,name', 'requester:id,name', 'ender:id,name'])
            ->orderByDesc('requested_at')
            ->limit(20)
            ->get());

        return Inertia::render('platform/support', [
            // Not `tenant`: that shared prop means "inside a business" and
            // drives the sidebar's Switch business entry (ADR 0019).
            'business' => ['id' => $found->id, 'name' => $found->name, 'active' => $found->status === Tenant::STATUS_ACTIVE],
            // Why support mode just ended, if it did (InitializeTenantFromSession).
            'ended' => $request->session()->get(InitializeTenantFromSession::ENDED_KEY),
            'sessions' => $sessions->map(fn (SupportSession $session): array => [
                'id' => $session->id,
                'status' => self::status($session),
                'reason' => $session->reason,
                'minutes' => $session->minutes,
                'requested_at' => $session->requested_at->toIso8601String(),
                'access_until' => $session->access_until?->toIso8601String(),
                'approved_by' => $session->approver?->name,
                'denial_reason' => $session->denial_reason,
                'end_note' => $this->support->endNote($session, $user),
            ])->values()->all(),
            'minutes' => config('support.read_minutes'),
            'steppedUp' => StepUp::isFresh($request),
            'inSupportHere' => $this->context->session()?->tenant_id === $found->id,
        ]);
    }

    public function store(Request $request, #[CurrentUser] User $user, string $tenant): RedirectResponse
    {
        $input = $request->validate([
            'reason' => ['required', 'string', 'max:500'],
            'minutes' => ['required', 'integer'],
        ]);

        return $this->attempt(
            fn () => $this->support->request($user, $this->tenant($tenant), (string) $input['reason'], (int) $input['minutes']),
            __('Support access requested. The owner has been told.'),
        );
    }

    /**
     * Password and a current TOTP code: valid for 5 minutes, used up by the
     * next enter or write-access request.
     */
    public function stepUp(Request $request, #[CurrentUser] User $user): RedirectResponse
    {
        $input = $request->validate([
            'password' => ['required', 'string', 'max:128'],
            'code' => ['required', 'string', 'max:10'],
        ]);

        if (! $this->stepUp->attempt($request, $user, (string) $input['password'], (string) $input['code'])) {
            return back()->withErrors(['code' => __('The password or the code is wrong.')]);
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Confirmed for 5 minutes.')]);

        return back();
    }

    public function enter(Request $request, #[CurrentUser] User $user, string $tenant, string $session): RedirectResponse
    {
        if (! StepUp::isFresh($request)) {
            return back()->withErrors(['support' => __('Confirm your password and code first.')]);
        }

        $found = $this->tenant($tenant);

        try {
            $this->tenants->run($found, function () use ($user, $session): void {
                $this->support->enter($user, SupportSession::query()->findOrFail($session));
            });
        } catch (AuthorizationException|InvalidArgumentException $e) {
            return back()->withErrors(['support' => $e->getMessage()]);
        }

        StepUp::consume($request);
        // Entering a business is a change of privilege: new session ID (ASVS 3.2.1).
        $request->session()->regenerate();
        $request->session()->put(InitializeTenantFromSession::SESSION_KEY, $found->id);
        $request->session()->put(InitializeTenantFromSession::SUPPORT_KEY, $session);

        return redirect()->route('dashboard');
    }

    /** Leaves support mode; the access window stays open until it ends. */
    public function leave(Request $request): RedirectResponse
    {
        $tenantId = $this->context->session()?->tenant_id;
        InitializeTenantFromSession::forget($request);

        return $tenantId === null
            ? redirect()->route('platform.tenants.index')
            : redirect()->route('platform.support.show', $tenantId);
    }

    /** Ends the current support session now. */
    public function end(Request $request, #[CurrentUser] User $user): RedirectResponse
    {
        $session = $this->context->session();

        if ($session !== null) {
            try {
                $this->support->end($user, $session, __('Ended by the Super Admin.'));
            } catch (InvalidArgumentException) {
                // Already over: leaving is all that's left.
            }
        }

        InitializeTenantFromSession::forget($request);
        Inertia::flash('toast', ['type' => 'success', 'message' => __('Support session ended.')]);

        return $session === null
            ? redirect()->route('platform.tenants.index')
            : redirect()->route('platform.support.show', $session->tenant_id);
    }

    /**
     * Asks the owner for write access, from inside support mode.
     */
    public function requestElevation(Request $request, #[CurrentUser] User $user): RedirectResponse
    {
        $input = $request->validate([
            'permissions' => ['required', 'array', 'min:1'],
            'permissions.*' => ['string', 'max:100'],
            'reason' => ['required', 'string', 'max:500'],
            'minutes' => ['required', 'integer'],
        ]);

        $session = $this->context->session();

        if ($session === null) {
            return back()->withErrors(['support' => __('You are not in support mode.')]);
        }

        if (! StepUp::isFresh($request)) {
            return back()->withErrors(['support' => __('Confirm your password and code first.')]);
        }

        $result = $this->attempt(
            fn (): SupportElevation => $this->support->requestElevation($user, $session, array_values(array_map('strval', (array) $input['permissions'])), (string) $input['reason'], (int) $input['minutes']),
            __('Write access requested. The owner has been told.'),
        );
        StepUp::consume($request);

        return $result;
    }

    /**
     * Write permissions support may ask for, with their descriptions: for
     * the banner's form.
     *
     * @return list<array{key: string, description: string}>
     */
    public static function writeOptions(SupportPermissions $permissions, PermissionCatalogue $catalogue): array
    {
        $descriptions = $catalogue->tenantPermissions();

        return array_map(fn (string $key): array => [
            'key' => $key,
            'description' => (string) __($descriptions[$key] ?? $key),
        ], $permissions->writable());
    }

    private static function status(SupportSession $session): string
    {
        return match (true) {
            $session->isPending() => 'requested',
            $session->isOpen() => 'open',
            $session->status === SupportSession::STATUS_REQUESTED, $session->status === SupportSession::STATUS_APPROVED => SupportSession::STATUS_EXPIRED,
            default => $session->status,
        };
    }

    private function tenant(string $id): Tenant
    {
        return Tenant::query()->findOrFail($id);
    }

    /**
     * @param  Closure(): mixed  $action
     */
    private function attempt(Closure $action, string $done): RedirectResponse
    {
        try {
            $action();
        } catch (AuthorizationException|InvalidArgumentException $e) {
            return back()->withErrors(['support' => $e->getMessage()]);
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => $done]);

        return back();
    }
}
