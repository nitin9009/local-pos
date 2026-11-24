<?php

declare(strict_types=1);

namespace App\Models;

use App\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Closure;
use Database\Factories\TenantFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Stancl\Tenancy\Database\Models\Tenant as BaseTenant;

/**
 * A customer account (ADR 0007, ADR 0014). Lives in a platform table without
 * row-level security; everything it owns is in tenant tables that have it.
 *
 * @property string $id
 * @property string $name
 * @property string $status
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
    public function run(callable $callback): mixed
    {
        return app(TenantContext::class)->run($this, Closure::fromCallable($callback));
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
