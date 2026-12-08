<?php

declare(strict_types=1);

namespace App\Tax;

use App\Models\TaxRate;
use App\Models\TaxRateVersion;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Resolves tax rates by document date (ADR 0026 §3): the version with the
 * latest effective_from on or before the date. The only way to read what a
 * rate is on a day. Archived rates still resolve, for older documents.
 *
 * Dates are calendar dates in India; a date-time is converted to India
 * first. The server runs in UTC.
 */
final class TaxRates
{
    public const TIMEZONE = 'Asia/Kolkata';

    /** Today in India. */
    public static function today(): CarbonImmutable
    {
        return CarbonImmutable::now(self::TIMEZONE)->startOfDay();
    }

    /**
     * The calendar date in India: "2025-09-22".
     */
    public static function day(CarbonInterface|string $date): string
    {
        if (is_string($date)) {
            $parsed = CarbonImmutable::createFromFormat('!Y-m-d', $date, self::TIMEZONE);

            if (! $parsed instanceof CarbonImmutable || $parsed->toDateString() !== $date) {
                throw new InvalidArgumentException("Not a date: [{$date}].");
            }

            return $date;
        }

        return CarbonImmutable::instance($date)->setTimezone(self::TIMEZONE)->toDateString();
    }

    /**
     * The version of $rate in force on $date, or null before its first
     * version (billing refuses such a line).
     */
    public function on(TaxRate|string $rate, CarbonInterface|string $date): ?TaxRateVersion
    {
        $id = $rate instanceof TaxRate ? $rate->id : $rate;

        return $this->onMany([$id], $date)[$id] ?? null;
    }

    /**
     * Each rate's version in force on $date, in one query: for a whole
     * bill. Rates with no version by then are left out.
     *
     * @param  list<string>  $rateIds
     * @return array<string, TaxRateVersion> keyed by tax_rate_id
     */
    public function onMany(array $rateIds, CarbonInterface|string $date): array
    {
        $rateIds = array_values(array_unique($rateIds));

        if ($rateIds === []) {
            return [];
        }

        // = and a date range only: both use the index under row-level
        // security (ADR 0014, V5).
        return TaxRateVersion::query()
            ->select(DB::raw('DISTINCT ON (tax_rate_id) tax_rate_versions.*'))
            ->whereIn('tax_rate_id', $rateIds)
            ->where('effective_from', '<=', self::day($date))
            ->orderBy('tax_rate_id')
            ->orderByDesc('effective_from')
            ->get()
            ->keyBy('tax_rate_id')
            ->all();
    }
}
