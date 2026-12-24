<?php

declare(strict_types=1);

namespace App\Http\Controllers\Counter;

use App\Business\CompanyDirectors;
use App\Models\Account;
use App\Models\Branch;
use App\Models\Company;
use App\Models\CompanyDirector;
use App\Models\Counter;
use App\Models\CounterShift;
use App\Models\DeviceShiftSettlement;
use App\Models\ShiftCashMove;
use App\Models\ShiftClose;
use App\Models\ShiftCount;
use App\Models\User;
use App\Models\Voucher;
use App\Shifts\CounterShifts;
use App\Shifts\DeviceShiftSettling;
use App\Shifts\OwnerCash;
use App\Shifts\PettyExpenseAccounts;
use App\Shifts\ShiftCashReasons;
use App\Shifts\ShiftTotals;
use App\Tax\TaxRates;
use Illuminate\Support\Facades\Gate;

/**
 * What the web counter shows of a counter's shift (ADR 0042, S5-1): only
 * what the user may see. With blind counting on, nobody at the counter
 * sees what is expected until their count is saved.
 */
final readonly class ShiftState
{
    /** Closes waiting for approval shown at a counter. */
    public const AWAITING = 20;

    public function __construct(
        private CounterShifts $shifts,
        private PettyExpenseAccounts $expenseAccounts,
        private DeviceShiftSettling $settling,
        private OwnerCash $ownerCash,
        private CompanyDirectors $directors,
    ) {}

    /** @return array<string, mixed> */
    public function of(User $user, Counter $counter): array
    {
        $open = $this->shifts->current($counter);
        $mayApprove = $this->shifts->mayApprove($user, $counter);
        $blind = $this->shifts->blind($counter);
        $reasons = $this->shifts->payReasons($user, $counter);

        return [
            'required' => $this->shifts->required($counter),
            'blind_count' => $blind,
            'may_own' => $this->shifts->mayOwn($user, $counter),
            'may_approve' => $mayApprove,
            // The shop's calendar day: the bar shows a shift's date once while it is today's.
            'today' => TaxRates::today()->toDateString(),
            'open' => $open === null ? null : $this->open($user, $open, $blind, $reasons),
            'awaiting' => $mayApprove ? $this->awaiting($user, $counter->branch, $counter) : [],
            'pay' => $this->pay($user, $counter, $reasons),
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

    /**
     * The open shift. Its moves go to the holder, and to whoever may record
     * pay-outs there: a move recorded elsewhere (the Shifts page) names who
     * recorded it, so the holder sees why the drawer changed.
     *
     * @param  list<string>  $reasons  the moves that post which the user may record here
     * @return array<string, mixed>
     */
    public function open(User $user, CounterShift $shift, bool $blind, array $reasons): array
    {
        $holder = $this->shifts->holderOf($shift);
        $mine = $holder === $user->id;
        $moves = $mine || $reasons !== [] ? ShiftCashMove::query()->where('shift_id', $shift->id)->orderBy('moved_at')->orderBy('id')->get() : collect();
        $names = User::query()->whereIn('id', array_values(array_unique([$shift->opened_by, $holder, ...$moves->pluck('created_by')->all()])))->pluck('name', 'id');
        $accounts = Account::query()->whereIn('id', $moves->pluck('account_id')->filter()->unique()->values()->all())->get()->keyBy('id');
        $voucherIds = $moves->pluck('voucher_id')->filter()->values()->all();
        $numbers = $voucherIds === [] ? collect() : Voucher::query()->whereIn('id', $voucherIds)->pluck('number', 'id');
        $corrected = $moves->pluck('corrects_id')->filter()->all();
        // Each undone move's correction, so the list marks one and links the other.
        $corrections = $moves->whereNotNull('corrects_id')->keyBy('corrects_id');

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
                'account' => $move->account_id === null ? null : ($accounts->get($move->account_id)?->shownName() ?? ''),
                'voucher' => $move->voucher_id === null ? null : (string) ($numbers[$move->voucher_id] ?? ''),
                'moved_at' => $move->moved_at->toIso8601String(),
                'corrects_id' => $move->corrects_id,
                'undone_by' => ($correction = $corrections->get($move->id)) instanceof ShiftCashMove ? [
                    'id' => $correction->id,
                    'voucher' => $correction->voucher_id === null ? null : (string) ($numbers[$correction->voucher_id] ?? ''),
                ] : null,
                // Who recorded it, when someone other than the holder did.
                'recorded_by' => $move->created_by === $holder ? null : (string) ($names[$move->created_by] ?? ''),
                // The safe's moves by the holder; one that posted by whoever may record it.
                'correctable' => $move->corrects_id === null && ! in_array($move->id, $corrected, true)
                    && ($move->voucher_id === null ? $mine : in_array($move->reason, $reasons, true)),
            ])->values()->all(),
            // Only with blind counting off, and only to the holder.
            'expected' => ! $blind && $mine ? self::expected($this->shifts->totals($shift)) : null,
            // The X report: those who approve closes here, or the holder with blind counting off.
            'may_report' => $this->shifts->mayReport($user, $shift),
        ];
    }

    /**
     * What the user may pay out of or into a drawer here, and to which
     * petty expense accounts.
     *
     * @param  list<string>  $reasons
     * @return array{reasons: list<string>, accounts: list<array{id: string, name: string}>, warn_above_paise: int, by_directors: bool, loan_warn_from_paise: int, directors: list<array{id: string, name: string}>, loan_balances_paise: array<string, int>, shared_loan_paise: int, may_add_directors: bool, directors_url: string, today: string}
     */
    private function pay(User $user, Counter $counter, array $reasons): array
    {
        $company = $counter->branch->company ?? throw new \LogicException('A branch belongs to a company.');
        $byDirectors = $this->ownerCash->byDirectors($company);
        $today = TaxRates::today()->toDateString();
        $owner = $byDirectors && array_intersect([ShiftCashReasons::OWNER_DRAWINGS, ShiftCashReasons::OWNER_CAPITAL], $reasons) !== [];

        $accounts = in_array(ShiftCashReasons::PETTY_EXPENSE, $reasons, true)
            ? $this->expenseAccounts->chosen($counter->branch->company ?? throw new \LogicException('A branch belongs to a company.'))
            : collect();

        return [
            'reasons' => $reasons,
            'accounts' => array_values($accounts->map(fn (Account $account): array => ['id' => $account->id, 'name' => $account->shownName()])->all()),
            'warn_above_paise' => CounterShifts::CASH_EXPENSE_WARNING_PAISE,
            // A company's owners are directors: their cash is a loan (S7b-3b).
            'by_directors' => $byDirectors,
            'loan_warn_from_paise' => OwnerCash::LOAN_CASH_LIMIT_PAISE,
            // ADR 0044 D3, D4, D6: the directors to name, what the company owes
            // each today, and the shared account's leftover, only to those who
            // may record a director's cash.
            ...$this->directorOptions($user, $company, $owner, $today),
            // The shop's day: the Income-tax Act a warning cites (ADR 0044 D1).
            'today' => $today,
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
     * A branch's closes waiting for approval, for the Shifts page.
     *
     * @return list<array<string, mixed>>
     */
    public function awaitingAt(User $user, Branch $branch): array
    {
        return $this->awaiting($user, $branch, null);
    }

    /** Whether the branch's company is owned by directors, so the owner's cash is a director's loan (S7b-3b). */
    public function byDirectors(Branch $branch): bool
    {
        return $this->ownerCash->byDirectors($branch->company ?? throw new \LogicException('A branch belongs to a company.'));
    }

    /**
     * The branch's directors for the Shifts page's pay form (ADR 0044 D3,
     * D4, D6), when its company's owners are directors and $user may
     * record their cash there; empty otherwise.
     *
     * @return array{directors: list<array{id: string, name: string}>, loan_balances_paise: array<string, int>, shared_loan_paise: int, may_add_directors: bool, directors_url: string}
     */
    public function directorsAt(User $user, Branch $branch): array
    {
        $company = $branch->company ?? throw new \LogicException('A branch belongs to a company.');
        $owner = $this->ownerCash->byDirectors($company) && Gate::forUser($user)->allows(ShiftCashReasons::POSTED[ShiftCashReasons::OWNER_DRAWINGS][1], $branch);

        return $this->directorOptions($user, $company, $owner, TaxRates::today()->toDateString());
    }

    /**
     * @return array{directors: list<array{id: string, name: string}>, loan_balances_paise: array<string, int>, shared_loan_paise: int, may_add_directors: bool, directors_url: string}
     */
    private function directorOptions(User $user, Company $company, bool $owner, string $today): array
    {
        $directors = $owner ? $this->directors->of($company) : collect();

        return [
            'directors' => array_values($directors->map(fn (CompanyDirector $director): array => ['id' => $director->id, 'name' => $director->name])->all()),
            'loan_balances_paise' => $owner ? $this->ownerCash->owedToEach($company, $directors, $today) : [],
            'shared_loan_paise' => $owner ? $this->ownerCash->sharedBalance($company, $today) : 0,
            'may_add_directors' => $owner && $this->directors->mayManage($user, $company),
            'directors_url' => route('companies.index').'#directors-'.$company->id,
        ];
    }

    /**
     * The petty expense accounts a branch's drawers may pay to.
     *
     * @return list<array{id: string, name: string}>
     */
    public function payAccounts(Branch $branch): array
    {
        return array_values($this->expenseAccounts->chosen($branch->company ?? throw new \LogicException('A branch belongs to a company.'))->map(fn (Account $account): array => ['id' => $account->id, 'name' => $account->shownName()])->all());
    }

    /**
     * Closes waiting for approval at the counter, or at the whole branch,
     * newest first.
     *
     * @return list<array<string, mixed>>
     */
    private function awaiting(User $user, Branch $branch, ?Counter $counter): array
    {
        $closes = ShiftClose::query()
            ->where('needs_approval', true)
            ->whereIn('shift_id', CounterShift::query()->when($counter !== null, fn ($query) => $query->where('counter_id', $counter?->id), fn ($query) => $query->where('branch_id', $branch->id))->select('id'))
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
        $only = $closes->contains('closed_by', $user->id) && $this->shifts->onlyApproverAt($user, $branch);
        $counters = Counter::query()->whereIn('id', $shifts->pluck('counter_id')->unique()->values()->all())->pluck('name', 'id');
        // A counter app's close is approved once settled (S7b-3a).
        $deviceIds = $shifts->where('source', CounterShift::SOURCE_DEVICE)->keys()->all();
        $settled = $deviceIds === [] ? [] : DeviceShiftSettlement::query()->whereIn('shift_id', $deviceIds)->pluck('shift_id')->all();
        $unsettled = array_values(array_diff($deviceIds, $settled));
        $waiting = $this->settling->waiting($unsettled);

        return array_values($closes->map(function (ShiftClose $close) use ($counts, $shifts, $names, $counters, $user, $only, $unsettled, $waiting): array {
            /** @var ShiftCount $count */
            $count = $counts->get($close->count_id);
            /** @var CounterShift $shift */
            $shift = $shifts->get($close->shift_id);
            $self = $close->closed_by === $user->id;

            return [
                'shift_id' => $close->shift_id,
                'counter' => (string) ($counters[$shift->counter_id] ?? ''),
                'business_date' => $shift->business_date->toDateString(),
                'opened_at' => $shift->opened_at->toIso8601String(),
                'closed_at' => $close->closed_at->toIso8601String(),
                'closed_by' => (string) ($names[$close->closed_by] ?? ''),
                'closed_by_me' => $self,
                // Your own close: only when nobody else may approve here.
                'may_approve' => (! $self || $only) && ! in_array($close->shift_id, $unsettled, true),
                'waiting_bills' => $waiting[$close->shift_id] ?? 0,
                ...self::count($count),
            ];
        })->all());
    }
}
