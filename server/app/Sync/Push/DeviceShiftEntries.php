<?php

declare(strict_types=1);

namespace App\Sync\Push;

use App\Accounting\PostingService;
use App\Audit\Actor;
use App\Audit\AuditLogger;
use App\Business\CompanyDirectors;
use App\Models\Account;
use App\Models\ClearedBill;
use App\Models\Company;
use App\Models\Counter;
use App\Models\CounterShift;
use App\Models\Device;
use App\Models\Membership;
use App\Models\ShiftCashMove;
use App\Models\ShiftCashMoveDecision;
use App\Models\ShiftCashMoveHold;
use App\Models\ShiftClose;
use App\Models\ShiftCount;
use App\Models\ShiftHandover;
use App\Models\SyncEntry;
use App\Models\SyncHeldEntry;
use App\Models\User;
use App\Models\Voucher;
use App\Models\VoucherFlag;
use App\Notices\Notices;
use App\Settings\Settings;
use App\Shifts\CounterShifts;
use App\Shifts\DeviceShiftSettling;
use App\Shifts\OwnerCash;
use App\Shifts\PettyExpenseAccounts;
use App\Shifts\ShiftCashReasons;
use App\Shifts\ShiftCountInput;
use App\Support\FieldErrors;
use App\Tax\TaxRates;
use Carbon\CarbonImmutable;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * Shifts from the counter app (ADR 0044 amendment, S7b-3a): a shift's
 * open, handovers, cash to and from the safe, cleared bills and its close,
 * each a pushed entry in format v1, stored as the device recorded them.
 *
 * Nothing the cashier did is refused: an entry is held (for an Admin to
 * reject) only when it can't be read, names a cashier or shift the server
 * doesn't know, or contradicts what the device sent before. A close is
 * always recorded; its difference posts once every bill and note of the
 * shift has posted or been decided (DeviceShiftSettling).
 *
 * Each runs in a savepoint under the counter's shift lock (7216), so a held
 * entry leaves nothing behind.
 */
final readonly class DeviceShiftEntries
{
    public const KINDS = [PushEntry::SHIFT_OPEN, PushEntry::SHIFT_HANDOVER, PushEntry::CASH_MOVE, PushEntry::BILL_CLEARED, PushEntry::SHIFT_CLOSE];

    /** The safe's moves and corrections: notes on the shift, never posted by themselves. */
    private const SAFE_REASONS = [ShiftCashReasons::SAFE_DROP, ShiftCashReasons::SAFE_CHANGE, ShiftCashReasons::CORRECTION];

    public function __construct(
        private DatabaseManager $db,
        private AuditLogger $audit,
        private Settings $settings,
        private DeviceShiftSettling $settling,
        private PostingService $posting,
        private PettyExpenseAccounts $expenseAccounts,
        private OwnerCash $ownerCash,
        private Notices $notices,
        private CompanyDirectors $directors,
    ) {}

    public function apply(Device $device, SyncEntry $entry, PushEntry $pushed): EntryOutcome
    {
        $counter = $device->counter;

        if ($counter === null) {
            return EntryOutcome::held(SyncHeldEntry::INVALID_ENTRY, (string) __('Only a counter’s device sends shifts.'));
        }

        if (($pushed->data['v'] ?? null) !== 1) {
            return EntryOutcome::held(SyncHeldEntry::INVALID_ENTRY, (string) __('A shift entry is in format version 1.'));
        }

        $counter->loadMissing('branch.company');

        try {
            $this->db->connection()->transaction(function () use ($device, $counter, $entry, $pushed): void {
                $this->db->connection()->select('SELECT pg_catalog.pg_advisory_xact_lock(?, pg_catalog.hashtext(?))', [CounterShifts::LOCK_CLASS, $counter->id]);
                $context = ['entry_id' => $entry->id, 'seq' => $entry->seq, 'device_time' => $pushed->deviceTime?->toIso8601String(), 'offline' => true];

                match ($pushed->kind) {
                    PushEntry::SHIFT_OPEN => $this->open($device, $counter, $pushed->data, $context),
                    PushEntry::SHIFT_HANDOVER => $this->handOver($device, $counter, $pushed->data, $context),
                    PushEntry::CASH_MOVE => $this->moveCash($device, $counter, $pushed->data, $context),
                    PushEntry::BILL_CLEARED => $this->clearBill($device, $counter, $pushed->data, $context),
                    PushEntry::SHIFT_CLOSE => $this->close($device, $counter, $pushed->data, $context),
                    default => throw new InvalidArgumentException((string) __('The server doesn’t know entries of kind “:kind” yet.', ['kind' => $pushed->kind])),
                };
            });
        } catch (InvalidArgumentException $e) {
            return EntryOutcome::held(SyncHeldEntry::INVALID_ENTRY, mb_substr($e->getMessage(), 0, 500));
        }

        return EntryOutcome::stored();
    }

    /**
     * @param  array<array-key, mixed>  $data
     * @param  array<string, mixed>  $context
     */
    private function open(Device $device, Counter $counter, array $data, array $context): void
    {
        $id = self::uuid($data, 'shift_id', __('A shift’s open needs the shift’s UUID.'));
        $openedBy = $this->cashier($data, 'cashier_membership_id');
        $openedAt = self::time($data, 'opened_at');
        $businessDate = self::date($data, 'business_date');
        $float = self::paise($data, 'float_paise', 0, __('A shift’s float is an amount in paise, 0 or more.'));

        if (CounterShift::query()->whereKey($id)->exists()) {
            throw new InvalidArgumentException((string) __('The server already has a shift with this UUID.'));
        }

        $open = $this->openShift($device, $counter);

        if ($open !== null) {
            throw new InvalidArgumentException((string) __('This device’s shift opened :opened is still open: its close hasn’t arrived.', ['opened' => $open->opened_at->toIso8601String()]));
        }

        $shift = (new CounterShift)->forceFill([
            'id' => $id,
            'company_id' => $counter->branch->company_id,
            'branch_id' => $counter->branch_id,
            'counter_id' => $counter->id,
            'business_date' => $businessDate,
            'opened_by' => $openedBy,
            'opened_at' => $openedAt,
            'received_at' => CarbonImmutable::now(),
            'float_paise' => $float,
            'source' => CounterShift::SOURCE_DEVICE,
            'device_id' => $device->id,
        ]);
        $shift->save();

        try {
            $this->db->connection()->statement('SET CONSTRAINTS public.counter_shifts_one_open IMMEDIATE');
            $this->db->connection()->statement('SET CONSTRAINTS public.counter_shifts_one_open DEFERRED');
        } catch (QueryException) {
            throw new InvalidArgumentException((string) __('Another shift is open on this device.'));
        }

        $this->audit->record('shift.opened', $shift, null, [
            'counter_id' => $counter->id,
            'counter' => $counter->name,
            'business_date' => $businessDate,
            'float_paise' => $float,
        ], $context, Actor::device($device->id));
    }

    /**
     * @param  array<array-key, mixed>  $data
     * @param  array<string, mixed>  $context
     */
    private function handOver(Device $device, Counter $counter, array $data, array $context): void
    {
        $shift = $this->shiftOf($device, $counter, $data);
        $from = $this->cashier($data, 'from_membership_id');
        $to = $this->cashier($data, 'to_membership_id');

        if ($from === $to) {
            throw new InvalidArgumentException((string) __('A handover is from one cashier to another.'));
        }

        $counted = self::optionalPaise($data, 'counted_cash_paise', 0);
        $expected = self::optionalPaise($data, 'expected_cash_paise', -CounterShifts::MAX_PAISE);

        if (($counted === null) !== ($expected === null)) {
            throw new InvalidArgumentException((string) __('A handover’s count comes with what was expected then.'));
        }

        (new ShiftHandover)->forceFill([
            'shift_id' => $shift->id,
            'from_user' => $from,
            'to_user' => $to,
            'handed_at' => self::time($data, 'handed_at'),
            'counted_cash_paise' => $counted,
            'expected_cash_paise' => $expected,
        ])->save();

        $this->audit->record('shift.handed_over', $shift, null, [
            'counter' => $counter->name,
            'from_user' => $from,
            'to_user' => $to,
            'counted_cash_paise' => $counted,
            'expected_cash_paise' => $expected,
        ], $context, Actor::device($device->id));
    }

    /**
     * A move of the drawer's cash. The safe's moves are notes on the shift.
     * A pay-out or pay-in (S7b-3b) posts as the device recorded it, by the
     * device, on the day it was recorded, flagged `without_right` when the
     * cashier lacked the right; a petty expense to an account the company
     * doesn't allow, or one that can't post, is stored and held for an
     * Admin. A correction undoes a move of the same shift: a posted one's
     * voucher is reversed; a held one is settled, and nothing posts.
     *
     * @param  array<array-key, mixed>  $data
     * @param  array<string, mixed>  $context
     */
    private function moveCash(Device $device, Counter $counter, array $data, array $context): void
    {
        $shift = $this->shiftOf($device, $counter, $data);
        $id = self::uuid($data, 'move_id', __('A cash move needs its UUID.'));
        $reason = $data['reason'] ?? null;
        $posted = is_string($reason) && array_key_exists($reason, ShiftCashReasons::POSTED);

        if (! is_string($reason) || (! $posted && ! in_array($reason, self::SAFE_REASONS, true))) {
            throw new InvalidArgumentException((string) __('A cash move is cash to or from the safe, a pay-out or pay-in, or a correction.'));
        }

        $amount = self::paise($data, 'amount_paise', 1, __('A cash move’s amount is in paise, 1 or more.'));
        $note = $data['note'] ?? null;

        if ($note !== null && (! is_string($note) || mb_strlen($note) > 200)) {
            throw new InvalidArgumentException((string) __('A cash move’s note is up to 200 characters.'));
        }

        if (ShiftCashMove::query()->whereKey($id)->exists()) {
            throw new InvalidArgumentException((string) __('The server already has a cash move with this UUID.'));
        }

        $createdBy = $this->cashier($data, 'membership_id');
        $movedAt = self::time($data, 'moved_at');

        if ($posted) {
            $this->payOut($device, $counter, $shift, $id, $reason, $amount, $note, $createdBy, $movedAt, $data, $context);

            return;
        }

        $correctsId = null;
        $reversal = null;
        $direction = ShiftCashReasons::CHOSEN[$reason] ?? null;

        if ($reason === ShiftCashReasons::CORRECTION) {
            $correctsId = self::uuid($data, 'corrects_id', __('A correction names the move it undoes.'));
            $corrected = ShiftCashMove::query()->whereKey($correctsId)->where('shift_id', $shift->id)->first();

            if ($corrected === null || $corrected->reason === ShiftCashReasons::CORRECTION
                || ShiftCashMove::query()->where('corrects_id', $correctsId)->exists()) {
                throw new InvalidArgumentException((string) __('A correction undoes a move of the same shift, once.'));
            }

            $direction = $corrected->direction === ShiftCashMove::OUT ? ShiftCashMove::IN : ShiftCashMove::OUT;
            $amount = $corrected->amount_paise;
            $reversal = $this->undoPosting($device, $counter, $corrected);
        }

        $move = (new ShiftCashMove)->forceFill([
            'id' => $id,
            'shift_id' => $shift->id,
            'direction' => $direction,
            'reason' => $reason,
            'amount_paise' => $amount,
            'note' => $note,
            'corrects_id' => $correctsId,
            'voucher_id' => $reversal?->id,
            'created_by' => $createdBy,
            'moved_at' => $movedAt,
        ]);
        $move->save();

        $this->audit->record('shift.cash_moved', $shift, null, [
            'counter' => $counter->name,
            'move_id' => $move->id,
            'reason' => $reason,
            'direction' => $direction,
            'amount_paise' => $amount,
            'corrects_id' => $correctsId,
            'voucher' => $reversal?->number,
        ], $context, Actor::device($device->id));
    }

    /**
     * A pay-out or pay-in the counter app recorded (S7b-3b): posted as
     * recorded, or stored and held. A petty expense names its account
     * (`account_id`); a company's owner's cash names its director
     * (`director_id`, S7b-3c), and posts to that director's loan account.
     *
     * @param  array<array-key, mixed>  $data
     * @param  array<string, mixed>  $context
     */
    private function payOut(Device $device, Counter $counter, CounterShift $shift, string $id, string $reason, int $amount, ?string $note, string $createdBy, CarbonImmutable $movedAt, array $data, array $context): void
    {
        $company = $counter->branch->company ?? throw new \LogicException('A branch belongs to a company.');
        [$direction, $right] = ShiftCashReasons::POSTED[$reason];
        $petty = $reason === ShiftCashReasons::PETTY_EXPENSE;
        $recordedAccountId = $petty ? self::uuid($data, 'account_id', __('A petty expense names its expense account by ID.')) : null;
        $account = $recordedAccountId === null ? null : Account::query()->where('company_id', $company->id)->find($recordedAccountId);
        $user = User::query()->findOrFail($createdBy);
        $withoutRight = ! Gate::forUser($user)->allows($right, $counter);
        $day = TaxRates::day($movedAt);
        // A company's owner's cash names its director (ADR 0044 D3): an ID, or held.
        $byDirectors = ! $petty && $this->ownerCash->byDirectors($company);
        $namedDirector = $byDirectors && isset($data['director_id']) && is_string($data['director_id']) && $data['director_id'] !== '' ? strtolower($data['director_id']) : null;
        $director = $this->directors->inUse($company, $namedDirector);
        // That director's cash: a loan taken or repaid in cash, and their account in debit, as on the move's day (its sections by that day).
        $flags = array_filter([VoucherFlag::WITHOUT_RIGHT => $withoutRight ? $amount : null], fn (?int $paise): bool => $paise !== null)
            + array_map(fn (array $check): int => $check['paise'], $this->ownerCash->checks($company, $reason, $amount, $day, $director));
        $held = null;
        $voucher = null;

        if ($petty && $account === null) {
            $held = [ShiftCashMoveHold::UNKNOWN_ACCOUNT, (string) __('The expense account it names isn’t in this company’s chart of accounts.')];
        } elseif ($petty && $account->archived_at !== null) {
            $held = [ShiftCashMoveHold::ACCOUNT_ARCHIVED, (string) __('The account “:name” is archived.', ['name' => $account->shownName()])];
        } elseif ($byDirectors && $namedDirector === null) {
            $held = [ShiftCashMoveHold::DIRECTOR_NOT_NAMED, (string) __('It doesn’t name the director whose loan it is.')];
        } elseif ($byDirectors && $director === null) {
            $held = [ShiftCashMoveHold::UNKNOWN_DIRECTOR, (string) __('The director it names isn’t one of this company’s directors in use.')];
        } elseif (! $petty && ! $byDirectors && $this->ownerAccountArchived($company, $reason)) {
            $held = [ShiftCashMoveHold::ACCOUNT_ARCHIVED, (string) __('The account it posts to is archived.')];
        } elseif ($petty && ! $this->expenseAccounts->chosen($company)->contains('id', $account->id)) {
            $held = [ShiftCashMoveHold::ACCOUNT_NOT_CHOSEN, (string) __('“:name” isn’t one of the company’s petty expense accounts.', ['name' => $account->shownName()])];
        } else {
            try {
                $voucher = $this->posting->postShiftCashMove($shift, $id, ShiftCashReasons::posted($reason), $amount, $petty ? $account->id : $director?->account_id, $this->narration($company, $counter, $reason, $note), $device, $day, $flags);
            } catch (FieldErrors $refused) {
                // The only refusal left: no financial year open to post it in.
                $held = [ShiftCashMoveHold::NO_OPEN_YEAR, mb_substr($refused->getMessage(), 0, 500)];
            }
        }

        $move = (new ShiftCashMove)->forceFill([
            'id' => $id,
            'shift_id' => $shift->id,
            'direction' => $direction,
            'reason' => $reason,
            'amount_paise' => $amount,
            'note' => $note,
            'corrects_id' => null,
            'account_id' => $account?->id,
            'director_id' => $director?->id,
            'voucher_id' => $voucher?->id,
            'created_by' => $createdBy,
            'moved_at' => $movedAt,
        ]);
        $move->save();

        if ($held !== null) {
            (new ShiftCashMoveHold)->forceFill([
                'move_id' => $move->id,
                'reason' => $held[0],
                'recorded_account_id' => $recordedAccountId,
                // Kept only when it is an ID; it may not be the company's.
                'recorded_director_id' => $namedDirector !== null && preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/', $namedDirector) === 1 ? $namedDirector : null,
                'detail' => $held[1],
            ])->save();

            $this->notices->toAdmins(Notices::SHIFT_PAY_HELD, [
                'counter' => $counter->name,
                'device' => $device->name,
                'reason' => $held[0],
                'what' => $reason,
                'by_directors' => $this->ownerCash->byDirectors($company),
                'amount_paise' => $amount,
            ]);
        }

        $this->audit->record('shift.cash_moved', $shift, null, [
            'counter' => $counter->name,
            'move_id' => $move->id,
            'reason' => $reason,
            'direction' => $direction,
            'amount_paise' => $amount,
            'note' => $note,
            'account_id' => $account?->id,
            'director_id' => $director?->id,
            'voucher' => $voucher?->number,
            'flags' => array_keys($flags),
            'held' => $held[0] ?? null,
        ], $context, Actor::device($device->id));
    }

    /**
     * What a correction undoes in the books: a posted move's voucher (its
     * own, or its decision's) is reversed by the device; a held move is
     * settled by the correction, and nothing posts.
     */
    private function undoPosting(Device $device, Counter $counter, ShiftCashMove $corrected): ?Voucher
    {
        $hold = ShiftCashMoveHold::query()->where('move_id', $corrected->id)->first();
        $decision = $hold === null ? null : ShiftCashMoveDecision::query()->where('hold_id', $hold->id)->first();
        $voucherId = $corrected->voucher_id ?? $decision?->voucher_id;

        if ($hold !== null && $decision === null) {
            (new ShiftCashMoveDecision)->forceFill([
                'hold_id' => $hold->id,
                'decision' => ShiftCashMoveDecision::CORRECTED,
                'decided_at' => CarbonImmutable::now(),
            ])->save();

            return null;
        }

        if ($voucherId === null) {
            return null;
        }

        /** @var Voucher $original */
        $original = Voucher::query()->findOrFail($voucherId);
        $company = $counter->branch->company ?? throw new \LogicException('A branch belongs to a company.');
        // Never refused: an undo that leaves a director's account in debit is flagged.
        $checks = $this->ownerCash->undoChecks($company, $original, PostingService::shiftUndoDay($original));

        return $this->posting->reverseShiftCashMove(
            $original,
            $this->ownerCash->undoReason($company, $counter->name, $corrected),
            $device,
            array_map(fn (array $check): int => $check['paise'], $checks),
        );
    }

    private function ownerAccountArchived(Company $company, string $reason): bool
    {
        $account = Account::query()->where('company_id', $company->id)->where('system_key', $this->ownerCash->accountKey($reason))->first();

        return $account === null || $account->archived_at !== null;
    }

    private function narration(Company $company, Counter $counter, string $reason, ?string $note): string
    {
        return (string) __(':what from the drawer at :counter: :note', [
            'what' => OwnerCash::label($reason, $this->ownerCash->byDirectors($company)),
            'counter' => $counter->name,
            'note' => $note ?? '',
        ]);
    }

    /**
     * @param  array<array-key, mixed>  $data
     * @param  array<string, mixed>  $context
     */
    private function clearBill(Device $device, Counter $counter, array $data, array $context): void
    {
        $shift = $this->shiftOf($device, $counter, $data, mayBeClosed: true);
        $id = self::uuid($data, 'clear_id', __('A cleared bill needs its UUID.'));
        $lines = $data['line_count'] ?? null;

        if (! is_int($lines) || $lines < 1 || $lines > 1000) {
            throw new InvalidArgumentException((string) __('A cleared bill has 1 to 1,000 lines.'));
        }

        $total = self::paise($data, 'total_paise', 0, __('A cleared bill’s total is in paise, 0 or more.'));

        if (ClearedBill::query()->whereKey($id)->exists()) {
            throw new InvalidArgumentException((string) __('The server already has a cleared bill with this UUID.'));
        }

        (new ClearedBill)->forceFill([
            'id' => $id,
            'counter_id' => $counter->id,
            'shift_id' => $shift->id,
            'cleared_by' => $this->cashier($data, 'membership_id'),
            'cleared_at' => self::time($data, 'cleared_at'),
            'line_count' => $lines,
            'total_paise' => $total,
        ])->save();

        $this->audit->record('bill.cleared', $shift, null, [
            'counter' => $counter->name,
            'line_count' => $lines,
            'total_paise' => $total,
        ], $context, Actor::device($device->id));
    }

    /**
     * The device's count and its own expected figures. The difference is the
     * device's (counted less its expected); the server compares its own
     * figures when the shift settles.
     *
     * @param  array<array-key, mixed>  $data
     * @param  array<string, mixed>  $context
     */
    private function close(Device $device, Counter $counter, array $data, array $context): void
    {
        $shift = $this->shiftOf($device, $counter, $data);
        $countId = self::uuid($data, 'count_id', __('A shift’s close needs its count’s UUID.'));
        $closedBy = $this->cashier($data, 'membership_id');
        $closedAt = self::time($data, 'closed_at');
        $closedOn = self::date($data, 'closed_on');
        $blind = $data['blind'] ?? null;

        if (! is_bool($blind)) {
            throw new InvalidArgumentException((string) __('A shift’s close says whether it was counted blind.'));
        }

        $cash = self::paise($data, 'cash_paise', 0, __('The cash counted is an amount in paise, 0 or more.'));
        $denominations = $data['denominations'] ?? null;

        if ($denominations !== null && ! self::validDenominations($denominations)) {
            throw new InvalidArgumentException((string) __('Notes are counted by denomination, with coins as one amount.'));
        }

        $expectedCash = self::paise($data, 'expected_cash_paise', -CounterShifts::MAX_PAISE, __('A shift’s close needs the cash, UPI and card the device expected.'));
        $expectedUpi = self::paise($data, 'expected_upi_paise', -CounterShifts::MAX_PAISE, __('A shift’s close needs the cash, UPI and card the device expected.'));
        $expectedCard = self::paise($data, 'expected_card_paise', -CounterShifts::MAX_PAISE, __('A shift’s close needs the cash, UPI and card the device expected.'));

        if (ShiftCount::query()->whereKey($countId)->exists()) {
            throw new InvalidArgumentException((string) __('The server already has a count with this UUID.'));
        }

        $count = (new ShiftCount)->forceFill([
            'id' => $countId,
            'shift_id' => $shift->id,
            'counted_by' => $closedBy,
            'counted_at' => $closedAt,
            'blind' => $blind,
            'cash_paise' => $cash,
            'denominations' => $denominations,
            'upi_paise' => self::optionalPaise($data, 'upi_paise', 0),
            'card_paise' => self::optionalPaise($data, 'card_paise', 0),
            'expected_cash_paise' => $expectedCash,
            'expected_upi_paise' => $expectedUpi,
            'expected_card_paise' => $expectedCard,
            'credit_paise' => self::optionalPaise($data, 'credit_paise', 0) ?? 0,
            'difference_paise' => $cash - $expectedCash,
        ]);
        $count->save();

        $tolerance = (int) $this->settings->get('shifts.close_tolerance_paise', $counter);
        $needsApproval = abs($count->difference_paise) > $tolerance;

        (new ShiftClose)->forceFill([
            'shift_id' => $shift->id,
            'count_id' => $count->id,
            'closed_by' => $closedBy,
            'closed_at' => $closedAt,
            'closed_on' => $closedOn,
            'tolerance_paise' => $tolerance,
            'needs_approval' => $needsApproval,
            'voucher_id' => null,
        ])->save();

        $this->audit->record('shift.closed', $shift, null, [
            'counter' => $counter->name,
            'count_id' => $count->id,
            'blind' => $blind,
            'cash_paise' => $cash,
            'expected_cash_paise' => $expectedCash,
            'difference_paise' => $count->difference_paise,
            'upi_paise' => $count->upi_paise,
            'expected_upi_paise' => $expectedUpi,
            'card_paise' => $count->card_paise,
            'expected_card_paise' => $expectedCard,
            'tolerance_paise' => $tolerance,
            'needs_approval' => $needsApproval,
        ], $context, Actor::device($device->id));

        // The close stands whatever settling says; a later run settles it.
        try {
            $this->settling->settleIfReady($shift);
        } catch (\Throwable $e) {
            Log::error('A device shift failed to settle at its close.', ['shift_id' => $shift->id, 'error' => $e::class]);
        }
    }

    /** The device's open shift at the counter, if any. */
    private function openShift(Device $device, Counter $counter): ?CounterShift
    {
        return CounterShift::query()
            ->where('counter_id', $counter->id)
            ->where('device_id', $device->id)
            ->whereNotExists(fn ($query) => $query->selectRaw('1')->from('shift_closes')->whereColumn('shift_closes.shift_id', 'counter_shifts.id'))
            ->first();
    }

    /**
     * The device's shift that $data names, open unless $mayBeClosed.
     *
     * @param  array<array-key, mixed>  $data
     */
    private function shiftOf(Device $device, Counter $counter, array $data, bool $mayBeClosed = false): CounterShift
    {
        $id = self::uuid($data, 'shift_id', __('A shift entry names its shift by UUID.'));
        $shift = CounterShift::query()->whereKey($id)->where('counter_id', $counter->id)->where('device_id', $device->id)->first();

        if ($shift === null) {
            throw new InvalidArgumentException((string) __('The server has no shift :id from this device: its open was held or hasn’t arrived.', ['id' => $id]));
        }

        if (! $mayBeClosed && ShiftClose::query()->where('shift_id', $shift->id)->exists()) {
            throw new InvalidArgumentException((string) __('This shift is closed already.'));
        }

        return $shift;
    }

    /**
     * The user behind a cashier's membership of this business (row-level
     * security keeps it to the business).
     *
     * @param  array<array-key, mixed>  $data
     */
    private function cashier(array $data, string $key): string
    {
        $id = self::uuid($data, $key, __('A shift entry names the cashier by membership.'));
        $user = Membership::query()->whereKey($id)->value('user_id');

        return is_string($user) ? $user : throw new InvalidArgumentException((string) __('The server doesn’t know the cashier :id.', ['id' => $id]));
    }

    /**
     * @param  array<array-key, mixed>  $data
     */
    private static function uuid(array $data, string $key, string $refusal): string
    {
        $value = $data[$key] ?? null;

        return is_string($value) && Str::isUuid($value) ? strtolower($value) : throw new InvalidArgumentException($refusal);
    }

    /**
     * @param  array<array-key, mixed>  $data
     */
    private static function paise(array $data, string $key, int $min, string $refusal): int
    {
        $value = $data[$key] ?? null;

        return is_int($value) && $value >= $min && $value <= CounterShifts::MAX_PAISE ? $value : throw new InvalidArgumentException($refusal);
    }

    /**
     * @param  array<array-key, mixed>  $data
     */
    private static function optionalPaise(array $data, string $key, int $min): ?int
    {
        return ($data[$key] ?? null) === null ? null : self::paise($data, $key, $min, (string) __(':field is an amount in paise.', ['field' => $key]));
    }

    /**
     * @param  array<array-key, mixed>  $data
     */
    private static function time(array $data, string $key): CarbonImmutable
    {
        $value = $data[$key] ?? null;

        try {
            // In UTC, as a bill's time is read (DeviceBillData::time): Eloquent
            // writes a time without its offset, so "+05:30" would be stored
            // 5½ hours late.
            return is_string($value) && $value !== '' ? CarbonImmutable::parse($value)->utc() : throw new InvalidArgumentException('');
        } catch (\Throwable) {
            throw new InvalidArgumentException((string) __(':field needs the counter’s time, in ISO 8601.', ['field' => $key]));
        }
    }

    /**
     * @param  array<array-key, mixed>  $data
     */
    private static function date(array $data, string $key): string
    {
        $value = $data[$key] ?? null;
        $parsed = is_string($value) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) === 1 ? CarbonImmutable::createFromFormat('!Y-m-d', $value) : null;

        return $parsed instanceof CarbonImmutable && $parsed->toDateString() === $value
            ? $value
            : throw new InvalidArgumentException((string) __(':field needs a date, as YYYY-MM-DD.', ['field' => $key]));
    }

    private static function validDenominations(mixed $denominations): bool
    {
        if (! is_array($denominations) || $denominations === []) {
            return false;
        }

        $allowed = [...array_map('strval', ShiftCountInput::NOTES), 'coins'];

        foreach ($denominations as $key => $value) {
            if (! in_array((string) $key, $allowed, true) || ! is_int($value) || $value < 0 || $value > CounterShifts::MAX_PAISE) {
                return false;
            }
        }

        return true;
    }
}
