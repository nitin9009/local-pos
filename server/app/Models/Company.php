<?php

declare(strict_types=1);

namespace App\Models;

use Carbon\CarbonImmutable;
use Database\Factories\CompanyFactory;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Stancl\Tenancy\Database\Concerns\BelongsToTenant;

/**
 * A legal entity with, when registered, one GSTIN (architecture §7).
 *
 * @property string $id
 * @property string $tenant_id
 * @property string $name
 * @property string|null $legal_name
 * @property string|null $gstin
 * @property string $state_code
 * @property CarbonImmutable|null $books_locked_through nothing may be posted on or before it; changed only by App\Accounting\FinancialYears
 * @property CarbonImmutable|null $archived_at
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 */
class Company extends Model
{
    use BelongsToTenant;

    /** @use HasFactory<CompanyFactory> */
    use HasFactory;

    use HasUuids;

    protected $fillable = ['name', 'legal_name', 'gstin', 'state_code'];

    /**
     * GSTINs are stored trimmed and in upper case; an empty value means none
     * (ADR 0014). The database's format check rejects anything else.
     *
     * @return Attribute<string|null, string|null>
     */
    protected function gstin(): Attribute
    {
        return Attribute::make(
            set: function (?string $value): ?string {
                $value = $value === null ? '' : strtoupper(trim($value));

                return $value === '' ? null : $value;
            },
        );
    }

    /** @return HasMany<Branch, $this> */
    public function branches(): HasMany
    {
        return $this->hasMany(Branch::class);
    }

    /** @return HasMany<FinancialYear, $this> */
    public function financialYears(): HasMany
    {
        return $this->hasMany(FinancialYear::class);
    }

    protected function casts(): array
    {
        return [
            'books_locked_through' => 'immutable_date',
            'archived_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
