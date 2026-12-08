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
 * A PAN's aggregate turnover for one financial year, as declared by someone
 * in the business (ADR 0026 §6). Never changed: a later declaration for the
 * same PAN and year supersedes it. Never deleted.
 *
 * @property string $id
 * @property string $tenant_id
 * @property string $pan
 * @property int $financial_year the year it starts: 2024 is 2024-25
 * @property int $turnover_paise
 * @property string $declared_by
 * @property string|null $reason why it replaced the earlier declaration for its year
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property-read User $declarer
 */
class TurnoverDeclaration extends Model
{
    use BelongsToTenant;
    use HasUuids;

    protected $fillable = ['pan', 'financial_year', 'turnover_paise', 'reason'];

    /** @return BelongsTo<User, $this> */
    public function declarer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'declared_by');
    }

    protected function performUpdate(Builder $query): bool
    {
        throw new LogicException('A turnover declaration is superseded by a new one, never changed.');
    }

    protected function performDeleteOnModel(): never
    {
        throw new LogicException('Turnover declarations are never deleted.');
    }

    protected function casts(): array
    {
        return [
            'financial_year' => 'integer',
            'turnover_paise' => 'integer',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
