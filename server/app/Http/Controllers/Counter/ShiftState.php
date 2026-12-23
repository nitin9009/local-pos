<?php

declare(strict_types=1);

namespace App\Http\Controllers\Counter;

use App\Models\Counter;
use App\Models\CounterShift;
use App\Models\ShiftCashMove;
use App\Models\ShiftClose;
use App\Models\ShiftCount;
use App\Models\User;
use App\Models\Voucher;
use App\Shifts\CounterShifts;
use App\Shifts\ShiftTotals;

/**
 * What the web counter shows of a counter's shift (ADR 0042, S5-1): only
 * what the user may see. With blind counting on, nobody at the counter
 * sees what is expected until their count is saved.
 */
final readonly class ShiftState
{
    /** Closes waiting for approval shown at a counter. */
    public const AWAITING = 20;

    public function __construct(private CounterShifts $shifts) {}

    /** @return array<string, mixed> */
    public function of(User $user, Counter $counter): array
    {
        $open = $this->shifts->current($counter);
        $mayApprove = $this->shifts->mayApprove($user, $counter);
        $blind = $this->shifts->blind($counter);

        return [
            'required' => $this->shifts->required($counter),
            'blind_count' => $blind,
            'may_own' => $this->shifts->mayOwn($user, $counter),
            'may_approve' => $mayApprove,
            'open' => $open === null ? null : $this->open($user, $open, $blind),
            'awaiting' => $mayApprove ? $this->awaiting($user, $counter) : [],
        ];
    }

    /**
     * A close as the screen shows it once saved: what was counted, what
     * was expected and the difference, and what happens next.
     *
     * @return array<string, mixed>
     */
    public function closed(User $user, Counter $counter, ShiftClose $close): array
    {
        /** @var ShiftCount $count */
        $count = ShiftCount::query()->findOrFail($close->count_id);
        $number = $close->voucher_id === null ? null : Voucher::query()->whereKey($close->voucher_id)->value('number');

        return [
            'shift_id' => $close->shift_id,
            'needs_approval' => $close->needs_approval,
            'voucher_number' => is_string($number) ? $number : null,
            'may_approve_self' => $close->needs_approval && $this->shifts->mayApprove($user, $counter) && $this->shifts->onlyApprover($user, $counter),
            ...self::count($count),
        ];
    }

    /** @return array<string, mixed> */
    public static function count(ShiftCount $count): array
    {
        return [
            'cash_paise' => $count->cash_paise,
            'upi_paise' => $count->upi_paise,
            'card_paise' => $count->card_paise,
            'expected' => [
                'cash_paise' => $count->expected_cash_paise,
                'upi_paise' => $count->expected_upi_paise,
                'card_paise' => $count->expected_card_paise,
                'credit_paise' => $count->credit_paise,
            ],
            'difference_paise' => $count->difference_paise,
        ];
    }

    /** @return array<string, mixed> */
    private function open(User $user, CounterShift $shift, bool $blind): array
    {
        $holder = $this->shifts->holderOf($shift);
        $names = User::query()->whereIn('id', array_values(array_unique([$shift->opened_by, $holder])))->pluck('name', 'id');
        $mine = $holder === $user->id;
        $moves = $mine ? ShiftCashMove::query()->where('shift_id', $shift->id)->orderBy('moved_at')->orderBy('id')->get() : collect();
        $corrected = $moves->pluck('corrects_id')->filter()->all();

        return [
            'id' => $shift->id,
            'business_date' => $shift->business_date->toDateString(),
            'opened_at' => $shift->opened_at->toIso8601String(),
            'opened_by' => (string) ($names[$shift->opened_by] ?? ''),
            'holder' => (string) ($names[$holder] ?? ''),
            'held_by_me' => $mine,
            'float_paise' => $shift->float_paise,
            'moves' => $moves->map(fn (ShiftCashMove $move): array => [
                'id' => $move->id,
                'direction' => $move->direction,
                'reason' => $move->reason,
                'amount_paise' => $move->amount_paise,
                'note' => $move->note,
                'moved_at' => $move->moved_at->toIso8601String(),
                'correctable' => $move->corrects_id === null && ! in_array($move->id, $corrected, true),
            ])->values()->all(),
            // Only with blind counting off, and only to the holder.
            'expected' => ! $blind && $mine ? self::expected($this->shifts->totals($shift)) : null,
        ];
    }

    /** @return array<string, int> */
    private static function expected(ShiftTotals $totals): array
    {
        return [
            'cash_paise' => $totals->expectedCashPaise(),
            'upi_paise' => $totals->expectedUpiPaise(),
            'card_paise' => $totals->expectedCardPaise(),
            'credit_paise' => $totals->creditPaise(),
        ];
    }

    /**
     * The counter's closes waiting for approval, newest first.
     *
     * @return list<array<string, mixed>>
     */
    private function awaiting(User $user, Counter $counter): array
    {
        $closes = ShiftClose::query()
            ->where('needs_approval', true)
            ->whereIn('shift_id', CounterShift::query()->where('counter_id', $counter->id)->select('id'))
            ->whereNotExists(fn ($query) => $query->selectRaw('1')->from('shift_approvals')
                ->whereColumn('shift_approvals.tenant_id', 'shift_closes.tenant_id')
                ->whereColumn('shift_approvals.shift_id', 'shift_closes.shift_id'))
            ->orderByDesc('closed_at')
            ->limit(self::AWAITING)
            ->get();

        if ($closes->isEmpty()) {
            return [];
        }

        $counts = ShiftCount::query()->whereIn('id', $closes->pluck('count_id')->all())->get()->keyBy('id');
        $shifts = CounterShift::query()->whereIn('id', $closes->pluck('shift_id')->all())->get()->keyBy('id');
        $names = User::query()->whereIn('id', $closes->pluck('closed_by')->unique()->values()->all())->pluck('name', 'id');
        $only = $closes->contains('closed_by', $user->id) && $this->shifts->onlyApprover($user, $counter);

        return array_values($closes->map(function (ShiftClose $close) use ($counts, $shifts, $names, $user, $only): array {
            /** @var ShiftCount $count */
            $count = $counts->get($close->count_id);
            /** @var CounterShift $shift */
            $shift = $shifts->get($close->shift_id);
            $self = $close->closed_by === $user->id;

            return [
                'shift_id' => $close->shift_id,
                'business_date' => $shift->business_date->toDateString(),
                'opened_at' => $shift->opened_at->toIso8601String(),
                'closed_at' => $close->closed_at->toIso8601String(),
                'closed_by' => (string) ($names[$close->closed_by] ?? ''),
                'closed_by_me' => $self,
                // Your own close: only when nobody else may approve here.
                'may_approve' => ! $self || $only,
                ...self::count($count),
            ];
        })->all());
    }
}
