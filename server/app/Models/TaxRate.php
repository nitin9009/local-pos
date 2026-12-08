<?php

declare(strict_types=1);

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use LogicException;
use Stancl\Tenancy\Database\Concerns\BelongsToTenant;

/**
 * A named tax rate with dated versions (ADR 0026 §3). Resolve it for a
 * document date only through App\Tax\TaxRates; change it only through
 * App\Tax\TaxRateService. Archived, never deleted: archived rates still
 * resolve, so older documents can be replayed.
 *
 * @property string $id
 * @property string $tenant_id
 * @property string $name
 * @property string $kind taxable, exempt, nil_rated or non_gst
 * @property string|null $system_key
 * @property string $slab_unit piece or pair: what a version's price slab is per
 * @property CarbonImmutable|null $archived_at
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property-read Collection<int, TaxRateVersion> $versions
 */
class TaxRate extends Model
{
    public const KINDS = ['taxable', 'exempt', 'nil_rated', 'non_gst'];

    /** tax_rates.name is varchar(60). */
    public const NAME_MAX = 60;

    /** What a price slab is per (ADR 0026 amendment of 8 Dec 2026). */
    public const SLAB_UNITS = ['piece', 'pair'];

    use BelongsToTenant;
    use HasUuids;

    protected $fillable = ['name', 'kind', 'slab_unit'];

    /** @var array<string, string> the column default, so a new rate has it before it is reloaded */
    protected $attributes = ['slab_unit' => 'piece'];

    /** @return HasMany<TaxRateVersion, $this> */
    public function versions(): HasMany
    {
        return $this->hasMany(TaxRateVersion::class)->orderBy('effective_from');
    }

    public function isArchived(): bool
    {
        return $this->archived_at !== null;
    }

    public function isTaxable(): bool
    {
        return $this->kind === 'taxable';
    }

    protected function performDeleteOnModel(): never
    {
        throw new LogicException('Tax rates are archived, never deleted.');
    }

    protected function casts(): array
    {
        return [
            'archived_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
