<?php

declare(strict_types=1);

namespace App\Sales;

use App\Accounting\VoucherFlags;
use App\Models\User;
use App\Models\VoucherFlag;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * The back office's lists of bills and credit notes, per branch (ADR 0043,
 * S8). Newest first by document date, then ID; pages of PAGE, keyset on
 * both (the `(tenant_id, branch_id, document_date, id)` index). Every
 * filter is `=`, `IN` or a date range, or an EXISTS on the document's own
 * lines, payments, voucher or flags, each found by an index. A page costs
 * the same number of queries whatever it holds.
 *
 * A bill's kind isn't stored: it comes from its lines' tax kinds, by
 * DocumentKind::of's rule (tested against tests/Fixtures/document-kind.json).
 */
final readonly class BillList
{
    public const PAGE = 50;

    public const INVOICE_KINDS = [DocumentKind::TAX_INVOICE, DocumentKind::BILL_OF_SUPPLY, DocumentKind::INVOICE_CUM_BILL_OF_SUPPLY];

    /** A credit note's kind: it reduces GST, can't (after the s.34(2) cutoff), or is against a bill of supply. */
    public const NOTE_KINDS = ['gst_reduced', 'after_cutoff', 'no_gst', 'bill_of_supply'];

    public const MODES = ['cash', 'upi', 'card', 'credit', 'exchange'];

    /** Review flags on bills; a ₹0 cost only for those who may see costs. */
    public const INVOICE_FLAGS = ['any', 'reported_late', VoucherFlag::OVER_CREDIT_LIMIT, VoucherFlag::FIGURES_DIFFER, VoucherFlag::CASH_RECEIPT_LIMIT, VoucherFlag::SOLD_WITHOUT_COST];

    public const NOTE_FLAGS = ['any', 'reported_late', VoucherFlag::ITC_REVERSAL_PENDING, VoucherFlag::FIGURES_DIFFER];

    /** The flags a credit note's voucher may carry for review: a counter app's figures (ADR 0044). */
    public const NOTE_VOUCHER_FLAGS = [VoucherFlag::FIGURES_DIFFER];

    public function __construct(private VoucherFlags $flags) {}

    /**
     * The flags a bill's voucher may carry for review (ADR 0040, ADR 0044):
     * a ₹0 cost only for those who may see costs.
     *
     * @return list<string>
     */
    public static function invoiceFlags(bool $seeCost): array
    {
        return [VoucherFlag::OVER_CREDIT_LIMIT, VoucherFlag::FIGURES_DIFFER, VoucherFlag::CASH_RECEIPT_LIMIT, ...($seeCost ? [VoucherFlag::SOLD_WITHOUT_COST] : [])];
    }

    /**
     * @param  array{0: string, 1: string}|null  $after  the last row's date and ID
     * @return array{rows: list<array<string, mixed>>, next: string|null, count: int, total_paise: int}
     */
    public function invoices(BillFilters $filters, ?array $after, bool $seeCost): array
    {
        $base = $this->invoiceQuery($filters, $seeCost);
        $totals = (clone $base)->selectRaw('count(*) AS documents, coalesce(sum(si.total_paise), 0) AS total')->first();
        $found = $this->page($base, 'si', $after, ['si.id', 'si.number', 'si.document_date', 'si.issued_at', 'si.counter_id', 'si.cashier_id', 'si.buyer_name', 'si.buyer_gstin', 'si.total_paise']);
        $ids = array_column($found['rows'], 'id');
        $cashiers = self::cashiers($found['rows']);

        $payments = $ids === [] ? collect() : DB::table('sales_invoice_payments')->whereIn('invoice_id', $ids)
            ->orderBy('invoice_id')->orderBy('line_no')->get(['invoice_id', 'mode'])->groupBy('invoice_id');
        $kinds = $ids === [] ? collect() : DB::table('sales_invoice_lines')->whereIn('invoice_id', $ids)->groupBy('invoice_id')
            ->selectRaw("invoice_id, bool_or(tax_kind = 'taxable') AS taxed, bool_or(tax_kind <> 'taxable') AS untaxed")->get()->keyBy('invoice_id');
        $returns = $ids === [] ? collect() : DB::table('sales_credit_notes')->whereIn('invoice_id', $ids)->groupBy('invoice_id')
            ->selectRaw('invoice_id, sum(total_paise) AS returned')->get()->keyBy('invoice_id');
        [$vouchers, $flags] = $this->vouchers($filters, 'sales_invoice', $ids);

        $rows = array_map(function (array $row) use ($payments, $kinds, $returns, $vouchers, $flags, $seeCost, $cashiers): array {
            $modes = array_values(array_unique($payments->get($row['id'], collect())->pluck('mode')->all()));
            $kind = $kinds->get($row['id']);
            $returned = (int) ($returns->get($row['id'])->returned ?? 0);
            $voucher = $vouchers[$row['id']] ?? null;

            return [
                'id' => (string) $row['id'],
                'number' => (string) $row['number'],
                'document_date' => (string) $row['document_date'],
                'issued_at' => self::iso($row['issued_at']),
                'counter_id' => (string) $row['counter_id'],
                // Who billed (ADR 0044): the signed-in user, or a counter app's cashier.
                'cashier' => $cashiers[$row['cashier_id']] ?? null,
                'buyer_name' => $row['buyer_name'],
                'buyer_gstin' => $row['buyer_gstin'],
                'total_paise' => (int) $row['total_paise'],
                'kind' => match (true) {
                    $kind === null => null,
                    $kind->taxed && $kind->untaxed => DocumentKind::INVOICE_CUM_BILL_OF_SUPPLY,
                    (bool) $kind->taxed => DocumentKind::TAX_INVOICE,
                    default => DocumentKind::BILL_OF_SUPPLY,
                },
                'modes' => $modes,
                // The new bill of an exchange is paid partly by its credit note.
                'exchange' => in_array('exchange', $modes, true),
                'returned' => $returned === 0 ? 'none' : ($returned >= (int) $row['total_paise'] ? 'full' : 'part'),
                'flags' => self::reviewFlags($voucher, $flags, self::invoiceFlags($seeCost)),
            ];
        }, $found['rows']);

        return ['rows' => $rows, 'next' => $found['next'], 'count' => (int) ($totals->documents ?? 0), 'total_paise' => (int) ($totals->total ?? 0)];
    }

    /**
     * @param  array{0: string, 1: string}|null  $after
     * @return array{rows: list<array<string, mixed>>, next: string|null, count: int, total_paise: int}
     */
    public function creditNotes(BillFilters $filters, ?array $after): array
    {
        $base = $this->noteQuery($filters);
        $totals = (clone $base)->selectRaw('count(*) AS documents, coalesce(sum(cn.total_paise), 0) AS total')->first();
        $found = $this->page($base, 'cn', $after, ['cn.id', 'cn.number', 'cn.document_date', 'cn.issued_at', 'cn.counter_id', 'cn.cashier_id', 'cn.invoice_id', 'cn.buyer_name', 'cn.buyer_gstin', 'cn.total_paise', 'cn.taxable_paise', 'cn.gst_reduced', 'cn.after_cutoff', 'cn.awaits_recipient_reversal']);
        $ids = array_column($found['rows'], 'id');
        $cashiers = self::cashiers($found['rows']);

        $refunds = $ids === [] ? collect() : DB::table('sales_credit_note_refunds')->whereIn('credit_note_id', $ids)
            ->orderBy('credit_note_id')->orderBy('line_no')->get(['credit_note_id', 'mode'])->groupBy('credit_note_id');
        $originals = $ids === [] ? collect() : DB::table('sales_invoices')->whereIn('id', array_values(array_unique(array_column($found['rows'], 'invoice_id'))))->pluck('number', 'id');
        // The new bill each exchange's note was set against (ADR 0041 §9).
        $settled = $ids === [] ? collect() : DB::table('sales_invoice_payments as p')
            ->join('sales_invoices as si', fn ($join) => $join->on('si.tenant_id', '=', 'p.tenant_id')->on('si.id', '=', 'p.invoice_id'))
            ->whereIn('p.credit_note_id', $ids)->get(['p.credit_note_id', 'si.id', 'si.number'])->keyBy('credit_note_id');
        [$vouchers, $flags] = $this->vouchers($filters, 'sales_credit_note', $ids);

        $rows = array_map(function (array $row) use ($refunds, $originals, $settled, $vouchers, $flags, $cashiers): array {
            $voucher = $vouchers[$row['id']] ?? null;
            $bill = $settled->get($row['id']);
            $reviewFlags = self::reviewFlags($voucher, $flags, self::NOTE_VOUCHER_FLAGS);

            if ($row['awaits_recipient_reversal']) {
                $reviewFlags[] = ['flag' => VoucherFlag::ITC_REVERSAL_PENDING, 'corrected_on' => null];
            }

            return [
                'id' => (string) $row['id'],
                'number' => (string) $row['number'],
                'document_date' => (string) $row['document_date'],
                'issued_at' => self::iso($row['issued_at']),
                'counter_id' => (string) $row['counter_id'],
                'cashier' => $cashiers[$row['cashier_id']] ?? null,
                'invoice' => ['id' => (string) $row['invoice_id'], 'number' => (string) ($originals[$row['invoice_id']] ?? '')],
                'buyer_name' => $row['buyer_name'],
                'buyer_gstin' => $row['buyer_gstin'],
                'total_paise' => (int) $row['total_paise'],
                'kind' => self::noteKind((bool) $row['gst_reduced'], (bool) $row['after_cutoff'], (int) $row['taxable_paise']),
                'modes' => array_values(array_unique($refunds->get($row['id'], collect())->pluck('mode')->all())),
                'settled_bill' => $bill === null ? null : ['id' => (string) $bill->id, 'number' => (string) $bill->number],
                'flags' => $reviewFlags,
            ];
        }, $found['rows']);

        return ['rows' => $rows, 'next' => $found['next'], 'count' => (int) ($totals->documents ?? 0), 'total_paise' => (int) ($totals->total ?? 0)];
    }

    /** A cursor's text: the row's date and ID. */
    public static function cursorOf(string $date, string $id): string
    {
        return $date.'|'.$id;
    }

    /**
     * A cursor read back, or null if it isn't one.
     *
     * @return array{0: string, 1: string}|null
     */
    public static function cursor(?string $text): ?array
    {
        if ($text === null || preg_match('/^(\d{4}-\d{2}-\d{2})\|([0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12})$/', strtolower($text), $match) !== 1) {
            return null;
        }

        return [$match[1], $match[2]];
    }

    private function invoiceQuery(BillFilters $filters, bool $seeCost): Builder
    {
        $query = $this->common(DB::table('sales_invoices as si'), 'si', $filters);
        $lines = fn (bool $taxed): Closure => fn (Builder $exists) => $exists->select(DB::raw(1))->from('sales_invoice_lines as l')
            ->whereColumn('l.tenant_id', 'si.tenant_id')->whereColumn('l.invoice_id', 'si.id')
            ->when($taxed, fn (Builder $q) => $q->where('l.tax_kind', 'taxable'), fn (Builder $q) => $q->whereIn('l.tax_kind', DocumentKind::NOT_TAXED));

        match ($filters->kind) {
            DocumentKind::TAX_INVOICE => $query->whereExists($lines(true))->whereNotExists($lines(false)),
            DocumentKind::BILL_OF_SUPPLY => $query->whereNotExists($lines(true)),
            DocumentKind::INVOICE_CUM_BILL_OF_SUPPLY => $query->whereExists($lines(true))->whereExists($lines(false)),
            default => null,
        };

        if ($filters->mode !== null) {
            $query->whereExists(fn (Builder $exists) => $exists->select(DB::raw(1))->from('sales_invoice_payments as p')
                ->whereColumn('p.tenant_id', 'si.tenant_id')->whereColumn('p.invoice_id', 'si.id')->where('p.mode', $filters->mode));
        }

        $this->flagged($query, 'si', 'sales_invoice', $filters->flag, self::invoiceFlags($seeCost), null);

        return $query;
    }

    /**
     * What a credit note is, for GST: against a bill of supply; against an
     * invoice but with nothing taxable on it, so no GST to reduce (exempt,
     * nil-rated or non-GST goods back); reducing GST; or too late to
     * reduce it (CreditNoteCutoff). noteQuery() filters the same way.
     */
    public static function noteKind(bool $gstReduced, bool $afterCutoff, int $taxablePaise): string
    {
        return match (true) {
            ! $gstReduced && ! $afterCutoff => 'bill_of_supply',
            $taxablePaise === 0 => 'no_gst',
            $gstReduced => 'gst_reduced',
            default => 'after_cutoff',
        };
    }

    private function noteQuery(BillFilters $filters): Builder
    {
        $query = $this->common(DB::table('sales_credit_notes as cn'), 'cn', $filters);

        // As noteKind() decides, in SQL.
        match ($filters->kind) {
            'gst_reduced' => $query->where('cn.gst_reduced', true)->where('cn.taxable_paise', '>', 0),
            'after_cutoff' => $query->where('cn.after_cutoff', true)->where('cn.taxable_paise', '>', 0),
            'no_gst' => $query->where(fn (Builder $q) => $q->where('cn.gst_reduced', true)->orWhere('cn.after_cutoff', true))->where('cn.taxable_paise', 0),
            'bill_of_supply' => $query->where('cn.gst_reduced', false)->where('cn.after_cutoff', false),
            default => null,
        };

        if ($filters->mode !== null) {
            $query->whereExists(fn (Builder $exists) => $exists->select(DB::raw(1))->from('sales_credit_note_refunds as r')
                ->whereColumn('r.tenant_id', 'cn.tenant_id')->whereColumn('r.credit_note_id', 'cn.id')->where('r.mode', $filters->mode));
        }

        $this->flagged($query, 'cn', 'sales_credit_note', $filters->flag, self::NOTE_VOUCHER_FLAGS, 'cn.awaits_recipient_reversal');

        return $query;
    }

    /** The branch, its dates and the user's counters, then the plain filters. */
    private function common(Builder $query, string $alias, BillFilters $filters): Builder
    {
        $query->where("{$alias}.branch_id", $filters->branch->id)
            ->where("{$alias}.document_date", '>=', $filters->from)
            ->where("{$alias}.document_date", '<=', $filters->to);

        if ($filters->counterIds !== null) {
            $query->whereIn("{$alias}.counter_id", $filters->counterIds);
        }

        foreach (['counter' => 'counter_id', 'shift' => 'shift_id', 'customer' => 'party_id'] as $filter => $column) {
            if ($filters->{$filter} !== null) {
                $query->where("{$alias}.{$column}", $filters->{$filter});
            }
        }

        return $query;
    }

    /**
     * Narrows to documents flagged for review: reported late (its
     * voucher), one of $flags on its voucher, or, for a credit note, the
     * column $itcColumn.
     *
     * @param  list<string>  $flags
     */
    private function flagged(Builder $query, string $alias, string $sourceType, ?string $flag, array $flags, ?string $itcColumn): void
    {
        if ($flag === null) {
            return;
        }

        $voucher = fn (Builder $exists) => $exists->select(DB::raw(1))->from('vouchers as v')
            ->whereColumn('v.tenant_id', "{$alias}.tenant_id")->whereColumn('v.company_id', "{$alias}.company_id")
            ->where('v.source_type', $sourceType)->whereColumn('v.source_id', "{$alias}.id")->where('v.action', 'post');
        $late = fn (Builder $exists) => $voucher($exists)->where('v.reported_late', true);
        $flagged = fn (array $wanted): Closure => fn (Builder $exists) => $voucher($exists)
            ->join('voucher_flags as f', fn ($join) => $join->on('f.tenant_id', '=', 'v.tenant_id')->on('f.voucher_id', '=', 'v.id'))
            ->whereIn('f.flag', $wanted);

        match (true) {
            $flag === 'reported_late' => $query->whereExists($late),
            $flag === VoucherFlag::ITC_REVERSAL_PENDING && $itcColumn !== null => $query->where($itcColumn, true),
            $flag === 'any' => $query->where(function (Builder $any) use ($late, $flagged, $flags, $itcColumn): void {
                $any->whereExists($late);

                if ($flags !== []) {
                    $any->orWhereExists($flagged($flags));
                }

                if ($itcColumn !== null) {
                    $any->orWhere($itcColumn, true);
                }
            }),
            in_array($flag, $flags, true) => $query->whereExists($flagged([$flag])),
            // A flag the user may not filter by (a cost without the right) matches nothing.
            default => $query->whereRaw('false'),
        };
    }

    /**
     * One page and the next page's cursor.
     *
     * @param  array{0: string, 1: string}|null  $after
     * @param  list<string>  $columns
     * @return array{rows: list<array<string, mixed>>, next: string|null}
     */
    private function page(Builder $base, string $alias, ?array $after, array $columns): array
    {
        $query = (clone $base)->select($columns)
            ->orderByDesc("{$alias}.document_date")->orderByDesc("{$alias}.id")
            ->limit(self::PAGE + 1);

        if ($after !== null) {
            $query->whereRowValues(["{$alias}.document_date", "{$alias}.id"], '<', $after);
        }

        $rows = array_map(fn (object $row): array => (array) $row, $query->get()->all());
        $more = count($rows) > self::PAGE;
        $rows = array_slice($rows, 0, self::PAGE);
        $last = end($rows);

        return [
            'rows' => $rows,
            'next' => $more && is_array($last) ? self::cursorOf((string) $last['document_date'], (string) $last['id']) : null,
        ];
    }

    /**
     * The posting vouchers of a page's documents, and their flags: three
     * queries at most.
     *
     * @param  list<mixed>  $ids
     * @return array{0: array<string, array{id: string, reported_late: bool}>, 1: array<string, list<array{flag: string, variant_id: string|null, branch_id: string|null, amount_paise: int|null, corrected_on: string|null}>>}
     */
    private function vouchers(BillFilters $filters, string $sourceType, array $ids): array
    {
        if ($ids === []) {
            return [[], []];
        }

        $vouchers = [];

        foreach (DB::table('vouchers')->where('company_id', $filters->branch->company_id)->where('source_type', $sourceType)
            ->whereIn('source_id', $ids)->where('action', 'post')->get(['id', 'source_id', 'reported_late']) as $voucher) {
            $vouchers[(string) $voucher->source_id] = ['id' => (string) $voucher->id, 'reported_late' => (bool) $voucher->reported_late];
        }

        return [$vouchers, $this->flags->forVouchers(array_column($vouchers, 'id'))];
    }

    /**
     * A document's review flags: reported late, then those of $shown on
     * its voucher, a missing cost once corrected saying when.
     *
     * @param  array{id: string, reported_late: bool}|null  $voucher
     * @param  array<string, list<array{flag: string, variant_id: string|null, branch_id: string|null, amount_paise: int|null, corrected_on: string|null}>>  $flags
     * @param  list<string>  $shown
     * @return list<array{flag: string, corrected_on: string|null}>
     */
    public static function reviewFlags(?array $voucher, array $flags, array $shown): array
    {
        if ($voucher === null) {
            return [];
        }

        $review = $voucher['reported_late'] ? ['reported_late' => null] : [];

        foreach ($flags[$voucher['id']] ?? [] as $flag) {
            if (! in_array($flag['flag'], $shown, true)) {
                continue;
            }

            // One badge per kind: a bill short of cost on three lines is one,
            // corrected only once all three are, on the last day.
            $review[$flag['flag']] = array_key_exists($flag['flag'], $review)
                ? ($review[$flag['flag']] === null || $flag['corrected_on'] === null ? null : max($review[$flag['flag']], $flag['corrected_on']))
                : $flag['corrected_on'];
        }

        return array_map(fn (string $flag, ?string $correctedOn): array => ['flag' => $flag, 'corrected_on' => $correctedOn], array_keys($review), array_values($review));
    }

    /** A timestamp as ISO 8601, for @/lib/dates. */
    /**
     * The names of a page's cashiers, in one query; none for a page whose
     * documents name none (saved before ADR 0044).
     *
     * @param  list<array<string, mixed>>  $rows
     * @return array<string, string>
     */
    private static function cashiers(array $rows): array
    {
        $ids = array_values(array_unique(array_filter(array_column($rows, 'cashier_id'), 'is_string')));

        return $ids === [] ? [] : User::query()->whereIn('id', $ids)->pluck('name', 'id')->map(fn (mixed $name): string => (string) $name)->all();
    }

    private static function iso(mixed $timestamp): string
    {
        return CarbonImmutable::parse((string) $timestamp)->toIso8601String();
    }
}
