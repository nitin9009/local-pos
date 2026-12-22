<?php

declare(strict_types=1);

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Stancl\Tenancy\Database\Concerns\BelongsToTenant;

/**
 * An uploaded CSV file of items or parties (ADR 0033). Changed only by
 * App\Imports\Imports.
 *
 * @property string $id
 * @property string $tenant_id
 * @property string $kind one of KINDS
 * @property string $status one of the STATUS_ constants
 * @property string $file_name
 * @property int $file_bytes
 * @property string $sha256
 * @property string $locale
 * @property int $line_count
 * @property int $record_count
 * @property int $created_count
 * @property int $skipped_count
 * @property int $failed_count
 * @property list<array{line: int|null, column: string|null, message: string}>|null $errors
 * @property int $error_count
 * @property array<string, mixed>|null $summary
 * @property string|null $stopped_because
 * @property string $created_by
 * @property CarbonImmutable|null $confirmed_at
 * @property CarbonImmutable|null $finished_at
 * @property CarbonImmutable|null $contacts_cleared_at
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property-read User|null $creator
 */
class Import extends Model
{
    use BelongsToTenant;
    use HasUuids;

    public const KINDS = ['items', 'parties', 'opening_stock', 'opening_balances', 'packs'];

    /** The file has errors: nothing can be imported from it. */
    public const STATUS_INVALID = 'invalid';

    /** Checked and waiting to be confirmed, for EXPIRES_HOURS. */
    public const STATUS_READY = 'ready';

    /** Never confirmed in time. */
    public const STATUS_EXPIRED = 'expired';

    public const STATUS_RUNNING = 'running';

    public const STATUS_DONE = 'done';

    /** Stopped part way; can carry on where it stopped. */
    public const STATUS_STOPPED = 'stopped';

    protected $guarded = ['*'];

    /** @return BelongsTo<User, $this> */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /** @return HasMany<ImportRow, $this> */
    public function rows(): HasMany
    {
        return $this->hasMany(ImportRow::class);
    }

    protected function casts(): array
    {
        return [
            'file_bytes' => 'integer',
            'line_count' => 'integer',
            'record_count' => 'integer',
            'created_count' => 'integer',
            'skipped_count' => 'integer',
            'failed_count' => 'integer',
            'error_count' => 'integer',
            'errors' => 'array',
            'summary' => 'array',
            'confirmed_at' => 'immutable_datetime',
            'finished_at' => 'immutable_datetime',
            'contacts_cleared_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
