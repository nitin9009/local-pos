<?php

declare(strict_types=1);

namespace App\Http\Controllers\Devices;

use App\Devices\CounterHandovers;
use App\Devices\CounterService;
use App\Devices\DeviceAuthorization;
use App\Devices\DeviceEnrolments;
use App\Devices\DeviceService;
use App\Http\Controllers\Concerns\AttemptsChanges;
use App\Http\Controllers\Controller;
use App\Models\Account;
use App\Models\Branch;
use App\Models\Company;
use App\Models\CompanyDirector;
use App\Models\Counter;
use App\Models\CounterHandover;
use App\Models\CounterShift;
use App\Models\Device;
use App\Models\DeviceBillHold;
use App\Models\DeviceBillHoldDecision;
use App\Models\SalesInvoice;
use App\Models\ShiftCashMove;
use App\Models\ShiftCashMoveDecision;
use App\Models\ShiftCashMoveHold;
use App\Models\SyncHeldEntry;
use App\Models\User;
use App\Settings\DocumentNumbering;
use App\Shifts\DeviceShiftSettling;
use App\Shifts\HeldPayOuts;
use App\Shifts\OwnerCash;
use App\Shifts\PettyExpenseAccounts;
use App\Shifts\ShiftCashReasons;
use App\Sync\Push\DeviceBillHolds;
use App\Sync\Push\PushEntry;
use App\Sync\Push\SyncHeldEntries;
use App\Tax\TaxRates;
use Closure;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use InvalidArgumentException;

/**
 * Counters and devices (ADR 0022): add counters, create sign-up codes, and
 * approve, reject or revoke devices. The route needs devices.manage
 * somewhere; the page lists only branches where the user holds it, and
 * every change is checked again against the branch concerned.
 */
final class DevicesController extends Controller
{
    use AttemptsChanges;

    public function __construct(
        private readonly DeviceAuthorization $authorization,
        private readonly CounterService $counters,
        private readonly DeviceEnrolments $enrolments,
        private readonly DeviceService $devices,
        private readonly CounterHandovers $handovers,
        private readonly DeviceShiftSettling $settling,
        private readonly DocumentNumbering $numbering,
        private readonly SyncHeldEntries $heldEntries,
        private readonly DeviceBillHolds $billHolds,
        private readonly HeldPayOuts $heldPayOuts,
        private readonly OwnerCash $ownerCash,
        private readonly PettyExpenseAccounts $expenseAccounts,
    ) {}

    /** The most held entries the page lists at once; the oldest first. */
    private const HELD_SHOWN = 100;

    /**
     * A fixed number of queries, however many counters and devices.
     */
    public function index(#[CurrentUser] User $user): Response
    {
        $branches = $this->authorization->manageableBranches($user);
        $branchIds = array_map(fn (Branch $branch): string => $branch->id, $branches);

        $counters = Counter::query()
            ->whereIn('branch_id', $branchIds)
            ->whereNull('archived_at')
            ->orderBy('name')
            ->get(['id', 'branch_id', 'name', 'code', 'kind']);

        $devices = Device::query()
            ->whereIn('branch_id', $branchIds)
            ->with(['counter:id,tenant_id,branch_id,name,code', 'branch:id,tenant_id,company_id,name,code', 'approver:id,name'])
            ->orderBy('created_at', 'desc')
            ->get();

        // Replaced counter PCs whose last numbers an Admin hasn't recorded
        // yet (ADR 0037): their counter can't approve a new device until then.
        $replaced = $devices->filter(fn (Device $device): bool => $device->kind === Device::KIND_COUNTER && $device->status === Device::STATUS_REVOKED && $device->approved_at !== null);
        $handedOver = $replaced->isEmpty() ? [] : CounterHandover::query()->whereIn('device_id', $replaced->modelKeys())->distinct()->pluck('device_id')->all();
        $awaiting = $replaced->reject(fn (Device $device): bool => in_array($device->id, $handedOver, true))->keyBy('id');

        // What counters pushed (ADR 0039, ADR 0044): their bills posted,
        // waiting, held and with figures that differ; the quarantine; and
        // the held bills, with what their bills became since. Seven
        // queries at most, however many devices.
        $deviceIds = $devices->modelKeys();
        $billCounts = $deviceIds === [] ? collect() : DB::table('device_bills as b')
            // A credit note posts with its own ID, an exchange's new bill
            // with the entry's exchange_bill_id; either may differ.
            ->leftJoin('sales_invoices as i', 'i.id', '=', 'b.id')
            ->leftJoin('sales_credit_notes as n', 'n.id', '=', 'b.id')
            ->leftJoin('device_bill_holds as h', 'h.device_bill_id', '=', 'b.id')
            ->leftJoin('device_bill_hold_decisions as d', 'd.hold_id', '=', 'h.id')
            ->leftJoin('device_bill_figures as f', fn ($join) => $join->on('f.invoice_id', '=', 'i.id')->orOn('f.credit_note_id', '=', 'n.id')->orOn('f.invoice_id', '=', 'b.exchange_bill_id'))
            ->whereIn('b.device_id', $deviceIds)
            ->groupBy('b.device_id')
            ->selectRaw('b.device_id, count(DISTINCT b.id) FILTER (WHERE i.id IS NOT NULL OR n.id IS NOT NULL) AS posted, count(DISTINCT b.id) FILTER (WHERE i.id IS NULL AND n.id IS NULL AND h.id IS NULL) AS waiting, count(DISTINCT b.id) FILTER (WHERE i.id IS NULL AND n.id IS NULL AND d.id IS NULL AND h.id IS NOT NULL) AS held, count(DISTINCT b.id) FILTER (WHERE f.id IS NOT NULL) AS figures_differ')
            ->get()
            ->keyBy('device_id');
        // A shift closed on the counter, waiting for its bills and notes to settle (S7b-3a).
        $unsettled = $deviceIds === [] ? [] : CounterShift::query()
            ->whereIn('device_id', $deviceIds)
            ->whereExists(fn ($query) => $query->selectRaw('1')->from('shift_closes')->whereColumn('shift_closes.shift_id', 'counter_shifts.id'))
            ->whereNotExists(fn ($query) => $query->selectRaw('1')->from('device_shift_settlements')->whereColumn('device_shift_settlements.shift_id', 'counter_shifts.id'))
            ->get(['id', 'tenant_id', 'device_id'])->all();
        $waitingByShift = $this->settling->waiting(array_values(array_map(fn (CounterShift $shift): string => $shift->id, $unsettled)));
        $closeWaiting = [];

        foreach ($unsettled as $shift) {
            $closeWaiting[(string) $shift->device_id] = ($closeWaiting[(string) $shift->device_id] ?? 0) + ($waitingByShift[$shift->id] ?? 0);
        }

        $heldBills = $deviceIds === [] ? collect() : DeviceBillHold::query()
            ->whereDoesntHave('decision')
            ->whereHas('deviceBill', fn ($query) => $query->whereIn('device_id', $deviceIds))
            ->with('deviceBill:id,tenant_id,device_id,counter_id,doc_type,number,document_date,invoice_id,exchange_bill_id')
            ->orderBy('created_at')
            ->limit(self::HELD_SHOWN)
            ->get();
        $since = $this->sinceHeld($heldBills);
        $held = $deviceIds === [] ? collect() : SyncHeldEntry::query()->whereIn('device_id', $deviceIds)
            ->whereDoesntHave('decision')
            ->orderBy('created_at')
            ->limit(self::HELD_SHOWN)
            ->get(['id', 'device_id', 'entry_id', 'seq', 'kind', 'payload', 'reason', 'detail', 'device_time', 'created_at']);
        $heldCount = $deviceIds === [] ? collect() : SyncHeldEntry::query()->whereIn('device_id', $deviceIds)
            ->whereDoesntHave('decision')
            ->selectRaw('device_id, count(*) AS entries')->groupBy('device_id')->pluck('entries', 'device_id');
        $byId = $devices->keyBy('id');
        $mayDecide = [];

        foreach ($branches as $branch) {
            $mayDecide[$branch->id] = $this->handovers->canRecord($user, $branch);
        }

        return Inertia::render('devices/index', [
            'branches' => array_map(fn (Branch $branch): array => ['id' => $branch->id, 'name' => $branch->name], $branches),
            'counters' => $counters->map(fn (Counter $counter): array => [
                'id' => $counter->id,
                'branch_id' => $counter->branch_id,
                'name' => $counter->name,
                'code' => $counter->code,
                'kind' => $counter->kind,
                'devices_in_use' => $devices->where('counter_id', $counter->id)
                    ->whereIn('status', [Device::STATUS_ACTIVE, Device::STATUS_PENDING])
                    ->count(),
            ])->values()->all(),
            'devices' => $devices->map(fn (Device $device): array => [
                'id' => $device->id,
                'name' => $device->name,
                'status' => $device->status,
                'branch' => $device->branch->name,
                'counter' => $device->counter?->name,
                // Not for a pending device: the approver must read it off the PC itself.
                'fingerprint' => $device->isPending() ? null : $device->formattedFingerprint(),
                'app_version' => $device->app_version,
                'key_protection' => $device->key_protection,
                'last_seen_at' => $device->last_seen_at?->toIso8601String(),
                'signed_up_at' => $device->created_at?->toIso8601String(),
                'approved_by' => $device->approver?->name,
                'reason' => $device->revocation_reason ?? $device->rejection_reason,
                'awaits_handover' => $awaiting->has($device->id),
                'handover' => $awaiting->has($device->id) ? $this->handoverForm($user, $device) : null,
                'sync' => $device->kind === Device::KIND_COUNTER && $device->approved_at !== null ? [
                    'last_pull_at' => $device->sync_last_pull_at?->toIso8601String(),
                    'last_push_at' => $device->sync_last_push_at?->toIso8601String(),
                    'outbox_count' => $device->outbox_count,
                    'outbox_oldest_at' => $device->outbox_oldest_at?->toIso8601String(),
                    'outbox_reported_at' => $device->outbox_reported_at?->toIso8601String(),
                    // The counter warns at an hour and a day too (Phase 2 plan).
                    'outbox_warning' => self::outboxWarning($device),
                    'posted' => self::count($billCounts->get($device->id), 'posted'),
                    'waiting_to_post' => self::count($billCounts->get($device->id), 'waiting'),
                    'bills_held' => self::count($billCounts->get($device->id), 'held'),
                    'figures_differ' => self::count($billCounts->get($device->id), 'figures_differ'),
                    'counter_id' => $device->counter_id,
                    'held' => (int) ($heldCount[$device->id] ?? 0),
                    // Null when no shift close waits to settle.
                    'shift_close_waiting' => $closeWaiting[$device->id] ?? null,
                ] : null,
                'attention' => $device->attention_reason,
            ])->values()->all(),
            'held' => $held->map(function (SyncHeldEntry $entry) use ($byId, $mayDecide): array {
                $device = $byId[$entry->device_id];
                $bill = SyncHeldEntries::billOf($entry);

                // Never the payload: a customer's name and phone are personal.
                return [
                    'id' => $entry->id,
                    'device' => $device->name,
                    'counter' => $device->counter?->name,
                    'counter_code' => $device->counter?->code,
                    'kind' => $entry->kind,
                    'exchange_number' => $bill?->exchange?->number,
                    'seq' => $entry->seq,
                    'reason' => $entry->reason,
                    'detail' => $entry->detail,
                    'received_at' => $entry->created_at?->toIso8601String(),
                    'device_time' => $entry->device_time?->toIso8601String(),
                    'number' => $bill?->number,
                    'date' => $bill?->date->toDateString(),
                    'can_decide' => $mayDecide[$device->branch_id] ?? false,
                ];
            })->values()->all(),
            'heldTotal' => (int) $heldCount->sum(),
            // Never the payload: a customer's name and phone are personal.
            'heldBills' => $heldBills->map(function (DeviceBillHold $hold) use ($byId, $mayDecide, $since): array {
                $device = $byId[$hold->deviceBill->device_id];
                [$reason, $detail] = $since[$hold->id] ?? [$hold->reason, $hold->detail];

                return [
                    'id' => $hold->id,
                    'device' => $device->name,
                    'counter' => $device->counter?->name,
                    'counter_code' => $device->counter?->code,
                    'kind' => $hold->deviceBill->doc_type,
                    'exchange' => $hold->deviceBill->exchange_bill_id !== null,
                    'number' => $hold->deviceBill->number,
                    'date' => $hold->deviceBill->document_date->toDateString(),
                    'reason' => $reason,
                    'detail' => $detail,
                    // Why Accept isn't offered; null when accepting may post it.
                    'accept_refusal' => DeviceBillHolds::acceptRefusal($reason),
                    'held_at' => $hold->created_at?->toIso8601String(),
                    'can_decide' => $mayDecide[$device->branch_id] ?? false,
                ];
            })->values()->all(),
            'heldPayOuts' => $this->heldPayOutRows($devices, $mayDecide),
            // The link to a counter's bills (S8), for those who may see bills.
            'canViewBills' => $user->can('sales.view'),
            'confirmLength' => DeviceService::CONFIRM_LENGTH,
        ]);
    }

    public function storeCounter(Request $request, #[CurrentUser] User $user): RedirectResponse
    {
        $input = $request->validate([
            'branch_id' => ['required', 'uuid'],
            'name' => ['required', 'string', 'max:100'],
            // Optional: C1, C2, … across the company otherwise (ADR 0025).
            'code' => ['nullable', 'string', 'max:5'],
            // Fixed once created (ADR 0035 §3).
            'kind' => ['nullable', Rule::in(Counter::KINDS)],
        ]);

        $branch = Branch::query()->findOrFail((string) $input['branch_id']);

        return $this->attempt(fn () => $this->counters->create($user, $branch, (string) $input['name'], isset($input['code']) ? (string) $input['code'] : null, (string) ($input['kind'] ?? Counter::KIND_DEVICE)), __('Counter added.'));
    }

    /**
     * The name, and the code that appears in invoice numbers (ADR 0025).
     */
    public function renameCounter(Request $request, #[CurrentUser] User $user, string $counter): RedirectResponse
    {
        $input = $request->validate([
            'name' => ['required', 'string', 'max:100'],
            'code' => ['nullable', 'string', 'max:5'],
        ]);
        $found = $this->counter($counter);

        return $this->attempt(fn () => DB::transaction(function () use ($user, $found, $input): void {
            $this->counters->rename($user, $found, (string) $input['name']);

            if (isset($input['code']) && $input['code'] !== '') {
                $this->counters->changeCode($user, $found, (string) $input['code']);
            }
        }), __('Counter saved.'));
    }

    public function archiveCounter(#[CurrentUser] User $user, string $counter): RedirectResponse
    {
        return $this->attempt(fn () => $this->counters->archive($user, $this->counter($counter)), __('Counter archived.'));
    }

    /**
     * The code is shown once, on the page this redirects to, and never
     * stored in plain text.
     */
    public function createCode(#[CurrentUser] User $user, string $counter): RedirectResponse
    {
        $found = $this->counter($counter);

        try {
            $issued = $this->enrolments->createCode($user, $found);
        } catch (AuthorizationException|InvalidArgumentException $e) {
            return back()->withErrors(['devices' => $e->getMessage()]);
        }

        Inertia::flash('enrolment', [
            'counter_id' => $found->id,
            'counter' => $found->name,
            'code' => $issued['code'],
            'expires_at' => $issued['expires_at']->toIso8601String(),
        ]);

        return back();
    }

    public function approve(Request $request, #[CurrentUser] User $user, string $device): RedirectResponse
    {
        $typed = (string) $request->validate(['fingerprint_start' => ['required', 'string', 'max:20']])['fingerprint_start'];

        return $this->attempt(fn () => $this->devices->approve($user, $this->device($device), $typed), __('Device approved. It can now sign in.'));
    }

    public function reject(Request $request, #[CurrentUser] User $user, string $device): RedirectResponse
    {
        $reason = (string) $request->validate(['reason' => ['required', 'string', 'max:500']])['reason'];

        return $this->attempt(fn () => $this->devices->reject($user, $this->device($device), $reason), __('Device rejected. The change is in the audit log.'));
    }

    public function revoke(Request $request, #[CurrentUser] User $user, string $device): RedirectResponse
    {
        $reason = (string) $request->validate(['reason' => ['required', 'string', 'max:500']])['reason'];

        return $this->attempt(fn () => $this->devices->revoke($user, $this->device($device), $reason), __('Device revoked. It is signed out now.'));
    }

    /**
     * The last numbers a replaced counter PC printed, from its receipts, or
     * "nothing is missing" (ADR 0037). Only an Admin may record them. The
     * year before's numbers come as earlier.<year>.<field> while that year
     * is open.
     */
    public function handover(Request $request, #[CurrentUser] User $user, string $device): RedirectResponse
    {
        $input = $request->validate([
            'last_invoice' => ['nullable', 'string', 'max:16'],
            'last_bill_of_supply' => ['nullable', 'string', 'max:16'],
            'last_credit_note' => ['nullable', 'string', 'max:16'],
            'earlier' => ['nullable', 'array', 'max:1'],
            'earlier.*.last_invoice' => ['nullable', 'string', 'max:16'],
            'earlier.*.last_bill_of_supply' => ['nullable', 'string', 'max:16'],
            'earlier.*.last_credit_note' => ['nullable', 'string', 'max:16'],
            'nothing_missing' => ['boolean'],
        ]);
        $numbers = fn (array $fields): array => array_map(
            fn (string $field): ?string => isset($fields[$field]) && is_string($fields[$field]) ? $fields[$field] : null,
            CounterHandovers::FIELDS,
        );
        $earlier = [];

        foreach ((array) ($input['earlier'] ?? []) as $year => $fields) {
            if (is_numeric($year) && is_array($fields)) {
                $earlier[(int) $year] = $numbers($fields);
            }
        }

        return $this->attemptChange(fn () => $this->handovers->record(
            $user,
            $this->device($device),
            $numbers($input),
            (bool) ($input['nothing_missing'] ?? false),
            $earlier,
        ), __('Last numbers recorded. The counter can approve its new device now.'), 'devices');
    }

    /**
     * Records a held bill under the number it printed or a corrected one
     * (ADR 0039). Only an Admin may.
     */
    public function acceptHeld(Request $request, #[CurrentUser] User $user, string $held): RedirectResponse
    {
        $number = (string) $request->validate(['number' => ['required', 'string', 'max:16']])['number'];

        return $this->attemptChange(fn () => $this->heldEntries->accept($user, SyncHeldEntry::query()->findOrFail($held), $number), __('Bill accepted and recorded.'), 'devices');
    }

    /**
     * Rejects a held entry with a reason; a bill's number is marked
     * cancelled (ADR 0039). Only an Admin may.
     */
    public function rejectHeld(Request $request, #[CurrentUser] User $user, string $held): RedirectResponse
    {
        $reason = (string) $request->validate(['reason' => ['required', 'string', 'max:500']])['reason'];

        return $this->attemptChange(fn () => $this->heldEntries->reject($user, SyncHeldEntry::query()->findOrFail($held), $reason), __('Entry rejected. The reason is in the audit log.'), 'devices');
    }

    /**
     * Posts a held counter bill as printed (ADR 0044); a gap above ₹1 in
     * its figures needs a reason. Only an Admin may.
     */
    public function acceptBill(Request $request, #[CurrentUser] User $user, string $hold): RedirectResponse
    {
        $reason = $request->validate(['reason' => ['nullable', 'string', 'max:500']])['reason'] ?? null;
        $found = DeviceBillHold::query()->with('deviceBill:id,tenant_id,doc_type')->findOrFail($hold);
        $done = $found->deviceBill->doc_type === PushEntry::CREDIT_NOTE ? __('Credit note accepted and posted.') : __('Bill accepted and posted.');

        return $this->attemptChange(fn () => $this->billHolds->accept($user, $found, is_string($reason) ? $reason : null), $done, 'devices');
    }

    /**
     * Rejects a held counter bill with a reason (ADR 0044): its number
     * counts as cancelled. Only an Admin may.
     */
    public function rejectBill(Request $request, #[CurrentUser] User $user, string $hold): RedirectResponse
    {
        $reason = (string) $request->validate(['reason' => ['required', 'string', 'max:500']])['reason'];
        $found = DeviceBillHold::query()->with('deviceBill:id,tenant_id,doc_type')->findOrFail($hold);
        $done = $found->deviceBill->doc_type === PushEntry::CREDIT_NOTE ? __('Credit note rejected. The reason is in the audit log.') : __('Bill rejected. The reason is in the audit log.');

        return $this->attemptChange(fn () => $this->billHolds->reject($user, $found, $reason), $done, 'devices');
    }

    /**
     * Decides a counter app's held pay-out (S7b-3b): posted as recorded, to
     * another petty expense account, or to Cash short or over, with a
     * reason. Only an Admin may.
     */
    public function decidePayOut(Request $request, #[CurrentUser] User $user, string $hold): RedirectResponse
    {
        $input = $request->validate([
            'decision' => ['required', 'string', Rule::in(ShiftCashMoveDecision::CHOICES)],
            'account_id' => ['nullable', 'uuid'],
            'director_id' => ['nullable', 'uuid'],
            'reason' => ['required', 'string', 'max:500'],
        ]);
        $found = ShiftCashMoveHold::query()->findOrFail($hold);

        return $this->attemptChange(fn () => $this->heldPayOuts->decide(
            $user,
            $found,
            (string) $input['decision'],
            isset($input['account_id']) ? (string) $input['account_id'] : null,
            (string) $input['reason'],
            isset($input['director_id']) ? strtolower((string) $input['director_id']) : null,
        ), __('Pay-out decided and posted. The reason is in the audit log.'), 'decision');
    }

    /**
     * A counter app's pay-outs the server holds (S7b-3b), oldest first.
     * Never a customer: a move names none. Six queries, plus the settings and
     * petty expense accounts of each company.
     *
     * @param  EloquentCollection<int, Device>  $devices
     * @param  array<string, bool>  $mayDecide  branch ID => may decide
     * @return list<array<string, mixed>>
     */
    private function heldPayOutRows(EloquentCollection $devices, array $mayDecide): array
    {
        $deviceIds = $devices->modelKeys();

        if ($deviceIds === []) {
            return [];
        }

        $holds = ShiftCashMoveHold::query()
            ->whereNotExists(fn ($query) => $query->selectRaw('1')->from('shift_cash_move_decisions')->whereColumn('shift_cash_move_decisions.hold_id', 'shift_cash_move_holds.id'))
            ->whereExists(fn ($query) => $query->selectRaw('1')->from('shift_cash_moves')
                ->join('counter_shifts', 'counter_shifts.id', '=', 'shift_cash_moves.shift_id')
                ->whereColumn('shift_cash_moves.id', 'shift_cash_move_holds.move_id')
                ->whereIn('counter_shifts.device_id', $deviceIds))
            // A batch's holds share a time: then in the order the counter recorded them.
            ->orderBy('created_at')
            ->orderBy('move_id')
            ->limit(self::HELD_SHOWN)
            ->get();

        if ($holds->isEmpty()) {
            return [];
        }

        $moves = ShiftCashMove::query()->whereIn('id', $holds->pluck('move_id')->all())->get()->keyBy('id');
        $shifts = CounterShift::query()->whereIn('id', $moves->pluck('shift_id')->unique()->values()->all())->get(['id', 'tenant_id', 'device_id', 'counter_id'])->keyBy('id');
        $accountIds = $holds->pluck('recorded_account_id')->filter()->unique()->values()->all();
        $accounts = $accountIds === [] ? collect() : Account::query()->whereIn('id', $accountIds)->get()->keyBy('id');
        $names = User::query()->whereIn('id', $moves->pluck('created_by')->unique()->values()->all())->pluck('name', 'id');
        $byId = $devices->keyBy('id');
        $companyModels = Company::query()->whereIn('id', $devices->map(fn (Device $device): string => $device->branch->company_id)->unique()->values()->all())->get()->keyBy('id');
        $companies = [];
        $balances = [];
        $rows = [];

        foreach ($holds as $hold) {
            /** @var ShiftCashMove $move */
            $move = $moves[$hold->move_id];
            /** @var CounterShift $shift */
            $shift = $shifts[$move->shift_id];
            /** @var Device $device */
            $device = $byId[$shift->device_id];
            /** @var Company $company */
            $company = $companyModels[$device->branch->company_id];
            $companies[$company->id] ??= [
                'by_directors' => $this->ownerCash->byDirectors($company),
                'accounts' => array_values($this->expenseAccounts->chosen($company)->map(fn (Account $account): array => ['id' => $account->id, 'name' => $account->shownName()])->all()),
            ];
            $recorded = $hold->recorded_account_id === null ? null : $accounts->get($hold->recorded_account_id);
            // A director's cash (ADR 0044 D6): each director the Admin may
            // choose, with what the checks say on their balance as on the
            // move's day, and the shared account's leftover.
            $owner = $move->reason !== ShiftCashReasons::PETTY_EXPENSE && $companies[$company->id]['by_directors'];
            $day = TaxRates::day($move->moved_at);
            $on = $owner ? ($balances[$company->id.'|'.$day] ??= $this->heldPayOuts->balancesOn($company, $day)) : null;

            $rows[] = [
                'id' => $hold->id,
                'device' => $device->name,
                'counter' => $device->counter?->name,
                'counter_code' => $device->counter?->code,
                'what' => $move->reason,
                'direction' => $move->direction,
                'amount_paise' => $move->amount_paise,
                'note' => $move->note,
                // Null when the account it named isn't in the company's chart.
                'recorded_account' => $recorded?->shownName(),
                'cashier' => (string) ($names[$move->created_by] ?? ''),
                'moved_at' => $move->moved_at->toIso8601String(),
                'reason' => $hold->reason,
                'detail' => $hold->detail,
                'held_at' => $hold->created_at?->toIso8601String(),
                'can_decide' => $mayDecide[$device->branch_id] ?? false,
                ...$companies[$company->id],
                'director_id' => $move->director_id,
                'directors' => $on === null ? [] : array_values($on['directors']->map(fn (CompanyDirector $director): array => [
                    'id' => $director->id,
                    'name' => $director->name,
                    'warnings' => array_column(OwnerCash::checksOn($move->reason, $move->amount_paise, $day, $director->name, $on['owed'][$director->id] ?? 0), 'warning'),
                ])->all()),
                'shared_note' => $on === null ? null : OwnerCash::sharedNote($on['shared']),
            ];
        }

        return $rows;
    }

    /**
     * Credit notes held because their bill was held, whose bill has been
     * decided since (S7b-2): posted, they can be accepted now; rejected,
     * they can only be rejected too. The hold stays as it was held; only
     * the page says what changed. Two queries, however many holds.
     *
     * @param  Collection<int, DeviceBillHold>  $holds
     * @return array<string, array{0: string, 1: string}> hold ID => [reason, detail]
     */
    private function sinceHeld(Collection $holds): array
    {
        $waiting = $holds->filter(fn (DeviceBillHold $hold): bool => $hold->reason === DeviceBillHold::BILL_HELD && $hold->deviceBill->invoice_id !== null);
        $billIds = $waiting->map(fn (DeviceBillHold $hold): string => (string) $hold->deviceBill->invoice_id)->unique()->values()->all();

        if ($billIds === []) {
            return [];
        }

        $posted = SalesInvoice::query()->whereIn('id', $billIds)->pluck('number', 'id');

        // The bill a counter sent, or an exchange's new bill, rejected with its entry.
        $rejected = [];

        foreach (DB::table('device_bills as e')
            ->join('device_bill_holds as h', 'h.device_bill_id', '=', 'e.id')
            ->join('device_bill_hold_decisions as d', 'd.hold_id', '=', 'h.id')
            ->where('d.decision', DeviceBillHoldDecision::REJECTED)
            ->where(fn ($query) => $query->whereIn('e.id', $billIds)->orWhereIn('e.exchange_bill_id', $billIds))
            ->get(['e.id', 'e.exchange_bill_id', 'e.number']) as $entry) {
            $rejected[(string) $entry->id] = (string) __('Its bill :number was rejected, so this credit note can only be rejected too.', ['number' => $entry->number]);

            if ($entry->exchange_bill_id !== null) {
                $rejected[(string) $entry->exchange_bill_id] = (string) __('Its bill was the new bill of exchange :number, which was rejected, so this credit note can only be rejected too.', ['number' => $entry->number]);
            }
        }

        $since = [];

        foreach ($waiting as $hold) {
            $billId = (string) $hold->deviceBill->invoice_id;

            if (isset($posted[$billId])) {
                $since[$hold->id] = [DeviceBillHold::BILL_POSTED, (string) __('Its bill :number is in the books now. Accept this credit note to post it.', ['number' => $posted[$billId]])];
            } elseif (isset($rejected[$billId])) {
                $since[$hold->id] = [DeviceBillHold::BILL_REJECTED, $rejected[$billId]];
            }
        }

        return $since;
    }

    private static function count(?object $row, string $column): int
    {
        $value = $row === null ? null : ((array) $row)[$column] ?? null;

        return is_numeric($value) ? (int) $value : 0;
    }

    /**
     * What the handover form needs: the first number of each series, as an
     * example of the format, this year and the year before while it is
     * open. Null for someone who may not record it.
     *
     * @return array{year: string, invoice_example: string, bill_of_supply_example: string, credit_note_example: string, earlier: list<array{year: int, label: string, invoice_example: string, bill_of_supply_example: string, credit_note_example: string}>}|null
     */
    private function handoverForm(User $user, Device $device): ?array
    {
        $counter = $device->counter;

        if ($counter === null || ! $this->handovers->canRecord($user, $device->branch)) {
            return null;
        }

        $counter->setRelation('branch', $device->branch);
        $years = $this->handovers->years($counter);
        $example = function (string $docType, int $year) use ($counter): string {
            [$prefix, $width] = $this->numbering->prefixFor($counter, $docType, $year);

            return $prefix.str_pad('1', $width, '0', STR_PAD_LEFT);
        };
        $examples = fn (int $year): array => [
            'invoice_example' => $example('sales_invoice', $year),
            'bill_of_supply_example' => $example('bill_of_supply', $year),
            'credit_note_example' => $example('credit_note', $year),
        ];

        return [
            'year' => CounterHandovers::yearLabel($years[0]),
            ...$examples($years[0]),
            'earlier' => array_map(
                fn (int $year): array => ['year' => $year, 'label' => CounterHandovers::yearLabel($year), ...$examples($year)],
                array_slice($years, 1),
            ),
        ];
    }

    /**
     * How long the counter's oldest unsent bill has waited: 'day' after 24
     * hours, 'hour' after one, else null.
     */
    private static function outboxWarning(Device $device): ?string
    {
        if (($device->outbox_count ?? 0) === 0 || $device->outbox_oldest_at === null) {
            return null;
        }

        $hours = $device->outbox_oldest_at->diffInHours(now(), false);

        return $hours >= 24 ? 'day' : ($hours >= 1 ? 'hour' : null);
    }

    /** Row-level security keeps these to the current business. */
    private function counter(string $id): Counter
    {
        return Counter::query()->with('branch')->findOrFail($id);
    }

    private function device(string $id): Device
    {
        return Device::query()->with(['branch', 'counter'])->findOrFail($id);
    }

    /**
     * @param  Closure(): mixed  $change
     */
    private function attempt(Closure $change, string $done): RedirectResponse
    {
        try {
            $change();
        } catch (AuthorizationException|InvalidArgumentException $e) {
            // The services give translated reasons (ADR 0019).
            return back()->withErrors(['devices' => $e->getMessage()]);
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => $done]);

        return back();
    }
}
