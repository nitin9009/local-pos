<?php

declare(strict_types=1);

namespace App\Counter;

use App\Accounting\PostingService;
use App\Authorization\TenantAccess;
use App\Models\Counter;
use App\Models\SalesCreditNote;
use App\Models\SalesInvoice;
use App\Models\SalesInvoicePayment;
use App\Models\User;
use App\Sales\CashReceiptLimit;
use App\Sales\CreditNoteDraft;
use App\Sales\CreditNoteStore;
use App\Sales\DocumentKind;
use App\Sales\DraftLine;
use App\Sales\InvoiceBuilder;
use App\Sales\InvoiceRequest;
use App\Sales\InvoiceStore;
use App\Sales\Payment;
use App\Sales\Refund;
use App\Sales\ReturnLimits;
use App\Sales\ReturnRequest;
use App\Sales\SalesReturns;
use App\Settings\DocumentNumbering;
use App\Shifts\CounterShifts;
use App\Support\FieldErrors;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Gate;
use InvalidArgumentException;

/**
 * Takes a return at a web counter (ADR 0041, ADR 0035): a credit note
 * against one invoice, built by SalesReturns, numbered by the server in
 * the counter's credit note series, stored by CreditNoteStore and posted
 * by PostingService::postReturn, all in one transaction.
 *
 *  - Whoever's sales.return covers the counter may take one, up to their
 *    roles' most generous return limit there. sales.approve there lets
 *    them refund more in a mode than the bill took in it.
 *  - The browser makes the note's UUID when the return starts: a retry
 *    returns the note saved first, by the same user at the same counter.
 *  - An exchange is a credit note and a new invoice in the same
 *    transaction, the balance paid or refunded once: the smaller of the
 *    two is set against the other through Exchange adjustments.
 *
 * The web counter's return screen (W2b) calls preview() as quantities
 * change, read only, and return() to save.
 */
final readonly class WebCounterReturns
{
    public const PERMISSION = 'sales.return';

    public function __construct(
        private SalesReturns $returns,
        private CreditNoteStore $store,
        private InvoiceBuilder $builder,
        private InvoiceStore $invoices,
        private WebCounterSales $sales,
        private DocumentNumbering $numbering,
        private PostingService $posting,
        private CounterShifts $shifts,
        private TenantAccess $access,
        private DatabaseManager $db,
    ) {}

    /**
     * Whether $user may take returns at the counter: a web counter in use,
     * covered by their sales.return.
     */
    public function mayReturn(User $user, Counter $counter): bool
    {
        $counter->loadMissing('branch.company');

        return $counter->isWeb()
            && $counter->archived_at === null
            && $counter->branch->archived_at === null
            && $counter->branch->company?->archived_at === null
            && Gate::forUser($user)->allows(self::PERMISSION, $counter);
    }

    /**
     * What $user may do with a return at the counter.
     */
    public function limits(User $user, Counter $counter): ReturnLimits
    {
        $limit = $this->access->limits($user, $counter)['max_return_paise'] ?? 0;

        return new ReturnLimits(is_int($limit) ? $limit : 0, Gate::forUser($user)->allows('sales.approve', $counter));
    }

    /**
     * The note as it would be saved now, worked out read only: no lock, no
     * transaction, nothing written. The save checks everything again.
     *
     * @throws AuthorizationException|FieldErrors with translated reasons
     */
    public function preview(User $user, ReturnRequest $request): CreditNoteDraft
    {
        $this->authorise($user, $request);

        return $this->returns->preview($request, $this->limits($user, $request->counter));
    }

    /**
     * @param  list<Refund>  $refunds
     *
     * @throws AuthorizationException|FieldErrors with translated reasons
     */
    public function return(User $user, ReturnRequest $request, array $refunds): SalesCreditNote
    {
        $this->authorise($user, $request);
        $saved = $this->saved($user, $request);

        if ($saved !== null) {
            return $saved;
        }

        $limits = $this->limits($user, $request->counter);

        try {
            return $this->db->connection()->transaction(function () use ($user, $request, $refunds, $limits): SalesCreditNote {
                $draft = $this->returns->build($request, $limits);
                $this->returns->checkRefunds($draft, $refunds, $limits);
                // In the user's open shift, or refused (ADR 0042 §2).
                $shift = $this->shifts->shiftFor($user, $request->counter);
                $number = $this->number($request, 'credit_note', $draft->documentDate);
                $note = $this->store->insert($draft, $number, $user, null, CarbonImmutable::now(), $refunds, $shift);
                $this->posting->postReturn($note, $user, null);

                return $note;
            });
        } catch (UniqueConstraintViolationException $clash) {
            return $this->saved($user, $request) ?? throw $clash;
        }
    }

    /**
     * An exchange (ADR 0041 §7): the credit note and the new bill, saved and
     * posted together. The smaller of the two totals is set against the
     * other; the rest is refunded by $refunds (the note is the larger) or
     * paid by $payments (the bill is), never both. An even exchange has
     * neither: the two documents settle each other.
     *
     * The note's UUID is the exchange's one key (W2b-2): sent again, the
     * pair comes back, the bill found through its exchange payment. The new
     * bill names the returned bill's customer, or none for a walk-in. The
     * return's own refusals come under "return.", apart from the new bill's.
     *
     * @param  list<Refund>  $refunds
     * @param  list<Payment>  $payments
     * @return array{0: SalesCreditNote, 1: SalesInvoice}
     *
     * @throws AuthorizationException|FieldErrors with translated reasons
     */
    public function exchange(User $user, ReturnRequest $return, InvoiceRequest $sale, array $refunds, array $payments): array
    {
        $this->authorise($user, $return);

        if ($sale->counter->id !== $return->counter->id || ! Gate::forUser($user)->allows(WebCounters::PERMISSION, $sale->counter)) {
            throw new AuthorizationException((string) __('You can’t bill at this counter.'));
        }

        $note = $this->saved($user, $return);

        if ($note !== null) {
            $invoice = SalesInvoice::query()->with(['lines', 'payments'])
                ->whereIn('id', SalesInvoicePayment::query()->where('credit_note_id', $note->id)->select('invoice_id'))
                ->first();

            return $invoice !== null && $invoice->created_by === $user->id
                ? [$note, $invoice]
                : throw FieldErrors::of('id', (string) __('Part of this exchange was saved already, by someone else or on its own. Start a new exchange.'));
        }

        if (SalesInvoice::query()->whereKey($sale->id)->exists()) {
            throw FieldErrors::of('id', (string) __('Part of this exchange was saved already, by someone else or on its own. Start a new exchange.'));
        }

        $limits = $this->limits($user, $return->counter);

        return $this->db->connection()->transaction(function () use ($user, $return, $sale, $refunds, $payments, $limits): array {
            try {
                $credit = $this->returns->build($return, $limits);
            } catch (FieldErrors $refused) {
                throw new FieldErrors(array_combine(array_map(fn (string $field): string => 'return.'.$field, array_keys($refused->errors)), array_values($refused->errors)));
            }

            if ($sale->partyId !== $credit->invoice->party_id) {
                throw FieldErrors::of('party_id', (string) __('An exchange bills the customer of the bill returned. To bill anyone else, take a return, then a new sale.'));
            }

            $bill = $this->builder->build($sale);
            $set = min($credit->tax->totalPaise, $bill->tax->totalPaise);

            if ($credit->tax->totalPaise > $bill->tax->totalPaise && $payments !== []) {
                throw FieldErrors::of('payments', (string) __('The return covers the new bill, so nothing is paid: refund the difference instead.'));
            }

            if ($bill->tax->totalPaise > $credit->tax->totalPaise && $refunds !== []) {
                throw FieldErrors::of('refunds', (string) __('The new bill is more than the return, so nothing is refunded: take the difference as payment instead.'));
            }

            $noteRefunds = $set > 0 ? [new Refund(SalesInvoicePayment::EXCHANGE, $set), ...$refunds] : $refunds;
            $billPayments = $set > 0 ? [new Payment(SalesInvoicePayment::EXCHANGE, $set, null, $credit->id), ...$payments] : $payments;

            // Before a number is issued: a refusal here costs nothing.
            $this->returns->checkRefunds($credit, $noteRefunds, $limits, exchange: true);
            InvoiceStore::checkPayments($billPayments, $bill->tax->totalPaise, $bill->party !== null);
            $this->builder->requireBuyerDetails($bill);
            $this->sales->checkCreditLimit($bill, $billPayments);
            // s.269ST of the Income-tax Act 1961: the balance the customer pays, in cash, under ₹2,00,000.
            CashReceiptLimit::check($billPayments);

            // Both documents in the user's open shift, or refused (ADR 0042 §2).
            $shift = $this->shifts->shiftFor($user, $return->counter);
            $now = CarbonImmutable::now();
            $note = $this->store->insert($credit, $this->number($return, 'credit_note', $credit->documentDate), $user, null, $now, $noteRefunds, $shift);
            $this->posting->postReturn($note, $user, null);

            $kind = DocumentKind::of(array_map(fn (DraftLine $line): string => $line->tax->taxKind, $bill->lines));
            $number = $this->number($return, $kind === DocumentKind::BILL_OF_SUPPLY ? 'bill_of_supply' : 'sales_invoice', $bill->documentDate);
            $invoice = $this->invoices->insert($bill, $number, $user, null, $now, $billPayments, $shift);
            $this->posting->postSale($invoice, $user, null);

            return [$note, $invoice];
        });
    }

    /** @throws AuthorizationException */
    private function authorise(User $user, ReturnRequest $request): void
    {
        if (! $this->mayReturn($user, $request->counter)) {
            throw new AuthorizationException((string) __('You can’t take returns at this counter.'));
        }
    }

    /** @throws FieldErrors */
    private function number(ReturnRequest $request, string $docType, string $date): string
    {
        try {
            return $this->numbering->issue($request->counter, $docType, CarbonImmutable::parse($date));
        } catch (InvalidArgumentException $refused) {
            throw FieldErrors::of('counter_id', $refused->getMessage());
        }
    }

    /**
     * The credit note already saved with this return's UUID, if any: only by
     * the same user at the same counter.
     *
     * @throws FieldErrors
     */
    private function saved(User $user, ReturnRequest $request): ?SalesCreditNote
    {
        $note = SalesCreditNote::query()->with(['lines', 'refunds'])->find($request->id);

        if ($note === null) {
            return null;
        }

        if ($note->counter_id !== $request->counter->id || $note->created_by !== $user->id) {
            throw FieldErrors::of('id', (string) __('This return was saved by someone else or at another counter. Start a new return.'));
        }

        return $note;
    }
}
