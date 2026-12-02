<?php

declare(strict_types=1);

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Stancl\Tenancy\Database\Concerns\BelongsToTenant;

/**
 * An in-app notice for one member of a business (ADR 0023 amendment).
 * Created only through App\Notices\Notices. The page shows it by kind, in
 * the reader's language; data holds names and counts, never a secret.
 *
 * @property string $id
 * @property string $tenant_id
 * @property string $membership_id
 * @property string $kind
 * @property array<string, mixed> $data
 * @property CarbonImmutable|null $read_at
 * @property CarbonImmutable $created_at
 */
class Notice extends Model
{
    use BelongsToTenant;
    use HasUuids;

    public const UPDATED_AT = null;

    /** Every field is set by App\Notices\Notices. */
    protected $guarded = ['*'];

    protected function casts(): array
    {
        return [
            'data' => 'array',
            'read_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
        ];
    }
}
