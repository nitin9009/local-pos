<?php

declare(strict_types=1);

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use LogicException;
use Stancl\Tenancy\Database\Concerns\BelongsToTenant;

/**
 * What became of a held pay-out (ADR 0044 amendment, S7b-3b), once:
 * posted as recorded (flagged), to another allowed account, or to Cash
 * short or over, by an Admin with a reason; or settled by the counter's
 * own correction, when nothing posts. Insert-only.
 *
 * @property string $id
 * @property string $tenant_id
 * @property string $hold_id
 * @property string $decision one of DECISIONS
 * @property string|null $account_id
 * @property string|null $director_id the director an Admin chose (ADR 0044 D3)
 * @property string|null $voucher_id
 * @property string|null $reason
 * @property string|null $decided_by
 * @property CarbonImmutable $decided_at
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 */
class ShiftCashMoveDecision extends Model
{
    use BelongsToTenant;
    use HasUuids;

    public const AS_RECORDED = 'as_recorded';

    public const OTHER_ACCOUNT = 'other_account';

    public const SHORT_OVER = 'short_over';

    /** The counter corrected the move: nothing posts. */
    public const CORRECTED = 'corrected';

    /** What an Admin may choose. */
    public const CHOICES = [self::AS_RECORDED, self::OTHER_ACCOUNT, self::SHORT_OVER];

    protected $guarded = ['*'];

    protected function performUpdate(Builder $query): never
    {
        throw new LogicException('A decision on a held pay-out is final.');
    }

    protected function performDeleteOnModel(): never
    {
        throw new LogicException('Decisions are never deleted.');
    }

    protected function casts(): array
    {
        return [
            'decided_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
