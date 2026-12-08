<?php

declare(strict_types=1);

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use LogicException;
use Stancl\Tenancy\Database\Concerns\BelongsToTenant;

/**
 * A tenant role: a level, a scope, permissions and limits (ADR 0004).
 * Change it only through App\Authorization\RoleService, which enforces the
 * hierarchy and audits.
 *
 * @property string $id
 * @property string $tenant_id
 * @property string $name
 * @property string|null $system_key
 * @property int $level
 * @property string $scope_type tenant, company, branch or counter
 * @property bool $requires_two_factor no longer read: two-factor is each user's choice (ADR 0027); dropped later (contract)
 * @property array<string, int|bool> $limits
 * @property CarbonImmutable|null $archived_at
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 */
class Role extends Model
{
    use BelongsToTenant;
    use HasUuids;

    public const SCOPE_TENANT = 'tenant';

    public const SCOPE_COMPANY = 'company';

    public const SCOPE_BRANCH = 'branch';

    public const SCOPE_COUNTER = 'counter';

    public const SCOPES = [self::SCOPE_TENANT, self::SCOPE_COMPANY, self::SCOPE_BRANCH, self::SCOPE_COUNTER];

    public const ADMIN = 'admin';

    public const ACCOUNTANT = 'accountant';

    protected $fillable = ['name', 'level', 'scope_type', 'limits'];

    /** @return HasMany<RolePermission, $this> */
    public function permissions(): HasMany
    {
        return $this->hasMany(RolePermission::class);
    }

    /** @return HasMany<MembershipRole, $this> */
    public function assignments(): HasMany
    {
        return $this->hasMany(MembershipRole::class);
    }

    /**
     * @return list<string>
     */
    public function permissionKeys(): array
    {
        return array_values($this->permissions->pluck('permission_key')->map(fn (mixed $key): string => (string) $key)->all());
    }

    public function isSystem(): bool
    {
        return $this->system_key !== null;
    }

    public function isAdmin(): bool
    {
        return $this->system_key === self::ADMIN;
    }

    public function isArchived(): bool
    {
        return $this->archived_at !== null;
    }

    /**
     * Roles are archived, never deleted (ADR 0018).
     */
    protected function performDeleteOnModel(): never
    {
        throw new LogicException('Roles are archived, never deleted.');
    }

    protected function casts(): array
    {
        return [
            'level' => 'integer',
            'requires_two_factor' => 'boolean',
            'limits' => 'array',
            'archived_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
