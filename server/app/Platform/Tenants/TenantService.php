<?php

declare(strict_types=1);

namespace App\Platform\Tenants;

use App\Audit\Actor;
use App\Audit\AuditLogger;
use App\Audit\PlatformAuditLogger;
use App\Audit\RequestContext;
use App\Authorization\SystemRoles;
use App\Masters\DefaultMasters;
use App\Models\Tenant;
use Illuminate\Database\DatabaseManager;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * The one path for creating and changing tenants (ADR 0012, ADR 0015).
 *
 * Every change is written to the platform audit chain, and to the tenant's
 * own chain, in the same transaction as the change. Creating a tenant starts
 * its chain. The Super Admin panel (PR-07) and the invitation flow (ADR 0012)
 * call this service; nothing else writes tenants.
 */
final class TenantService
{
    public function __construct(
        private readonly DatabaseManager $db,
        private readonly PlatformAuditLogger $platformAudit,
        private readonly AuditLogger $audit,
        private readonly SystemRoles $systemRoles,
        private readonly DefaultMasters $defaultMasters,
    ) {}

    /**
     * @param  array<string, mixed>|null  $context  request ID, IP address, invitation ID
     */
    public function create(string $name, Actor $actor, ?array $context = null): Tenant
    {
        $name = $this->validName($name);

        return $this->db->connection()->transaction(function () use ($name, $actor, $context): Tenant {
            $tenant = Tenant::query()->create(['name' => $name]);
            $values = ['name' => $tenant->name, 'status' => $tenant->status];

            $this->platformAudit->record('tenant.created', $actor, 'tenant', $tenant->id, null, $values, $context);
            $tenant->run(function () use ($tenant, $values, $context, $actor): void {
                $this->audit->record('tenant.created', $tenant, null, $values, $context, $actor);
                // Admin, Manager, Accountant, Inventory staff and Cashier (ADR 0004).
                $this->systemRoles->install($actor);
                // Units, conversions and tax rates to start with (ADR 0026).
                $this->defaultMasters->install($actor);
            });

            return $tenant;
        });
    }

    /**
     * @param  array<string, mixed>|null  $context
     */
    public function rename(Tenant $tenant, string $name, Actor $actor, ?array $context = null): Tenant
    {
        return $this->change($tenant, ['name' => $this->validName($name)], 'tenant.renamed', $actor, $context);
    }

    public function suspend(Tenant $tenant, Actor $actor, string $reason): Tenant
    {
        return $this->change($tenant, ['status' => Tenant::STATUS_SUSPENDED], 'tenant.suspended', $actor, ['reason' => $this->validReason($reason)]);
    }

    public function reactivate(Tenant $tenant, Actor $actor, string $reason): Tenant
    {
        return $this->change($tenant, ['status' => Tenant::STATUS_ACTIVE], 'tenant.reactivated', $actor, ['reason' => $this->validReason($reason)]);
    }

    /**
     * Notes who owns the tenant, in the tenant's `data`, so the Super Admin's
     * Tenants page can show whether the owner uses two-factor sign-in without
     * reading the business's own tables (ADR 0027 amendment). A copy of the
     * owner membership: MembershipService keeps it when ownership is set up
     * or transferred, and permissions:sync fills it for older tenants. Never
     * used for authorisation. Audited in the platform chain; the tenant's
     * chain already has the membership change.
     */
    public function recordOwner(Tenant $tenant, string $userId, Actor $actor): void
    {
        $old = $tenant->getAttribute('owner_user_id');

        if ($old === $userId) {
            return;
        }

        $this->db->connection()->transaction(function () use ($tenant, $userId, $old, $actor): void {
            $tenant->setAttribute('owner_user_id', $userId);
            $tenant->save();

            $this->platformAudit->record('tenant.owner_recorded', $actor, 'tenant', $tenant->id,
                ['owner_user_id' => $old], ['owner_user_id' => $userId], RequestContext::fromRequest(request()));
        });
    }

    /**
     * Makes every counter of the business pull again from zero (ADR 0038
     * §4): after a database restore, or when their copies can't be
     * trusted. A new UUIDv7 each time, never a count, so an older backup
     * can't bring back an epoch a counter already holds. Audited in both
     * chains with the reason.
     *
     * @return string the new epoch
     */
    public function resetSync(Tenant $tenant, Actor $actor, string $reason): string
    {
        $reason = $this->validReason($reason);
        $old = $tenant->syncEpoch();
        $new = (string) Str::uuid7();

        $this->db->connection()->transaction(function () use ($tenant, $actor, $reason, $old, $new): void {
            $tenant->setAttribute('sync_epoch', $new);
            $tenant->save();

            $this->platformAudit->record('tenant.sync_reset', $actor, 'tenant', $tenant->id, ['sync_epoch' => $old], ['sync_epoch' => $new], ['reason' => $reason]);
            $tenant->run(fn () => $this->audit->record('tenant.sync_reset', $tenant, ['sync_epoch' => $old], ['sync_epoch' => $new], ['reason' => $reason], $actor));
        });

        return $new;
    }

    /**
     * @param  array<string, string>  $changes
     * @param  array<string, mixed>|null  $context
     */
    private function change(Tenant $tenant, array $changes, string $action, Actor $actor, ?array $context): Tenant
    {
        return $this->db->connection()->transaction(function () use ($tenant, $changes, $action, $actor, $context): Tenant {
            $old = array_intersect_key($tenant->only(array_keys($changes)), $changes);
            $tenant->fill($changes)->save();

            $this->platformAudit->record($action, $actor, 'tenant', $tenant->id, $old, $changes, $context);
            $tenant->run(fn () => $this->audit->record($action, $tenant, $old, $changes, $context, $actor));

            return $tenant;
        });
    }

    private function validName(string $name): string
    {
        $name = trim($name);

        if ($name === '' || mb_strlen($name) > 150) {
            throw new InvalidArgumentException('A tenant name must be 1 to 150 characters.');
        }

        return $name;
    }

    private function validReason(string $reason): string
    {
        $reason = trim($reason);

        if ($reason === '') {
            throw new InvalidArgumentException('Give a reason; it is recorded in the audit log.');
        }

        return $reason;
    }
}
