<?php

declare(strict_types=1);

namespace App\Shifts;

use App\Accounting\VoucherFlags;
use App\Models\Account;
use App\Models\ClearedBill;
use App\Models\CounterShift;
use App\Models\DeviceShiftSettlement;
use App\Models\ShiftApproval;
use App\Models\ShiftCashMove;
use App\Models\ShiftCashMoveDecision;
use App\Models\ShiftCashMoveHold;
use App\Models\ShiftClose;
use App\Models\ShiftCount;
use App\Models\ShiftHandover;
use App\Models\User;
use App\Models\Voucher;
use App\Settings\Settings;
use App\Tax\TaxRates;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\Eloquent\Collection;
use LogicException;

/**
 * A shift's report (ADR 0042 amendment, S5-2): the X report while it is
 * open, the Z report once closed. Built from the books and the shift's own
 * rows only, so it agrees with what the close expected: handovers; bills,
 * credit notes, exchanges and cleared bills; totals by mode; cash moves by
 * reason; expected, counted and the difference; the approval; and what was
 * posted to the shift after its close. Never a customer or a bill's lines.
 * A fixed number of queries, whatever the shift's size.
 */
final readonly class ShiftReport
{
    /** Payment modes shown, in order. Exchange is set against its note, so it isn't one. */
    public const MODES = ['cash', 'upi', 'card', 'credit'];

    public function __construct(
        private ShiftFigures $figures,
        private DatabaseManager $db,
        private Settings $settings,
        private DeviceShiftSettling $settling,
        private OwnerCash $ownerCash,
        private VoucherFlags $flags,
    ) {}

    /** @return array<string, mixed> */
    public function of(CounterShift $shift): array
    {
        $shift->loadMissing('counter.branch.company');
        $counter = $shift->counter;
        $company = $counter->branch->company ?? throw new LogicException('A branch belongs to a company.');
        $totals = $this->figures->of($shift);
        $close = ShiftClose::query()->where('shift_id', $shift->id)->first();
        $approval = $close === null ? null : ShiftApproval::query()->where('shift_id', $shift->id)->first();
        $device = $shift->source === CounterShift::SOURCE_DEVICE;
        $settlement = $device && $close !== null ? DeviceShiftSettlement::query()->where('shift_id', $shift->id)->first() : null;
        $waiting = $device && $close !== null && $settlement === null ? ($this->settling->waiting([$shift->id])[$shift->id] ?? 0) : 0;
        $counts = $close === null ? collect() : ShiftCount::query()->whereIn('id', array_values(array_filter([$close->count_id, $approval?->count_id])))->get()->keyBy('id');
        $handovers = ShiftHandover::query()->where('shift_id', $shift->id)->orderBy('handed_at')->orderBy('id')->get();
        $moves = ShiftCashMove::query()->where('shift_id', $shift->id)->orderBy('moved_at')->orderBy('id')->get();
        $cleared = ClearedBill::query()->where('shift_id', $shift->id)
            ->selectRaw('count(*) AS bills, coalesce(sum(total_paise), 0) AS total, coalesce(sum(line_count), 0) AS lines, coalesce(max(line_count), 0) AS most')
            ->toBase()->first();
        $extra = $this->documentExtras($shift);
        // After the close as the server knows it: a web close's own time, a
        // device shift's settlement (its bills and notes have posted by then;
        // the close's time is the device's clock).
        $cutoff = $device ? $settlement?->settled_at : $close?->closed_at;
        $after = $cutoff === null ? [] : $this->postedAfter($shift, $close->voucher_id ?? $settlement?->voucher_id, $cutoff, $approval);

        $userIds = array_values(array_unique(array_filter([
            $shift->opened_by,
            $close?->closed_by,
            $approval?->approved_by,
            ...$handovers->pluck('from_user')->all(),
            ...$handovers->pluck('to_user')->all(),
            ...$moves->pluck('created_by')->all(),
        ])));
        $names = User::query()->whereIn('id', $userIds)->pluck('name', 'id');
        $accounts = Account::query()->whereIn('id', $moves->pluck('account_id')->filter()->unique()->values()->all())->get()->keyBy('id');
        // A held pay-out (S7b-3b): its hold, and the voucher its decision posted.
        $holds = ShiftCashMoveHold::query()->whereIn('move_id', $moves->pluck('id')->all())->get()->keyBy('move_id');
        $decisions = $holds->isEmpty() ? collect() : ShiftCashMoveDecision::query()->whereIn('hold_id', $holds->pluck('id')->all())->get()->keyBy('hold_id');
        $moveVoucher = function (ShiftCashMove $move) use ($holds, $decisions): ?string {
            $hold = $holds->get($move->id);

            return $move->voucher_id ?? ($hold === null ? null : $decisions->get($hold->id)?->voucher_id);
        };
        $moveVouchers = array_values(array_filter($moves->map($moveVoucher)->all()));
        $moveFlags = $this->flags->forVouchers($moveVouchers);
        $voucherIds = array_values(array_filter([$close?->voucher_id, $settlement?->voucher_id, $approval?->voucher_id, ...$moveVouchers]));
        $numbers = $voucherIds === [] ? collect() : Voucher::query()->whereIn('id', $voucherIds)->pluck('number', 'id');
        $name = fn (?string $id): string => $id === null ? '' : (string) ($names[$id] ?? '');
        $number = fn (?string $id): ?string => $id === null ? null : (isset($numbers[$id]) ? (string) $numbers[$id] : null);

        $corrected = $moves->pluck('corrects_id')->filter()->all();
        $standing = $moves->filter(fn (ShiftCashMove $move): bool => $move->corrects_id === null && ! in_array($move->id, $corrected, true));
        $byReason = [];

        foreach ($standing as $move) {
            $key = $move->reason.'|'.($move->account_id ?? '');
            $byReason[$key] ??= [
                'reason' => $move->reason,
                'account' => $move->account_id === null ? null : ($accounts->get($move->account_id)?->shownName() ?? ''),
                'in_paise' => 0,
                'out_paise' => 0,
            ];
            $byReason[$key][$move->direction === ShiftCashMove::IN ? 'in_paise' : 'out_paise'] += $move->amount_paise;
        }

        /** @var ShiftCount|null $closed */
        $closed = $close === null ? null : $counts->get($close->count_id);
        /** @var ShiftCount|null $approved */
        $approved = $approval === null ? null : $counts->get($approval->count_id);
        $final = $approved ?? $closed;

        return [
            'final' => $close !== null,
            'company' => ['name' => $company->name, 'gstin' => $company->gstin],
            'branch' => $counter->branch->name,
            'counter' => $counter->name,
            // The roll it prints on: 58mm or 80mm; a4 or a5 prints the page copy.
            'paper' => (string) $this->settings->get('printing.paper', $counter),
            'business_date' => $shift->business_date->toDateString(),
            'opened_at' => $shift->opened_at->toIso8601String(),
            'opened_by' => $name($shift->opened_by),
            'closed_at' => $close?->closed_at->toIso8601String(),
            'closed_by' => $close === null ? null : $name($close->closed_by),
            'printed_at' => CarbonImmutable::now()->toIso8601String(),
            'float_paise' => $shift->float_paise,
            'handovers' => array_values($handovers->map(fn (ShiftHandover $handover): array => [
                'from' => $name($handover->from_user),
                'to' => $name($handover->to_user),
                'at' => $handover->handed_at->toIso8601String(),
                'counted_paise' => $handover->counted_cash_paise,
                'expected_paise' => $handover->expected_cash_paise,
            ])->all()),
            'bills' => ['count' => $totals->billCount, 'total_paise' => $totals->billsPaise, 'discount_paise' => $extra['discount']],
            'credit_notes' => ['count' => $totals->noteCount, 'total_paise' => $totals->notesPaise],
            'exchanges' => ['count' => $totals->exchangeCount, 'paid_paise' => $extra['exchange_paid'], 'refunded_paise' => $extra['exchange_refunded']],
            // A cleared bill with many lines is worth a look: the most on one is shown.
            'cleared' => ['count' => (int) ($cleared->bills ?? 0), 'total_paise' => (int) ($cleared->total ?? 0), 'lines' => (int) ($cleared->lines ?? 0), 'most_lines' => (int) ($cleared->most ?? 0)],
            'modes' => array_map(fn (string $mode): array => [
                'mode' => $mode,
                'taken_paise' => $totals->paid($mode),
                'refunded_paise' => $totals->refunded($mode),
            ], self::MODES),
            'moves' => array_values($moves->map(fn (ShiftCashMove $move): array => [
                'id' => $move->id,
                'reason' => $move->reason,
                'direction' => $move->direction,
                'amount_paise' => $move->amount_paise,
                'note' => $move->note,
                'account' => $move->account_id === null ? null : ($accounts->get($move->account_id)?->shownName() ?? ''),
                'voucher' => $number($moveVoucher($move)),
                'by' => $name($move->created_by),
                'at' => $move->moved_at->toIso8601String(),
                // The day in India it was recorded: the Act its flags cite (ADR 0044 D1).
                'day' => TaxRates::day($move->moved_at),
                'corrects_id' => $move->corrects_id,
                // S7b-3b: a counter app's pay-out the server holds, and the voucher's flags.
                'held' => ($hold = $holds->get($move->id)) !== null && ! $decisions->has($hold->id) ? $hold->reason : null,
                'flags' => self::flagNames($moveFlags[$moveVoucher($move) ?? ''] ?? []),
            ])->all()),
            // A company's owners are directors: their cash is a loan (S7b-3b).
            'by_directors' => $this->ownerCash->byDirectors($company),
            'cashiers' => $this->byCashier($shift, $moves, $names),
            'move_totals' => array_values($byReason),
            // The close's own figures once closed: a later posting never changes them.
            'expected' => $final === null ? [
                'cash_paise' => $totals->expectedCashPaise(),
                'upi_paise' => $totals->expectedUpiPaise(),
                'card_paise' => $totals->expectedCardPaise(),
                'credit_paise' => $totals->creditPaise(),
            ] : [
                'cash_paise' => $final->expected_cash_paise,
                'upi_paise' => $final->expected_upi_paise,
                'card_paise' => $final->expected_card_paise,
                'credit_paise' => $final->credit_paise,
            ],
            'count' => $final === null ? null : [
                'cash_paise' => $final->cash_paise,
                'upi_paise' => $final->upi_paise,
                'card_paise' => $final->card_paise,
                'difference_paise' => $final->difference_paise,
                'blind' => $closed !== null && $closed->blind,
            ],
            'close' => $close === null ? null : [
                'needs_approval' => $close->needs_approval,
                'tolerance_paise' => $close->tolerance_paise,
                'voucher' => $number($close->voucher_id ?? $settlement?->voucher_id),
                'counted_paise' => $closed?->cash_paise,
            ],
            'approval' => $approval === null ? null : [
                'by' => $name($approval->approved_by),
                'at' => $approval->approved_at->toIso8601String(),
                'self_approved' => $approval->self_approved,
                'recounted' => $approval->count_id !== $close->count_id,
                'voucher' => $number($approval->voucher_id),
            ],
            'after_close' => $after,
            // A counter app's shift (S7b-3a): provisional until its difference has
            // posted, waiting for its bills and notes; and the server's own
            // expected figures once settled, when they differ from the device's.
            'device' => ! $device ? null : [
                'provisional' => $close !== null && ($settlement === null || ($close->needs_approval && $approval === null)),
                'waiting_bills' => $waiting,
                'server_expected' => $settlement === null || ! $settlement->expected_differs ? null : [
                    'cash_paise' => $settlement->server_expected_cash_paise,
                    'upi_paise' => $settlement->server_expected_upi_paise,
                    'card_paise' => $settlement->server_expected_card_paise,
                ],
            ],
        ];
    }

    /**
     * A voucher's flag names, in a fixed order.
     *
     * @param  list<array{flag: string}>  $flags
     * @return list<string>
     */
    private static function flagNames(array $flags): array
    {
        $names = array_map(fn (array $flag): string => $flag['flag'], $flags);
        sort($names);

        return $names;
    }

    /**
     * The shift by cashier (S7b-3b): each one's posted bills and credit
     * notes (who billed: cashier_id, else whoever saved it), the cash they
     * took less what they refunded, and the cash moves they recorded. One
     * query for the documents; the moves are already loaded.
     *
     * @param  Collection<int, ShiftCashMove>  $moves
     * @param  \Illuminate\Support\Collection<array-key, mixed>  $names  user ID => name
     * @return list<array{name: string, bills: int, bills_paise: int, notes: int, notes_paise: int, cash_paise: int, moved_in_paise: int, moved_out_paise: int}>
     */
    private function byCashier(CounterShift $shift, Collection $moves, \Illuminate\Support\Collection $names): array
    {
        $rows = $this->db->connection()->select(<<<'SQL'
            SELECT who, sum(bills) AS bills, sum(bills_paise) AS bills_paise, sum(notes) AS notes, sum(notes_paise) AS notes_paise, sum(cash_paise) AS cash_paise
            FROM (
                SELECT coalesce(i.cashier_id, i.created_by)::text AS who, 1 AS bills, i.total_paise AS bills_paise, 0 AS notes, 0 AS notes_paise,
                    (SELECT coalesce(sum(p.amount_paise), 0) FROM public.sales_invoice_payments p WHERE p.tenant_id = i.tenant_id AND p.invoice_id = i.id AND p.mode = 'cash') AS cash_paise
                FROM public.sales_invoices i WHERE i.shift_id = :billed
                UNION ALL
                SELECT coalesce(n.cashier_id, n.created_by)::text, 0, 0, 1, n.total_paise,
                    -(SELECT coalesce(sum(r.amount_paise), 0) FROM public.sales_credit_note_refunds r WHERE r.tenant_id = n.tenant_id AND r.credit_note_id = n.id AND r.mode = 'cash')
                FROM public.sales_credit_notes n WHERE n.shift_id = :returned
            ) documents
            GROUP BY who
            SQL, ['billed' => $shift->id, 'returned' => $shift->id]);

        $by = [];

        foreach ($rows as $row) {
            $who = is_string($row->who ?? null) ? $row->who : '';
            $by[$who] = ['bills' => (int) $row->bills, 'bills_paise' => (int) $row->bills_paise, 'notes' => (int) $row->notes, 'notes_paise' => (int) $row->notes_paise, 'cash_paise' => (int) $row->cash_paise, 'moved_in_paise' => 0, 'moved_out_paise' => 0];
        }

        foreach ($moves as $move) {
            $by[$move->created_by] ??= ['bills' => 0, 'bills_paise' => 0, 'notes' => 0, 'notes_paise' => 0, 'cash_paise' => 0, 'moved_in_paise' => 0, 'moved_out_paise' => 0];
            $by[$move->created_by][$move->direction === ShiftCashMove::IN ? 'moved_in_paise' : 'moved_out_paise'] += $move->amount_paise;
        }

        $missing = array_values(array_diff(array_keys($by), array_map('strval', $names->keys()->all())));
        $names = $missing === [] ? $names : $names->merge(User::query()->whereIn('id', $missing)->pluck('name', 'id'));
        $list = [];

        foreach ($by as $who => $figures) {
            $list[] = ['name' => (string) ($names[$who] ?? ''), ...$figures];
        }

        usort($list, fn (array $a, array $b): int => strcmp($a['name'], $b['name']));

        return $list;
    }

    /**
     * Discounts on the shift's posted bills, and what exchanges took or
     * refunded beyond the goods set against each other. One query.
     *
     * @return array{discount: int, exchange_paid: int, exchange_refunded: int}
     */
    private function documentExtras(CounterShift $shift): array
    {
        $row = $this->db->connection()->selectOne(<<<'SQL'
            SELECT
                (SELECT coalesce(sum(i.discount_paise), 0) FROM public.sales_invoices i WHERE i.shift_id = :billed
                    AND EXISTS (SELECT 1 FROM public.vouchers v WHERE v.company_id = i.company_id AND v.source_type = 'sales_invoice' AND v.source_id = i.id AND v.action = 'post')) AS discount,
                (SELECT coalesce(sum(p.amount_paise), 0) FROM public.sales_invoice_payments p
                    JOIN public.sales_invoices i ON i.tenant_id = p.tenant_id AND i.id = p.invoice_id
                    WHERE i.shift_id = :paid AND p.mode <> 'exchange'
                      AND EXISTS (SELECT 1 FROM public.sales_invoice_payments x WHERE x.tenant_id = i.tenant_id AND x.invoice_id = i.id AND x.mode = 'exchange')) AS exchange_paid,
                (SELECT coalesce(sum(r.amount_paise), 0) FROM public.sales_credit_note_refunds r
                    JOIN public.sales_credit_notes n ON n.tenant_id = r.tenant_id AND n.id = r.credit_note_id
                    WHERE n.shift_id = :refunded AND r.mode <> 'exchange'
                      AND EXISTS (SELECT 1 FROM public.sales_credit_note_refunds x WHERE x.tenant_id = n.tenant_id AND x.credit_note_id = n.id AND x.mode = 'exchange')) AS exchange_refunded
            SQL, ['billed' => $shift->id, 'paid' => $shift->id, 'refunded' => $shift->id]);

        return [
            'discount' => (int) ($row->discount ?? 0),
            'exchange_paid' => (int) ($row->exchange_paid ?? 0),
            'exchange_refunded' => (int) ($row->exchange_refunded ?? 0),
        ];
    }

    /**
     * Vouchers of the shift's documents and moves written after $cutoff,
     * other than the difference (the close's or the approval's, shown with
     * them): a held pay-out an Admin decided (S7b-3b), say. Each at its
     * document's own amount (a sale's total, not its voucher's, which counts
     * the cost of goods too). One query.
     *
     * @return list<array{number: string, kind: string, posting_date: string, amount_paise: int}>
     */
    private function postedAfter(CounterShift $shift, ?string $closeVoucherId, CarbonInterface $cutoff, ?ShiftApproval $approval): array
    {
        $rows = $this->db->connection()->select(<<<'SQL'
            SELECT v.number, v.kind, v.posting_date,
                   CASE v.source_type
                       WHEN 'sales_invoice' THEN (SELECT i.total_paise FROM public.sales_invoices i WHERE i.id = v.source_id)
                       WHEN 'sales_credit_note' THEN (SELECT n.total_paise FROM public.sales_credit_notes n WHERE n.id = v.source_id)
                       WHEN 'shift_cash_move' THEN (SELECT m.amount_paise FROM public.shift_cash_moves m WHERE m.id = v.source_id)
                       ELSE v.total_paise
                   END AS amount
            FROM public.vouchers v
            WHERE v.company_id = :company
              AND v.created_at > :closed
              AND v.id IS DISTINCT FROM :own
              AND v.id IS DISTINCT FROM :approved
              AND (
                  (v.source_type = 'sales_invoice' AND v.source_id IN (SELECT i.id FROM public.sales_invoices i WHERE i.shift_id = :bills))
                  OR (v.source_type = 'sales_credit_note' AND v.source_id IN (SELECT n.id FROM public.sales_credit_notes n WHERE n.shift_id = :notes))
                  OR (v.source_type = 'shift_cash_move' AND v.source_id IN (SELECT m.id FROM public.shift_cash_moves m WHERE m.shift_id = :moves))
                  OR (v.source_type = 'counter_shift' AND v.source_id = :shift)
              )
            ORDER BY v.created_at, v.id
            SQL, [
            'company' => $shift->company_id,
            'closed' => $cutoff->toIso8601String(),
            'own' => $closeVoucherId,
            'approved' => $approval?->voucher_id,
            'bills' => $shift->id,
            'notes' => $shift->id,
            'moves' => $shift->id,
            'shift' => $shift->id,
        ]);

        return array_values(array_map(function (object $row): array {
            $row = (array) $row;

            return [
                'number' => (string) $row['number'],
                'kind' => (string) $row['kind'],
                'posting_date' => substr((string) $row['posting_date'], 0, 10),
                'amount_paise' => (int) $row['amount'],
            ];
        }, $rows));
    }
}
