<?php

declare(strict_types=1);

namespace App\Http\Controllers\Counter;

use App\Counter\WebCounters;
use App\Http\Controllers\Controller;
use App\Models\Counter;
use App\Models\CounterShift;
use App\Models\User;
use App\Shifts\CounterShifts;
use App\Shifts\ShiftCashReasons;
use App\Shifts\ShiftCountInput;
use App\Support\FieldErrors;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Shifts at the web counter (ADR 0042, S5-1). Each answer carries the
 * counter's shift as the screen shows it (ShiftState); a refusal comes
 * back by field, 422. Behind `can:shifts.own` (open, take over, cash
 * moves, close) or `can:shifts.approve` (approve), held somewhere; the
 * service checks each at the counter. Clearing a bill needs only
 * sales.bill there.
 */
final class ShiftsController extends Controller
{
    public function __construct(
        private readonly CounterShifts $shifts,
        private readonly WebCounters $webCounters,
        private readonly ShiftState $state,
    ) {}

    public function open(Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $input = $request->validate([
            'counter_id' => ['required', 'uuid'],
            'id' => ['required', 'uuid'],
            'float_paise' => ['required', 'integer', 'min:0', 'max:'.CounterShifts::MAX_PAISE],
        ]);
        $counter = $this->counterFor($user, (string) $input['counter_id']);

        return $this->answer($user, $counter, fn () => $this->shifts->open($user, $counter, strtolower((string) $input['id']), (int) $input['float_paise']));
    }

    public function takeOver(Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $input = $request->validate([
            'counter_id' => ['required', 'uuid'],
            'counted_paise' => ['nullable', 'integer', 'min:0', 'max:'.CounterShifts::MAX_PAISE],
        ]);
        $counter = $this->counterFor($user, (string) $input['counter_id']);

        return $this->answer($user, $counter, fn () => $this->shifts->takeOver($user, $counter, isset($input['counted_paise']) ? (int) $input['counted_paise'] : null));
    }

    public function moveCash(Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $input = $request->validate([
            'counter_id' => ['required', 'uuid'],
            'id' => ['required', 'uuid'],
            'reason' => ['nullable', 'string', 'in:'.implode(',', array_keys(ShiftCashReasons::CHOSEN))],
            'amount_paise' => ['nullable', 'integer', 'min:1', 'max:'.CounterShifts::MAX_PAISE],
            'note' => ['nullable', 'string', 'max:200'],
            'corrects_id' => ['nullable', 'uuid'],
        ]);
        $counter = $this->counterFor($user, (string) $input['counter_id']);
        $corrects = isset($input['corrects_id']) ? strtolower((string) $input['corrects_id']) : null;

        return $this->answer($user, $counter, fn () => $this->shifts->moveCash(
            $user,
            $counter,
            strtolower((string) $input['id']),
            (string) ($input['reason'] ?? ''),
            (int) ($input['amount_paise'] ?? 0),
            isset($input['note']) ? (string) $input['note'] : null,
            $corrects,
        ));
    }

    public function close(Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $input = $request->validate([
            'counter_id' => ['required', 'uuid'],
            'id' => ['required', 'uuid'],
            ...self::countRules(''),
        ]);
        $counter = $this->counterFor($user, (string) $input['counter_id']);

        try {
            $close = $this->shifts->close($user, $counter, strtolower((string) $input['id']), self::countOf($input));
        } catch (FieldErrors $refused) {
            return response()->json(['errors' => $refused->errors], 422);
        }

        return response()->json([
            'closed' => $this->state->closed($user, $counter, $close),
            'shift' => $this->state->of($user, $counter),
        ]);
    }

    public function approve(Request $request, #[CurrentUser] User $user, string $shift): JsonResponse
    {
        $input = $request->validate([
            'recount' => ['nullable', 'array'],
            'recount.id' => ['nullable', 'uuid'],
            ...self::countRules('recount.'),
        ]);
        $found = CounterShift::query()->find($shift);
        $counter = $found === null ? null : Counter::query()->with('branch.company')->find($found->counter_id);

        abort_if($found === null || $counter === null || ! $this->shifts->mayApprove($user, $counter), 403);
        // The browser makes a recount's UUID: without one, the request is wrong.
        abort_if(isset($input['recount']) && ! isset($input['recount']['id']), 422);

        try {
            $recount = isset($input['recount']) && is_array($input['recount']) ? $input['recount'] : null;
            $this->shifts->approve($user, $found, $recount === null ? null : strtolower((string) $recount['id']), $recount === null ? null : self::countOf($recount));
        } catch (FieldErrors $refused) {
            return response()->json(['errors' => $refused->errors], 422);
        }

        return response()->json(['shift' => $this->state->of($user, $counter)]);
    }

    /**
     * The counter's shift as the screen shows it (S5-2): asked for again
     * now and then, so a move recorded on the Shifts page shows here.
     */
    public function state(Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $input = $request->validate(['counter_id' => ['required', 'uuid']]);
        $counter = Counter::query()->with('branch.company')->find((string) $input['counter_id']);

        abort_if($counter === null || ! $this->webCounters->mayBill($user, $counter), 403);

        return response()->json(['shift' => $this->state->of($user, $counter)]);
    }

    /**
     * A bill with lines cleared unsaved (ADR 0042): its UUID, line count and
     * total only.
     */
    public function clearedBill(Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $input = $request->validate([
            'counter_id' => ['required', 'uuid'],
            'id' => ['required', 'uuid'],
            'line_count' => ['required', 'integer', 'min:1', 'max:1000'],
            'total_paise' => ['required', 'integer', 'min:0', 'max:'.CounterShifts::MAX_PAISE],
        ]);
        $counter = Counter::query()->with('branch.company')->find((string) $input['counter_id']);

        abort_if($counter === null || ! $this->webCounters->mayBill($user, $counter), 403);

        $this->shifts->clearBill($user, $counter, strtolower((string) $input['id']), (int) $input['line_count'], (int) $input['total_paise']);

        return response()->json(['recorded' => true]);
    }

    /**
     * A count: the cash as one total, or notes by count and coins, and
     * the machines' totals if typed.
     *
     * @return array<string, list<string>>
     */
    public static function countRules(string $prefix): array
    {
        return [
            // The cash or the notes: countOf() asks for one.
            $prefix.'cash_paise' => ['nullable', 'integer', 'min:0', 'max:'.CounterShifts::MAX_PAISE],
            $prefix.'notes' => ['nullable', 'array'],
            ...array_combine(
                array_map(fn (int $note): string => $prefix.'notes.'.$note, ShiftCountInput::NOTES),
                array_map(fn (): array => ['nullable', 'integer', 'min:0', 'max:100000'], ShiftCountInput::NOTES),
            ),
            $prefix.'coins_paise' => ['nullable', 'integer', 'min:0', 'max:'.CounterShifts::MAX_PAISE],
            $prefix.'upi_paise' => ['nullable', 'integer', 'min:0', 'max:'.CounterShifts::MAX_PAISE],
            $prefix.'card_paise' => ['nullable', 'integer', 'min:0', 'max:'.CounterShifts::MAX_PAISE],
        ];
    }

    /**
     * @param  array<string, mixed>  $input
     *
     * @throws FieldErrors
     */
    public static function countOf(array $input): ShiftCountInput
    {
        $upi = isset($input['upi_paise']) ? (int) $input['upi_paise'] : null;
        $card = isset($input['card_paise']) ? (int) $input['card_paise'] : null;

        if (! isset($input['cash_paise']) && ! isset($input['notes'])) {
            throw FieldErrors::of('cash_paise', (string) __('Type the cash counted, as one amount or by notes and coins.'));
        }

        if (isset($input['notes']) && is_array($input['notes'])) {
            $notes = array_map(fn ($count): int => (int) $count, array_filter($input['notes'], fn ($count): bool => $count !== null));

            return ShiftCountInput::byDenomination($notes, (int) ($input['coins_paise'] ?? 0), $upi, $card);
        }

        return new ShiftCountInput((int) ($input['cash_paise'] ?? 0), null, $upi, $card);
    }

    /** @param \Closure(): mixed $change */
    private function answer(User $user, Counter $counter, \Closure $change): JsonResponse
    {
        try {
            $change();
        } catch (FieldErrors $refused) {
            return response()->json(['errors' => $refused->errors], 422);
        }

        return response()->json(['shift' => $this->state->of($user, $counter)]);
    }

    private function counterFor(User $user, string $id): Counter
    {
        $counter = Counter::query()->with('branch.company')->find($id);

        abort_if($counter === null || ! $this->shifts->mayOwn($user, $counter), 403);

        return $counter;
    }
}
