<?php

declare(strict_types=1);

namespace App\Settings;

use App\Models\Branch;
use App\Models\Company;
use App\Models\Counter;
use Carbon\CarbonImmutable;

/**
 * Checks a company's invoice and credit note number formats across its
 * counters (ADR 0025 §5, ADR 0037; CGST Rules 46 and 53):
 *  - every number a format can make fits in 16 characters, with the
 *    highest running number and the longest counter and branch codes in
 *    the company;
 *  - only allowed characters, and the codes a format uses exist;
 *  - no two counters can issue the same number in a year;
 *  - no credit note prefix overlaps an invoice prefix.
 *
 * Used when a format is set (with the change applied), when a counter's
 * code changes, and to warn on the Settings page and in the wizard (as
 * things stand).
 */
final readonly class SeriesCheck
{
    public const KEY = 'billing.series_format';

    public const CREDIT_NOTE_KEY = 'billing.credit_note_series_format';

    /** Each format setting, and the document type it numbers. */
    public const KEYS = [self::KEY => 'sales_invoice', self::CREDIT_NOTE_KEY => 'credit_note'];

    public function __construct(private Settings $settings) {}

    /**
     * The first problem, translated, or null.
     *
     * @param  array{0: string, 1: string, 2: string, 3?: string}|null  $change  [scope type, scope id, format, setting key (the invoice format if left out)] to apply before checking
     */
    public function problem(Company $company, ?array $change = null): ?string
    {
        if ($change !== null) {
            SeriesFormat::parse($change[2]);
        }

        $changedKey = $change[3] ?? self::KEY;
        $branches = Branch::query()
            ->where('company_id', $company->id)
            ->whereNull('archived_at')
            ->with(['company', 'counters' => fn ($query) => $query->whereNull('archived_at')])
            ->get();

        $year = SeriesFormat::yearOf(CarbonImmutable::now());
        $longestBranch = (int) ($branches->max(fn (Branch $branch): int => strlen($branch->code)) ?? 10);
        $longestCounter = (int) ($branches->flatMap(fn (Branch $branch) => $branch->counters)->max(fn (Counter $counter): int => strlen((string) $counter->code)) ?? SeriesFormat::MAX_COUNTER_CODE);
        $prefixes = array_fill_keys(array_keys(self::KEYS), []);

        foreach ($branches as $branch) {
            foreach ($branch->counters as $counter) {
                /** @var Counter $counter */
                $counter->setRelation('branch', $branch);
                $where = ['counter' => $counter->name, 'branch' => $branch->name];

                foreach (self::KEYS as $key => $docType) {
                    $format = $this->formatFor($counter, $branch, $key, $key === $changedKey ? $change : null);
                    $parts = array_column(SeriesFormat::parse($format), 0);

                    if (in_array('ctr', $parts, true) && ($counter->code ?? '') === '') {
                        return (string) __('Give counter :counter at :branch a code first: its invoice numbers use it.', $where);
                    }

                    if (in_array('br', $parts, true) && ! SeriesFormat::codeFits($branch->code)) {
                        return (string) __('Branch code :code can’t appear in an invoice number: use only letters, digits, "-" and "/".', ['code' => $branch->code]);
                    }

                    $length = SeriesFormat::longest($format, $longestBranch, $longestCounter);

                    if ($length > SeriesFormat::MAX_LENGTH) {
                        return $docType === 'credit_note'
                            ? (string) __('Credit note numbers at :counter, :branch could reach :length characters; the GST limit is 16. Shorten the format or the codes it uses.', [...$where, 'length' => $length])
                            : (string) __('Invoice numbers at :counter, :branch could reach :length characters; the GST limit is 16. Shorten the format or the codes it uses.', [...$where, 'length' => $length]);
                    }

                    $prefix = SeriesFormat::prefix($format, $year, $branch->code, (string) $counter->code);
                    $label = $counter->name.' ('.$branch->name.')';

                    foreach ($prefixes[$key] as [$other, $otherPrefix]) {
                        if (SeriesFormat::overlap($prefix, $otherPrefix)) {
                            return $docType === 'credit_note'
                                ? (string) __(':first and :second could issue the same credit note number. Add {BR} or {CTR} to the format, or give the counters different codes.', ['first' => $other, 'second' => $label])
                                : (string) __(':first and :second could issue the same invoice number. Add {BR} or {CTR} to the format, or give the counters different codes.', ['first' => $other, 'second' => $label]);
                        }
                    }

                    $prefixes[$key][] = [$label, $prefix];
                }
            }
        }

        foreach ($prefixes[self::CREDIT_NOTE_KEY] as [$label, $creditNote]) {
            foreach ($prefixes[self::KEY] as [$other, $invoice]) {
                if (SeriesFormat::overlap($creditNote, $invoice)) {
                    return (string) __('Credit note numbers at :first could look like invoice numbers at :second. Give credit notes their own letters, such as R.', ['first' => $label, 'second' => $other]);
                }
            }
        }

        if ($change !== null && $branches->flatMap(fn (Branch $branch) => $branch->counters)->isEmpty()) {
            // No counters yet: judge the longest numbers the codes allow.
            SeriesFormat::assertFits($change[2], $longestBranch, SeriesFormat::MAX_COUNTER_CODE);
        }

        return null;
    }

    /**
     * @param  array{0: string, 1: string, 2: string, 3?: string}|null  $change
     */
    private function formatFor(Counter $counter, Branch $branch, string $key, ?array $change): string
    {
        if ($change !== null) {
            [$type, $id, $format] = $change;
            // The most specific level wins, as in Settings: a counter's own
            // value beats the branch's, which beats the company's.
            $overriddenBelow = match ($type) {
                'company' => $this->settings->stored($key, 'counter', $counter->id) !== null
                    || $this->settings->stored($key, 'branch', $branch->id) !== null,
                'branch' => $this->settings->stored($key, 'counter', $counter->id) !== null,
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

        return (string) $this->settings->get($key, $counter);
    }
}
