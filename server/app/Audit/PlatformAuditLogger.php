<?php

declare(strict_types=1);

namespace App\Audit;

use Illuminate\Database\DatabaseManager;

/**
 * Appends to the platform audit chain: actions that belong to no tenant,
 * such as a Super Admin creating or suspending a tenant (ADR 0015).
 */
final class PlatformAuditLogger
{
    public function __construct(private readonly DatabaseManager $db) {}

    /**
     * @param  array<array-key, mixed>|null  $old
     * @param  array<array-key, mixed>|null  $new
     * @param  array<array-key, mixed>|null  $context
     * @param  string|null  $connection  another connection, when the change is made on it (hsn:import runs as the owner)
     */
    public function record(
        string $action,
        Actor $actor,
        ?string $subjectType = null,
        ?string $subjectId = null,
        ?array $old = null,
        ?array $new = null,
        ?array $context = null,
        ?string $connection = null,
    ): AuditRecord {
        return AuditChain::platform()->append(
            $this->db->connection($connection),
            $actor,
            $action,
            $subjectType,
            $subjectId,
            $old,
            $new,
            $context,
        );
    }
}
