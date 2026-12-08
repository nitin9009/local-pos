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
 * The date from which a PAN must e-invoice, recorded by the declaration
 * that first showed it (ADR 0026 §6). Coverage stays: never changed or
 * deleted. The earliest row for a PAN counts.
 *
 * @property string $id
 * @property string $tenant_id
 * @property string $pan
 * @property CarbonImmutable $covered_from always 1 April
 * @property string $turnover_declaration_id
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property-read TurnoverDeclaration $declaration
 */
class EinvoiceCoverage extends Model
{
    use BelongsToTenant;
    use HasUuids;

    protected $table = 'einvoice_coverage';

    protected $fillable = ['pan', 'covered_from', 'turnover_declaration_id'];

    /** @return BelongsTo<TurnoverDeclaration, $this> */
    public function declaration(): BelongsTo
    {
        return $this->belongsTo(TurnoverDeclaration::class, 'turnover_declaration_id');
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
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
