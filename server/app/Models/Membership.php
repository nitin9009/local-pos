<?php

declare(strict_types=1);

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use LogicException;
use Stancl\Tenancy\Database\Concerns\BelongsToTenant;

/**
 * A user's place in one tenant (ADR 0007): status, the owner flag and role
 * assignments. Change it only through App\Authorization\MembershipService.
 *
 * @property string $id
 * @property string $tenant_id
 * @property string $user_id
 * @property string $status
 * @property bool $is_owner
 * @property CarbonImmutable|null $deactivated_at
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 */
class Membership extends Model
{
    use BelongsToTenant;
    use HasUuids;

    public const STATUS_ACTIVE = 'active';

    public const STATUS_DEACTIVATED = 'deactivated';

    protected $fillable = ['user_id'];

    protected $attributes = [
        'status' => self::STATUS_ACTIVE,
        'is_owner' => false,
    ];

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** @return HasMany<MembershipRole, $this> */
    public function assignments(): HasMany
    {
        return $this->hasMany(MembershipRole::class);
    }

    public function isActive(): bool
    {
        return $this->status === self::STATUS_ACTIVE;
    }

    /**
     * Memberships are deactivated, never deleted (ADR 0018).
     */
    protected function performDeleteOnModel(): never
    {
        throw new LogicException('Memberships are deactivated, never deleted.');
    }

    protected function casts(): array
    {
        return [
            'is_owner' => 'boolean',
            'deactivated_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
