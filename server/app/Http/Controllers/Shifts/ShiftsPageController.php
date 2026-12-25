<?php

declare(strict_types=1);

namespace App\Http\Controllers\Shifts;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Counter\ShiftsController;
use App\Http\Controllers\Counter\ShiftState;
use App\Models\Branch;
use App\Models\Counter;
use App\Models\CounterShift;
use App\Models\DeviceShiftSettlement;
use App\Models\ShiftApproval;
use App\Models\ShiftClose;
use App\Models\ShiftCount;
use App\Models\ShiftHandover;
use App\Models\User;
use App\Models\Voucher;
use App\Sales\BillAccess;
use App\Shifts\CounterShifts;
use App\Shifts\DeviceShiftSettling;
use App\Shifts\ShiftCashReasons;
use App\Shifts\ShiftReport;
use App\Support\FieldErrors;
use App\Tax\TaxRates;
use Carbon\CarbonImmutable;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Shifts, per branch (ADR 0042 amendment, S5-2): open shifts, closes
 * waiting for approval and closed shifts, with the X and Z reports and
 * pay-outs. Behind `can:viewShifts` (shifts.approve or shifts.own held
 * somewhere). At a branch, those who approve shift closes see every shift;
 * anyone else, only their own (opened, taken over or closed). Each action
 * is checked again at the shift's counter by CounterShifts. The web
 * counter uses the same JSON actions for its X and Z reports and pay-outs.
 */
final class ShiftsPageController extends Controller
{
    public const PAGE = 50;

    public function __construct(
        private readonly CounterShifts $shifts,
        private readonly ShiftReport $reports,
        private readonly ShiftState $state,
        private readonly DeviceShiftSettling $settling,
    ) {}

    public function index(Request $request, #[CurrentUser] User $user): Response
    {
        $input = $request->validate([
            'branch' => ['nullable', 'uuid'],
            'before' => ['nullable', 'string', 'max:80'],
        ]);
        $abilities = [CounterShifts::APPROVE, CounterShifts::OWN];
        $gate = Gate::forUser($user);
        $counters = Counter::query()->whereNull('archived_at')->get()->groupBy('branch_id');
        // A role at the branch, or at one of its counters (a Cashier's, say).
        $branches = Branch::query()->whereNull('archived_at')->with('company')->orderBy('name')->get()
            ->filter(fn (Branch $branch): bool => $gate->any($abilities, $branch)
                || $counters->get($branch->id, collect())->contains(fn (Counter $counter): bool => $gate->any($abilities, $counter->setRelation('branch', $branch))))
            ->values();
        $branch = isset($input['branch']) ? $branches->firstWhere('id', strtolower((string) $input['branch'])) : $branches->first();

        abort_if(isset($input['branch']) && $branch === null, 404);

        return Inertia::render('shifts/index', [
            'branches' => array_values($branches->map(fn (Branch $b): array => ['id' => $b->id, 'name' => $b->name])->all()),
            'branch' => $branch === null ? null : $this->branch($user, $branch, isset($input['before']) ? (string) $input['before'] : null),
        ]);
    }

    /** The X report of an open shift, or the Z report of a closed one. */
    public function report(#[CurrentUser] User $user, string $shift): JsonResponse
    {
        $found = $this->shift($shift);

        abort_unless($this->shifts->mayReport($user, $found), 403);

        return response()->json(['report' => $this->reports->of($found)]);
    }

    /** A pay-out or pay-in on the counter's open shift, from either page. */
    public function pay(Request $request, #[CurrentUser] User $user, string $shift): JsonResponse
    {
        $input = $request->validate([
            'id' => ['required', 'uuid'],
            'reason' => ['required', 'string', 'in:'.implode(',', array_keys(ShiftCashReasons::POSTED))],
            'amount_paise' => ['required', 'integer', 'min:1', 'max:'.CounterShifts::MAX_PAISE],
            'note' => ['required', 'string', 'max:200'],
            'account_id' => ['nullable', 'uuid'],
            'director_id' => ['nullable', 'uuid'],
            'acknowledge' => ['nullable', 'boolean'],
        ]);
        $found = $this->shift($shift);

        abort_unless($this->shifts->mayPay($user, $found->counter, (string) $input['reason']), 403);

        return $this->answer($user, $found, fn () => $this->shifts->pay(
            $user,
            $found,
            strtolower((string) $input['id']),
            (string) $input['reason'],
            (int) $input['amount_paise'],
            (string) $input['note'],
            isset($input['account_id']) ? strtolower((string) $input['account_id']) : null,
            (bool) ($input['acknowledge'] ?? false),
            isset($input['director_id']) ? strtolower((string) $input['director_id']) : null,
        ));
    }

    /** Undoes a move of the open shift: the safe's by its holder, one that posted by whoever may record it. */
    public function undo(Request $request, #[CurrentUser] User $user, string $shift, string $move): JsonResponse
    {
        $input = $request->validate(['id' => ['required', 'uuid'], 'acknowledge' => ['nullable', 'boolean']]);
        $found = $this->shift($shift);

        return $this->answer($user, $found, fn () => $this->shifts->undo($user, $found, strtolower((string) $input['id']), strtolower($move), (bool) ($input['acknowledge'] ?? false)));
    }

    /** Approves a close on the Shifts page, as counted or with the approver's own recount. */
    public function approve(Request $request, #[CurrentUser] User $user, string $shift): JsonResponse
    {
        $input = $request->validate([
            'recount' => ['nullable', 'array'],
            'recount.id' => ['nullable', 'uuid'],
            ...ShiftsController::countRules('recount.'),
        ]);
        $found = $this->shift($shift);

        abort_unless($this->shifts->mayApprove($user, $found->counter), 403);
        abort_if(isset($input['recount']) && ! isset($input['recount']['id']), 422);

        try {
            $recount = isset($input['recount']) && is_array($input['recount']) ? $input['recount'] : null;
            $this->shifts->approve($user, $found, $recount === null ? null : strtolower((string) $recount['id']), $recount === null ? null : ShiftsController::countOf($recount));
        } catch (FieldErrors $refused) {
            return response()->json(['errors' => $refused->errors], 422);
        }

        return response()->json(['shift' => null]);
    }

    /**
     * A branch's shifts as the user may see them.
     *
     * @return array<string, mixed>
     */
    private function branch(User $user, Branch $branch, ?string $before): array
    {
        $approver = Gate::forUser($user)->allows(CounterShifts::APPROVE, $branch);
        // Web counters' shifts, and the counter app's (S7b-3a).
        $counters = Counter::query()->where('branch_id', $branch->id)->get()->keyBy('id');
        $openQuery = CounterShift::query()
            ->where('branch_id', $branch->id)
            ->whereNotExists(fn ($query) => $query->selectRaw('1')->from('shift_closes')
                ->whereColumn('shift_closes.tenant_id', 'counter_shifts.tenant_id')
                ->whereColumn('shift_closes.shift_id', 'counter_shifts.id'));
        $closedQuery = CounterShift::query()->where('branch_id', $branch->id);

        if (! $approver) {
            self::onlyOwn($openQuery, $user);
            self::onlyOwn($closedQuery, $user);
        }

        $open = $openQuery->orderByDesc('opened_at')->limit(self::PAGE)->get();

        [$closedAt, $closedId] = self::cursor($before);
        $closes = ShiftClose::query()
            ->whereIn('shift_id', $closedQuery->select('id'))
            ->when($closedAt !== null, fn (Builder $query) => $query->where(fn (Builder $page) => $page
                ->where('closed_at', '<', $closedAt)
                ->orWhere(fn (Builder $same) => $same->where('closed_at', '=', $closedAt)->where('id', '<', $closedId))))
            ->orderByDesc('closed_at')
            ->orderByDesc('id')
            ->limit(self::PAGE + 1)
            ->get();
        $more = $closes->count() > self::PAGE;
        $closes = $closes->take(self::PAGE);
        $closedShifts = CounterShift::query()->whereIn('id', $closes->pluck('shift_id')->all())->get()->keyBy('id');
        $approvals = ShiftApproval::query()->whereIn('shift_id', $closes->pluck('shift_id')->all())->get()->keyBy('shift_id');
        $deviceIds = $closedShifts->where('source', CounterShift::SOURCE_DEVICE)->keys()->all();
        $settlements = $deviceIds === [] ? collect() : DeviceShiftSettlement::query()->whereIn('shift_id', $deviceIds)->get()->keyBy('shift_id');
        $waiting = $this->settling->waiting(array_values(array_diff($deviceIds, $settlements->keys()->all())));
        $counts = ShiftCount::query()->whereIn('id', [...$closes->pluck('count_id')->all(), ...$approvals->pluck('count_id')->all()])->get()->keyBy('id');
        $voucherIds = array_values(array_filter([...$closes->pluck('voucher_id')->all(), ...$approvals->pluck('voucher_id')->all(), ...$settlements->pluck('voucher_id')->all()]));
        $numbers = $voucherIds === [] ? collect() : Voucher::query()->whereIn('id', $voucherIds)->pluck('number', 'id');
        $names = User::query()->whereIn('id', array_values(array_unique([...$open->pluck('opened_by')->all(), ...$closes->pluck('closed_by')->all(), ...$approvals->pluck('approved_by')->all()])))->pluck('name', 'id');
        $last = $closes->last();

        return [
            'id' => $branch->id,
            'name' => $branch->name,
            'may_approve' => $approver,
            // Each shift links to its bills for those who may see them here (S8).
            'may_view_bills' => app(BillAccess::class)->branches($user)->contains('id', $branch->id),
            'today' => TaxRates::today()->toDateString(),
            'open' => array_values($open->map(function (CounterShift $shift) use ($user, $counters): array {
                /** @var Counter|null $counter */
                $counter = $counters->get($shift->counter_id);
                $shift->setRelation('counter', $counter ?? $shift->counter);
                $device = $shift->source === CounterShift::SOURCE_DEVICE;
                // The counter app records its own drawer's moves: none from here.
                $reasons = $device ? [] : $this->shifts->payReasons($user, $shift->counter);

                return [
                    'counter' => $shift->counter->name,
                    'device' => $device,
                    'pay' => $reasons,
                    ...$this->state->open($user, $shift, true, $reasons),
                ];
            })->all()),
            'awaiting' => $approver ? $this->state->awaitingAt($user, $branch) : [],
            'closed' => array_values($closes->map(function (ShiftClose $close) use ($closedShifts, $approvals, $counts, $numbers, $names, $counters, $settlements, $waiting): array {
                /** @var CounterShift $shift */
                $shift = $closedShifts->get($close->shift_id);
                $approval = $approvals->get($close->shift_id);
                $device = $shift->source === CounterShift::SOURCE_DEVICE;
                $settlement = $settlements->get($close->shift_id);
                $settling = $device && $settlement === null;
                /** @var ShiftCount|null $count */
                $count = $counts->get($approval->count_id ?? $close->count_id);

                return [
                    'shift_id' => $shift->id,
                    'counter' => $counters->get($shift->counter_id)->name ?? '',
                    'business_date' => $shift->business_date->toDateString(),
                    'opened_at' => $shift->opened_at->toIso8601String(),
                    'opened_by' => (string) ($names[$shift->opened_by] ?? ''),
                    'closed_at' => $close->closed_at->toIso8601String(),
                    'closed_by' => (string) ($names[$close->closed_by] ?? ''),
                    'difference_paise' => $count->difference_paise ?? 0,
                    // A counter app's close settles once its bills and notes have posted or been decided.
                    'status' => $settling ? 'settling' : ($close->needs_approval ? ($approval === null ? 'waiting' : 'approved') : 'final'),
                    'self_approved' => $approval->self_approved ?? false,
                    'voucher' => ($id = $approval->voucher_id ?? $close->voucher_id ?? $settlement?->voucher_id) === null ? null : (string) ($numbers[$id] ?? ''),
                    'device' => $device,
                    'waiting_bills' => $settling ? ($waiting[$shift->id] ?? 0) : 0,
                    'expected_differs' => $settlement !== null && $settlement->expected_differs,
                ];
            })->all()),
            'next' => $more && $last !== null ? $last->closed_at->toIso8601String().'|'.$last->id : null,
            'pay_accounts' => $this->state->payAccounts($branch),
            // A company's owners are directors: their cash is a director's loan (S7b-3b).
            'by_directors' => $this->state->byDirectors($branch),
            // ADR 0044 D3, D4, D6: whose loan a director's cash is, and their balances today.
            ...$this->state->directorsAt($user, $branch),
        ];
    }

    /**
     * Only the shifts $user opened, took over or closed.
     *
     * @param  Builder<CounterShift>  $query
     */
    private static function onlyOwn(Builder $query, User $user): void
    {
        $query->where(fn (Builder $own) => $own
            ->where('opened_by', $user->id)
            ->orWhereIn('id', ShiftHandover::query()->where('to_user', $user->id)->select('shift_id'))
            ->orWhereIn('id', ShiftClose::query()->where('closed_by', $user->id)->select('shift_id')));
    }

    /** @return array{0: CarbonImmutable|null, 1: string|null} */
    private static function cursor(?string $before): array
    {
        if ($before === null || ! str_contains($before, '|')) {
            return [null, null];
        }

        [$at, $id] = explode('|', $before, 2);

        if (preg_match('/^[0-9a-f-]{36}$/', $id) !== 1) {
            return [null, null];
        }

        try {
            return [CarbonImmutable::parse($at), $id];
        } catch (\Throwable) {
            return [null, null];
        }
    }

    private function shift(string $id): CounterShift
    {
        $shift = CounterShift::query()->with('counter.branch.company')->find(strtolower($id));

        abort_if($shift === null, 404);

        return $shift;
    }

    /** @param \Closure(): mixed $change */
    private function answer(User $user, CounterShift $shift, \Closure $change): JsonResponse
    {
        try {
            $change();
        } catch (FieldErrors $refused) {
            return response()->json(['errors' => $refused->errors], 422);
        }

        return response()->json(['shift' => $this->state->of($user, $shift->counter)]);
    }
}
