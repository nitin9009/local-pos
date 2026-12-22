<?php

declare(strict_types=1);

namespace App\Models;

use App\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Closure;
use Database\Factories\TenantFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\HasMany;
use LogicException;
use Stancl\Tenancy\Database\Models\Tenant as BaseTenant;

/**
 * A customer account (ADR 0007, ADR 0014). Lives in a platform table without
 * row-level security; everything it owns is in tenant tables that have it.
 *
 * @property string $id
 * @property string $name
 * @property string $status
 * @property string|null $owner_user_id in `data`: a copy for the Tenants page, kept by TenantService::recordOwner (ADR 0027)
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 */
class Tenant extends BaseTenant
{
    /** @use HasFactory<TenantFactory> */
    use HasFactory;

    public const STATUS_ACTIVE = 'active';

    public const STATUS_SUSPENDED = 'suspended';

    /**
     * Real columns. stancl/tenancy stores any other attribute in `data`.
     *
     * @return list<string>
     */
    public static function getCustomColumns(): array
    {
        return ['id', 'name', 'status', 'created_at', 'updated_at'];
    }

    /**
     * Runs $callback as this tenant and always restores the previous context,
     * even when the callback throws (stancl's own run() doesn't).
     */
    /**
     * The business's sync epoch (ADR 0038 §4), kept in `data`: a counter
     * whose cursor carries another starts again from zero. Empty until
     * the first reset; each reset sets a new UUIDv7, so restoring an older
     * backup can't bring back an epoch a counter already holds.
     */
    public function syncEpoch(): string
    {
        $epoch = $this->getAttribute('sync_epoch');

        return is_string($epoch) ? $epoch : '';
    }

    public function run(callable $callback): mixed
    {
        return app(TenantContext::class)->run($this, Closure::fromCallable($callback));
    }

    /**
     * The runtime user can only SELECT from tenants (ADR 0015). Inserts go
     * through public.platform_create_tenant(), which always creates an active
     * tenant. Use App\Platform\Tenants\TenantService, which also audits.
     *
     * @param  Builder<static>  $query
     */
    protected function performInsert(Builder $query): bool
    {
        if ($this->fireModelEvent('creating') === false) {
            return false;
        }

        if ($this->usesTimestamps()) {
            $this->updateTimestamps();
        }

        $attributes = $this->getAttributesForInsert();

        $row = $this->getConnection()->selectOne(
            'SELECT * FROM public.platform_create_tenant(?, ?, ?::jsonb)',
            [$attributes['id'] ?? null, $attributes['name'] ?? null, $attributes['data'] ?? null],
        );

        $this->setRawAttributes([...$this->getAttributes(), ...(array) $row]);
        $this->exists = true;
        $this->wasRecentlyCreated = true;
        $this->fireModelEvent('created', false);

        return true;
    }

    /**
     * Updates go through public.platform_update_tenant(), which can change
     * only the name, status and data.
     *
     * @param  Builder<static>  $query
     */
    protected function performUpdate(Builder $query): bool
    {
        if ($this->fireModelEvent('updating') === false) {
            return false;
        }

        if ($this->usesTimestamps()) {
            $this->updateTimestamps();
        }

        $dirty = array_keys($this->getDirty());

        if ($dirty === []) {
            return true;
        }

        $unchangeable = array_diff($dirty, ['name', 'status', 'data', 'updated_at']);
        if ($unchangeable !== []) {
            throw new LogicException('Only a tenant\'s name, status and data can change, not: '.implode(', ', $unchangeable).'.');
        }

        $attributes = $this->getAttributes();

        $row = $this->getConnection()->selectOne(
            'SELECT * FROM public.platform_update_tenant(?, ?, ?, ?::jsonb)',
            [$this->getKey(), $attributes['name'] ?? null, $attributes['status'] ?? null, $attributes['data'] ?? null],
        ) ?? throw new LogicException("Tenant [{$this->getKey()}] no longer exists.");

        $this->setRawAttributes([...$this->getAttributes(), ...(array) $row]);
        $this->syncChanges();
        $this->fireModelEvent('updated', false);

        return true;
    }

    /**
     * Tenants are suspended, never deleted (ADR 0015).
     */
    protected function performDeleteOnModel(): never
    {
        throw new LogicException('Tenants are never deleted. Suspend the tenant instead.');
    }

    /** @return HasMany<Company, $this> */
    public function companies(): HasMany
    {
        return $this->hasMany(Company::class);
    }

    protected function casts(): array
    {
        return [
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
