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
 * A recorded e-invoicing coverage that a correction withdrew, while it was
 * still provisional (ADR 0026 amendment). The coverage row itself is never
 * changed; this row says it no longer counts. Never changed or deleted.
 *
 * @property string $id
 * @property string $tenant_id
 * @property string $einvoice_coverage_id
 * @property string $turnover_declaration_id the correction
 * @property string $reason
 * @property string $withdrawn_by
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 */
class EinvoiceCoverageWithdrawal extends Model
{
    use BelongsToTenant;
    use HasUuids;

    protected $fillable = ['einvoice_coverage_id', 'turnover_declaration_id', 'reason'];

    /** @return BelongsTo<EinvoiceCoverage, $this> */
    public function coverage(): BelongsTo
    {
        return $this->belongsTo(EinvoiceCoverage::class, 'einvoice_coverage_id');
    }

    protected function performUpdate(Builder $query): bool
    {
        throw new LogicException('A withdrawal stays as recorded.');
    }

    protected function performDeleteOnModel(): never
    {
        throw new LogicException('Withdrawals are never deleted.');
    }

    protected function casts(): array
    {
        return [
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
