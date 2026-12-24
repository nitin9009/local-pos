<?php

declare(strict_types=1);

namespace App\Shifts;

use App\Accounting\PostingService;
use App\Audit\AuditLogger;
use App\Audit\RequestContext;
use App\Business\CompanyDirectors;
use App\Devices\CounterHandovers;
use App\Models\Account;
use App\Models\Company;
use App\Models\CompanyDirector;
use App\Models\Counter;
use App\Models\CounterShift;
use App\Models\Device;
use App\Models\ShiftCashMove;
use App\Models\ShiftCashMoveDecision;
use App\Models\ShiftCashMoveHold;
use App\Models\User;
use App\Models\VoucherFlag;
use App\Support\FieldErrors;
use App\Support\Refusals;
use App\Tax\TaxRates;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\DatabaseManager;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;

/**
 * A counter app's pay-out the server couldn't post (ADR 0044 amendment,
 * S7b-3b), decided once by an Admin (`devices.handover` at the counter),
 * never simply rejected: the cash left the drawer. Each choice needs a
 * reason, kept in the audit log:
 *
 *  - as recorded: posted to the account the counter recorded, flagged
 *    `account_not_chosen` when it isn't one of the company's petty expense
 *    accounts (an owner's move: to its own account, once it can post);
 *  - another account: a petty expense posted to one of the company's petty
 *    expense accounts the Admin picks;
 *  - Cash short or over: a petty expense posted there, to be recovered
 *    from the cashier.
 *
 * A company's owner's cash posts to a director's own loan account: the one
 * the counter named, or the one the Admin chooses when it named none or an
 * unknown one (ADR 0044 D3, D6). The checks on that director's balance as
 * on the move's day are shown in the decide form and flag the voucher;
 * never a refusal.
 *
 * It posts dated the day the counter recorded it (the first open day, if
 * that is locked), by the Admin, flagged `without_right` when the cashier
 * lacked the right. A move the counter corrected first needs no decision.
 */
final readonly class HeldPayOuts
{
    public function __construct(
        private DatabaseManager $db,
        private PostingService $posting,
        private PettyExpenseAccounts $expenseAccounts,
        private OwnerCash $ownerCash,
        private AuditLogger $audit,
        private CounterHandovers $handovers,
        private CompanyDirectors $directors,
    ) {}

    /**
     * A company's directors in use, what the company owes each, and what
     * the shared account holds, as on $day: what the decide form warns
     * with. Three queries.
     *
     * @return array{directors: Collection<int, CompanyDirector>, owed: array<string, int>, shared: int}
     */
    public function balancesOn(Company $company, string $day): array
    {
        $directors = $this->directors->of($company);

        return [
            'directors' => $directors,
            'owed' => $this->ownerCash->owedToEach($company, $directors, $day),
            'shared' => $this->ownerCash->sharedBalance($company, $day),
        ];
    }

    /** Whether $user may decide the held pay-outs of $counter. */
    public function mayDecide(User $user, Counter $counter): bool
    {
        return $this->handovers->canRecord($user, $counter->branch);
    }

    /**
     * @throws AuthorizationException|FieldErrors with translated reasons
     */
    public function decide(User $user, ShiftCashMoveHold $hold, string $decision, ?string $accountId, string $reason, ?string $directorId = null): ShiftCashMoveDecision
    {
        /** @var ShiftCashMove $move */
        $move = ShiftCashMove::query()->findOrFail($hold->move_id);
        /** @var CounterShift $shift */
        $shift = CounterShift::query()->with('counter.branch.company')->findOrFail($move->shift_id);
        $counter = $shift->counter;
        $company = $counter->branch->company ?? throw new \LogicException('A branch belongs to a company.');

        if (! $this->mayDecide($user, $counter)) {
            throw new AuthorizationException((string) __('Only an Admin decides a counter’s held pay-outs.'));
        }

        $reason = mb_substr(trim($reason), 0, 500);
        $refusals = new Refusals;
        $petty = $move->reason === ShiftCashReasons::PETTY_EXPENSE;

        if (! in_array($decision, ShiftCashMoveDecision::CHOICES, true)) {
            $refusals->add('decision', (string) __('Choose what to do with it.'));
        } elseif (! $petty && $decision !== ShiftCashMoveDecision::AS_RECORDED) {
            $refusals->add('decision', (string) __('The owner’s cash posts only to its own account: post it as recorded.'));
        } elseif ($decision === ShiftCashMoveDecision::AS_RECORDED && $petty && $move->account_id === null) {
            $refusals->add('decision', (string) __('The account it recorded isn’t in this company’s chart. Post it to another account, or to Cash short or over.'));
        }

        if ($decision === ShiftCashMoveDecision::OTHER_ACCOUNT && ($accountId === null || ! $this->expenseAccounts->chosen($company)->contains('id', $accountId))) {
            $refusals->add('account_id', (string) __('Choose one of the petty expense accounts.'));
        }

        // A company's owner's cash: the director the counter named, or the one chosen.
        $director = null;

        if (! $petty && $this->ownerCash->byDirectors($company)) {
            $director = $this->directors->inUse($company, $directorId ?? $move->director_id);

            if ($director === null) {
                $refusals->add('director_id', (string) __('Choose the director whose loan this is.'));
            }
        }

        if ($reason === '') {
            $refusals->add('reason', (string) __('Give a reason; it is recorded in the audit log.'));
        }

        $refusals->throwIfAny();

        return $this->db->connection()->transaction(function () use ($user, $hold, $move, $shift, $counter, $company, $decision, $accountId, $reason, $petty, $director): ShiftCashMoveDecision {
            $this->db->connection()->select('SELECT pg_catalog.pg_advisory_xact_lock(?, pg_catalog.hashtext(?))', [CounterShifts::LOCK_CLASS, $counter->id]);

            $done = ShiftCashMoveDecision::query()->where('hold_id', $hold->id)->first();

            if ($done !== null) {
                throw FieldErrors::of('decision', $done->decision === ShiftCashMoveDecision::CORRECTED
                    ? (string) __('The counter corrected this pay-out: nothing is posted.')
                    : (string) __('This pay-out was already decided.'));
            }

            $account = match ($decision) {
                ShiftCashMoveDecision::AS_RECORDED => $petty ? $move->account_id : $director?->account_id,
                ShiftCashMoveDecision::OTHER_ACCOUNT => $accountId,
                default => Account::query()->where('company_id', $company->id)->where('system_key', 'cash_short_over')->value('id'),
            };
            $notChosen = $decision === ShiftCashMoveDecision::AS_RECORDED && $petty
                && ! $this->expenseAccounts->chosen($company)->contains('id', $account);
            $createdBy = User::query()->find($move->created_by);
            $withoutRight = $createdBy === null || ! Gate::forUser($createdBy)->allows(ShiftCashReasons::POSTED[$move->reason][1] ?? '', $counter);
            $flags = array_filter([
                VoucherFlag::WITHOUT_RIGHT => $withoutRight ? $move->amount_paise : null,
                VoucherFlag::ACCOUNT_NOT_CHOSEN => $notChosen ? $move->amount_paise : null,
            ], fn (?int $paise): bool => $paise !== null) + array_map(fn (array $check): int => $check['paise'], $this->ownerCash->checks($company, $move->reason, $move->amount_paise, TaxRates::day($move->moved_at), $director));

            try {
                $voucher = $this->posting->postShiftCashMove(
                    $shift,
                    $move->id,
                    ShiftCashReasons::posted($move->reason),
                    $move->amount_paise,
                    is_string($account) ? $account : null,
                    $this->narration($company, $counter, $move, $decision),
                    $user,
                    TaxRates::day($move->moved_at),
                    $flags,
                );
            } catch (FieldErrors $refused) {
                throw FieldErrors::of('decision', $refused->getMessage());
            }

            $decided = (new ShiftCashMoveDecision)->forceFill([
                'hold_id' => $hold->id,
                'decision' => $decision,
                'account_id' => $voucher->lines()->where('account_id', '!=', $this->cashAccount($company))->value('account_id'),
                'director_id' => $director?->id,
                'voucher_id' => $voucher->id,
                'reason' => $reason,
                'decided_by' => $user->id,
                'decided_at' => CarbonImmutable::now(),
            ]);
            $decided->save();

            $device = $shift->device_id === null ? null : Device::query()->find($shift->device_id);
            $this->audit->record('shift.pay_decided', $shift, null, [
                'move_id' => $move->id,
                'counter' => $counter->name,
                'device' => $device?->name,
                'what' => $move->reason,
                'amount_paise' => $move->amount_paise,
                'held' => $hold->reason,
                'decision' => $decision,
                'account_id' => $decided->account_id,
                'director_id' => $director?->id,
                'reason' => $reason,
                'voucher' => $voucher->number,
                'flags' => array_keys($flags),
            ], RequestContext::fromRequest(request()));

            return $decided;
        });
    }

    private function cashAccount(Company $company): ?string
    {
        $id = Account::query()->where('company_id', $company->id)->where('system_key', 'cash')->value('id');

        return is_string($id) ? $id : null;
    }

    private function narration(Company $company, Counter $counter, ShiftCashMove $move, string $decision): string
    {
        $what = OwnerCash::label($move->reason, $this->ownerCash->byDirectors($company));

        return $decision === ShiftCashMoveDecision::SHORT_OVER
            ? (string) __(':what from the drawer at :counter, to be recovered from the cashier: :note', ['what' => $what, 'counter' => $counter->name, 'note' => $move->note ?? ''])
            : (string) __(':what from the drawer at :counter: :note', ['what' => $what, 'counter' => $counter->name, 'note' => $move->note ?? '']);
    }
}
