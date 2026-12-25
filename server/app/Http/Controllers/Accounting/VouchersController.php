<?php

declare(strict_types=1);

namespace App\Http\Controllers\Accounting;

use App\Accounting\AccountingAccess;
use App\Accounting\DraftLine;
use App\Accounting\FinancialYears;
use App\Accounting\PostingService;
use App\Accounting\VoucherDraft;
use App\Accounting\VoucherFlags;
use App\Http\Controllers\Controller;
use App\Items\ItemAccess;
use App\Masters\DefaultMasters;
use App\Models\Account;
use App\Models\Branch;
use App\Models\Company;
use App\Models\Counter;
use App\Models\Device;
use App\Models\GstState;
use App\Models\Party;
use App\Models\SalesCreditNote;
use App\Models\SalesInvoice;
use App\Models\StockAdjustment;
use App\Models\StockMove;
use App\Models\StockWriteDown;
use App\Models\User;
use App\Models\Voucher;
use App\Models\VoucherFlag;
use App\Models\VoucherLine;
use App\Parties\PartyList;
use App\Sales\BillAccess;
use App\Stock\Quantity;
use App\Support\Decimal;
use App\Support\FieldErrors;
use App\Support\Refusals;
use App\Support\Rupees;
use App\Tax\TaxRates;
use Closure;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Inertia\Response;
use InvalidArgumentException;

/**
 * Accounts → Vouchers (ADR 0031 §5): a company's posted vouchers, one
 * voucher with its lines, journals, opening balances and reversals.
 * Everything is posted by PostingService, which checks the permission at
 * the company again and refuses support access.
 */
final class VouchersController extends Controller
{
    public const PAGE = 50;

    public function __construct(
        private readonly PostingService $posting,
        private readonly FinancialYears $years,
        private readonly AccountingAccess $access,
    ) {}

    public function index(Request $request, #[CurrentUser] User $user): Response
    {
        $input = $request->validate([
            'company' => ['nullable', 'uuid'],
            'before' => ['nullable', 'uuid'],
        ]);
        $companies = $this->access->companies($user);
        $company = $this->access->pick($companies, isset($input['company']) ? (string) $input['company'] : null);

        return Inertia::render('accounting/vouchers', [
            'companies' => array_map(fn (Company $one): array => ['id' => $one->id, 'name' => $one->name], $companies),
            'book' => $company === null ? null : $this->page($user, $company, isset($input['before']) ? (string) $input['before'] : null),
        ]);
    }

    public function show(string $voucher, #[CurrentUser] User $user, ItemAccess $items, BillAccess $bills, VoucherFlags $voucherFlags): Response
    {
        // Found once the tenant is set, not by route binding (row-level security).
        $voucher = Voucher::query()->findOrFail($voucher);
        $company = Company::query()->findOrFail($voucher->company_id);
        abort_unless($this->access->can($user, 'accounts.view', $company), 403);

        $voucher->load([
            'lines.account:id,name,system_key', 'lines.party:id,name', 'reverses:id,number', 'reversal:id,number,reverses_voucher_id', 'poster:id,name',
            'stockMoves.godown:id,name,code', 'stockMoves.variant:id,item_id,options', 'stockMoves.variant.item:id,name,base_unit_id', 'stockMoves.variant.item.baseUnit:id,symbol,system_key',
        ]);
        // The states sale lines name (ADR 0040): one query.
        $states = GstState::query()->whereIn('code', $voucher->lines->pluck('place_of_supply')->filter()->unique()->values()->all())->pluck('name', 'code');
        // A line's value is its cost: only for those who may see it.
        $seeCost = $items->canSeeCost($user);
        // What it was flagged for review, each once; a missing or corrected cost only for those who may see cost.
        $flags = array_values(array_unique(array_column($voucherFlags->forVouchers([$voucher->id])[$voucher->id] ?? [], 'flag')));
        $flags = array_values(array_filter($flags, fn (string $flag): bool => $seeCost || ! in_array($flag, [VoucherFlag::SOLD_WITHOUT_COST, VoucherFlag::COST_CORRECTED], true)));
        // A credit note that reduces no GST (ADR 0041): its Sales returns lines say so.
        $gstNotReduced = $voucher->kind === 'sale_return' && in_array(VoucherFlag::GST_NOT_REDUCED, $flags, true);
        // Why stock was adjusted (ADR 0032): one query more, for those only.
        $adjustment = $voucher->kind === 'stock_adjustment'
            ? StockAdjustment::query()->where('voucher_id', $voucher->id)->first(['id', 'reason', 'note', 'itc_may_need_reversal'])
            : null;
        // A write-down run (ADR 0032, #121): its reason, and the run's other voucher.
        $writeDown = in_array($voucher->kind, ['stock_write_down', 'stock_write_back'], true)
            ? StockWriteDown::query()->where(fn ($query) => $query->where('voucher_id', $voucher->id)->orWhere('correction_voucher_id', $voucher->id))
                ->with(['voucher:id,number', 'correctionVoucher:id,number'])->first()
            : null;

        return Inertia::render('accounting/voucher', [
            'voucher' => [
                'id' => $voucher->id,
                'company_id' => $company->id,
                'company' => $company->name,
                'number' => $voucher->number,
                'kind' => $voucher->shownKind(),
                'document_date' => $voucher->document_date->toDateString(),
                'posting_date' => $voucher->posting_date->toDateString(),
                'reported_late' => $voucher->reported_late,
                'narration' => $voucher->narration,
                'total_paise' => $voucher->total_paise,
                'posted_by' => $voucher->poster?->name,
                // A counter app's posting (S7b): its device, counter and cashier.
                'posted_by_device' => $voucher->posted_by === null ? self::postedByDevice($voucher) : null,
                'posted_at' => $voucher->posted_at->toIso8601String(),
                // Its review flags (VoucherFlags), shown in the reader's language by the document date.
                'flags' => $flags,
                'reverses' => $voucher->reverses === null ? null : ['id' => $voucher->reverses->id, 'number' => $voucher->reverses->number],
                'reversal' => $voucher->reversal === null ? null : ['id' => $voucher->reversal->id, 'number' => $voucher->reversal->number],
                'lines' => $voucher->lines->map(fn (VoucherLine $line): array => [
                    'line_no' => $line->line_no,
                    'account_id' => $line->account_id,
                    'account' => $line->account->shownName(),
                    'party_id' => $line->party_id,
                    'party' => $line->party?->name,
                    'split' => self::split($line, $states, $gstNotReduced),
                    'debit_paise' => $line->debit_paise,
                    'credit_paise' => $line->credit_paise,
                ])->values()->all(),
                // The stock it moved (ADR 0032), in the item's base unit.
                'stock' => $voucher->stockMoves->map(fn (StockMove $move): array => [
                    'line_no' => $move->line_no,
                    'item' => $move->variant->item->name,
                    'variant' => $move->variant->options === [] ? null : implode(', ', array_values($move->variant->options)),
                    'godown' => $move->godown->shownName(),
                    'quantity' => str_starts_with($move->quantity, '-') ? '-'.Decimal::trim(substr($move->quantity, 1)) : Decimal::trim($move->quantity),
                    'unit' => DefaultMasters::shownSymbol($move->variant->item->baseUnit->system_key, $move->variant->item->baseUnit->symbol),
                    'per_unit' => DefaultMasters::shownPerSymbol($move->variant->item->baseUnit->system_key, $move->variant->item->baseUnit->symbol),
                    'value_paise' => $seeCost ? $move->value_paise : null,
                    // A value written down or back moves no quantity (ADR 0032, #121).
                    'value_only' => Quantity::toMilli($move->quantity) !== 0 ? null : ($move->value_paise < 0 ? 'down' : 'up'),
                ])->values()->all(),
                // The bill or credit note it posts, for those who may see it there (S8).
                'document' => self::document($voucher, $user, $bills),
                'write_down' => $writeDown === null ? null : [
                    'id' => $writeDown->id,
                    'kind' => $writeDown->kind,
                    'reason' => $writeDown->reason,
                    'as_on' => $writeDown->as_on->toDateString(),
                    'is_correction' => $writeDown->correction_voucher_id === $voucher->id,
                    'voucher' => ['id' => $writeDown->voucher->id, 'number' => $writeDown->voucher->number],
                    'correction' => $writeDown->correctionVoucher === null ? null : ['id' => $writeDown->correctionVoucher->id, 'number' => $writeDown->correctionVoucher->number],
                    // A write-down's write-backs, or the write-downs a write-back draws on (#121 part 2).
                    'linked' => $writeDown->linkedRuns()->map(fn (StockWriteDown $linked): array => ['id' => $linked->voucher->id, 'number' => $linked->voucher->number])->values()->all(),
                ],
                'adjustment' => $adjustment === null ? null : [
                    'reason' => $adjustment->reasonLabel(),
                    'note' => $adjustment->note,
                    'itc' => $adjustment->itc_may_need_reversal,
                ],
            ],
            // A sale is credited with a credit note, never reversed (ADR 0040), and a credit note isn't either (ADR 0041).
            'canReverse' => ! $voucher->isReversal() && ! in_array($voucher->kind, ['sale', 'sale_return', 'shift_difference', 'cash_payment', 'cash_receipt', 'stock_write_down', 'stock_write_back'], true) && $voucher->reversal === null && $this->access->can($user, 'vouchers.reverse', $company),
            'reverseDefaults' => self::reverseDefaults($voucher, $company),
        ]);
    }

    /**
     * What a sale's line is for, as GSTR-1 splits it (ADR 0040): a Sales
     * line by rate or kind, B2B or B2C, and place of supply ("5% · B2C ·
     * Madhya Pradesh (23)", "Exempt · B2C · …"), and a Sales returns line
     * so (ADR 0041), with "GST can't be reduced" on a financial credit
     * note; an output tax line by
     * rate ("5%"). Null for a line without these.
     *
     * @param  Collection<string, string>  $states
     */
    private static function split(VoucherLine $line, Collection $states, bool $gstNotReduced = false): ?string
    {
        if ($line->supply_type === null) {
            return null;
        }

        $parts = [match ($line->supply_type) {
            'taxable' => Decimal::trim((string) ($line->tax_rate ?? '0')).'%',
            'exempt' => (string) __('Exempt'),
            'nil_rated' => (string) __('Nil-rated'),
            'non_gst' => (string) __('Non-GST'),
            default => $line->supply_type,
        }];

        if (in_array($line->account->system_key, ['sales', 'sales_returns'], true)) {
            if ($line->supply_to !== null) {
                $parts[] = strtoupper($line->supply_to);
            }

            if ($line->place_of_supply !== null) {
                $parts[] = (string) __(':state (:code)', ['state' => $states[$line->place_of_supply] ?? $line->place_of_supply, 'code' => $line->place_of_supply]);
            }
        }

        if ($gstNotReduced && $line->account->system_key === 'sales_returns' && $line->supply_type === 'taxable') {
            $parts[] = (string) __('GST can’t be reduced');
        }

        return implode(' · ', $parts);
    }

    /**
     * A reversal belongs in the original's period, for GST too: dated the
     * day the original was posted. When that day is locked, "post on the
     * first open day" is ticked and the lock named: the reversal keeps the
     * date as its document_date, enters the books on the first open day and
     * is reported late, like a late bill.
     *
     * @return array{date: string, first_open_day: bool, locked_through: string|null}
     */
    private static function reverseDefaults(Voucher $voucher, Company $company): array
    {
        $posted = $voucher->posting_date->toDateString();
        $locked = $company->books_locked_through?->toDateString();

        if ($locked === null || $posted > $locked) {
            return ['date' => $posted, 'first_open_day' => false, 'locked_through' => null];
        }

        return ['date' => $posted, 'first_open_day' => true, 'locked_through' => $locked];
    }

    public function createJournal(Request $request, #[CurrentUser] User $user, PartyList $parties): Response
    {
        return $this->form($request, $user, $parties, 'journal');
    }

    public function createOpening(Request $request, #[CurrentUser] User $user, PartyList $parties): Response
    {
        return $this->form($request, $user, $parties, 'opening');
    }

    public function storeJournal(Request $request, #[CurrentUser] User $user): RedirectResponse
    {
        return $this->store($request, $user, 'journal');
    }

    public function storeOpening(Request $request, #[CurrentUser] User $user): RedirectResponse
    {
        return $this->store($request, $user, 'opening');
    }

    public function reverse(Request $request, string $voucher, #[CurrentUser] User $user): RedirectResponse
    {
        $voucher = Voucher::query()->findOrFail($voucher);
        $input = $request->validate([
            'date' => ['required', 'string', 'max:10'],
            'reason' => ['required', 'string', 'max:500'],
            'first_open_day' => ['nullable', 'boolean'],
        ]);

        return $this->attempt(
            fn (): Voucher => $this->posting->reverse($user, $voucher, (string) $input['date'], (string) $input['reason'], (bool) ($input['first_open_day'] ?? false)),
            __('Reversed.'),
            'reversal',
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function page(User $user, Company $company, ?string $before): array
    {
        $vouchers = Voucher::query()
            ->where('company_id', $company->id)
            ->when($before !== null, fn ($query) => $query->where('id', '<', $before))
            ->withExists('reversal')
            ->orderByDesc('id')
            ->limit(self::PAGE + 1)
            ->get(['id', 'number', 'kind', 'source_type', 'document_date', 'posting_date', 'reported_late', 'narration', 'total_paise']);

        $next = null;

        if ($vouchers->count() > self::PAGE) {
            $vouchers = $vouchers->take(self::PAGE);
            $next = $vouchers->last()?->id;
        }

        return [
            'company_id' => $company->id,
            'vouchers' => $vouchers->map(fn (Voucher $voucher): array => [
                'id' => $voucher->id,
                'number' => $voucher->number,
                'kind' => $voucher->shownKind(),
                'document_date' => $voucher->document_date->toDateString(),
                'posting_date' => $voucher->posting_date->toDateString(),
                'reported_late' => $voucher->reported_late,
                'narration' => $voucher->narration,
                'total_paise' => $voucher->total_paise,
                'reversed' => (bool) $voucher->getAttribute('reversal_exists'),
            ])->values()->all(),
            'next' => $next,
            'first' => $before === null,
            'canPost' => $this->access->can($user, 'vouchers.post', $company),
        ];
    }

    private function form(Request $request, User $user, PartyList $parties, string $kind): Response
    {
        $input = $request->validate([
            'company' => ['nullable', 'uuid'],
            'party_search' => ['nullable', 'string', 'max:60'],
            'party_kind' => ['nullable', 'in:customer,supplier'],
        ]);
        $companies = $this->access->companies($user, 'vouchers.post');
        $company = $this->access->pick($companies, isset($input['company']) ? (string) $input['company'] : null);
        $search = isset($input['party_search']) ? (string) $input['party_search'] : '';
        $partyKind = isset($input['party_kind']) ? (string) $input['party_kind'] : 'customer';

        return Inertia::render('accounting/voucher-form', [
            'kind' => $kind,
            'companies' => array_map(fn (Company $one): array => ['id' => $one->id, 'name' => $one->name], $companies),
            'book' => $company === null ? null : $this->formBook($company, $kind),
            // A new ID for each visit: sending the same entry twice posts it once.
            'entryId' => (string) Str::uuid7(),
            'partyLookup' => Inertia::optional(fn (): array => [
                'search' => $search,
                'kind' => $partyKind,
                'parties' => trim($search) === '' ? [] : $parties->page($search, $partyKind === 'supplier' ? 'supplier' : 'customer', null, false, null, 20)['parties']
                    ->map(fn (Party $party): array => ['id' => $party->id, 'name' => $party->name, 'gstin' => $party->gstin])
                    ->values()->all(),
            ]),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function formBook(Company $company, string $kind): array
    {
        $years = $this->years->years($company);
        $accounts = Account::query()
            ->with('group:id,name,nature,system_key')
            ->where('company_id', $company->id)
            ->whereNull('archived_at')
            ->orderBy('name')
            ->get(['id', 'group_id', 'name', 'system_key']);

        if ($kind === 'opening') {
            // Opening stock comes from the stock ledger (ADR 0032), not from here.
            $accounts = $accounts->filter(fn (Account $account): bool => ! in_array($account->system_key, ['opening_difference', 'stock'], true)
                && in_array($account->group->nature, ['asset', 'liability'], true));
        } else {
            // Stock changes only with the stock ledger, and the opening
            // difference only with the opening entries (ADR 0032).
            $accounts = $accounts->filter(fn (Account $account): bool => ! in_array($account->system_key, ['opening_difference', 'stock'], true));
        }

        return [
            'company_id' => $company->id,
            'begin_on' => $this->years->beginOf($years),
            'locked_through' => $company->books_locked_through?->toDateString(),
            'today' => TaxRates::today()->toDateString(),
            'has_postings' => PostingService::hasPostings($company),
            'accounts' => $accounts->map(fn (Account $account): array => [
                'id' => $account->id,
                'name' => $account->shownName(),
                'group' => $account->group->shownName(),
                'party' => match ($account->system_key) {
                    'customers' => 'customer',
                    'suppliers' => 'supplier',
                    default => null,
                },
            ])->sortBy('name', SORT_NATURAL | SORT_FLAG_CASE)->values()->all(),
        ];
    }

    private function store(Request $request, User $user, string $kind): RedirectResponse
    {
        $input = $request->validate([
            'company_id' => ['required', 'uuid'],
            'entry_id' => ['required', 'uuid'],
            'document_date' => [$kind === 'journal' ? 'required' : 'nullable', 'string', 'max:10'],
            'narration' => ['nullable', 'string', 'max:500'],
            'first_open_day' => ['nullable', 'boolean'],
            'lines' => ['required', 'array', 'min:1', 'max:'.PostingService::MAX_LINES],
            'lines.*.account_id' => ['nullable', 'string', 'max:36'],
            'lines.*.party_id' => ['nullable', 'string', 'max:36'],
            'lines.*.debit' => ['nullable', 'string', 'max:20'],
            'lines.*.credit' => ['nullable', 'string', 'max:20'],
        ]);
        $company = Company::query()->findOrFail((string) $input['company_id']);

        return $this->attempt(function () use ($input, $user, $company, $kind): Voucher {
            $narration = trim((string) ($input['narration'] ?? ''));

            return $this->posting->post($user, $company, new VoucherDraft(
                kind: $kind,
                sourceType: $kind === 'opening' ? 'opening_entry' : 'journal_entry',
                sourceId: (string) $input['entry_id'],
                documentDate: (string) ($input['document_date'] ?? ''),
                lines: $this->lines(is_array($input['lines']) ? array_values($input['lines']) : []),
                narration: $narration === '' ? null : $narration,
                postOnFirstOpenDay: (bool) ($input['first_open_day'] ?? false),
            ));
        }, $kind === 'opening' ? __('Opening balances posted.') : __('Journal posted.'), 'voucher');
    }

    /**
     * Amounts typed as rupees and paise; a line left empty is refused by
     * the service, by its place in the form.
     *
     * @param  list<mixed>  $rows
     * @return list<DraftLine>
     *
     * @throws FieldErrors
     */
    private function lines(array $rows): array
    {
        $refusals = new Refusals;
        $lines = [];

        foreach ($rows as $i => $row) {
            $row = is_array($row) ? $row : [];
            $amounts = [];

            foreach (['debit', 'credit'] as $side) {
                $text = trim((string) ($row[$side] ?? ''));
                $paise = $text === '' ? 0 : Rupees::toPaise($text);

                if ($paise === null) {
                    $refusals->add("lines.{$i}.{$side}", (string) __('Enter an amount in rupees, such as 1250.50.'));
                }

                $amounts[$side] = $paise ?? 0;
            }

            $party = trim((string) ($row['party_id'] ?? ''));
            $lines[] = new DraftLine(trim((string) ($row['account_id'] ?? '')), $amounts['debit'], $amounts['credit'], $party === '' ? null : $party);
        }

        $refusals->throwIfAny();

        return $lines;
    }

    /**
     * Posts, then shows the voucher. A refusal goes back to the form, each
     * reason by its field (AttemptsChanges, for a redirect elsewhere).
     *
     * @param  Closure(): Voucher  $change
     */
    private function attempt(Closure $change, string $done, string $formKey): RedirectResponse
    {
        try {
            $voucher = $change();
        } catch (FieldErrors $e) {
            return back()->withErrors($e->errors);
        } catch (AuthorizationException|InvalidArgumentException $e) {
            return back()->withErrors([$formKey => $e->getMessage()]);
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => $done]);

        return to_route('vouchers.show', $voucher);
    }

    /**
     * The device that posted a voucher nobody signed in posted, with its
     * counter and the cashier recorded on the document: a bill's or note's
     * cashier, a pay-out's (a reversal's: the correction's), a close's
     * closer. Null for the system's own postings. Three queries at most.
     *
     * @return array{device: string, counter: string, cashier: string|null}|null
     */
    private static function postedByDevice(Voucher $voucher): ?array
    {
        [$deviceId, $cashierId] = match ($voucher->source_type) {
            'sales_invoice', 'sales_credit_note' => (function () use ($voucher): array {
                $document = ($voucher->source_type === 'sales_invoice' ? SalesInvoice::query() : SalesCreditNote::query())
                    ->find($voucher->source_id, ['id', 'device_id', 'cashier_id']);

                return [$document?->device_id, $document?->cashier_id];
            })(),
            'shift_cash_move' => (function () use ($voucher): array {
                $row = DB::table('shift_cash_moves AS m')
                    ->join('counter_shifts AS s', 's.id', '=', 'm.shift_id')
                    ->leftJoin('shift_cash_moves AS fix', 'fix.corrects_id', '=', 'm.id')
                    ->where('m.id', $voucher->source_id)
                    ->first(['s.device_id', 'm.created_by', 'fix.created_by AS corrected_by']);

                return [$row->device_id ?? null, $voucher->reverses_voucher_id !== null ? ($row->corrected_by ?? $row->created_by ?? null) : ($row->created_by ?? null)];
            })(),
            'counter_shift' => (function () use ($voucher): array {
                $row = DB::table('counter_shifts AS s')
                    ->leftJoin('shift_closes AS c', 'c.shift_id', '=', 's.id')
                    ->where('s.id', $voucher->source_id)
                    ->first(['s.device_id', 'c.closed_by']);

                return [$row->device_id ?? null, $row->closed_by ?? null];
            })(),
            default => [null, null],
        };

        if (! is_string($deviceId)) {
            return null;
        }

        $device = Device::query()->with('counter:id,name')->find($deviceId, ['id', 'name', 'counter_id']);

        if ($device === null) {
            return null;
        }

        return [
            'device' => $device->name,
            'counter' => $device->counter === null ? '' : $device->counter->name,
            'cashier' => is_string($cashierId) ? User::query()->whereKey($cashierId)->value('name') : null,
        ];
    }

    /**
     * The bill or credit note a sale or return voucher posts, when $user
     * may see it at its branch or counter (ADR 0043). Three queries, on a
     * sale or return only.
     *
     * @return array{kind: 'invoice'|'credit_note', id: string, number: string}|null
     */
    private static function document(Voucher $voucher, User $user, BillAccess $bills): ?array
    {
        $found = match ($voucher->source_type) {
            'sales_invoice' => SalesInvoice::query()->find($voucher->source_id, ['id', 'number', 'branch_id', 'counter_id']),
            'sales_credit_note' => SalesCreditNote::query()->find($voucher->source_id, ['id', 'number', 'branch_id', 'counter_id']),
            default => null,
        };

        if ($found === null) {
            return null;
        }

        $branch = Branch::query()->find($found->branch_id);
        $counter = Counter::query()->find($found->counter_id);

        if ($branch === null || $counter === null || ! $bills->allows($user, BillAccess::VIEW, $branch, $counter)) {
            return null;
        }

        return ['kind' => $found instanceof SalesInvoice ? 'invoice' : 'credit_note', 'id' => $found->id, 'number' => $found->number];
    }
}
