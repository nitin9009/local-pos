<?php

declare(strict_types=1);

namespace App\Shifts;

use App\Accounting\PostingService;
use App\Audit\AuditLogger;
use App\Audit\RequestContext;
use App\Authorization\PermissionHolders;
use App\Business\CompanyDirectors;
use App\Counter\WebCounters;
use App\Models\Branch;
use App\Models\ClearedBill;
use App\Models\Counter;
use App\Models\CounterShift;
use App\Models\DeviceShiftSettlement;
use App\Models\ShiftApproval;
use App\Models\ShiftCashMove;
use App\Models\ShiftClose;
use App\Models\ShiftCount;
use App\Models\ShiftHandover;
use App\Models\User;
use App\Models\Voucher;
use App\Notices\Notices;
use App\Settings\Settings;
use App\Support\FieldErrors;
use App\Support\Refusals;
use App\Tax\IncomeTaxSections;
use App\Tax\TaxRates;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\DatabaseManager;
use Illuminate\Support\Facades\Gate;
use LogicException;

/**
 * Shifts at a web counter (ADR 0042, S5-1): the only way they change.
 *
 *  - open(): a user whose shifts.own covers the counter, and who may bill
 *    there, opens one with a float. One open at a counter at a time.
 *  - takeOver(): the next user signing in at a counter with a shift open
 *    takes it over, with an optional count; signing out never closes one.
 *  - moveCash(): cash to or from the safe, by the shift's holder; a note
 *    on the shift, never posted (one Cash account, option A).
 *  - close(): by the holder, with a count. Blind by default: the expected
 *    figures are shown only once the count is saved. Within the tolerance
 *    the close is final and the difference posted; beyond it, it waits for
 *    approve().
 *  - approve(): a holder of shifts.approve at the counter. The person who
 *    closed it approves only when no other active member may at the
 *    branch, and it is recorded as self-approved.
 *  - shiftFor(): the shift a bill, return or exchange saved now belongs
 *    to, or a refusal when shifts.required is on and the user doesn't hold
 *    an open one.
 *  - clearBill(): a bill with lines cleared unsaved, counted on the shift.
 *
 * Everything is insert-only and audited in the same transaction. Changes
 * to a counter's shift hold an advisory lock on the counter; a document's
 * save holds it shared, so a close never misses a bill being saved. Rows
 * are never locked: the tables are insert-only (no UPDATE right).
 */
final readonly class CounterShifts
{
    /** Advisory locks on a counter's shift. */
    public const LOCK_CLASS = 7216;

    public const OWN = 'shifts.own';

    public const APPROVE = 'shifts.approve';

    /** The most a float, count or move may be: ₹10,00,00,000. */
    public const MAX_PAISE = 100_000_000_000;

    /**
     * A business expense paid in cash above ₹10,000 to one person in a day
     * isn't allowed for income tax (IncomeTaxSections::CASH_EXPENSE). A petty
     * expense above it is warned about and needs a tick; never refused.
     */
    public const CASH_EXPENSE_WARNING_PAISE = 1_000_000;

    public function __construct(
        private WebCounters $webCounters,
        private ShiftFigures $figures,
        private PostingService $posting,
        private Settings $settings,
        private Notices $notices,
        private AuditLogger $audit,
        private DatabaseManager $db,
        private PettyExpenseAccounts $expenseAccounts,
        private DeviceShiftSettling $settling,
        private OwnerCash $ownerCash,
        private CompanyDirectors $directors,
    ) {}

    /** Whether $user may open, take over, move cash in and close shifts at $counter. */
    public function mayOwn(User $user, Counter $counter): bool
    {
        return $this->webCounters->mayBill($user, $counter) && Gate::forUser($user)->allows(self::OWN, $counter);
    }

    /**
     * Whether $user may approve closes at $counter: a web counter, or a
     * device counter whose closes come from the counter app (S7b-3a).
     */
    public function mayApprove(User $user, Counter $counter): bool
    {
        return Gate::forUser($user)->allows(self::APPROVE, $counter);
    }

    /** Whether shifts.required is on at the counter. */
    public function required(Counter $counter): bool
    {
        return (bool) $this->settings->get('shifts.required', $counter);
    }

    /** Whether shifts.blind_count is on at the counter. */
    public function blind(Counter $counter): bool
    {
        return (bool) $this->settings->get('shifts.blind_count', $counter);
    }

    /** The open shift at $counter, if any. One query. */
    public function current(Counter $counter): ?CounterShift
    {
        return CounterShift::query()
            ->where('counter_id', $counter->id)
            ->whereNotExists(fn ($query) => $query->selectRaw('1')->from('shift_closes')
                ->whereColumn('shift_closes.tenant_id', 'counter_shifts.tenant_id')
                ->whereColumn('shift_closes.shift_id', 'counter_shifts.id'))
            ->orderByDesc('opened_at')
            ->first();
    }

    /** Who holds $shift now: the last to take it over, else who opened it. */
    public function holderOf(CounterShift $shift): string
    {
        $last = ShiftHandover::query()->where('shift_id', $shift->id)->orderByDesc('handed_at')->orderByDesc('id')->value('to_user');

        return is_string($last) ? $last : $shift->opened_by;
    }

    /**
     * What the shift's posted documents and moves add up to.
     */
    public function totals(CounterShift $shift): ShiftTotals
    {
        return $this->figures->of($shift);
    }

    /**
     * Opens a shift at $counter with a float. $id is the UUID the browser
     * made: sent again, the same shift comes back.
     *
     * @throws AuthorizationException|FieldErrors with translated reasons
     */
    public function open(User $user, Counter $counter, string $id, int $floatPaise): CounterShift
    {
        $this->authoriseOwn($user, $counter);

        if ($floatPaise < 0 || $floatPaise > self::MAX_PAISE) {
            throw FieldErrors::of('float_paise', (string) __('Type the float as an amount, 0 or more.'));
        }

        return $this->db->connection()->transaction(function () use ($user, $counter, $id, $floatPaise): CounterShift {
            $this->lock($counter);
            $same = CounterShift::query()->find($id);

            if ($same !== null) {
                return $same->counter_id === $counter->id && $same->opened_by === $user->id
                    ? $same
                    : throw FieldErrors::of('id', (string) __('This shift was opened by someone else or at another counter. Reload the page.'));
            }

            $open = $this->current($counter);

            if ($open !== null) {
                throw FieldErrors::of('counter_id', (string) __('A shift is open here already, held by :name.', ['name' => $this->nameOf($this->holderOf($open))]));
            }

            $counter->loadMissing('branch');
            $now = CarbonImmutable::now();
            $shift = (new CounterShift)->forceFill([
                'id' => $id,
                'company_id' => $counter->branch->company_id,
                'branch_id' => $counter->branch_id,
                'counter_id' => $counter->id,
                'business_date' => TaxRates::today()->toDateString(),
                'opened_by' => $user->id,
                'opened_at' => $now,
                'received_at' => $now,
                'float_paise' => $floatPaise,
                'source' => CounterShift::SOURCE_WEB,
                'device_id' => null,
            ]);
            $shift->save();
            $this->checkOneOpen();

            $this->audit->record('shift.opened', $shift, null, [
                'counter_id' => $counter->id,
                'counter' => $counter->name,
                'business_date' => $shift->business_date->toDateString(),
                'float_paise' => $floatPaise,
            ], RequestContext::fromRequest(request()));

            return $shift;
        });
    }

    /**
     * $user takes over the shift open at $counter, with an optional count
     * of the cash, recorded with what was expected and never posted. The
     * holder taking it again changes nothing.
     *
     * @throws AuthorizationException|FieldErrors with translated reasons
     */
    public function takeOver(User $user, Counter $counter, ?int $countedPaise): CounterShift
    {
        $this->authoriseOwn($user, $counter);

        if ($countedPaise !== null && ($countedPaise < 0 || $countedPaise > self::MAX_PAISE)) {
            throw FieldErrors::of('counted_paise', (string) __('Type the cash counted as an amount, 0 or more.'));
        }

        return $this->db->connection()->transaction(function () use ($user, $counter, $countedPaise): CounterShift {
            $this->lock($counter);
            $shift = $this->current($counter) ?? throw FieldErrors::of('counter_id', (string) __('No shift is open here. Open one first.'));
            $from = $this->holderOf($shift);

            if ($from === $user->id) {
                return $shift;
            }

            $expected = $countedPaise === null ? null : $this->totals($shift)->expectedCashPaise();
            $handover = (new ShiftHandover)->forceFill([
                'shift_id' => $shift->id,
                'from_user' => $from,
                'to_user' => $user->id,
                'handed_at' => CarbonImmutable::now(),
                'counted_cash_paise' => $countedPaise,
                'expected_cash_paise' => $expected,
            ]);
            $handover->save();

            $this->audit->record('shift.handed_over', $shift, ['holder' => $from], [
                'holder' => $user->id,
                'counter' => $counter->name,
                'counted_cash_paise' => $countedPaise,
                'expected_cash_paise' => $expected,
            ], RequestContext::fromRequest(request()));

            return $shift;
        });
    }

    /**
     * Cash to or from the safe in the holder's shift, or the opposite of a
     * mistaken move ($corrects). $id is the UUID the browser made.
     *
     * @throws AuthorizationException|FieldErrors with translated reasons
     */
    public function moveCash(User $user, Counter $counter, string $id, string $reason, int $amountPaise, ?string $note, ?string $corrects = null): ShiftCashMove
    {
        $this->authoriseOwn($user, $counter);
        $note = $note === null || trim($note) === '' ? null : mb_substr(trim($note), 0, 200);

        if ($corrects === null && ! array_key_exists($reason, ShiftCashReasons::CHOSEN)) {
            throw FieldErrors::of('reason', (string) __('Choose why the cash moves.'));
        }

        if ($corrects === null && ($amountPaise < 1 || $amountPaise > self::MAX_PAISE)) {
            throw FieldErrors::of('amount_paise', (string) __('Type an amount above nil.'));
        }

        return $this->db->connection()->transaction(function () use ($user, $counter, $id, $reason, $amountPaise, $note, $corrects): ShiftCashMove {
            $this->lock($counter);
            $same = ShiftCashMove::query()->find($id);

            if ($same !== null) {
                return $same->created_by === $user->id ? $same : throw FieldErrors::of('id', (string) __('This was recorded by someone else. Reload the page.'));
            }

            $shift = $this->heldBy($user, $counter);
            $direction = ShiftCashReasons::CHOSEN[$reason] ?? null;

            if ($corrects !== null) {
                $wrong = ShiftCashMove::query()->where('shift_id', $shift->id)->find($corrects)
                    ?? throw FieldErrors::of('corrects_id', (string) __('Choose a move of this shift to correct.'));

                if ($wrong->reason === ShiftCashReasons::CORRECTION || ShiftCashMove::query()->where('corrects_id', $wrong->id)->exists()) {
                    throw FieldErrors::of('corrects_id', (string) __('That move is a correction or was corrected already.'));
                }

                // A move that posted is undone with its own right (undo()).
                if ($wrong->voucher_id !== null) {
                    throw FieldErrors::of('corrects_id', (string) __('Undo a pay-out or pay-in with Undo beside it.'));
                }

                $reason = ShiftCashReasons::CORRECTION;
                $amountPaise = $wrong->amount_paise;
                $direction = $wrong->direction === ShiftCashMove::IN ? ShiftCashMove::OUT : ShiftCashMove::IN;
            }

            $move = (new ShiftCashMove)->forceFill([
                'id' => $id,
                'shift_id' => $shift->id,
                'direction' => $direction,
                'reason' => $reason,
                'amount_paise' => $amountPaise,
                'note' => $note,
                'corrects_id' => $corrects,
                'created_by' => $user->id,
                'moved_at' => CarbonImmutable::now(),
            ]);
            $move->save();

            $this->audit->record('shift.cash_moved', $shift, null, [
                'move_id' => $move->id,
                'counter' => $counter->name,
                'direction' => $move->direction,
                'reason' => $reason,
                'amount_paise' => $amountPaise,
                'note' => $note,
                'corrects_id' => $corrects,
            ], RequestContext::fromRequest(request()));

            return $move;
        });
    }

    /**
     * Closes the holder's shift with a count ($countId: the UUID the
     * browser made; sent again, the same close comes back). The expected
     * figures are stored with the count. Within the tolerance the close is
     * final and any difference posted; beyond it, those who approve shift
     * closes at the branch are told.
     *
     * @throws AuthorizationException|FieldErrors with translated reasons
     */
    public function close(User $user, Counter $counter, string $countId, ShiftCountInput $input): ShiftClose
    {
        $this->authoriseOwn($user, $counter);
        self::checkCount($input);

        return $this->db->connection()->transaction(function () use ($user, $counter, $countId, $input): ShiftClose {
            $this->lock($counter);
            $same = ShiftCount::query()->find($countId);

            if ($same !== null) {
                $closed = ShiftClose::query()->where('count_id', $same->id)->first();

                return $closed !== null && $closed->closed_by === $user->id
                    ? $closed
                    : throw FieldErrors::of('id', (string) __('This count was saved already. Reload the page.'));
            }

            $shift = $this->heldBy($user, $counter);
            $count = $this->count($shift, $user, $countId, $input, $this->blind($counter));
            $tolerance = (int) $this->settings->get('shifts.close_tolerance_paise', $counter);
            $needsApproval = abs($count->difference_paise) > $tolerance;
            $now = CarbonImmutable::now();
            $closedOn = TaxRates::today()->toDateString();
            $voucher = ! $needsApproval && $count->difference_paise !== 0
                ? $this->posting->postShiftDifference($shift, $count->difference_paise, $closedOn, $user)
                : null;

            $close = (new ShiftClose)->forceFill([
                'shift_id' => $shift->id,
                'count_id' => $count->id,
                'closed_by' => $user->id,
                'closed_at' => $now,
                'closed_on' => $closedOn,
                'tolerance_paise' => $tolerance,
                'needs_approval' => $needsApproval,
                'voucher_id' => $voucher?->id,
            ]);
            $close->save();

            $this->audit->record('shift.closed', $shift, null, [
                'counter' => $counter->name,
                'count_id' => $count->id,
                'blind' => $count->blind,
                'cash_paise' => $count->cash_paise,
                'expected_cash_paise' => $count->expected_cash_paise,
                'difference_paise' => $count->difference_paise,
                'upi_paise' => $count->upi_paise,
                'expected_upi_paise' => $count->expected_upi_paise,
                'card_paise' => $count->card_paise,
                'expected_card_paise' => $count->expected_card_paise,
                'tolerance_paise' => $tolerance,
                'needs_approval' => $needsApproval,
                'voucher' => $voucher?->number,
            ], RequestContext::fromRequest(request()));

            if ($needsApproval) {
                $counter->loadMissing('branch');
                $this->notices->toHoldersAt(Notices::SHIFT_AWAITS_APPROVAL, self::APPROVE, $counter->branch, [
                    'counter_id' => $counter->id,
                    'counter' => $counter->name,
                    // The Shifts page opens at this branch (S5-2).
                    'branch_id' => $counter->branch_id,
                    'branch' => $counter->branch->name,
                    'closed_by' => $user->name,
                    'difference_paise' => $count->difference_paise,
                ]);
            }

            return $close;
        });
    }

    /**
     * Approves a close beyond the tolerance, as counted at the close or as
     * $recount counts it again, and posts the difference, dated the day it
     * closed.
     *
     * @throws AuthorizationException|FieldErrors with translated reasons
     */
    public function approve(User $user, CounterShift $shift, ?string $recountId = null, ?ShiftCountInput $recount = null): ShiftApproval
    {
        $counter = Counter::query()->with('branch')->findOrFail($shift->counter_id);

        if (! $this->mayApprove($user, $counter)) {
            throw new AuthorizationException((string) __('You can’t approve shift closes at this counter.'));
        }

        if ($recount !== null) {
            self::checkCount($recount);
        }

        return $this->db->connection()->transaction(function () use ($user, $shift, $counter, $recountId, $recount): ShiftApproval {
            $this->lock($counter);
            $close = ShiftClose::query()->where('shift_id', $shift->id)->first();

            if ($close === null || ! $close->needs_approval) {
                throw FieldErrors::of('shift_id', (string) __('This shift doesn’t wait for approval.'));
            }

            // A device's close is approved once its bills and notes are settled (S7b-3a).
            if ($shift->source === CounterShift::SOURCE_DEVICE && ! DeviceShiftSettlement::query()->where('shift_id', $shift->id)->exists()) {
                $waiting = $this->settling->waiting([$shift->id])[$shift->id] ?? 0;

                throw FieldErrors::of('shift_id', $waiting > 0
                    ? trans_choice('This close waits for :count bill or note from the counter. Approve it once it has posted or been decided.|This close waits for :count bills or notes from the counter. Approve it once they have posted or been decided.', $waiting, ['count' => $waiting])
                    : (string) __('This close can’t be approved yet: its figures haven’t settled. Check that the financial year of its close day is open.'));
            }

            $done = ShiftApproval::query()->where('shift_id', $shift->id)->first();

            if ($done !== null) {
                return $done->approved_by === $user->id ? $done : throw FieldErrors::of('shift_id', (string) __('This shift was approved already.'));
            }

            $self = $close->closed_by === $user->id;

            if ($self && ! $this->onlyApprover($user, $counter)) {
                throw FieldErrors::of('shift_id', (string) __('Someone else who approves shift closes at this branch must approve your own close.'));
            }

            /** @var ShiftCount $closed */
            $closed = ShiftCount::query()->findOrFail($close->count_id);
            $count = $recount === null || $recountId === null ? $closed : $this->recount($closed, $user, $recountId, $recount);
            $voucher = $count->difference_paise === 0
                ? null
                : $this->posting->postShiftDifference($shift, $count->difference_paise, $close->closed_on->toDateString(), $user);

            $approval = (new ShiftApproval)->forceFill([
                'shift_id' => $shift->id,
                'count_id' => $count->id,
                'approved_by' => $user->id,
                'approved_at' => CarbonImmutable::now(),
                'self_approved' => $self,
                'voucher_id' => $voucher?->id,
            ]);
            $approval->save();

            $this->audit->record('shift.approved', $shift, null, [
                'counter' => $counter->name,
                'count_id' => $count->id,
                'recounted' => $count->id !== $closed->id,
                'cash_paise' => $count->cash_paise,
                'difference_paise' => $count->difference_paise,
                'self_approved' => $self,
                'voucher' => $voucher?->number,
            ], RequestContext::fromRequest(request()));

            return $approval;
        });
    }

    /**
     * Whether nobody but $user may approve shift closes at the counter's
     * branch: then they approve their own close (ADR 0042 §6).
     */
    public function onlyApprover(User $user, Counter $counter): bool
    {
        $counter->loadMissing('branch');

        return $this->onlyApproverAt($user, $counter->branch);
    }

    /** Whether nobody but $user may approve shift closes at $branch. One query. */
    public function onlyApproverAt(User $user, Branch $branch): bool
    {
        return ! PermissionHolders::at(self::APPROVE, $branch)->where('user_id', '!=', $user->id)->exists();
    }

    /**
     * The shift a document $user saves now at $counter belongs to: call
     * inside the transaction that saves it, before it is numbered. Holds
     * the counter's lock shared to the commit, so a close waits for it.
     *
     * With shifts.required on, the user must hold the open shift; off, a
     * document joins the open shift if there is one, whoever holds it.
     *
     * @throws FieldErrors with a translated reason, under counter_id
     */
    public function shiftFor(User $user, Counter $counter): ?string
    {
        if ($this->db->connection()->transactionLevel() === 0) {
            throw new LogicException('A document finds its shift inside the transaction that saves it.');
        }

        $this->db->connection()->select('SELECT pg_catalog.pg_advisory_xact_lock_shared(?, pg_catalog.hashtext(?))', [self::LOCK_CLASS, $counter->id]);
        $shift = $this->current($counter);
        $required = $this->required($counter);

        if ($shift === null) {
            return $required ? throw FieldErrors::of('counter_id', (string) __('Open a shift first.')) : null;
        }

        $holder = $this->holderOf($shift);

        if ($required && $holder !== $user->id) {
            throw FieldErrors::of('counter_id', (string) __('This shift is held by :name. Take it over first.', ['name' => $this->nameOf($holder)]));
        }

        return $shift->id;
    }

    /**
     * A bill with lines cleared unsaved at $counter: its UUID, line count
     * and total, on the shift open now, if any. Sent again, nothing changes.
     *
     * @throws AuthorizationException
     */
    public function clearBill(User $user, Counter $counter, string $id, int $lineCount, int $totalPaise): void
    {
        if (! $this->webCounters->mayBill($user, $counter)) {
            throw new AuthorizationException((string) __('You can’t bill at this counter.'));
        }

        $this->db->connection()->transaction(function () use ($user, $counter, $id, $lineCount, $totalPaise): void {
            if (ClearedBill::query()->whereKey($id)->exists()) {
                return;
            }

            $this->db->connection()->select('SELECT pg_catalog.pg_advisory_xact_lock_shared(?, pg_catalog.hashtext(?))', [self::LOCK_CLASS, $counter->id]);
            $shift = $this->current($counter);
            $cleared = (new ClearedBill)->forceFill([
                'id' => $id,
                'counter_id' => $counter->id,
                'shift_id' => $shift?->id,
                'cleared_by' => $user->id,
                'cleared_at' => CarbonImmutable::now(),
                'line_count' => $lineCount,
                'total_paise' => $totalPaise,
            ]);
            $cleared->save();

            $this->audit->record('bill.cleared', $cleared, null, [
                'counter' => $counter->name,
                'shift_id' => $shift?->id,
                'line_count' => $lineCount,
                'total_paise' => $totalPaise,
            ], RequestContext::fromRequest(request()));
        });
    }

    /**
     * Whether $user may record $reason, a move that posts, at $counter:
     * shifts.owner_cash for the owner's drawings and capital (Admins only),
     * shifts.pay_expenses for a petty expense.
     */
    public function mayPay(User $user, Counter $counter, string $reason): bool
    {
        $needs = ShiftCashReasons::POSTED[$reason][1] ?? null;

        return $needs !== null && $counter->isWeb() && Gate::forUser($user)->allows($needs, $counter);
    }

    /**
     * The moves that post which $user may record at $counter.
     *
     * @return list<string>
     */
    public function payReasons(User $user, Counter $counter): array
    {
        return array_values(array_filter(array_keys(ShiftCashReasons::POSTED), fn (string $reason): bool => $this->mayPay($user, $counter, $reason)));
    }

    /**
     * Whether $user may see $shift and reprint its report: those who approve
     * shift closes at its counter, and those whose shift it was (who opened
     * it, took it over or closed it).
     */
    public function maySee(User $user, CounterShift $shift): bool
    {
        $counter = $shift->counter;

        if ($this->mayApprove($user, $counter)) {
            return true;
        }

        return $shift->opened_by === $user->id
            || ShiftHandover::query()->where('shift_id', $shift->id)->where('to_user', $user->id)->exists()
            || ShiftClose::query()->where('shift_id', $shift->id)->where('closed_by', $user->id)->exists();
    }

    /**
     * Whether $user may print $shift's report now. A closed shift's (the Z
     * report): whoever may see it. An open shift's (the X report), which
     * shows what is expected: those who approve shift closes there; with
     * blind counting off, the shift's holder too.
     */
    public function mayReport(User $user, CounterShift $shift): bool
    {
        $counter = $shift->counter;

        if (ShiftClose::query()->where('shift_id', $shift->id)->exists()) {
            return $this->maySee($user, $shift);
        }

        return $this->mayApprove($user, $counter)
            || (! $this->blind($counter) && $this->mayOwn($user, $counter) && $this->holderOf($shift) === $user->id);
    }

    /**
     * Records a move that posts on the counter's open $shift (S5-2): the
     * owner's drawings or cash in, or a petty expense to one of the
     * company's chosen accounts. Whoever holds the right at the counter
     * records it, at the counter or on the Shifts page; the holder sees who.
     * $id is the UUID the browser made: sent again, the same move comes
     * back. A petty expense above ₹10,000 needs $acknowledged (IncomeTaxSections::CASH_EXPENSE).
     * A company's owner's cash names one of its directors, $directorId, and
     * posts to that director's loan account (ADR 0044 D3); with no director
     * recorded yet it is refused here, saying where to add one.
     *
     * @throws AuthorizationException|FieldErrors with translated reasons
     */
    public function pay(User $user, CounterShift $shift, string $id, string $reason, int $amountPaise, string $note, ?string $accountId, bool $acknowledged, ?string $directorId = null): ShiftCashMove
    {
        $counter = $shift->counter;
        $counter->loadMissing('branch.company');
        self::refuseDeviceShift($shift);

        if (! array_key_exists($reason, ShiftCashReasons::POSTED)) {
            throw FieldErrors::of('reason', (string) __('Choose why the cash moves.'));
        }

        if (! $this->mayPay($user, $counter, $reason)) {
            throw new AuthorizationException((string) __('You can’t record this at this counter.'));
        }

        $refusals = new Refusals;
        $note = mb_substr(trim($note), 0, 200);

        if ($amountPaise < 1 || $amountPaise > self::MAX_PAISE) {
            $refusals->add('amount_paise', (string) __('Type an amount above nil.'));
        }

        if ($note === '') {
            $refusals->add('note', (string) __('Say what it was for.'));
        }

        if ($reason === ShiftCashReasons::PETTY_EXPENSE) {
            $chosen = $this->expenseAccounts->chosen($counter->branch->company ?? throw new LogicException('A branch belongs to a company.'));

            if ($chosen->isEmpty()) {
                $refusals->add('account_id', (string) __('No petty expense accounts are chosen for this company. An Admin chooses them in Settings, under Shifts.'));
            } elseif ($accountId === null || ! $chosen->contains('id', $accountId)) {
                $refusals->add('account_id', (string) __('Choose one of the petty expense accounts.'));
            }

            if ($amountPaise > self::CASH_EXPENSE_WARNING_PAISE && ! $acknowledged) {
                $refusals->add('acknowledge', (string) __('Cash payments above ₹10,000 to one person in a day aren’t allowed as a business expense under :act.', ['act' => IncomeTaxSections::cite(IncomeTaxSections::CASH_EXPENSE, TaxRates::today()->toDateString())]));
            }
        } else {
            $accountId = null;
        }

        // A director's cash (ADR 0044 D3, D4): named, then a loan taken or
        // repaid in cash, and that director's account in debit, on their
        // balance today. Warned, with the second tick; never refused.
        $company = $counter->branch->company ?? throw new LogicException('A branch belongs to a company.');
        $director = null;

        if ($reason !== ShiftCashReasons::PETTY_EXPENSE && $this->ownerCash->byDirectors($company)) {
            if ($this->directors->of($company)->isEmpty()) {
                $refusals->add('director_id', $this->directors->mayManage($user, $company)
                    ? (string) __('No director is recorded for this company yet. Add one on the Companies page, under this company’s directors.')
                    : (string) __('No director is recorded for this company yet. Ask an Admin to add one on the Companies page.'));
            } else {
                $director = $this->directors->inUse($company, $directorId);

                if ($director === null) {
                    $refusals->add('director_id', (string) __('Choose the director whose loan this is.'));
                }
            }
        }

        $today = TaxRates::today()->toDateString();
        $checks = $amountPaise < 1 ? [] : $this->ownerCash->checks($company, $reason, $amountPaise, $today, $director);

        if ($checks !== [] && ! $acknowledged) {
            $shared = OwnerCash::sharedNote($this->ownerCash->sharedBalance($company, $today));
            $refusals->add('acknowledge', implode(' ', [...array_column($checks, 'warning'), ...($shared === null ? [] : [$shared])]));
        }

        $refusals->throwIfAny();
        [$direction] = ShiftCashReasons::POSTED[$reason];

        return $this->db->connection()->transaction(function () use ($user, $shift, $counter, $company, $id, $reason, $direction, $amountPaise, $note, $accountId, $acknowledged, $checks, $director): ShiftCashMove {
            $this->lock($counter);
            $same = ShiftCashMove::query()->find($id);

            if ($same !== null) {
                return $same->created_by === $user->id ? $same : throw FieldErrors::of('id', (string) __('This was recorded by someone else. Reload the page.'));
            }

            if ($this->current($counter)?->id !== $shift->id) {
                throw FieldErrors::of('shift_id', (string) __('This shift is closed. Reload the page.'));
            }

            $narration = (string) __(':what from the drawer at :counter: :note', [
                'what' => OwnerCash::label($reason, $this->ownerCash->byDirectors($company)),
                'counter' => $counter->name,
                'note' => $note,
            ]);
            $voucher = $this->posting->postShiftCashMove($shift, $id, ShiftCashReasons::posted($reason), $amountPaise, $director->account_id ?? $accountId, $narration, $user, null, array_map(fn (array $check): int => $check['paise'], $checks));

            $move = (new ShiftCashMove)->forceFill([
                'id' => $id,
                'shift_id' => $shift->id,
                'direction' => $direction,
                'reason' => $reason,
                'amount_paise' => $amountPaise,
                'note' => $note,
                'corrects_id' => null,
                'account_id' => $accountId,
                'director_id' => $director?->id,
                'voucher_id' => $voucher->id,
                'created_by' => $user->id,
                'moved_at' => CarbonImmutable::now(),
            ]);
            $move->save();

            $this->audit->record('shift.cash_moved', $shift, null, [
                'move_id' => $move->id,
                'counter' => $counter->name,
                'direction' => $direction,
                'reason' => $reason,
                'amount_paise' => $amountPaise,
                'note' => $note,
                'account_id' => $accountId,
                'director_id' => $director?->id,
                'voucher' => $voucher->number,
                'cash_expense_acknowledged' => $reason === ShiftCashReasons::PETTY_EXPENSE && $amountPaise > self::CASH_EXPENSE_WARNING_PAISE ? $acknowledged : null,
                'owner_cash_warnings' => $checks === [] ? null : array_keys($checks),
                'owner_cash_acknowledged' => $checks === [] ? null : $acknowledged,
            ], RequestContext::fromRequest(request()));

            return $move;
        });
    }

    /**
     * Undoes a move of the open $shift with the opposite move, naming it.
     * A safe move: by the shift's holder. A move that posted: by whoever
     * may record it there, with its voucher reversed. After the close, a
     * mistake is put right by a journal. $id is the UUID the browser made.
     * Undoing a director's cash in that leaves their account in debit
     * needs $acknowledged, and flags the reversal (OwnerCash::undoChecks).
     *
     * @throws AuthorizationException|FieldErrors with translated reasons
     */
    public function undo(User $user, CounterShift $shift, string $id, string $moveId, bool $acknowledged = false): ShiftCashMove
    {
        $counter = $shift->counter;
        self::refuseDeviceShift($shift);

        return $this->db->connection()->transaction(function () use ($user, $shift, $counter, $id, $moveId, $acknowledged): ShiftCashMove {
            $this->lock($counter);
            $same = ShiftCashMove::query()->find($id);

            if ($same !== null) {
                return $same->created_by === $user->id && $same->corrects_id === $moveId ? $same : throw FieldErrors::of('id', (string) __('This was recorded by someone else. Reload the page.'));
            }

            $wrong = ShiftCashMove::query()->where('shift_id', $shift->id)->find($moveId)
                ?? throw FieldErrors::of('corrects_id', (string) __('Choose a move of this shift to correct.'));

            if ($wrong->voucher_id !== null) {
                if (! $this->mayPay($user, $counter, $wrong->reason)) {
                    throw new AuthorizationException((string) __('You can’t record this at this counter.'));
                }
            } else {
                $this->authoriseOwn($user, $counter);
            }

            if ($this->current($counter)?->id !== $shift->id) {
                throw FieldErrors::of('corrects_id', (string) __('This shift is closed: put a mistake right with a journal.'));
            }

            if ($wrong->voucher_id === null && $this->holderOf($shift) !== $user->id) {
                throw FieldErrors::of('corrects_id', (string) __('This shift is held by :name. Take it over first.', ['name' => $this->nameOf($this->holderOf($shift))]));
            }

            if ($wrong->reason === ShiftCashReasons::CORRECTION || ShiftCashMove::query()->where('corrects_id', $wrong->id)->exists()) {
                throw FieldErrors::of('corrects_id', (string) __('That move is a correction or was corrected already.'));
            }

            $reversal = null;
            $checks = [];

            if ($wrong->voucher_id !== null) {
                $company = $counter->branch->company ?? throw new LogicException('A branch belongs to a company.');
                /** @var Voucher $original */
                $original = Voucher::query()->findOrFail($wrong->voucher_id);
                $day = PostingService::shiftUndoDay($original);
                $checks = $this->ownerCash->undoChecks($company, $original, $day);

                if ($checks !== [] && ! $acknowledged) {
                    $shared = OwnerCash::sharedNote($this->ownerCash->sharedBalance($company, $day));

                    throw FieldErrors::of('acknowledge', implode(' ', [...array_column($checks, 'warning'), ...($shared === null ? [] : [$shared])]));
                }

                $reversal = $this->posting->reverseShiftCashMove(
                    $original,
                    $this->ownerCash->undoReason($company, $counter->name, $wrong),
                    $user,
                    array_map(fn (array $check): int => $check['paise'], $checks),
                );
            }

            $move = (new ShiftCashMove)->forceFill([
                'id' => $id,
                'shift_id' => $shift->id,
                'direction' => $wrong->direction === ShiftCashMove::IN ? ShiftCashMove::OUT : ShiftCashMove::IN,
                'reason' => ShiftCashReasons::CORRECTION,
                'amount_paise' => $wrong->amount_paise,
                'note' => null,
                'corrects_id' => $wrong->id,
                'account_id' => null,
                'voucher_id' => $reversal?->id,
                'created_by' => $user->id,
                'moved_at' => CarbonImmutable::now(),
            ]);
            $move->save();

            $this->audit->record('shift.cash_moved', $shift, null, [
                'move_id' => $move->id,
                'counter' => $counter->name,
                'direction' => $move->direction,
                'reason' => ShiftCashReasons::CORRECTION,
                'amount_paise' => $move->amount_paise,
                'note' => null,
                'corrects_id' => $wrong->id,
                'voucher' => $reversal?->number,
                'owner_cash_warnings' => $checks === [] ? null : array_keys($checks),
                'owner_cash_acknowledged' => $checks === [] ? null : true,
            ], RequestContext::fromRequest(request()));

            return $move;
        });
    }

    /**
     * Tells those who approve shift closes at its branch, once, about each
     * shift open more than a day. Run hourly by shifts:notify-long-open,
     * for the business set. Returns how many shifts were told about.
     */
    public function noticeLongOpen(): int
    {
        $since = CarbonImmutable::now()->subDay();
        $told = 0;
        $shifts = CounterShift::query()
            ->where('opened_at', '<', $since)
            ->whereNotExists(fn ($query) => $query->selectRaw('1')->from('shift_closes')
                ->whereColumn('shift_closes.tenant_id', 'counter_shifts.tenant_id')
                ->whereColumn('shift_closes.shift_id', 'counter_shifts.id'))
            ->with('counter.branch')
            ->orderBy('opened_at')
            ->get();

        foreach ($shifts as $shift) {
            // Once per shift: the notice names it.
            $noticed = $this->db->connection()->table('notices')
                ->where('kind', Notices::SHIFT_OPEN_LONG)
                ->whereRaw("data->>'shift_id' = ?", [$shift->id])
                ->exists();

            if ($noticed) {
                continue;
            }

            $this->notices->toHoldersAt(Notices::SHIFT_OPEN_LONG, self::APPROVE, $shift->counter->branch, [
                'shift_id' => $shift->id,
                'counter_id' => $shift->counter_id,
                'counter' => $shift->counter->name,
                'branch' => $shift->counter->branch->name,
                'opened_at' => $shift->opened_at->toIso8601String(),
                'holder' => $this->nameOf($this->holderOf($shift)),
            ]);
            $told++;
        }

        return $told;
    }

    /** @throws AuthorizationException */
    private function authoriseOwn(User $user, Counter $counter): void
    {
        if (! $this->mayOwn($user, $counter)) {
            throw new AuthorizationException((string) __('You can’t open or close shifts at this counter.'));
        }
    }

    /**
     * The open shift at $counter, held by $user.
     *
     * @throws FieldErrors
     */
    private function heldBy(User $user, Counter $counter): CounterShift
    {
        $shift = $this->current($counter) ?? throw FieldErrors::of('counter_id', (string) __('No shift is open here. Open one first.'));
        $holder = $this->holderOf($shift);

        if ($holder !== $user->id) {
            throw FieldErrors::of('counter_id', (string) __('This shift is held by :name. Take it over first.', ['name' => $this->nameOf($holder)]));
        }

        return $shift;
    }

    private function count(CounterShift $shift, User $user, string $id, ShiftCountInput $input, bool $blind): ShiftCount
    {
        $totals = $this->totals($shift);
        $count = (new ShiftCount)->forceFill([
            'id' => $id,
            'shift_id' => $shift->id,
            'counted_by' => $user->id,
            'counted_at' => CarbonImmutable::now(),
            'blind' => $blind,
            'cash_paise' => $input->cashPaise,
            'denominations' => $input->denominations,
            'upi_paise' => $input->upiPaise,
            'card_paise' => $input->cardPaise,
            'expected_cash_paise' => $totals->expectedCashPaise(),
            'expected_upi_paise' => $totals->expectedUpiPaise(),
            'expected_card_paise' => $totals->expectedCardPaise(),
            'credit_paise' => $totals->creditPaise(),
            'difference_paise' => $input->cashPaise - $totals->expectedCashPaise(),
        ]);
        $count->save();

        return $count;
    }

    /** The approver's own count, against what was expected at the close. */
    private function recount(ShiftCount $closed, User $user, string $id, ShiftCountInput $input): ShiftCount
    {
        if (ShiftCount::query()->whereKey($id)->exists()) {
            throw FieldErrors::of('recount_id', (string) __('This count was saved already. Reload the page.'));
        }

        $count = (new ShiftCount)->forceFill([
            'id' => $id,
            'shift_id' => $closed->shift_id,
            'counted_by' => $user->id,
            'counted_at' => CarbonImmutable::now(),
            'blind' => false,
            'cash_paise' => $input->cashPaise,
            'denominations' => $input->denominations,
            'upi_paise' => $input->upiPaise ?? $closed->upi_paise,
            'card_paise' => $input->cardPaise ?? $closed->card_paise,
            'expected_cash_paise' => $closed->expected_cash_paise,
            'expected_upi_paise' => $closed->expected_upi_paise,
            'expected_card_paise' => $closed->expected_card_paise,
            'credit_paise' => $closed->credit_paise,
            'difference_paise' => $input->cashPaise - $closed->expected_cash_paise,
        ]);
        $count->save();

        return $count;
    }

    /** @throws FieldErrors */
    private static function checkCount(ShiftCountInput $input): void
    {
        if ($input->cashPaise < 0 || $input->cashPaise > self::MAX_PAISE) {
            throw FieldErrors::of('cash_paise', (string) __('Type the cash counted as an amount, 0 or more.'));
        }

        foreach (['upi_paise' => $input->upiPaise, 'card_paise' => $input->cardPaise] as $field => $amount) {
            if ($amount !== null && ($amount < 0 || $amount > self::MAX_PAISE)) {
                throw FieldErrors::of($field, (string) __('Type the machine’s total as an amount, 0 or more, or leave it empty.'));
            }
        }
    }

    private function lock(Counter $counter): void
    {
        $this->db->connection()->select('SELECT pg_catalog.pg_advisory_xact_lock(?, pg_catalog.hashtext(?))', [self::LOCK_CLASS, $counter->id]);
    }

    /**
     * The counter app records its own drawer's moves (S7b-3a): one made here
     * would be missing from what the device expects at its close.
     *
     * @throws FieldErrors with a translated reason
     */
    private static function refuseDeviceShift(CounterShift $shift): void
    {
        if ($shift->source === CounterShift::SOURCE_DEVICE) {
            throw FieldErrors::of('shift_id', (string) __('The counter app records its own drawer’s cash moves: record this one on the counter.'));
        }
    }

    /** The database's own check, now rather than at commit. */
    private function checkOneOpen(): void
    {
        $this->db->connection()->statement('SET CONSTRAINTS public.counter_shifts_one_open IMMEDIATE');
        $this->db->connection()->statement('SET CONSTRAINTS public.counter_shifts_one_open DEFERRED');
    }

    private function nameOf(string $userId): string
    {
        return (string) User::query()->whereKey($userId)->value('name');
    }
}
