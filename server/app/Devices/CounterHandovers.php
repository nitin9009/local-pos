<?php

declare(strict_types=1);

namespace App\Devices;

use App\Audit\Actor;
use App\Audit\AuditLogger;
use App\Audit\RequestContext;
use App\Authorization\PermissionCatalogue;
use App\Authorization\TenantAccess;
use App\Models\Branch;
use App\Models\Counter;
use App\Models\CounterHandover;
use App\Models\Device;
use App\Models\DocumentNumberGap;
use App\Models\FinancialYear;
use App\Models\User;
use App\Settings\DocumentNumbering;
use App\Settings\SeriesFormat;
use App\Support\FieldErrors;
use App\Support\Refusals;
use App\Tax\TaxRates;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\DatabaseManager;
use InvalidArgumentException;

/**
 * Replacing a counter PC (ADR 0037, ADR 0022 amendment).
 *
 * A counter has one approved device at a time. When it is replaced, an
 * Admin records the last numbers the old PC printed, from its receipts, or
 * confirms nothing is missing, before its replacement is approved. Per
 * document type, in the counter's series for this financial year and, if
 * it is open, the year before (a PC billed in March and replaced in April;
 * ADR 0037 amendment), one number per year:
 *  - the new device starts after the higher of that number and the last
 *    one recorded (the cutoff);
 *  - the numbers in between show in the gap report as "lost with device
 *    X" until they arrive;
 *  - the old device's bills up to the cutoff, if it ever syncs, fill the
 *    gap; any above it go to the quarantine.
 */
final readonly class CounterHandovers
{
    public const PERMISSION = 'devices.handover';

    /** The form's field for each document type's last number. */
    public const FIELDS = [
        'sales_invoice' => 'last_invoice',
        'bill_of_supply' => 'last_bill_of_supply',
        'credit_note' => 'last_credit_note',
    ];

    public function __construct(
        private TenantAccess $access,
        private PermissionCatalogue $catalogue,
        private DocumentNumbering $numbering,
        private AuditLogger $audit,
        private DatabaseManager $db,
    ) {}

    public function canRecord(User $user, Branch $branch): bool
    {
        return $this->access->allows($user, self::PERMISSION, $branch);
    }

    /** Whether $device was replaced without its handover recorded yet. */
    public static function awaits(Device $device): bool
    {
        return $device->kind === Device::KIND_COUNTER
            && $device->status === Device::STATUS_REVOKED
            && $device->approved_at !== null
            && ! CounterHandover::query()->where('device_id', $device->id)->exists();
    }

    /**
     * The approved-then-revoked device of $counter still waiting for its
     * handover, if any.
     */
    public static function awaitingFor(Counter $counter): ?Device
    {
        return Device::query()
            ->where('counter_id', $counter->id)
            ->where('kind', Device::KIND_COUNTER)
            ->where('status', Device::STATUS_REVOKED)
            ->whereNotNull('approved_at')
            ->whereNotExists(fn ($query) => $query->selectRaw('1')->from('counter_handovers')->whereColumn('counter_handovers.device_id', 'devices.id'))
            ->orderBy('revoked_at')
            ->first();
    }

    /**
     * The financial years a handover records numbers in, the current one
     * first: this year, and the year before while it is open (its books
     * began on or before it).
     *
     * @return list<int> each year's first calendar year
     */
    public function years(Counter $counter): array
    {
        $current = SeriesFormat::yearOf(TaxRates::today());
        $counter->loadMissing('branch');
        $previous = FinancialYear::query()
            ->where('company_id', $counter->branch->company_id)
            ->where('starts_on', sprintf('%04d-04-01', $current - 1))
            ->whereNull('locked_at')
            ->exists();

        return $previous ? [$current, $current - 1] : [$current];
    }

    /** "2025-26" */
    public static function yearLabel(int $year): string
    {
        return sprintf('%d-%02d', $year, ($year + 1) % 100);
    }

    /** The form's field for $docType's last number in $year: the current year's, or earlier.<year>.<field>. */
    public static function field(string $docType, int $year, int $current): string
    {
        return $year === $current ? self::FIELDS[$docType] : "earlier.{$year}.".self::FIELDS[$docType];
    }

    /**
     * @param  array<string, string|null>  $lastPrinted  document type => the last number on the old PC's receipts this year; blank when nothing is missing
     * @param  array<int, array<string, string|null>>  $earlier  year => document type => the last number it printed in that earlier year
     * @return list<CounterHandover>
     *
     * @throws AuthorizationException|FieldErrors|InvalidArgumentException with translated reasons
     */
    public function record(User $actor, Device $old, array $lastPrinted, bool $nothingMissing, array $earlier = []): array
    {
        $old->loadMissing('branch', 'counter.branch');

        if (! $this->canRecord($actor, $old->branch)) {
            throw new AuthorizationException((string) __('You need the permission “:permission” at this branch.', [
                'permission' => __($this->catalogue->tenantPermissions()[self::PERMISSION] ?? self::PERMISSION),
            ]));
        }

        $counter = $old->counter;

        if ($counter === null || ! self::awaits($old)) {
            throw new InvalidArgumentException((string) __('Only a replaced counter device that hasn’t been handed over yet can be.'));
        }

        $counter->setRelation('branch', $old->branch);
        $years = $this->years($counter);
        $current = $years[0];
        $entered = $this->entered($counter, $years, $lastPrinted, $earlier, $nothingMissing);

        return $this->db->connection()->transaction(function () use ($actor, $old, $counter, $entered, $years, $current, $nothingMissing): array {
            $handovers = [];
            $recorded = [];

            foreach (DocumentNumbering::TYPES as $docType) {
                foreach ($years as $year) {
                    $number = $entered[$docType][$year]['number'] ?? null;
                    $field = $entered[$docType][$year]['field'] ?? self::field($docType, $year, $current);

                    // An earlier year is recorded when a number is given, or
                    // when nothing is missing and the server has its series.
                    if ($year !== $current && $number === null && (! $nothingMissing || ! $this->hasSeries($counter, $docType, $year))) {
                        continue;
                    }

                    try {
                        [$prefix, $width] = $this->numbering->prefixFor($counter, $docType, $year);
                        $series = $this->numbering->deviceSeries($counter, $docType, $year, $prefix, $width);
                    } catch (InvalidArgumentException $e) {
                        throw FieldErrors::of($field, $e->getMessage());
                    }

                    $last = $series['last_number'];
                    $cutoff = $number === null ? $last : $this->seqOf($number, $prefix, $width, $field, $this->examples($counter, $docType, $years));

                    if ($cutoff < $last) {
                        throw FieldErrors::of($field, (string) __('The server already has :number from this counter. Enter that or a later number.', [
                            'number' => $prefix.str_pad((string) $last, $width, '0', STR_PAD_LEFT),
                        ]));
                    }

                    $handover = new CounterHandover;
                    $handover->forceFill([
                        'counter_id' => $counter->id,
                        'device_id' => $old->id,
                        'doc_type' => $docType,
                        'series_id' => $series['id'],
                        'entered_number' => $number,
                        'cutoff' => $cutoff,
                        'created_by' => $actor->id,
                    ])->save();

                    if ($cutoff > $last) {
                        $gap = new DocumentNumberGap;
                        $gap->forceFill([
                            'series_id' => $series['id'],
                            'from_seq' => $last + 1,
                            'to_seq' => $cutoff,
                            'reason' => DocumentNumberGap::LOST_WITH_DEVICE,
                            'device_id' => $old->id,
                            'handover_id' => $handover->id,
                            'created_by' => $actor->id,
                        ])->save();

                        $this->db->connection()->update(
                            'UPDATE public.document_series SET last_number = ?, updated_at = ? WHERE id = ?',
                            [$cutoff, CarbonImmutable::now(), $series['id']],
                        );
                    }

                    $handovers[] = $handover;
                    $recorded[$docType.' '.self::yearLabel($year)] = ['entered' => $number, 'cutoff' => $cutoff, 'lost' => $cutoff - $last];
                }
            }

            $this->audit->record('device.handed_over', $old, null, $recorded, RequestContext::fromRequest(request()), Actor::user($actor->id));

            return $handovers;
        });
    }

    /**
     * The numbers entered, by document type and the year whose series each
     * is in: a number typed under another open year's field is taken as
     * that year's. One number per document type and year.
     *
     * @param  list<int>  $years
     * @param  array<string, string|null>  $lastPrinted
     * @param  array<int, array<string, string|null>>  $earlier
     * @return array<string, array<int, array{number: string, field: string}>> document type => year => the number and the field it was typed in
     *
     * @throws FieldErrors with translated reasons
     */
    private function entered(Counter $counter, array $years, array $lastPrinted, array $earlier, bool $nothingMissing): array
    {
        $current = $years[0];
        $refusals = new Refusals;
        $entered = [];

        foreach (DocumentNumbering::TYPES as $docType) {
            $entered[$docType] = [];
            $prefixes = [];

            foreach ($years as $year) {
                try {
                    $prefixes[$year] = $this->numbering->prefixFor($counter, $docType, $year)[0];
                } catch (InvalidArgumentException $e) {
                    // The save says why, for the field concerned.
                }
            }

            foreach ($years as $typedIn) {
                $value = strtoupper(trim((string) ($typedIn === $current ? ($lastPrinted[$docType] ?? '') : ($earlier[$typedIn][$docType] ?? ''))));

                if ($value === '') {
                    continue;
                }

                $field = self::field($docType, $typedIn, $current);
                // Its own field's year first, then any other open year's.
                $year = collect([$typedIn, ...$years])->first(fn (int $year): bool => isset($prefixes[$year]) && str_starts_with($value, $prefixes[$year])) ?? $typedIn;

                if (isset($entered[$docType][$year])) {
                    $refusals->add($field, (string) __('Enter one number for each financial year: :year already has :number.', [
                        'year' => self::yearLabel($year),
                        'number' => $entered[$docType][$year]['number'],
                    ]));

                    continue;
                }

                $entered[$docType][$year] = ['number' => $value, 'field' => $field];
            }

            if ($entered[$docType] === [] && ! $nothingMissing) {
                $refusals->add(self::FIELDS[$docType], (string) __('Enter the last number on the old PC’s receipts, or confirm that nothing is missing.'));
            }
        }

        $refusals->throwIfAny();

        return $entered;
    }

    /**
     * The first number of $docType's series in each year, for a refusal.
     *
     * @param  list<int>  $years
     * @return list<string>
     */
    private function examples(Counter $counter, string $docType, array $years): array
    {
        $examples = [];

        foreach ($years as $year) {
            try {
                [$prefix, $width] = $this->numbering->prefixFor($counter, $docType, $year);
                $examples[] = $prefix.str_pad('1', $width, '0', STR_PAD_LEFT);
            } catch (InvalidArgumentException) {
                continue;
            }
        }

        return $examples;
    }

    /** Whether the server has $counter's device series for $docType in $year. */
    private function hasSeries(Counter $counter, string $docType, int $year): bool
    {
        return $this->db->connection()->table('document_series')
            ->where('company_id', $counter->branch->company_id)
            ->where('doc_type', $docType)
            ->where('financial_year', $year)
            ->where('counter_id', $counter->id)
            ->where('mode', 'device')
            ->exists();
    }

    /**
     * @param  list<string>  $examples  each open year's first number
     *
     * @throws FieldErrors with a translated reason
     */
    private function seqOf(string $number, string $prefix, int $width, string $field, array $examples): int
    {
        $tail = substr($number, strlen($prefix));

        if (! str_starts_with($number, $prefix) || strlen($tail) !== $width || preg_match('/^[0-9]+$/', $tail) !== 1 || (int) $tail < 1) {
            throw FieldErrors::of($field, count($examples) > 1
                ? (string) __('Enter a number from one of this counter’s series, like :first or :second.', ['first' => $examples[0], 'second' => $examples[1]])
                : (string) __('Enter a number from this counter’s series, like :example.', [
                    'example' => $examples[0] ?? $prefix.str_pad('1', $width, '0', STR_PAD_LEFT),
                ]));
        }

        return (int) $tail;
    }
}
