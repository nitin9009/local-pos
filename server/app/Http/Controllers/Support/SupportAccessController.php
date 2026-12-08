<?php

declare(strict_types=1);

namespace App\Http\Controllers\Support;

use App\Authorization\PermissionCatalogue;
use App\Authorization\TenantAccess;
use App\Http\Controllers\Controller;
use App\Models\SupportElevation;
use App\Models\SupportSession;
use App\Models\User;
use App\SupportAccess\SupportAccess;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Database\DatabaseManager;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use InvalidArgumentException;

/**
 * The business's Support access page (ADR 0024): pending, open and past
 * sessions with what was done in each; the owner approves or denies;
 * anyone with support.view may end. Behind tenant, then can:support.view.
 */
final class SupportAccessController extends Controller
{
    /** Approving needs a password confirmation this recent (seconds). */
    public const CONFIRMATION_WINDOW = 300;

    public function __construct(
        private readonly SupportAccess $support,
        private readonly TenantAccess $access,
        private readonly PermissionCatalogue $catalogue,
        private readonly DatabaseManager $db,
    ) {}

    /**
     * A fixed number of queries: sessions, their elevations, people, and one
     * query for every session's summary.
     */
    public function index(#[CurrentUser] User $user): Response
    {
        $sessions = SupportSession::query()
            ->with(['requester:id,name', 'approver:id,name', 'ender:id,name', 'elevations'])
            ->orderByDesc('requested_at')
            ->limit(30)
            ->get();

        $summaries = $this->summaries(array_values($sessions->all()));
        $descriptions = $this->catalogue->tenantPermissions();

        return Inertia::render('support-access/index', [
            'isOwner' => $this->access->isOwner($user),
            'sessions' => $sessions->map(fn (SupportSession $session): array => [
                'id' => $session->id,
                'status' => self::status($session),
                'requested_by' => $session->requester->name ?? '',
                'reason' => $session->reason,
                'minutes' => $session->minutes,
                'requested_at' => $session->requested_at->toIso8601String(),
                'request_expires_at' => $session->request_expires_at->toIso8601String(),
                'approved_by' => $session->approver?->name,
                'access_until' => $session->access_until?->toIso8601String(),
                'ended_at' => $session->ended_at?->toIso8601String(),
                'denial_reason' => $session->denial_reason,
                'end_note' => $this->support->endNote($session, $user),
                'summary' => $summaries[$session->id] ?? ['pages' => 0, 'changes' => 0, 'denied' => 0],
                'elevations' => $session->elevations->sortByDesc('requested_at')->map(fn (SupportElevation $elevation): array => [
                    'id' => $elevation->id,
                    'status' => self::status($elevation),
                    'permissions' => array_map(fn (string $key): string => (string) __($descriptions[$key] ?? $key), $elevation->permissions),
                    'reason' => $elevation->reason,
                    'minutes' => $elevation->minutes,
                    'access_until' => $elevation->access_until?->toIso8601String(),
                    'first_used_at' => $elevation->first_used_at?->toIso8601String(),
                ])->values()->all(),
            ])->values()->all(),
        ]);
    }

    /**
     * One session's trail in the business's audit chain.
     */
    public function show(string $session): Response
    {
        $found = SupportSession::query()->with('requester:id,name')->findOrFail($session);

        $entries = $this->support->trailQuery($found)
            ->orderBy('seq')
            ->limit(500)
            ->get(['seq', 'occurred_at', 'action', 'subject_type', 'context']);

        return Inertia::render('support-access/show', [
            'session' => [
                'id' => $found->id,
                'requested_by' => $found->requester->name ?? '',
                'reason' => $found->reason,
                'status' => self::status($found),
            ],
            'entries' => $entries->map(function (object $entry): array {
                $context = json_decode((string) ($entry->context ?? 'null'), true);

                return [
                    'seq' => (int) $entry->seq,
                    'occurred_at' => CarbonImmutable::parse((string) $entry->occurred_at)->toIso8601String(),
                    'action' => (string) $entry->action,
                    'subject' => $entry->subject_type === null ? null : (string) $entry->subject_type,
                    'route' => is_array($context) && isset($context['route']) ? (string) $context['route'] : null,
                    'method' => is_array($context) && isset($context['method']) ? (string) $context['method'] : null,
                ];
            })->values()->all(),
        ]);
    }

    public function approve(Request $request, #[CurrentUser] User $user, string $session): RedirectResponse
    {
        return $this->confirmed($request, fn () => $this->attempt(
            fn () => $this->support->approve($user, SupportSession::query()->findOrFail($session)),
            __('Support access approved.'),
        ));
    }

    public function deny(Request $request, #[CurrentUser] User $user, string $session): RedirectResponse
    {
        $reason = (string) $request->validate(['reason' => ['required', 'string', 'max:500']])['reason'];

        return $this->attempt(fn () => $this->support->deny($user, SupportSession::query()->findOrFail($session), $reason), __('Support access denied.'));
    }

    public function end(#[CurrentUser] User $user, string $session): RedirectResponse
    {
        return $this->attempt(fn () => $this->support->end($user, SupportSession::query()->with('requester:id,name')->findOrFail($session), __('Ended by the business.')), __('Support session ended.'));
    }

    public function approveElevation(Request $request, #[CurrentUser] User $user, string $elevation): RedirectResponse
    {
        return $this->confirmed($request, fn () => $this->attempt(
            fn () => $this->support->approveElevation($user, $this->elevation($elevation)),
            __('Write access approved.'),
        ));
    }

    public function denyElevation(Request $request, #[CurrentUser] User $user, string $elevation): RedirectResponse
    {
        $reason = (string) $request->validate(['reason' => ['required', 'string', 'max:500']])['reason'];

        return $this->attempt(fn () => $this->support->denyElevation($user, $this->elevation($elevation), $reason), __('Write access denied.'));
    }

    public function endElevation(#[CurrentUser] User $user, string $elevation): RedirectResponse
    {
        return $this->attempt(fn () => $this->support->endElevation($user, $this->elevation($elevation)), __('Write access ended.'));
    }

    /**
     * Pages viewed and changes made per session, from one query over the
     * span of all listed sessions, bucketed here.
     *
     * @param  list<SupportSession>  $sessions
     * @return array<string, array{pages: int, changes: int, denied: int}>
     */
    private function summaries(array $sessions): array
    {
        $windows = [];
        foreach ($sessions as $session) {
            if ($session->approved_at === null) {
                continue;
            }

            $windows[$session->id] = [
                'actor' => $session->requested_by,
                'from' => $session->approved_at,
                'to' => $session->ended_at ?? $session->access_until ?? CarbonImmutable::now(),
            ];
        }

        if ($windows === []) {
            return [];
        }

        $from = min(array_column($windows, 'from'));
        $to = max(array_column($windows, 'to'));

        $entries = $this->db->connection()->table('audit_log')
            ->where('actor_type', 'support')
            ->whereIn('actor_id', array_values(array_unique(array_column($windows, 'actor'))))
            ->where('occurred_at', '>=', $from)
            ->where('occurred_at', '<=', $to)
            ->get(['actor_id', 'occurred_at', 'action', 'context']);

        $pages = array_fill_keys(array_keys($windows), 0);
        $changes = $pages;
        $denied = $pages;

        foreach ($entries as $entry) {
            $at = CarbonImmutable::parse((string) $entry->occurred_at);
            $context = json_decode((string) ($entry->context ?? 'null'), true);

            foreach ($windows as $id => $window) {
                if ($entry->actor_id !== $window['actor'] || $at->lessThan($window['from']) || $at->greaterThan($window['to'])) {
                    continue;
                }

                if ($entry->action === 'support.access') {
                    if (! (is_array($context) && ($context['partial'] ?? false) === true)) {
                        $pages[$id]++;
                    }
                } elseif ($entry->action === 'support.denied') {
                    $denied[$id]++;
                } elseif (! str_starts_with((string) $entry->action, 'support.')) {
                    $changes[$id]++;
                }
            }
        }

        $summaries = [];
        foreach ($pages as $id => $count) {
            $summaries[(string) $id] = ['pages' => $count, 'changes' => $changes[$id], 'denied' => $denied[$id]];
        }

        return $summaries;
    }

    private static function status(SupportSession|SupportElevation $item): string
    {
        return match (true) {
            $item->isPending() => 'requested',
            $item->isOpen() => 'open',
            $item->status === SupportSession::STATUS_REQUESTED, $item->status === SupportSession::STATUS_APPROVED => SupportSession::STATUS_EXPIRED,
            default => $item->status,
        };
    }

    private function elevation(string $id): SupportElevation
    {
        return SupportElevation::query()->with('session.requester:id,name')->findOrFail($id);
    }

    /**
     * @param  Closure(): RedirectResponse  $then
     */
    private function confirmed(Request $request, Closure $then): RedirectResponse
    {
        $confirmedAt = (int) $request->session()->get('auth.password_confirmed_at', 0);

        if (time() - $confirmedAt > self::CONFIRMATION_WINDOW) {
            $request->session()->put('url.intended', route('support-access.index'));

            return redirect()->route('password.confirm')
                ->with('status', __('Confirm your password, then approve again.'));
        }

        return $then();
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
