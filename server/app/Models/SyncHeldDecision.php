<?php

declare(strict_types=1);

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;
use Stancl\Tenancy\Database\Concerns\BelongsToTenant;

/**
 * An Admin's answer to a held entry (ADR 0039): accepted (a bill under the
 * number recorded) or rejected, with a reason.
 *
 * @property string $id
 * @property string $tenant_id
 * @property string $held_entry_id
 * @property string $decision 'accepted' or 'rejected'
 * @property string|null $number
 * @property string|null $document_number_id
 * @property string|null $reason
 * @property string $decided_by
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property-read User $decider
 */
class SyncHeldDecision extends Model
{
    use BelongsToTenant;
    use HasUuids;

    public const ACCEPTED = 'accepted';

    public const REJECTED = 'rejected';

    protected $guarded = ['*'];

    /** @return BelongsTo<User, $this> */
    public function decider(): BelongsTo
    {
        return $this->belongsTo(User::class, 'decided_by');
    }

    protected function performUpdate(Builder $query): never
    {
        throw new LogicException('A decision is final.');
    }

    protected function performDeleteOnModel(): never
    {
        throw new LogicException('A decision is final.');
    }

    protected function casts(): array
    {
        return [
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
