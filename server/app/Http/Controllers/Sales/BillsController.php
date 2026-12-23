<?php

declare(strict_types=1);

namespace App\Http\Controllers\Sales;

use App\Http\Controllers\Controller;
use App\Items\ItemAccess;
use App\Models\Branch;
use App\Models\Counter;
use App\Models\CounterShift;
use App\Models\Party;
use App\Models\SalesCreditNote;
use App\Models\SalesInvoice;
use App\Models\SalesInvoiceLine;
use App\Models\ShiftClose;
use App\Models\User;
use App\Parties\PartyAccess;
use App\Parties\Phone;
use App\Sales\BillAccess;
use App\Sales\BillCopies;
use App\Sales\BillFilters;
use App\Sales\BillList;
use App\Sales\BillView;
use App\Sales\DocumentKind;
use App\Support\FieldErrors;
use App\Sync\Push\PendingCounterBills;
use App\Tax\TaxRates;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Bills and credit notes in the back office (ADR 0043, S8): a list of
 * each per branch, each document's view, and copies printed from it.
 * Behind `can:sales.view` (held somewhere); each branch, counter and
 * document is checked again here (BillAccess). A copy needs
 * `sales.reprint` at the document's branch or counter.
 */
final class BillsController extends Controller
{
    /** At most this many customers answer a lookup. */
    private const CUSTOMERS = 10;

    /** At most this many shifts are offered as a filter. */
    private const SHIFTS = 100;

    public function __construct(
        private readonly BillAccess $access,
        private readonly BillList $list,
        private readonly BillView $view,
        private readonly BillCopies $copies,
        private readonly ItemAccess $items,
        private readonly PendingCounterBills $pending,
    ) {}

    public function invoices(Request $request, #[CurrentUser] User $user): Response
    {
        return $this->listPage($request, $user, true);
    }

    public function creditNotes(Request $request, #[CurrentUser] User $user): Response
    {
        return $this->listPage($request, $user, false);
    }

    public function invoice(#[CurrentUser] User $user, string $invoice): Response
    {
        // Found once the tenant is set, not by route binding (row-level security).
        $found = SalesInvoice::query()->findOrFail($invoice);
        [$branch, $counter] = $this->place($user, $found);

        return Inertia::render('bills/invoice', [
            'document' => $this->view->invoice($user, $found, $branch, $counter, $this->items->canSeeCost($user)),
        ]);
    }

    public function creditNote(#[CurrentUser] User $user, string $note): Response
    {
        $found = SalesCreditNote::query()->findOrFail($note);
        [$branch, $counter] = $this->place($user, $found);

        return Inertia::render('bills/credit-note', [
            'document' => $this->view->creditNote($user, $found, $branch, $counter),
        ]);
    }

    /** Records a copy of a bill about to print, and answers the time it was recorded. */
    public function invoiceCopy(Request $request, #[CurrentUser] User $user, string $invoice): JsonResponse
    {
        $found = SalesInvoice::query()->with('lines:id,tenant_id,invoice_id,tax_kind')->findOrFail($invoice);
        $kinds = array_values($found->lines->map(fn (SalesInvoiceLine $line): string => $line->tax_kind)->all());

        return $this->copy($request, $user, $found, DocumentKind::of($kinds));
    }

    public function creditNoteCopy(Request $request, #[CurrentUser] User $user, string $note): JsonResponse
    {
        return $this->copy($request, $user, SalesCreditNote::query()->findOrFail($note), 'credit_note');
    }

    /**
     * Customers to filter by, as the counter's picker finds them: `=` on a
     * phone number or a GSTIN, sent in the body so the number stays out of
     * URLs and access logs. The list's URL then carries the party's ID only.
     */
    public function customers(Request $request, PartyAccess $parties): JsonResponse
    {
        $input = $request->validate(['q' => ['required', 'string', 'max:30']]);
        /** @var User $user */
        $user = $request->user();
        $search = trim((string) $input['q']);
        $phone = Phone::normalise($search);
        $gstin = strtoupper((string) preg_replace('/\s+/', '', $search));
        $gstin = preg_match('/^[0-9]{2}[0-9A-Z]{13}$/', $gstin) === 1 ? $gstin : null;

        if ($phone === null && $gstin === null) {
            return response()->json(['errors' => ['q' => __('Type a 10-digit phone number or a 15-character GSTIN.')]], 422);
        }

        $full = $parties->canManage($user);
        // Archived customers too: their bills are still listed.
        $found = Party::query()
            ->where('is_customer', true)
            ->where(fn ($query) => $phone !== null ? $query->where('phone', $phone) : $query->where('gstin', $gstin))
            ->orderByDesc('id')
            ->limit(self::CUSTOMERS)
            ->get(['id', 'name', 'gstin', 'phone', 'archived_at']);

        return response()->json(['customers' => array_values($found->map(fn (Party $party): array => [
            'id' => $party->id,
            'name' => $party->name,
            'gstin' => $party->gstin,
            'phone' => $party->phone === null ? null : ($full ? Phone::display($party->phone) : Phone::mask($party->phone)),
            'archived' => $party->archived_at !== null,
        ])->all())]);
    }

    private function listPage(Request $request, User $user, bool $invoices): Response
    {
        // A list is a GET: a refused filter can't redirect back to a form
        // that was never posted. The list drops it and shows the refusal
        // under its field instead, as list.refused.
        $validator = Validator::make($request->query(), [
            'branch' => ['nullable', 'uuid'],
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d'],
            'counter' => ['nullable', 'uuid'],
            'shift' => ['nullable', 'uuid'],
            'kind' => ['nullable', Rule::in($invoices ? BillList::INVOICE_KINDS : BillList::NOTE_KINDS)],
            'mode' => ['nullable', Rule::in(BillList::MODES)],
            'customer' => ['nullable', 'uuid'],
            'flag' => ['nullable', Rule::in($invoices ? BillList::INVOICE_FLAGS : BillList::NOTE_FLAGS)],
            'after' => ['nullable', 'string', 'max:80'],
        ]);
        /** @var array<string, mixed> $input */
        $input = $validator->valid();
        $refused = array_map(fn (array $messages): string => (string) $messages[0], $validator->errors()->messages());
        $branches = $this->access->branches($user);
        $wanted = isset($input['branch']) ? strtolower((string) $input['branch']) : null;
        $branch = $wanted !== null ? $branches->firstWhere('id', $wanted) : $branches->first();

        // Not a branch the user may see, or not a branch at all. A bad page
        // cursor starts again from the first page, unremarked.
        abort_if(isset($refused['branch']) || ($wanted !== null && $branch === null), 404);
        unset($refused['after']);

        $props = [
            'branches' => array_values($branches->map(fn (Branch $one): array => ['id' => $one->id, 'name' => $one->name])->all()),
            'list' => $branch instanceof Branch ? [...$this->listOf($user, $branch, $input, $invoices), 'refused' => $refused === [] ? (object) [] : $refused] : null,
        ];

        // Page names stay literal, for InertiaPagesTest.
        return $invoices ? Inertia::render('bills/index', $props) : Inertia::render('bills/credit-notes', $props);
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    private function listOf(User $user, Branch $branch, array $input, bool $invoices): array
    {
        $counters = Counter::query()->where('branch_id', $branch->id)->orderBy('name')->get(['id', 'tenant_id', 'branch_id', 'name', 'code', 'kind', 'archived_at']);
        $counterIds = $this->access->counterIds($user, $branch, $counters);
        $visible = $counterIds === null ? $counters : $counters->whereIn('id', $counterIds)->values();
        $id = fn (string $key): ?string => isset($input[$key]) ? strtolower((string) $input[$key]) : null;
        $counter = $id('counter');
        $shiftId = $id('shift');

        abort_if($counter !== null && ! $visible->contains('id', $counter), 404);

        $today = TaxRates::today()->toDateString();
        $from = isset($input['from']) ? (string) $input['from'] : null;
        $to = isset($input['to']) ? (string) $input['to'] : null;

        if ($shiftId !== null) {
            $shift = CounterShift::query()->where('branch_id', $branch->id)->whereIn('counter_id', $visible->pluck('id')->all())->find($shiftId);

            abort_if($shift === null, 404);

            // From the shift's day to its close (or today), unless dates were chosen.
            $from ??= $shift->business_date->toDateString();
            $to ??= ShiftClose::query()->where('shift_id', $shift->id)->first(['closed_on'])?->closed_on->toDateString() ?? $today;
        }

        $from ??= $to ?? $today;
        $to ??= max($from, $today);

        if ($to < $from) {
            [$from, $to] = [$to, $from];
        }

        $seeCost = $this->items->canSeeCost($user);
        $flag = isset($input['flag']) ? (string) $input['flag'] : null;
        $filters = new BillFilters(
            $branch,
            $counterIds,
            $from,
            $to,
            $counter,
            $shiftId,
            isset($input['kind']) ? (string) $input['kind'] : null,
            isset($input['mode']) ? (string) $input['mode'] : null,
            $id('customer'),
            $flag,
        );
        $after = BillList::cursor(isset($input['after']) ? (string) $input['after'] : null);
        $found = $invoices ? $this->list->invoices($filters, $after, $seeCost) : $this->list->creditNotes($filters, $after);
        $customer = $filters->customer === null ? null : Party::query()->find($filters->customer, ['id', 'name', 'gstin']);
        $company = $branch->company;
        $pending = $company === null ? null : $this->pending->forCompany($company);

        return [
            'branch_id' => $branch->id,
            'filters' => [
                'from' => $from,
                'to' => $to,
                'counter' => $counter,
                'shift' => $shiftId,
                'kind' => $filters->kind,
                'mode' => $filters->mode,
                'customer' => $filters->customer,
                'flag' => $flag,
            ],
            'counters' => array_values($visible->map(fn (Counter $one): array => ['id' => $one->id, 'name' => $one->name])->all()),
            'shifts' => $this->shifts($branch, $visible, $from, $to),
            'customer' => $customer === null ? null : ['id' => $customer->id, 'name' => $customer->name, 'gstin' => $customer->gstin],
            'see_cost' => $seeCost,
            'rows' => $found['rows'],
            'next' => $found['next'],
            'first' => $after === null,
            'count' => $found['count'],
            'total_paise' => $found['total_paise'],
            'counter_bills' => $pending === null ? null : [...$pending, 'held_link' => Gate::forUser($user)->allows('devices.manage')],
        ];
    }

    /**
     * The shifts at the visible counters that began in the dates shown,
     * newest first, with who opened each. Two queries.
     *
     * @param  Collection<int, Counter>  $counters
     * @return list<array{id: string, counter_id: string, business_date: string, opened_at: string, opened_by: string}>
     */
    private function shifts(Branch $branch, Collection $counters, string $from, string $to): array
    {
        $shifts = CounterShift::query()->where('branch_id', $branch->id)
            ->where('business_date', '>=', $from)->where('business_date', '<=', $to)
            ->whereIn('counter_id', $counters->pluck('id')->all())
            ->orderByDesc('opened_at')->limit(self::SHIFTS)
            ->get(['id', 'counter_id', 'business_date', 'opened_by', 'opened_at']);
        $names = User::query()->whereIn('id', $shifts->pluck('opened_by')->unique()->values()->all())->pluck('name', 'id');

        return array_values($shifts->map(fn (CounterShift $shift): array => [
            'id' => $shift->id,
            'counter_id' => $shift->counter_id,
            'business_date' => $shift->business_date->toDateString(),
            'opened_at' => $shift->opened_at->toIso8601String(),
            'opened_by' => (string) ($names[$shift->opened_by] ?? ''),
        ])->all());
    }

    /**
     * The document's branch and counter, once $user may see it there.
     *
     * @return array{0: Branch, 1: Counter}
     */
    private function place(User $user, SalesInvoice|SalesCreditNote $document): array
    {
        $branch = Branch::query()->with('company')->findOrFail($document->branch_id);
        $counter = Counter::query()->findOrFail($document->counter_id);

        abort_unless($this->access->allows($user, BillAccess::VIEW, $branch, $counter), 403);

        return [$branch, $counter];
    }

    private function copy(Request $request, User $user, SalesInvoice|SalesCreditNote $document, string $kind): JsonResponse
    {
        $input = $request->validate([
            'copy' => ['required', 'string', 'max:30'],
            'paper' => ['required', 'string', 'max:10'],
        ]);
        $branch = Branch::query()->findOrFail($document->branch_id);
        $counter = Counter::query()->findOrFail($document->counter_id);

        abort_unless($this->access->allows($user, BillAccess::REPRINT, $branch, $counter), 403);

        try {
            $at = $this->copies->record($user, $document, $kind, (string) $input['copy'], (string) $input['paper']);
        } catch (FieldErrors $refused) {
            return response()->json(['errors' => $refused->errors], 422);
        }

        return response()->json(['printed_at' => $at->toIso8601String(), 'printed' => $this->copies->printed($document)]);
    }
}
