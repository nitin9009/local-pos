<?php

namespace App\Http\Middleware;

use App\Authorization\PermissionCatalogue;
use App\Authorization\TenantAccess;
use App\Authorization\TwoFactorRule;
use App\Counter\WebCounters;
use App\Http\Controllers\Platform\SupportController;
use App\Http\Navigation;
use App\Models\SupportSession;
use App\Models\User;
use App\Notices\Notices;
use App\Support\Locales;
use App\SupportAccess\StepUp;
use App\SupportAccess\SupportContext;
use App\SupportAccess\SupportPermissions;
use App\Tenancy\TenantContext;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Middleware;

class HandleInertiaRequests extends Middleware
{
    /**
     * The root template that's loaded on the first page visit.
     *
     * @see https://inertiajs.com/server-side-setup#root-template
     *
     * @var string
     */
    protected $rootView = 'app';

    /**
     * Determines the current asset version.
     *
     * @see https://inertiajs.com/asset-versioning
     */
    public function version(Request $request): ?string
    {
        return parent::version($request);
    }

    /**
     * Define the props that are shared by default.
     *
     * Only what the shell needs, never the whole user model (ADR 0019).
     *
     * @see https://inertiajs.com/shared-data
     *
     * @return array<string, mixed>
     */
    public function share(Request $request): array
    {
        $user = $request->user();
        $user = $user instanceof User ? $user : null;
        $tenant = app(TenantContext::class)->current();
        $locale = app()->getLocale();

        return [
            ...parent::share($request),
            'name' => config('app.name'),
            'auth' => [
                'user' => $user === null ? null : [
                    'id' => $user->id,
                    'name' => $user->name,
                    'email' => $user->email,
                    'email_verified_at' => $user->email_verified_at?->toIso8601String(),
                    'two_factor_enabled' => $user->hasConfirmedTwoFactor(),
                    'is_super_admin' => $user->is_super_admin,
                    'locale' => $user->locale,
                ],
            ],
            'tenant' => $tenant === null ? null : ['id' => $tenant->id, 'name' => $tenant->name],
            'locale' => $locale,
            'locales' => Locales::SUPPORTED,
            'translations' => Locales::translations($locale),
            'navigation' => fn () => app(Navigation::class)->for($user),
            // Unread in-app notices for the bell (ADR 0023 amendment). Deferred:
            // the page renders first, and the count follows in its own small
            // request, so its query is never on a page's critical path. Not
            // `notices`: the Notices page has a prop of that name.
            'noticeBell' => Inertia::defer(fn (): ?array => self::noticeSummary($user), 'bell'),
            // The Super Admin's support-mode banner (ADR 0024): from memory, no query.
            'support' => fn (): ?array => self::supportBanner($request),
            // For the business's Admins: support working here now, or waiting
            // for approval. Deferred, off the page's critical path.
            'supportActivity' => Inertia::defer(fn (): ?array => self::supportActivity($user), 'bell'),
            // Owners and Admins without two-factor sign-in: a dismissible suggestion
            // (ADR 0027 amendment). From memory: the membership is already loaded.
            'twoFactorPrompt' => fn (): bool => self::twoFactorPrompt($request, $user),
            'sidebarOpen' => ! $request->hasCookie('sidebar_state') || $request->cookie('sidebar_state') === 'true',
            // The header's "POS counter" button (ADR 0035 §6): sales.bill
            // somewhere in this business. From memory: rights are loaded.
            'counterButton' => fn (): bool => $user !== null && $tenant !== null && app(WebCounters::class)->showsButton($user),
        ];
    }

    /**
     * The bell's count: only inside a business, for one of its members.
     *
     * @return array{unread: int}|null
     */
    private static function noticeSummary(?User $user): ?array
    {
        $membership = $user === null ? null : app(TenantAccess::class)->membership($user);

        return $membership === null ? null : ['unread' => app(Notices::class)->unreadCount($membership)];
    }

    /**
     * Whether to suggest setting up two-factor sign-in: not on the Security
     * page itself, not in support mode, and not within 30 days of dismissal.
     */
    private static function twoFactorPrompt(Request $request, ?User $user): bool
    {
        if ($user === null || $request->routeIs('security.edit') || app(SupportContext::class)->active()) {
            return false;
        }

        $dismissed = $user->two_factor_prompt_dismissed_at;

        if ($dismissed !== null && $dismissed->greaterThan(now()->subDays(TwoFactorRule::PROMPT_AGAIN_AFTER_DAYS))) {
            return false;
        }

        return app(TwoFactorRule::class)->shouldSuggest($user);
    }

    /**
     * @return array<string, mixed>|null
     */
    private static function supportBanner(Request $request): ?array
    {
        $context = app(SupportContext::class);
        $session = $context->session();

        if ($session === null) {
            return null;
        }

        return [
            'session_id' => $session->id,
            'read_only' => $context->isReadOnly(),
            'write_permissions' => $context->writePermissions(),
            'access_until' => $session->access_until?->toIso8601String(),
            'write_until' => collect($context->elevations())->map(fn ($elevation) => $elevation->access_until)->filter()->min()?->toIso8601String(),
            'write_options' => SupportController::writeOptions(app(SupportPermissions::class), app(PermissionCatalogue::class)),
            'write_minutes' => config('support.write_minutes'),
            'stepped_up' => StepUp::isFresh($request),
        ];
    }

    /**
     * @return array{open: array{name: string, until: string|null}|null, pending: int}|null
     */
    private static function supportActivity(?User $user): ?array
    {
        if ($user === null || app(SupportContext::class)->active() || ! app(TenantContext::class)->isInitialized() || ! Gate::forUser($user)->allows('support.view')) {
            return null;
        }

        $sessions = SupportSession::query()
            ->with('requester:id,name')
            ->whereIn('status', [SupportSession::STATUS_REQUESTED, SupportSession::STATUS_APPROVED])
            ->get();
        $open = $sessions->first(fn (SupportSession $session): bool => $session->isOpen());

        return [
            'open' => $open === null ? null : ['name' => $open->requester->name ?? '', 'until' => $open->access_until?->toIso8601String()],
            'pending' => $sessions->filter(fn (SupportSession $session): bool => $session->isPending())->count(),
        ];
    }
}
