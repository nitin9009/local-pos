<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Authorization\TenantAccess;
use App\Models\Notice;
use App\Models\Party;
use App\Models\User;
use App\Notices\Notices;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Gate;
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
        $latest = $membership === null ? [] : $this->notices->latest($membership);
        // A notice names a customer by ID only: their name, as it is now
        // (anonymised included), is looked up for those notices, in one query.
        $partyIds = array_values(array_unique(array_filter(array_map(
            fn (Notice $notice): ?string => $notice->kind === Notices::SALES_OVER_CREDIT_LIMIT && is_string($notice->data['party_id'] ?? null) ? $notice->data['party_id'] : null,
            $latest,
        ))));
        $parties = $partyIds === [] ? collect() : Party::query()->whereKey($partyIds)->pluck('name', 'id');

        return Inertia::render('notices/index', [
            'notices' => array_map(fn (Notice $notice): array => [
                'id' => $notice->id,
                'kind' => $notice->kind,
                'data' => $notice->kind === Notices::SALES_OVER_CREDIT_LIMIT
                    ? [...$notice->data, 'party' => $parties[$notice->data['party_id'] ?? ''] ?? null]
                    : $notice->data,
                'read' => $notice->read_at !== null,
                'created_at' => $notice->created_at->toIso8601String(),
            ], $latest),
            // A notice naming a bill links to it for those who may see bills (S8).
            'may_view_bills' => Gate::forUser($user)->allows('sales.view'),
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
