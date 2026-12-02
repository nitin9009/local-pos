<?php

declare(strict_types=1);

namespace App\SupportAccess;

use Carbon\CarbonImmutable;
use Illuminate\Database\DatabaseManager;

/**
 * Each business's support status for the Tenants list (ADR 0024), read from
 * the platform audit chain only: no business's own data is read across
 * tenants. One query over the last day's support lifecycle entries.
 *
 * Per business, the latest entry decides:
 *  - support.requested → pending, until request_expires_at;
 *  - support.approved → active, until access_until;
 *  - denied, ended or expired → nothing.
 * A pending or active status past its time counts as nothing too, even
 * before support:expire records it.
 */
final readonly class PlatformSupportStatus
{
    private const ACTIONS = ['support.requested', 'support.approved', 'support.denied', 'support.ended', 'support.expired'];

    public function __construct(private DatabaseManager $db) {}

    /**
     * @return array<string, array{status: 'pending'|'active', until: string}> by tenant ID
     */
    public function all(): array
    {
        // A request lives 24 hours; an approval after it adds at most 4.
        $since = CarbonImmutable::now()->subHours((int) config('support.request_hours', 24) + 1);

        $entries = $this->db->connection()->table('platform_audit_log')
            ->whereIn('action', self::ACTIONS)
            ->where('occurred_at', '>=', $since)
            ->where('subject_type', 'tenant')
            ->orderBy('seq')
            ->get(['subject_id', 'action', 'context']);

        $latest = [];
        foreach ($entries as $entry) {
            $latest[(string) $entry->subject_id] = [(string) $entry->action, json_decode((string) ($entry->context ?? 'null'), true)];
        }

        $now = CarbonImmutable::now();
        $statuses = [];

        foreach ($latest as $tenantId => [$action, $context]) {
            $until = match ($action) {
                'support.requested' => is_array($context) ? ($context['request_expires_at'] ?? null) : null,
                'support.approved' => is_array($context) ? ($context['access_until'] ?? null) : null,
                default => null,
            };

            if (! is_string($until) || CarbonImmutable::parse($until)->lessThanOrEqualTo($now)) {
                continue;
            }

            $statuses[$tenantId] = [
                'status' => $action === 'support.approved' ? 'active' : 'pending',
                'until' => CarbonImmutable::parse($until)->toIso8601String(),
            ];
        }

        return $statuses;
    }
}
