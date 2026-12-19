<?php

declare(strict_types=1);

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Stancl\Tenancy\Database\Concerns\BelongsToTenant;

/**
 * One record of an import (ADR 0033): an item with its variant rows, or a
 * party, with the values it will be saved with.
 *
 * @property string $id
 * @property string $tenant_id
 * @property string $import_id
 * @property int $position
 * @property int $first_line
 * @property int $last_line
 * @property string $status one of the STATUS_ constants
 * @property array<string, mixed>|null $data
 * @property string|null $existing_id
 * @property list<string>|null $differs column names only
 * @property string|null $record_id
 * @property string|null $message
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property-read Import $import
 */
class ImportRow extends Model
{
    use BelongsToTenant;
    use HasUuids;

    /** To be created. */
    public const STATUS_PENDING = 'pending';

    /** Already exists: to be skipped. */
    public const STATUS_SKIP = 'skip';

    public const STATUS_CREATED = 'created';

    public const STATUS_SKIPPED = 'skipped';

    public const STATUS_FAILED = 'failed';

    protected $guarded = ['*'];

    /** @return BelongsTo<Import, $this> */
    public function import(): BelongsTo
    {
        return $this->belongsTo(Import::class);
    }

    protected function casts(): array
    {
        return [
            'position' => 'integer',
            'first_line' => 'integer',
            'last_line' => 'integer',
            'data' => 'array',
            'differs' => 'array',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
