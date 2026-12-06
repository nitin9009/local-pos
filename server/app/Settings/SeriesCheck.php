<?php

declare(strict_types=1);

namespace App\Settings;

use App\Models\Branch;
use App\Models\Company;
use App\Models\Counter;
use Carbon\CarbonImmutable;

/**
 * Checks a company's invoice number formats across its counters (ADR 0025
 * §5): every counter's numbers fit in 16 characters, use only allowed
 * characters, and no two counters can issue the same number in a year.
 *
 * Used when a format is set (with the change applied) and to warn on the
 * Settings page and in the wizard (as things stand).
 */
final readonly class SeriesCheck
{
    public const KEY = 'billing.series_format';

    public function __construct(private Settings $settings) {}

    /**
     * The first problem, translated, or null.
     *
     * @param  array{0: string, 1: string, 2: string}|null  $change  [scope type, scope id, format] to apply before checking
     */
    public function problem(Company $company, ?array $change = null): ?string
    {
        if ($change !== null) {
            SeriesFormat::parse($change[2]);
        }

        $branches = Branch::query()
            ->where('company_id', $company->id)
            ->whereNull('archived_at')
            ->with(['company', 'counters' => fn ($query) => $query->whereNull('archived_at')])
            ->get();

        $year = SeriesFormat::yearOf(CarbonImmutable::now());
        $prefixes = [];

        foreach ($branches as $branch) {
            foreach ($branch->counters as $counter) {
                /** @var Counter $counter */
                $counter->setRelation('branch', $branch);
                $format = $this->formatFor($counter, $branch, $change);
                $parts = array_column(SeriesFormat::parse($format), 0);

                if (in_array('ctr', $parts, true) && ($counter->code ?? '') === '') {
                    return (string) __('Give counter :counter at :branch a code first: its invoice numbers use it.', ['counter' => $counter->name, 'branch' => $branch->name]);
                }

                if (in_array('br', $parts, true) && ! SeriesFormat::codeFits($branch->code)) {
                    return (string) __('Branch code :code can’t appear in an invoice number: use only letters, digits, "-" and "/".', ['code' => $branch->code]);
                }

                $prefix = SeriesFormat::prefix($format, $year, $branch->code, (string) $counter->code);
                $length = strlen($prefix[0]) + $prefix[1];

                if ($length > SeriesFormat::MAX_LENGTH) {
                    return (string) __('Invoice numbers at :counter, :branch would be :length characters; the GST limit is 16.', ['counter' => $counter->name, 'branch' => $branch->name, 'length' => $length]);
                }

                foreach ($prefixes as [$other, $otherPrefix]) {
                    if (SeriesFormat::overlap($prefix, $otherPrefix)) {
                        return (string) __(':first and :second could issue the same invoice number. Add {BR} or {CTR} to the format, or give the counters different codes.', [
                            'first' => $other,
                            'second' => $counter->name.' ('.$branch->name.')',
                        ]);
                    }
                }

                $prefixes[] = [$counter->name.' ('.$branch->name.')', $prefix];
            }
        }

        if ($prefixes === [] && $change !== null) {
            // No counters yet: judge the longest numbers the codes allow.
            $longestBranch = $branches->max(fn (Branch $branch): int => strlen($branch->code)) ?? 10;
            SeriesFormat::assertFits($change[2], (int) $longestBranch, 4);
        }

        return null;
    }

    /**
     * @param  array{0: string, 1: string, 2: string}|null  $change
     */
    private function formatFor(Counter $counter, Branch $branch, ?array $change): string
    {
        if ($change !== null) {
            [$type, $id, $format] = $change;

            // The most specific level wins, as in Settings: a counter's own
            // value beats the branch's, which beats the company's.
            $overriddenBelow = match ($type) {
                'company' => $this->settings->stored(self::KEY, 'counter', $counter->id) !== null
                    || $this->settings->stored(self::KEY, 'branch', $branch->id) !== null,
                'branch' => $this->settings->stored(self::KEY, 'counter', $counter->id) !== null,
                default => false,
            };

            $applies = match ($type) {
                'company' => $id === $branch->company_id,
                'branch' => $id === $branch->id,
                'counter' => $id === $counter->id,
                default => false,
            };

            if ($applies && ! $overriddenBelow) {
                return $format;
            }
        }

        return (string) $this->settings->get(self::KEY, $counter);
    }
}
