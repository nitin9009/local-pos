<?php

declare(strict_types=1);

namespace App\Audit;

use App\Tenancy\TenantContext;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\Eloquent\Model;
use LogicException;

/**
 * Appends to the current tenant's audit chain (architecture §9, ADR 0015).
 *
 * The only way application code writes audit_log. Call it inside the same
 * transaction as the change it records, so both commit or neither does.
 */
final class AuditLogger
{
    public function __construct(
        private readonly TenantContext $tenants,
        private readonly DatabaseManager $db,
        private readonly AuditSource $source,
    ) {}

    /**
     * @param  array<array-key, mixed>|null  $old  values before the change
     * @param  array<array-key, mixed>|null  $new  values after the change
     * @param  array<array-key, mixed>|null  $context  request ID, IP, user agent, reasons
     */
    public function record(
        string $action,
        ?Model $subject = null,
        ?array $old = null,
        ?array $new = null,
        ?array $context = null,
        ?Actor $actor = null,
    ): AuditRecord {
        $tenantId = $this->tenants->id()
            ?? throw new LogicException('Tenant audit entries need a tenant context (TenantContext::run).');
        $source = $this->source->context();

        if ($source !== []) {
            $context = [...($context ?? []), ...$source];
        }

        return AuditChain::forTenant($tenantId)->append(
            $this->db->connection(),
            $actor ?? Actor::system(),
            $action,
            $subject?->getMorphClass(),
            $subject === null ? null : (string) $subject->getKey(),
            $old,
            $new,
            $context,
        );
    }

    /**
     * Records a change to an Eloquent model, with only the attributes that
     * changed. Call after save(), inside the same transaction.
     *
     * @param  array<array-key, mixed>|null  $context
     */
    public function recordChange(string $action, Model $model, ?array $context = null, ?Actor $actor = null): AuditRecord
    {
        $changed = array_keys($model->getChanges());
        $old = array_intersect_key($model->getPrevious(), array_flip($changed));
        $new = array_intersect_key($model->getAttributes(), array_flip($changed));

        return $this->record($action, $model, $old ?: null, $new ?: null, $context, $actor);
    }
}
