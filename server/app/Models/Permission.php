<?php

declare(strict_types=1);

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use LogicException;

/**
 * A row of the permission catalogue (platform table). Written only by
 * `php artisan permissions:sync` from config/permissions.php (ADR 0018).
 *
 * @property string $key
 * @property string $scope tenant or platform
 * @property string $group
 * @property string $description
 * @property CarbonImmutable|null $retired_at
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 */
class Permission extends Model
{
    protected $primaryKey = 'key';

    protected $keyType = 'string';

    public $incrementing = false;

    protected $fillable = ['key', 'scope', 'group', 'description', 'retired_at'];

    /**
     * Retired, never deleted: role_permissions rows keep their history.
     */
    protected function performDeleteOnModel(): never
    {
        throw new LogicException('Permissions are retired, never deleted.');
    }

    protected function casts(): array
    {
        return [
            'retired_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
