<?php

declare(strict_types=1);

namespace App\Models;

use Carbon\CarbonImmutable;
use Database\Factories\FinancialYearFactory;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Stancl\Tenancy\Database\Concerns\BelongsToTenant;

/**
 * A company's financial year: always 1 April to 31 March (ADR 0014).
 *
 * @property string $id
 * @property string $tenant_id
 * @property string $company_id
 * @property CarbonImmutable $starts_on
 * @property CarbonImmutable $ends_on
 * @property CarbonImmutable|null $locked_at
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 */
class FinancialYear extends Model
{
    use BelongsToTenant;

    /** @use HasFactory<FinancialYearFactory> */
    use HasFactory;

    use HasUuids;

    protected $fillable = ['company_id', 'starts_on', 'ends_on'];

    /**
     * The year that starts on 1 April of $startYear.
     *
     * @return array{starts_on: string, ends_on: string}
     */
    public static function spanStarting(int $startYear): array
    {
        return [
            'starts_on' => sprintf('%04d-04-01', $startYear),
            'ends_on' => sprintf('%04d-03-31', $startYear + 1),
        ];
    }

    /**
     * Short label used in invoice numbers, e.g. "26-27" (CGST Rule 46).
     */
    public function label(): string
    {
        return $this->starts_on->format('y').'-'.$this->ends_on->format('y');
    }

    public function isLocked(): bool
    {
        return $this->locked_at !== null;
    }

    /** @return BelongsTo<Company, $this> */
    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    protected function casts(): array
    {
        return [
            'starts_on' => 'immutable_date',
            'ends_on' => 'immutable_date',
            'locked_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
