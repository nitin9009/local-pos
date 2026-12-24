<?php

declare(strict_types=1);

namespace App\Sales;

use App\Accounting\AccountingAccess;
use App\Accounting\VoucherFlags;
use App\Counter\ReceiptBill;
use App\Models\Branch;
use App\Models\Company;
use App\Models\Counter;
use App\Models\CounterShift;
use App\Models\Device;
use App\Models\DeviceBill;
use App\Models\DeviceBillFigures;
use App\Models\GstState;
use App\Models\SalesCreditNote;
use App\Models\SalesInvoice;
use App\Models\SalesInvoicePayment;
use App\Models\SyncEntry;
use App\Models\SyncHeldEntry;
use App\Models\User;
use App\Models\Voucher;
use App\Models\VoucherFlag;
use App\Settings\Settings;

/**
 * A bill or credit note as the back office shows it (ADR 0043, S8): the
 * document as it prints (ReceiptBill, CreditNoteDocument), the shop's
 * details as issued, and around it the counter, who issued it, its shift,
 * its voucher and review flags, what was returned against it or what it
 * was set against, and the copies printed since. Never a cost or a
 * customer's contact details; a ₹0 cost flag only for those who may see
 * costs. A fixed number of queries.
 */
final readonly class BillView
{
    public function __construct(
        private ShopDetails $shop,
        private VoucherFlags $flags,
        private BillCopies $copies,
        private BillAccess $access,
        private AccountingAccess $accounting,
        private Settings $settings,
        private CreditNoteDocument $documents,
    ) {}

    /** @return array<string, mixed> */
    public function invoice(User $user, SalesInvoice $invoice, Branch $branch, Counter $counter, bool $seeCost): array
    {
        $invoice->load(['lines', 'payments']);
        $company = $branch->company ?? Company::query()->findOrFail($invoice->company_id);
        $saved = ReceiptBill::saved($invoice);
        /** @var array{document_kind: string} $bill */
        $bill = $saved['bill'];
        $voucher = $this->voucher($company, 'sales_invoice', $invoice->id);
        $flags = $voucher === null ? [] : $this->flags->forVouchers([$voucher->id]);
        $noteIds = array_values(array_filter($invoice->payments->pluck('credit_note_id')->all(), 'is_string'));

        return [
            ...$this->around($user, $invoice, $company, $branch, $counter, $voucher),
            'number' => $invoice->number,
            'kind' => $bill['document_kind'],
            'printed_original' => self::printedOriginal($invoice, $counter, $bill['document_kind']),
            // Where a counter app's figures and the server's part (ADR 0044).
            'device_figures' => $this->deviceFigures($invoice),
            'header' => $this->header($invoice, $company, $branch),
            'bill' => $saved['bill'],
            'payments' => $saved['payments'],
            'flags' => BillList::reviewFlags(self::flagged($voucher), $flags, BillList::invoiceFlags($seeCost)),
            // Returned against it, newest first.
            'credit_notes' => array_values(SalesCreditNote::query()->where('invoice_id', $invoice->id)
                ->orderByDesc('document_date')->orderByDesc('id')->get(['id', 'number', 'document_date', 'total_paise'])
                ->map(fn (SalesCreditNote $note): array => [
                    'id' => $note->id,
                    'number' => $note->number,
                    'document_date' => $note->document_date->toDateString(),
                    'total_paise' => $note->total_paise,
                ])->all()),
            // An exchange's new bill: the credit notes that paid part of it.
            'exchange_notes' => $noteIds === [] ? [] : array_values(SalesCreditNote::query()->whereIn('id', $noteIds)->orderBy('number')->get(['id', 'number'])
                ->map(fn (SalesCreditNote $note): array => ['id' => $note->id, 'number' => $note->number])->all()),
            'copies' => BillCopies::allowed($bill['document_kind']),
        ];
    }

    /** @return array<string, mixed> */
    public function creditNote(User $user, SalesCreditNote $note, Branch $branch, Counter $counter): array
    {
        $company = $branch->company ?? Company::query()->findOrFail($note->company_id);
        $voucher = $this->voucher($company, 'sales_credit_note', $note->id);
        $flags = BillList::reviewFlags(self::flagged($voucher), $voucher === null ? [] : $this->flags->forVouchers([$voucher->id]), BillList::NOTE_VOUCHER_FLAGS);

        if ($note->awaits_recipient_reversal) {
            $flags[] = ['flag' => VoucherFlag::ITC_REVERSAL_PENDING, 'corrected_on' => null];
        }

        // The new bill an exchange's note was set against (ADR 0041 §9).
        $settled = SalesInvoicePayment::query()->where('credit_note_id', $note->id)->value('invoice_id');

        return [
            ...$this->around($user, $note, $company, $branch, $counter, $voucher),
            'number' => $note->number,
            'kind' => BillList::noteKind($note->gst_reduced, $note->after_cutoff, $note->taxable_paise),
            'note' => $this->documents->of($note),
            'levy' => GstState::query()->whereKey($note->supplier_state_code)->value('intra_state_levy') ?? 'SGST',
            'flags' => $flags,
            'invoice_id' => $note->invoice_id,
            // Where a counter app's figures and the server's part (ADR 0044 amendment).
            'device_figures' => $this->deviceFigures($note),
            'settled_bill' => is_string($settled) ? ['id' => $settled, 'number' => (string) SalesInvoice::query()->whereKey($settled)->value('number')] : null,
            'copies' => ['copy'],
        ];
    }

    /**
     * Whether the bill printed "Original for recipient" when it was saved
     * (Rule 48, ADR 0043 §5): a tax invoice or invoice-cum-bill of supply
     * saved at a web counter since the marking shipped. The shop's details
     * on the bill shipped in the same release, so a bill that kept them was
     * printed with the marking; one saved before keeps none.
     *
     * A counter app's bill says itself what it printed (ADR 0044): its
     * entry's `copy`, "original" for a tax invoice's first print.
     */
    public static function printedOriginal(SalesInvoice $invoice, Counter $counter, string $kind): bool
    {
        if ($kind === DocumentKind::BILL_OF_SUPPLY) {
            return false;
        }

        if ($invoice->device_id !== null) {
            return self::deviceCopy($invoice) === 'original';
        }

        return $counter->kind === Counter::KIND_WEB && $invoice->shop_name !== null;
    }

    /** The copy marking a counter app's bill printed, from the entry it came in. */
    private static function deviceCopy(SalesInvoice $invoice): ?string
    {
        $bill = DeviceBill::query()->find($invoice->id, ['id', 'sync_entry_id', 'held_entry_id']);

        if ($bill === null) {
            return null;
        }

        $payload = $bill->sync_entry_id !== null
            ? SyncEntry::query()->whereKey($bill->sync_entry_id)->value('payload')
            : SyncHeldEntry::query()->whereKey($bill->held_entry_id)->value('payload');
        $entry = is_string($payload) ? json_decode($payload, true, 32) : null;
        $copy = is_array($entry) && is_array($entry['data'] ?? null) ? ($entry['data']['copy'] ?? null) : null;

        return is_string($copy) ? $copy : null;
    }

    /**
     * The server's working of a counter app's bill where it differs, or the
     * gap an Admin accepted (ADR 0044): figures only, never a customer.
     *
     * @return array{printed_total_paise: int, server_total_paise: int|null, difference_paise: int, reason: string, lines: list<array{line_no: int, field: string, printed: int|string, server: int|string|null}>}|null
     */
    private function deviceFigures(SalesInvoice|SalesCreditNote $document): ?array
    {
        if ($document->device_id === null) {
            return null;
        }

        $figures = DeviceBillFigures::query()->where($document instanceof SalesCreditNote ? 'credit_note_id' : 'invoice_id', $document->id)->first();

        return $figures === null ? null : [
            'printed_total_paise' => $figures->printed_total_paise,
            'server_total_paise' => $figures->server_total_paise,
            'difference_paise' => $figures->difference_paise,
            'reason' => $figures->reason,
            'lines' => $figures->lines,
        ];
    }

    /** @return array<string, mixed> what both views show around the document */
    private function around(User $user, SalesInvoice|SalesCreditNote $document, Company $company, Branch $branch, Counter $counter, ?Voucher $voucher): array
    {
        $shift = $document->shift_id === null ? null : CounterShift::query()->find($document->shift_id, ['id', 'counter_id', 'business_date', 'opened_by', 'opened_at']);
        $people = User::query()->whereIn('id', array_values(array_filter([$document->created_by, $document->cashier_id, $shift?->opened_by], 'is_string')))->pluck('name', 'id');
        $device = $document->device_id === null ? null : (string) Device::query()->whereKey($document->device_id)->value('name');

        return [
            'id' => $document->id,
            'branch' => ['id' => $branch->id, 'name' => $branch->name],
            'company' => $company->name,
            'document_date' => $document->document_date->toDateString(),
            'issued_at' => $document->issued_at->toIso8601String(),
            'counter' => ['id' => $counter->id, 'name' => $counter->name],
            // A counter app's bill: its cashier on the device (ADR 0044).
            'issued_by' => match (true) {
                $document->created_by !== null => (string) ($people[$document->created_by] ?? ''),
                $document->cashier_id !== null && isset($people[$document->cashier_id]) => (string) __(':cashier on :device', ['cashier' => $people[$document->cashier_id], 'device' => $device]),
                default => (string) $device,
            },
            'shift' => $shift === null ? null : [
                'id' => $shift->id,
                'business_date' => $shift->business_date->toDateString(),
                'opened_at' => $shift->opened_at->toIso8601String(),
                'opened_by' => (string) ($people[$shift->opened_by] ?? ''),
            ],
            'voucher' => $voucher === null ? null : [
                'id' => $voucher->id,
                'number' => $voucher->number,
                'posting_date' => $voucher->posting_date->toDateString(),
                'reported_late' => $voucher->reported_late,
                // Opened only by those who may read the books.
                'link' => $this->accounting->can($user, 'accounts.view', $company),
            ],
            'printed' => $this->copies->printed($document),
            'may_reprint' => $this->access->allows($user, BillAccess::REPRINT, $branch, $counter),
            'paper' => (string) $this->settings->get('printing.paper', $counter),
        ];
    }

    /** @return array<string, mixed> the receipt header: the shop as issued */
    private function header(SalesInvoice $invoice, Company $company, Branch $branch): array
    {
        $shop = $this->shop->of($invoice, $company, $branch);
        $state = GstState::query()->find($invoice->supplier_state_code);

        return [
            'name' => $shop['name'],
            'legal_name' => $shop['legal_name'],
            'gstin' => $invoice->supplier_gstin,
            'address' => $shop['address'],
            'signatory' => $shop['signatory'],
            'state_code' => $invoice->supplier_state_code,
            'state_name' => $state->name ?? $invoice->supplier_state_code,
            'intra_state_levy' => $state->intra_state_levy ?? 'SGST',
            'as_of_today' => $shop['as_of_today'],
        ];
    }

    /** @return array{id: string, reported_late: bool}|null */
    private static function flagged(?Voucher $voucher): ?array
    {
        return $voucher === null ? null : ['id' => $voucher->id, 'reported_late' => $voucher->reported_late];
    }

    private function voucher(Company $company, string $sourceType, string $sourceId): ?Voucher
    {
        return Voucher::query()->where('company_id', $company->id)->where('source_type', $sourceType)
            ->where('source_id', $sourceId)->where('action', 'post')
            ->first(['id', 'number', 'posting_date', 'reported_late']);
    }
}
