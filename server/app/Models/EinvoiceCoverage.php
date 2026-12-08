<?php

declare(strict_types=1);

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;
use LogicException;
use Stancl\Tenancy\Database\Concerns\BelongsToTenant;

/**
 * The date from which a PAN must e-invoice, recorded by the declaration
 * that first showed it (ADR 0026 §6). Never changed or deleted. Until the
 * business issues a document under it, a correction may withdraw it, with
 * an EinvoiceCoverageWithdrawal row. The earliest row not withdrawn counts.
 *
 * @property string $id
 * @property string $tenant_id
 * @property string $pan
 * @property CarbonImmutable $covered_from always 1 April
 * @property string $turnover_declaration_id
 * @property int|null $threshold_paise the threshold it was recorded under (null before it was kept)
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property-read TurnoverDeclaration $declaration
 * @property-read EinvoiceCoverageWithdrawal|null $withdrawal
 */
class EinvoiceCoverage extends Model
{
    use BelongsToTenant;
    use HasUuids;

    protected $table = 'einvoice_coverage';

    protected $fillable = ['pan', 'covered_from', 'turnover_declaration_id', 'threshold_paise'];

    /** @return BelongsTo<TurnoverDeclaration, $this> */
    public function declaration(): BelongsTo
    {
        return $this->belongsTo(TurnoverDeclaration::class, 'turnover_declaration_id');
    }

    /** @return HasOne<EinvoiceCoverageWithdrawal, $this> */
    public function withdrawal(): HasOne
    {
        return $this->hasOne(EinvoiceCoverageWithdrawal::class, 'einvoice_coverage_id');
    }

    protected function performUpdate(Builder $query): bool
    {
        throw new LogicException('E-invoicing coverage stays as recorded.');
    }

    protected function performDeleteOnModel(): never
    {
        throw new LogicException('E-invoicing coverage is never deleted.');
    }

    protected function casts(): array
    {
        return [
            'covered_from' => 'immutable_date',
            'threshold_paise' => 'integer',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
