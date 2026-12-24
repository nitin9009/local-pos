<?php

declare(strict_types=1);

namespace App\Shifts;

use App\Accounting\PostingService;
use App\Audit\Actor;
use App\Audit\AuditLogger;
use App\Models\Branch;
use App\Models\Counter;
use App\Models\CounterShift;
use App\Models\Device;
use App\Models\DeviceShiftSettlement;
use App\Models\ShiftClose;
use App\Models\ShiftCount;
use App\Models\User;
use App\Notices\Notices;
use App\Sync\Push\PushEntry;
use Carbon\CarbonImmutable;
use Illuminate\Database\DatabaseManager;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use Throwable;

/**
 * Settles a device shift's close (ADR 0044 amendment, S7b-3a) once every
 * bill and note printed in it has posted or been decided: a bill waiting
 * to post, held, or quarantined keeps it waiting, with no timeout, until
 * an Admin decides it.
 *
 * Settling records the server's expected figures (from the books, as for
 * a web shift) beside the device's, flagged when they differ. Within the
 * tolerance it posts the device's difference (counted less the device's
 * expected), dated the close day, with the device as actor; a locked day
 * posts on the first open day, reported late. Beyond it, approvers are
 * told now, and the approval posts it.
 */
final readonly class DeviceShiftSettling
{
    private const BILL_KINDS = "'".PushEntry::SALES_INVOICE."', '".PushEntry::BILL_OF_SUPPLY."', '".PushEntry::CREDIT_NOTE."'";

    public function __construct(
        private DatabaseManager $db,
        private ShiftFigures $figures,
        private PostingService $posting,
        private AuditLogger $audit,
        private Notices $notices,
    ) {}

    /**
     * Bills and notes of each shift not yet posted or decided: received and
     * waiting or held, or in the push quarantine. One query.
     *
     * @param  list<string>  $shiftIds
     * @return array<string, int> shift ID => count, for shifts with any
     */
    public function waiting(array $shiftIds): array
    {
        if ($shiftIds === []) {
            return [];
        }

        $marks = implode(', ', array_fill(0, count($shiftIds), '?'));
        $kinds = self::BILL_KINDS;
        $rows = $this->db->connection()->select(<<<SQL
            SELECT shift_id, count(*) AS waiting FROM (
                SELECT b.shift_id::text AS shift_id
                FROM public.device_bills b
                WHERE b.shift_id IN ({$marks})
                  AND NOT EXISTS (SELECT 1 FROM public.sales_invoices i WHERE i.tenant_id = b.tenant_id AND i.id = b.id)
                  AND NOT EXISTS (SELECT 1 FROM public.sales_credit_notes n WHERE n.tenant_id = b.tenant_id AND n.id = b.id)
                  AND NOT EXISTS (
                      SELECT 1 FROM public.device_bill_holds h
                      JOIN public.device_bill_hold_decisions d ON d.tenant_id = h.tenant_id AND d.hold_id = h.id
                      WHERE h.tenant_id = b.tenant_id AND h.device_bill_id = b.id AND d.decision = 'rejected'
                  )
                UNION ALL
                SELECT lower(e.payload::jsonb #>> '{data,shift_id}')
                FROM public.sync_held_entries e
                JOIN public.counter_shifts s ON s.tenant_id = e.tenant_id AND s.device_id = e.device_id
                WHERE s.id IN ({$marks})
                  AND e.kind IN ({$kinds})
                  AND lower(e.payload::jsonb #>> '{data,shift_id}') = s.id::text
                  AND NOT EXISTS (SELECT 1 FROM public.sync_held_decisions d WHERE d.tenant_id = e.tenant_id AND d.held_entry_id = e.id)
            ) w
            GROUP BY shift_id
            SQL, [...$shiftIds, ...$shiftIds]);

        $waiting = [];

        foreach ($rows as $row) {
            $waiting[(string) $row->shift_id] = (int) $row->waiting;
        }

        return $waiting;
    }

    /**
     * Settles $shift if it is a closed, unsettled device shift with nothing
     * waiting. Idempotent. A refusal from the posting (no open year on the
     * close day, say) leaves it unsettled, logged, for a later run.
     */
    public function settleIfReady(CounterShift $shift): ?DeviceShiftSettlement
    {
        if ($shift->source !== CounterShift::SOURCE_DEVICE || $shift->device_id === null) {
            return null;
        }

        try {
            return $this->db->connection()->transaction(function () use ($shift): ?DeviceShiftSettlement {
                $this->db->connection()->select('SELECT pg_catalog.pg_advisory_xact_lock(?, pg_catalog.hashtext(?))', [CounterShifts::LOCK_CLASS, $shift->counter_id]);
                $close = ShiftClose::query()->where('shift_id', $shift->id)->first();

                if ($close === null || DeviceShiftSettlement::query()->where('shift_id', $shift->id)->exists() || ($this->waiting([$shift->id])[$shift->id] ?? 0) > 0) {
                    return null;
                }

                /** @var ShiftCount $count */
                $count = ShiftCount::query()->findOrFail($close->count_id);
                /** @var Device $device */
                $device = Device::query()->findOrFail($shift->device_id);
                $totals = $this->figures->of($shift);
                $differs = $totals->expectedCashPaise() !== $count->expected_cash_paise
                    || $totals->expectedUpiPaise() !== $count->expected_upi_paise
                    || $totals->expectedCardPaise() !== $count->expected_card_paise;
                $voucher = ! $close->needs_approval && $count->difference_paise !== 0
                    ? $this->posting->postShiftDifference($shift, $count->difference_paise, $close->closed_on->toDateString(), $device)
                    : null;

                $settlement = (new DeviceShiftSettlement)->forceFill([
                    'shift_id' => $shift->id,
                    'count_id' => $count->id,
                    'server_expected_cash_paise' => $totals->expectedCashPaise(),
                    'server_expected_upi_paise' => $totals->expectedUpiPaise(),
                    'server_expected_card_paise' => $totals->expectedCardPaise(),
                    'expected_differs' => $differs,
                    'voucher_id' => $voucher?->id,
                    'settled_at' => CarbonImmutable::now(),
                ]);
                $settlement->save();

                $this->audit->record('shift.settled', $shift, null, [
                    'count_id' => $count->id,
                    'device_expected_cash_paise' => $count->expected_cash_paise,
                    'server_expected_cash_paise' => $totals->expectedCashPaise(),
                    'device_expected_upi_paise' => $count->expected_upi_paise,
                    'server_expected_upi_paise' => $totals->expectedUpiPaise(),
                    'device_expected_card_paise' => $count->expected_card_paise,
                    'server_expected_card_paise' => $totals->expectedCardPaise(),
                    'expected_differs' => $differs,
                    'difference_paise' => $count->difference_paise,
                    'needs_approval' => $close->needs_approval,
                    'voucher' => $voucher?->number,
                ], null, Actor::device($device->id));

                if ($close->needs_approval) {
                    $this->tellApprovers($shift, $close, $count);
                }

                return $settlement;
            });
        } catch (InvalidArgumentException $e) {
            // Nothing is logged but the shift and the kind of refusal.
            Log::warning('A device shift could not settle yet.', ['shift_id' => $shift->id, 'refusal' => $e::class]);

            return null;
        }
    }

    /**
     * Settles every closed device shift that is ready (of $deviceId only, if
     * given): after a push, after a bill is decided, and from
     * sync:post-waiting. Returns how many settled.
     */
    public function settleReady(?string $deviceId = null): int
    {
        $shifts = CounterShift::query()
            ->where('source', CounterShift::SOURCE_DEVICE)
            ->when($deviceId !== null, fn ($query) => $query->where('device_id', $deviceId))
            ->whereExists(fn ($query) => $query->selectRaw('1')->from('shift_closes')->whereColumn('shift_closes.shift_id', 'counter_shifts.id'))
            ->whereNotExists(fn ($query) => $query->selectRaw('1')->from('device_shift_settlements')->whereColumn('device_shift_settlements.shift_id', 'counter_shifts.id'))
            ->orderBy('opened_at')
            ->get();

        $settled = 0;

        foreach ($shifts as $shift) {
            try {
                $settled += $this->settleIfReady($shift) !== null ? 1 : 0;
            } catch (Throwable $e) {
                Log::error('A device shift failed to settle.', ['shift_id' => $shift->id, 'error' => $e::class]);
            }
        }

        return $settled;
    }

    private function tellApprovers(CounterShift $shift, ShiftClose $close, ShiftCount $count): void
    {
        /** @var Counter $counter */
        $counter = Counter::query()->findOrFail($shift->counter_id);
        /** @var Branch $branch */
        $branch = Branch::query()->findOrFail($shift->branch_id);

        $this->notices->toHoldersAt(Notices::SHIFT_AWAITS_APPROVAL, CounterShifts::APPROVE, $branch, [
            'counter_id' => $counter->id,
            'counter' => $counter->name,
            'branch_id' => $branch->id,
            'branch' => $branch->name,
            'closed_by' => (string) User::query()->whereKey($close->closed_by)->value('name'),
            'difference_paise' => $count->difference_paise,
        ]);
    }
}
