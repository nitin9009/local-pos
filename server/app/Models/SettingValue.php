<?php

declare(strict_types=1);

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Stancl\Tenancy\Database\Concerns\BelongsToTenant;

/**
 * One setting set by the business at one level (ADR 0025). Change it only
 * through App\Settings\SettingsService.
 *
 * @property string $id
 * @property string $tenant_id
 * @property string $key
 * @property string $scope_type
 * @property string|null $scope_id
 * @property mixed $value
 * @property string|null $updated_by
 * @property CarbonImmutable|null $updated_at
 */
class SettingValue extends Model
{
    use BelongsToTenant;
    use HasUuids;

    /** Every field is set by SettingsService. */
    protected $guarded = ['*'];

    protected function casts(): array
    {
        return [
            'value' => 'json',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
