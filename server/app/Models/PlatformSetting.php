<?php

declare(strict_types=1);

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use LogicException;

/**
 * A Super Admin's platform default (ADR 0025). Changed, never deleted.
 *
 * @property string $key
 * @property mixed $value
 * @property string|null $updated_by
 * @property CarbonImmutable|null $updated_at
 */
class PlatformSetting extends Model
{
    protected $primaryKey = 'key';

    public $incrementing = false;

    protected $keyType = 'string';

    /** Every field is set by SettingsService. */
    protected $guarded = ['*'];

    protected function performDeleteOnModel(): never
    {
        throw new LogicException('Platform settings are changed, never deleted.');
    }

    protected function casts(): array
    {
        return [
            'value' => 'json',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
