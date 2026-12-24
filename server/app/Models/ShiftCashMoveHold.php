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
 * A counter app's pay-out the server couldn't post (ADR 0044 amendment,
 * S7b-3b): stored in the drawer's moves, held until an Admin decides it
 * (ShiftCashMoveDecision). Insert-only.
 *
 * @property string $id
 * @property string $tenant_id
 * @property string $move_id
 * @property string $reason one of REASONS
 * @property string|null $recorded_account_id the account the counter recorded, which may not be the company's
 * @property string|null $recorded_director_id the director the counter recorded, which may not be the company's (ADR 0044 D3)
 * @property string $detail
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 */
class ShiftCashMoveHold extends Model
{
    use BelongsToTenant;
    use HasUuids;

    /** A petty expense to an account the company doesn't allow for petty expenses. */
    public const ACCOUNT_NOT_CHOSEN = 'account_not_chosen';

    /** A petty expense to an account that isn't in the company's chart. */
    public const UNKNOWN_ACCOUNT = 'unknown_account';

    /** A pay-out to an archived account. */
    public const ACCOUNT_ARCHIVED = 'account_archived';

    /** No financial year is open to post it in. */
    public const NO_OPEN_YEAR = 'no_open_year';

    /** A company's owner's cash that names no director (ADR 0044 D3). */
    public const DIRECTOR_NOT_NAMED = 'director_not_named';

    /** A company's owner's cash naming a director not in the company, or archived (ADR 0044 D3). */
    public const UNKNOWN_DIRECTOR = 'unknown_director';

    public const REASONS = [self::ACCOUNT_NOT_CHOSEN, self::UNKNOWN_ACCOUNT, self::ACCOUNT_ARCHIVED, self::NO_OPEN_YEAR, self::DIRECTOR_NOT_NAMED, self::UNKNOWN_DIRECTOR];

    protected $guarded = ['*'];

    protected function performUpdate(Builder $query): never
    {
        throw new LogicException('A held pay-out is kept as held: its decision is a new row.');
    }

    protected function performDeleteOnModel(): never
    {
        throw new LogicException('Held pay-outs are never deleted.');
    }

    protected function casts(): array
    {
        return [
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
