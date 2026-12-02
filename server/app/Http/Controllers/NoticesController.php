<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Authorization\TenantAccess;
use App\Models\Notice;
use App\Models\User;
use App\Notices\Notices;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Http\RedirectResponse;
use Inertia\Inertia;
use Inertia\Response;

/**
 * The signed-in member's own notices in the current business (ADR 0023
 * amendment). Self-service: it lists and marks only the member's own.
 */
final class NoticesController extends Controller
{
    public function __construct(
        private readonly Notices $notices,
        private readonly TenantAccess $access,
    ) {}

    public function index(#[CurrentUser] User $user): Response
    {
        $membership = $this->access->membership($user);

        return Inertia::render('notices/index', [
            'notices' => $membership === null ? [] : array_map(fn (Notice $notice): array => [
                'id' => $notice->id,
                'kind' => $notice->kind,
                'data' => $notice->data,
                'read' => $notice->read_at !== null,
                'created_at' => $notice->created_at->toIso8601String(),
            ], $this->notices->latest($membership)),
        ]);
    }

    public function markRead(#[CurrentUser] User $user, string $notice): RedirectResponse
    {
        $membership = $this->access->membership($user);

        if ($membership !== null) {
            $this->notices->markRead($membership, $notice);
        }

        return back();
    }

    public function markAllRead(#[CurrentUser] User $user): RedirectResponse
    {
        $membership = $this->access->membership($user);

        if ($membership !== null) {
            $this->notices->markRead($membership);
        }

        return back();
    }
}
