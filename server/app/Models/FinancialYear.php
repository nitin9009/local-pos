<?php

declare(strict_types=1);

namespace App\Models;

use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Database\Factories\FinancialYearFactory;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Stancl\Tenancy\Database\Concerns\BelongsToTenant;

/**
 * A company's financial year: always 1 April to 31 March (ADR 0014).
 *
 * books_begin_on is the first date books are kept for in this year: the
 * year's start, or later for a business that starts mid-year. Nothing may
 * be posted before it.
 *
 * locked_at is set on a year the books now begin after. Locking a year up
 * to a day is companies.books_locked_through (ADR 0031). Change years only
 * through App\Accounting\FinancialYears.
 *
 * @property string $id
 * @property string $tenant_id
 * @property string $company_id
 * @property CarbonImmutable $starts_on
 * @property CarbonImmutable $ends_on
 * @property CarbonImmutable $books_begin_on
 * @property CarbonImmutable|null $locked_at
 * @property CarbonImmutable|null $annual_return_filed_on the day the year's annual return was filed: the s.34(2) cutoff, if before 30 November (ADR 0041)
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 */
class FinancialYear extends Model
{
    use BelongsToTenant;

    /** @use HasFactory<FinancialYearFactory> */
    use HasFactory;

    use HasUuids;

    protected $fillable = ['company_id', 'starts_on', 'ends_on', 'books_begin_on'];

    protected static function booted(): void
    {
        // The database trigger does the same; this keeps the model in step
        // without a reload after create().
        static::creating(function (FinancialYear $year): void {
            if ($year->getAttribute('books_begin_on') === null) {
                $year->setAttribute('books_begin_on', $year->getAttribute('starts_on'));
            }
        });
    }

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

    /**
     * Whether a document dated $date may be posted into this year: the year
     * is open, and the date is on or after books_begin_on and on or before
     * ends_on. The Posting Service (PR-13b) must reject anything else, and
     * anything up to the company's books_locked_through.
     */
    public function acceptsPostingsOn(CarbonInterface $date): bool
    {
        $day = $date->toDateString();

        return ! $this->isLocked()
            && $day >= $this->books_begin_on->toDateString()
            && $day <= $this->ends_on->toDateString();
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
            'books_begin_on' => 'immutable_date',
            'locked_at' => 'immutable_datetime',
            'annual_return_filed_on' => 'immutable_date',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
