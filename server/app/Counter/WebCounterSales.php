<?php

declare(strict_types=1);

namespace App\Counter;

use App\Accounting\PostingService;
use App\Models\Account;
use App\Models\SalesInvoice;
use App\Models\User;
use App\Models\VoucherLine;
use App\Sales\CashReceiptLimit;
use App\Sales\DocumentKind;
use App\Sales\DraftLine;
use App\Sales\InvoiceBuilder;
use App\Sales\InvoiceDraft;
use App\Sales\InvoiceRequest;
use App\Sales\InvoiceStore;
use App\Sales\Payment;
use App\Settings\DocumentNumbering;
use App\Shifts\CounterShifts;
use App\Support\FieldErrors;
use App\Support\Rupees;
use Carbon\CarbonImmutable;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\UniqueConstraintViolationException;
use InvalidArgumentException;

/**
 * Saves a bill at a web counter (ADR 0035, W2a): built by InvoiceBuilder,
 * numbered by the server in its series (a bill of supply in its own, a tax
 * invoice and an invoice-cum-bill of supply in the invoice series), stored
 * by InvoiceStore and posted by PostingService::postSale, all in one
 * transaction. Nothing is saved, numbered or posted unless all of it is.
 *
 * The browser makes the invoice's UUID when the bill starts: a retry, a
 * double-click or a save whose answer was lost returns the invoice saved
 * first, by the same user at the same counter, with its number.
 *
 * Before a number is issued, the save also asks what only a save needs
 * (W2a-2): Rule 46(f)'s buyer details on a bill of ₹50,000 or more, and
 * a credit sale within the customer's credit limit (ADR 0029 §6, ADR 0040
 * §3: the counter enforces the limit; posting only flags it).
 */
final class WebCounterSales
{
    public function __construct(
        private readonly InvoiceBuilder $builder,
        private readonly DocumentNumbering $numbering,
        private readonly InvoiceStore $store,
        private readonly PostingService $posting,
        private readonly CounterShifts $shifts,
        private readonly DatabaseManager $db,
    ) {}

    /**
     * @param  list<Payment>  $payments
     *
     * @throws FieldErrors with translated reasons, by field
     */
    public function save(User $user, InvoiceRequest $request, array $payments): SalesInvoice
    {
        $saved = $this->saved($user, $request);

        if ($saved !== null) {
            return $saved;
        }

        try {
            return $this->db->connection()->transaction(function () use ($user, $request, $payments): SalesInvoice {
                $draft = $this->builder->build($request);
                // Before a number is issued: a refusal here costs nothing.
                InvoiceStore::checkPayments($payments, $draft->tax->totalPaise, $draft->party !== null);
                $this->builder->requireBuyerDetails($draft);
                $this->checkCreditLimit($draft, $payments);
                // s.269ST of the Income-tax Act 1961: never ₹2,00,000 in cash from one person.
                CashReceiptLimit::check($payments);
                // In the user's open shift, or refused (ADR 0042 §2).
                $shift = $this->shifts->shiftFor($user, $request->counter);
                $kind = DocumentKind::of(array_map(fn (DraftLine $line): string => $line->tax->taxKind, $draft->lines));

                try {
                    $number = $this->numbering->issue(
                        $request->counter,
                        $kind === DocumentKind::BILL_OF_SUPPLY ? 'bill_of_supply' : 'sales_invoice',
                        CarbonImmutable::parse($draft->documentDate),
                    );
                } catch (InvalidArgumentException $refused) {
                    throw FieldErrors::of('counter_id', $refused->getMessage());
                }

                $invoice = $this->store->insert($draft, $number, $user, null, CarbonImmutable::now(), $payments, $shift);
                $this->posting->postSale($invoice, $user, null);

                return $invoice;
            });
        } catch (UniqueConstraintViolationException $clash) {
            // The same bill, saved by a request that got there first.
            return $this->saved($user, $request) ?? throw $clash;
        }
    }

    /**
     * A credit sale stays within the customer's credit limit in the
     * company: their balance on Customers with this bill's credit. No limit
     * set means no limit. One query for the balance. An exchange's new bill
     * is checked so too (WebCounterReturns).
     *
     * @param  list<Payment>  $payments
     *
     * @throws FieldErrors
     */
    public function checkCreditLimit(InvoiceDraft $draft, array $payments): void
    {
        $credit = array_sum(array_map(fn (Payment $payment): int => $payment->mode === 'credit' ? $payment->amountPaise : 0, $payments));
        $party = $draft->party;

        if ($credit === 0 || $party === null || $party->credit_limit_paise === null) {
            return;
        }

        $customers = Account::query()->where('company_id', $draft->company->id)->where('system_key', 'customers')->value('id');
        $balance = $customers === null ? 0 : (int) VoucherLine::query()
            ->where('company_id', $draft->company->id)
            ->where('party_id', $party->id)
            ->where('account_id', $customers)
            ->toBase()
            ->selectRaw('coalesce(sum(debit_paise), 0) - coalesce(sum(credit_paise), 0) AS balance')
            ->value('balance');
        $available = max($party->credit_limit_paise - $balance, 0);

        if ($credit > $available && $available === 0) {
            throw FieldErrors::of('payments', (string) __(':name has no credit left (limit ₹:limit). Take the payment by another mode.', [
                'name' => $party->name,
                'limit' => Rupees::shown($party->credit_limit_paise),
            ]));
        }

        if ($credit > $available) {
            throw FieldErrors::of('payments', (string) __('This bill takes :name over their credit limit of ₹:limit: ₹:available is left. Take the rest by another mode.', [
                'name' => $party->name,
                'limit' => Rupees::shown($party->credit_limit_paise),
                'available' => Rupees::shown($available),
            ]));
        }
    }

    /**
     * The invoice already saved with this bill's UUID, if any: only by the
     * same user at the same counter.
     *
     * @throws FieldErrors
     */
    private function saved(User $user, InvoiceRequest $request): ?SalesInvoice
    {
        $invoice = SalesInvoice::query()->with(['lines', 'payments'])->find($request->id);

        if ($invoice === null) {
            return null;
        }

        if ($invoice->counter_id !== $request->counter->id || $invoice->created_by !== $user->id) {
            throw FieldErrors::of('id', (string) __('This bill was saved by someone else or at another counter. Start a new bill.'));
        }

        return $invoice;
    }
}
