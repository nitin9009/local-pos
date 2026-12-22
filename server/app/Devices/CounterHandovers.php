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
 * document type, in the counter's series for this financial year:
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
     * @param  array<string, string|null>  $lastPrinted  document type => the last number on the old PC's receipts; blank when nothing is missing
     * @return list<CounterHandover>
     *
     * @throws AuthorizationException|FieldErrors|InvalidArgumentException with translated reasons
     */
    public function record(User $actor, Device $old, array $lastPrinted, bool $nothingMissing): array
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

        $entered = [];
        $refusals = new Refusals;

        foreach (DocumentNumbering::TYPES as $docType) {
            $value = trim((string) ($lastPrinted[$docType] ?? ''));
            $entered[$docType] = $value === '' ? null : strtoupper($value);

            if ($entered[$docType] === null && ! $nothingMissing) {
                $refusals->add(self::FIELDS[$docType], (string) __('Enter the last number on the old PC’s receipts, or confirm that nothing is missing.'));
            }
        }

        $refusals->throwIfAny();
        $year = SeriesFormat::yearOf(TaxRates::today());

        return $this->db->connection()->transaction(function () use ($actor, $old, $counter, $entered, $year): array {
            $handovers = [];
            $recorded = [];

            foreach ($entered as $docType => $number) {
                $field = self::FIELDS[$docType];

                try {
                    [$prefix, $width] = $this->numbering->prefixFor($counter, $docType, $year);
                    $series = $this->numbering->deviceSeries($counter, $docType, $year, $prefix, $width);
                } catch (InvalidArgumentException $e) {
                    throw FieldErrors::of($field, $e->getMessage());
                }

                $last = $series['last_number'];
                $cutoff = $number === null ? $last : $this->seqOf($number, $prefix, $width, $field);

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
                $recorded[$docType] = ['entered' => $number, 'cutoff' => $cutoff, 'lost' => $cutoff - $last];
            }

            $this->audit->record('device.handed_over', $old, null, $recorded, RequestContext::fromRequest(request()), Actor::user($actor->id));

            return $handovers;
        });
    }

    /**
     * @throws FieldErrors with a translated reason
     */
    private function seqOf(string $number, string $prefix, int $width, string $field): int
    {
        $tail = substr($number, strlen($prefix));

        if (! str_starts_with($number, $prefix) || strlen($tail) !== $width || preg_match('/^[0-9]+$/', $tail) !== 1 || (int) $tail < 1) {
            throw FieldErrors::of($field, (string) __('Enter a number from this counter’s series, like :example.', [
                'example' => $prefix.str_pad('1', $width, '0', STR_PAD_LEFT),
            ]));
        }

        return (int) $tail;
    }
}
