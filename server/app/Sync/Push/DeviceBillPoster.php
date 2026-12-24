<?php

declare(strict_types=1);

namespace App\Sync\Push;

use App\Accounting\PostingService;
use App\Models\Counter;
use App\Models\CounterCustomerLink;
use App\Models\CounterShift;
use App\Models\Device;
use App\Models\DeviceBill;
use App\Models\DeviceBillFigures;
use App\Models\DeviceBillHold;
use App\Models\DeviceBillHoldDecision;
use App\Models\FinancialYear;
use App\Models\GstState;
use App\Models\ItemPack;
use App\Models\ItemVariant;
use App\Models\Membership;
use App\Models\Party;
use App\Models\SalesCreditNote;
use App\Models\SalesInvoice;
use App\Models\SalesInvoiceLine;
use App\Models\SalesInvoicePayment;
use App\Models\SyncEntry;
use App\Models\SyncHeldEntry;
use App\Models\TaxRate;
use App\Models\TaxRateVersion;
use App\Models\Unit;
use App\Models\Voucher;
use App\Notices\Notices;
use App\Pricing\ResolvedPrice;
use App\Sales\CreditNoteDraft;
use App\Sales\CreditNoteStore;
use App\Sales\Discount;
use App\Sales\DraftLine;
use App\Sales\InvoiceDraft;
use App\Sales\InvoiceLineInput;
use App\Sales\InvoiceMath;
use App\Sales\InvoiceStore;
use App\Sales\InvoiceTax;
use App\Sales\LineTax;
use App\Sales\Payment;
use App\Sales\ReturnLineTax;
use App\Sales\ReturnMath;
use App\Sales\ReturnTax;
use App\Sales\SalesReturns;
use App\Sales\TaxTerms;
use App\Settings\Settings;
use App\Stock\Quantity;
use App\Support\Decimal;
use App\Support\FieldErrors;
use App\Support\Rupees;
use App\Tax\TaxRates;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use JsonException;
use LogicException;

/**
 * Posts the bills a counter app printed (ADR 0044), in place of S7a's
 * waiting poster. A bill posts as printed: its lines, tax, round-off
 * and total are stored as they came, through InvoiceStore with the device
 * as issuer, and posted by PostingService::postSale.
 *
 * Before it posts, the poster checks the printed figures add up among
 * themselves (DeviceBillFigureCheck) and works the bill out again from its
 * quantities, prices and discounts, with the server's tax rates on the
 * bill's date and InvoiceBuilder's place of supply. Where the two differ by
 * more than `sync.figures_tolerance_paise`, it keeps the server's figures in
 * device_bill_figures and the voucher is flagged figures_differ.
 *
 * It never refuses: a bill it can't post is held (device_bill_holds) for an
 * Admin, with a notice. The status is derived: posted when an invoice has
 * the bill's ID, held when a hold has no decision, waiting otherwise.
 *
 * Every call takes an advisory lock on the bill's ID, so a push and
 * `sync:post-waiting` never post the same bill twice; the invoice's key and
 * postSale's idempotency hold behind it.
 *
 * Credit notes (ADR 0044 amendment, S7b-2) post the same way, through
 * CreditNoteStore and PostingService::postReturn, under the bill's returns
 * lock as well: their printed shares of the bill's lines, with stock back
 * at the sale's own cost. A note waits while its bill waits, and posts
 * when the bill does (postNotesOf); it is held while its bill is held, or
 * if the bill was rejected or less of a line is left than it returns. A
 * note printed as reducing GST after the s.34(2) cutoff posts without it:
 * the tax goes into its value, and the figures row records what printed.
 * An exchange is one entry: its note, then the new bill it settles, in one
 * savepoint, held together.
 */
final readonly class DeviceBillPoster implements BillPoster
{
    /** pg_advisory_xact_lock(class, hashtext(bill ID)): shifts use 7216. */
    public const LOCK_CLASS = 7217;

    /** Accepting a gap above ₹1 needs the Admin's reason (ADR 0044 §4). */
    public const REASON_ABOVE_PAISE = 100;

    private const DETAIL_MAX = 500;

    public function __construct(
        private TaxRates $rates,
        private Settings $settings,
        private InvoiceStore $store,
        private CreditNoteStore $notes,
        private SalesReturns $returns,
        private PostingService $posting,
        private Notices $notices,
        private DatabaseManager $db,
    ) {}

    public function post(DeviceBill $bill): BillPosting
    {
        $this->lock($bill);
        $posted = $this->posted($bill);

        if ($posted !== null) {
            return $posted;
        }

        $hold = DeviceBillHold::query()->where('device_bill_id', $bill->id)->first();

        if ($hold !== null) {
            return new BillPosting(BillPosting::HELD, null, $hold->reason);
        }

        try {
            $prepared = $bill->doc_type === PushEntry::CREDIT_NOTE ? $this->prepareNote($bill, false) : $this->prepare($bill, false);
        } catch (DeviceBillHeld $held) {
            return $this->hold($bill, $held->reason, $held->getMessage());
        } catch (DeviceNoteWaits) {
            return new BillPosting(BillPosting::WAITING);
        }

        try {
            return $this->postPrepared($bill, $prepared);
        } catch (FieldErrors $e) {
            // No open day to post on; or payments the books refuse.
            return $this->hold($bill, array_key_exists('document_date', $e->errors)
                ? DeviceBillHold::NO_OPEN_YEAR
                : DeviceBillHold::FIGURES_INCONSISTENT, $e->getMessage());
        } catch (QueryException $e) {
            // A database check refused the stored figures. Never the body.
            Log::error('A counter bill could not be stored as printed.', ['device_bill_id' => $bill->id, 'sqlstate' => $e->getCode()]);

            return $this->hold($bill, DeviceBillHold::FIGURES_INCONSISTENT, (string) __('The books can’t hold this bill’s figures as printed.'));
        }
    }

    /**
     * A held bill made ready for an Admin's acceptance (DeviceBillHolds):
     * printed figures that don't add up are taken as printed, with the gap
     * to Round-off. Call inside the transaction that records the decision.
     *
     * @throws InvalidArgumentException with a translated reason, when it still can't be posted
     */
    public function prepareAccepted(DeviceBill $bill): PreparedDeviceBill|PreparedDeviceNote
    {
        $this->lock($bill);

        try {
            return $bill->doc_type === PushEntry::CREDIT_NOTE ? $this->prepareNote($bill, true) : $this->prepare($bill, true);
        } catch (DeviceBillHeld $held) {
            throw new InvalidArgumentException($held->getMessage());
        } catch (DeviceNoteWaits) {
            throw new InvalidArgumentException((string) __('This credit note’s bill isn’t in the books yet. The note posts on its own once its bill does.'));
        }
    }

    /**
     * Stores the bill's invoice (or the note, and an exchange's new bill),
     * its figures if any, and posts it, in a savepoint; then the device's
     * credit notes that waited for it.
     *
     * @throws FieldErrors|QueryException|InvalidArgumentException
     */
    public function postPrepared(DeviceBill $bill, PreparedDeviceBill|PreparedDeviceNote $prepared): BillPosting
    {
        return $this->db->connection()->transaction(function () use ($bill, $prepared): BillPosting {
            if ($prepared instanceof PreparedDeviceBill) {
                $voucherId = $this->postBill($bill->tenant_id, $prepared, $bill->number);
                $this->postNotesOf($bill->id);

                return new BillPosting(BillPosting::POSTED, $voucherId);
            }

            $note = $this->notes->insert(
                $prepared->draft, $bill->number, null, $prepared->device, $prepared->issuedAt, $prepared->refunds,
                $prepared->shiftId, $prepared->cashierId, $prepared->shop,
            );

            if ($prepared->figures !== null) {
                (new DeviceBillFigures)->forceFill([
                    'tenant_id' => $bill->tenant_id,
                    'credit_note_id' => $note->id,
                    ...$prepared->figures,
                ])->save();
            }

            $voucher = $this->posting->postReturn($note, null, $prepared->device);

            if ($prepared->exchange !== null) {
                $this->postBill($bill->tenant_id, $prepared->exchange, (string) $prepared->exchangeNumber);
                $this->postNotesOf($prepared->exchange->draft->id);
            }

            return new BillPosting(BillPosting::POSTED, $voucher->id);
        });
    }

    /**
     * Stores a prepared bill's invoice and figures, and posts it: the
     * voucher's ID.
     */
    private function postBill(string $tenantId, PreparedDeviceBill $prepared, string $number): string
    {
        $invoice = $this->store->insert(
            $prepared->draft, $number, null, $prepared->device, $prepared->issuedAt, $prepared->payments,
            $prepared->shiftId, $prepared->cashierId, $prepared->shop,
        );

        if ($prepared->figures !== null) {
            (new DeviceBillFigures)->forceFill([
                'tenant_id' => $tenantId,
                'invoice_id' => $invoice->id,
                ...$prepared->figures,
            ])->save();
        }

        return $this->posting->postSale($invoice, null, $prepared->device)->id;
    }

    /**
     * The credit notes counters sent against a bill that has just posted:
     * each posts now, or is held, as if it had just arrived.
     */
    private function postNotesOf(string $invoiceId): void
    {
        $notes = DeviceBill::query()
            ->where('invoice_id', $invoiceId)
            ->where('doc_type', PushEntry::CREDIT_NOTE)
            ->orderBy('created_at')
            ->get();

        foreach ($notes as $note) {
            $this->post($note);
        }
    }

    private function lock(DeviceBill $bill): void
    {
        $this->db->connection()->select('SELECT pg_advisory_xact_lock(?, hashtext(?))', [self::LOCK_CLASS, $bill->id]);
    }

    private function posted(DeviceBill $bill): ?BillPosting
    {
        $note = $bill->doc_type === PushEntry::CREDIT_NOTE;

        if (! ($note ? SalesCreditNote::query() : SalesInvoice::query())->whereKey($bill->id)->exists()) {
            return null;
        }

        $voucherId = Voucher::query()
            ->where('source_type', $note ? 'sales_credit_note' : 'sales_invoice')
            ->where('source_id', $bill->id)
            ->where('action', 'post')
            ->value('id');

        return new BillPosting(BillPosting::POSTED, is_string($voucherId) ? $voucherId : null);
    }

    private function hold(DeviceBill $bill, string $reason, string $detail): BillPosting
    {
        (new DeviceBillHold)->forceFill([
            'tenant_id' => $bill->tenant_id,
            'device_bill_id' => $bill->id,
            'reason' => $reason,
            'detail' => mb_substr($detail, 0, self::DETAIL_MAX),
        ])->save();

        $device = Device::query()->with('counter')->find($bill->device_id);

        $this->notices->toAdmins(Notices::SYNC_BILL_HELD, [
            'counter' => $device?->counter?->name,
            'device' => $device?->name,
            'number' => $bill->number,
            'kind' => $bill->doc_type,
            'reason' => $reason,
        ]);

        return new BillPosting(BillPosting::HELD, null, $reason);
    }

    /**
     * @throws DeviceBillHeld
     */
    private function prepare(DeviceBill $bill, bool $accepting): PreparedDeviceBill
    {
        return $this->prepareBill($bill, $bill->id, $this->read($bill), $accepting);
    }

    /**
     * A bill's draft from its printed figures: the device bill's own, or an
     * exchange's new bill, sent in its note's entry ($context), with its
     * own ID.
     *
     * @throws DeviceBillHeld
     */
    private function prepareBill(DeviceBill $context, string $id, DeviceBillData $data, bool $accepting): PreparedDeviceBill
    {
        $bill = $context;
        $device = Device::query()->findOrFail($bill->device_id);
        $counter = Counter::query()->with('branch.company')->findOrFail($bill->counter_id);
        $branch = $counter->branch;
        $company = $branch->company ?? throw new LogicException('A branch belongs to a company.');

        $problems = $accepting ? DeviceBillFigureCheck::blocking($data) : DeviceBillFigureCheck::problems($data);

        if ($accepting && $data->paidPaise() !== $data->totalPaise) {
            $problems[] = (string) __('The payments come to ₹:paid, but the bill’s total is ₹:total. A bill is accepted only when its payments match its total: reject it, with the reason.', [
                'paid' => Rupees::fromPaise($data->paidPaise()),
                'total' => Rupees::fromPaise($data->totalPaise),
            ]);
        }

        if ($problems !== []) {
            throw new DeviceBillHeld(DeviceBillHold::FIGURES_INCONSISTENT, implode(' ', $problems));
        }

        $date = $bill->document_date->toDateString();
        $yearId = FinancialYear::query()
            ->where('company_id', $company->id)
            ->where('starts_on', '<=', $date)
            ->where('ends_on', '>=', $date)
            ->value('id');

        if (! is_string($yearId)) {
            throw new DeviceBillHeld(DeviceBillHold::NO_OPEN_YEAR, (string) __('No financial year of this company covers the bill’s date. Add the year, then accept the bill.'));
        }

        $states = array_values(array_filter([$data->placeOfSupply, $data->buyer?->stateCode]));
        $known = GstState::query()->whereIn('code', $states)->pluck('code')->all();

        if (count(array_unique($states)) !== count($known)) {
            throw new DeviceBillHeld(DeviceBillHold::FIGURES_INCONSISTENT, (string) __('The bill’s place of supply or the buyer’s state isn’t a state code.'));
        }

        $party = $this->party($data);
        $lines = $this->items($data, $date);
        $tolerance = (int) $this->settings->get('sync.figures_tolerance_paise', $company);

        $lineTaxes = array_map(fn (DeviceBillLine $line): LineTax => new LineTax(
            grossPaise: $line->grossPaise,
            lineDiscountPaise: $line->lineDiscountPaise,
            billDiscountPaise: $line->billDiscountPaise,
            taxablePaise: $line->taxablePaise,
            rate: Decimal::trim($line->rate),
            cessRate: Decimal::trim($line->cessRate),
            cgstPaise: $line->cgstPaise,
            sgstPaise: $line->sgstPaise,
            igstPaise: $line->igstPaise,
            cessPaise: $line->cessPaise,
            // Accepted figures: each line is its taxable value and tax.
            totalPaise: $accepting ? $line->taxablePaise + $line->taxPaise() : $line->totalPaise,
            taxKind: $line->taxKind,
        ), $data->lines);

        $linesTotal = array_sum(array_map(fn (LineTax $tax): int => $tax->totalPaise, $lineTaxes));
        $roundOff = $accepting ? $data->totalPaise - $linesTotal : $data->roundOffPaise;
        $gap = $accepting ? self::acceptedGap($data, $roundOff) : 0;
        $billDiscountPaise = array_sum(array_map(fn (DeviceBillLine $line): int => $line->billDiscountPaise, $data->lines));
        $billDiscount = $data->billDiscountBasisPoints !== null
            ? Discount::percent($data->billDiscountBasisPoints)
            : ($billDiscountPaise > 0 ? Discount::amount($billDiscountPaise) : null);
        $valueOf = fn (string $kind): int => array_sum(array_map(fn (LineTax $tax): int => $tax->taxKind === $kind ? $tax->taxablePaise : 0, $lineTaxes));

        $tax = new InvoiceTax(
            lines: $lineTaxes,
            grossPaise: array_sum(array_map(fn (LineTax $tax): int => $tax->grossPaise, $lineTaxes)),
            discountPaise: array_sum(array_map(fn (LineTax $tax): int => $tax->lineDiscountPaise + $tax->billDiscountPaise, $lineTaxes)),
            taxablePaise: $valueOf('taxable'),
            exemptPaise: $valueOf('exempt'),
            nilRatedPaise: $valueOf('nil_rated'),
            nonGstPaise: $valueOf('non_gst'),
            cgstPaise: array_sum(array_map(fn (LineTax $tax): int => $tax->cgstPaise, $lineTaxes)),
            sgstPaise: array_sum(array_map(fn (LineTax $tax): int => $tax->sgstPaise, $lineTaxes)),
            igstPaise: array_sum(array_map(fn (LineTax $tax): int => $tax->igstPaise, $lineTaxes)),
            cessPaise: array_sum(array_map(fn (LineTax $tax): int => $tax->cessPaise, $lineTaxes)),
            beforeRoundingPaise: $linesTotal,
            roundOffPaise: $roundOff,
            totalPaise: $data->totalPaise,
        );

        $draftLines = [];

        foreach ($data->lines as $index => $line) {
            [$variant, $pack, $unit, $version] = $lines[$index];
            $draftLines[] = new DraftLine(
                item: $variant->item,
                variant: $variant,
                pack: $pack,
                unit: $unit,
                quantity: $line->quantity,
                factor: $line->factor,
                price: new ResolvedPrice($line->unitPricePaise, $line->priceSource, $data->priceListId, $line->unitPricePaise),
                version: $version,
                discount: self::lineDiscount($line),
                tax: $lineTaxes[$index],
            );
        }

        $draft = new InvoiceDraft(
            id: $id,
            company: $company,
            branch: $branch,
            counter: $counter,
            financialYearId: $yearId,
            documentDate: $date,
            party: $party,
            placeOfSupply: $data->placeOfSupply,
            interState: $data->interState,
            pricesIncludeTax: $data->pricesIncludeTax,
            priceListId: $data->priceListId,
            rounding: $data->rounding,
            billDiscount: $billDiscount,
            lines: $draftLines,
            tax: $tax,
            buyer: $data->buyer,
        );

        $server = $this->serverTax($data, $lines, $party, $company->state_code, $billDiscount);
        $figures = self::figures($data, $tax, $server, $tolerance, $gap);

        return new PreparedDeviceBill(
            device: $device,
            draft: $draft,
            payments: array_map(fn (Payment $payment): Payment => new Payment(
                $payment->mode,
                $payment->amountPaise,
                // What the books can't hold of a printed tender is left out.
                $payment->mode === 'cash' && $payment->tenderedPaise !== null && $payment->tenderedPaise >= $payment->amountPaise ? $payment->tenderedPaise : null,
                // An exchange's new bill: the part its credit note pays.
                $payment->creditNoteId,
            ), $data->payments),
            issuedAt: $data->issuedAt ?? $bill->created_at ?? $bill->document_date,
            cashierId: $data->cashierMembershipId === null ? null : self::stringOrNull(Membership::query()->whereKey($data->cashierMembershipId)->value('user_id')),
            // Device shifts arrive from S7b-3; a shift the server has is named.
            shiftId: $data->shiftId === null ? null : self::stringOrNull(CounterShift::query()->whereKey($data->shiftId)->where('counter_id', $counter->id)->value('id')),
            shop: $data->shop,
            figures: $figures,
            acceptedGapPaise: $gap,
        );
    }

    /**
     * The bill's payload, from the entry it came in or the held entry an
     * Admin accepted.
     *
     * @throws DeviceBillHeld
     */
    private function read(DeviceBill $bill): DeviceBillData
    {
        try {
            return DeviceBillData::from($this->payload($bill));
        } catch (OldBillFormat $e) {
            throw new DeviceBillHeld(DeviceBillHold::OLD_FORMAT, $e->getMessage());
        } catch (InvalidArgumentException $e) {
            throw new DeviceBillHeld(DeviceBillHold::FIGURES_INCONSISTENT, $e->getMessage());
        }
    }

    /**
     * The bill's customer: one the counter made, by its link, or one it
     * pulled. A bill to a registered buyer, or on credit, needs it found.
     *
     * @throws DeviceBillHeld
     */
    private function party(DeviceBillData $data): ?Party
    {
        $partyId = $data->counterCustomerId !== null
            ? CounterCustomerLink::query()->where('counter_customer_id', $data->counterCustomerId)->value('party_id')
            : $data->partyId;
        $party = is_string($partyId) ? Party::query()->find($partyId) : null;

        if ($party === null && ($data->buyerGstin !== null || $data->hasCredit())) {
            throw new DeviceBillHeld(DeviceBillHold::CUSTOMER_REFUSED, (string) __('The bill’s customer isn’t on the server, and a bill to a GST-registered buyer or on credit needs one.'));
        }

        if ($party !== null && $data->buyerGstin !== null && $party->gstin !== $data->buyerGstin) {
            throw new DeviceBillHeld(DeviceBillHold::CUSTOMER_REFUSED, (string) __('The GSTIN printed on the bill isn’t the customer’s.'));
        }

        return $party;
    }

    /**
     * Each line's variant, pack, unit and the tax rate version in force on
     * the bill's date. Five queries.
     *
     * @return array<int, array{ItemVariant, ItemPack|null, Unit, TaxRateVersion}>
     *
     * @throws DeviceBillHeld
     */
    private function items(DeviceBillData $data, string $date): array
    {
        $variantIds = array_values(array_unique(array_map(fn (DeviceBillLine $line): string => $line->variantId, $data->lines)));
        $variants = ItemVariant::query()->with('item')->whereIn('id', $variantIds)->get()->keyBy('id');
        $packIds = array_values(array_unique(array_filter(array_map(fn (DeviceBillLine $line): ?string => $line->packId, $data->lines))));
        $packs = $packIds === [] ? collect() : ItemPack::query()->whereIn('id', $packIds)->get()->keyBy('id');
        $units = Unit::query()
            ->whereIn('id', [...$variants->map(fn (ItemVariant $variant): string => $variant->item->base_unit_id)->all(), ...$packs->pluck('unit_id')->all()])
            ->get()
            ->keyBy('id');
        $rateIds = array_values(array_unique($variants->map(fn (ItemVariant $variant): string => $variant->item->tax_rate_id)->all()));
        $versions = $this->rates->onMany($rateIds, $date);

        $resolved = [];
        $missing = [];
        $noRate = [];

        foreach ($data->lines as $index => $line) {
            $variant = $variants->get($line->variantId);
            $pack = $line->packId === null ? null : $packs->get($line->packId);

            if ($variant === null || ($line->packId !== null && ($pack === null || $pack->item_id !== $variant->item_id))) {
                $missing[] = $line->lineNo;

                continue;
            }

            $version = $versions[$variant->item->tax_rate_id] ?? null;

            if ($version === null) {
                $noRate[] = $line->lineNo;

                continue;
            }

            $unit = $units->get($pack !== null ? $pack->unit_id : $variant->item->base_unit_id)
                ?? throw new LogicException('An item or pack without its unit.');
            $resolved[$index] = [$variant, $pack, $unit, $version];
        }

        if ($missing !== []) {
            throw new DeviceBillHeld(DeviceBillHold::UNKNOWN_ITEM, (string) trans_choice(
                'Line :lines names an item or pack this server doesn’t have.|Lines :lines name items or packs this server doesn’t have.',
                count($missing),
                ['lines' => implode(', ', array_slice($missing, 0, 20))],
            ));
        }

        if ($noRate !== []) {
            throw new DeviceBillHeld(DeviceBillHold::UNKNOWN_ITEM, (string) trans_choice(
                'Line :lines: the item’s tax rate has no rate in force on the bill’s date.|Lines :lines: the items’ tax rates have no rate in force on the bill’s date.',
                count($noRate),
                ['lines' => implode(', ', array_slice($noRate, 0, 20))],
            ));
        }

        return $resolved;
    }

    /**
     * The server's working of the bill (InvoiceMath): the printed
     * quantities, prices and discounts, the server's rates on the bill's
     * date, and InvoiceBuilder's place of supply. Null if it can't be
     * worked out; the bill still posts as printed.
     *
     * @param  array<int, array{ItemVariant, ItemPack|null, Unit, TaxRateVersion}>  $lines
     */
    private function serverTax(DeviceBillData $data, array $lines, ?Party $party, string $companyState, ?Discount $billDiscount): ?InvoiceTax
    {
        $rateIds = array_values(array_unique(array_map(fn (array $line): string => $line[0]->item->tax_rate_id, $lines)));
        $kinds = TaxRate::query()->whereIn('id', $rateIds)->pluck('kind', 'id');
        $place = $party?->gstin !== null
            ? $party->state_code
            : ($data->buyer->stateCode ?? $party->state_code ?? $companyState);
        $inputs = [];

        foreach ($data->lines as $index => $line) {
            [$variant, , , $version] = $lines[$index];
            $inputs[] = new InvoiceLineInput(
                quantity: $line->quantity,
                unitPricePaise: $line->unitPricePaise,
                pricesIncludeTax: $data->pricesIncludeTax,
                terms: TaxTerms::of($version),
                factor: $line->factor,
                discount: self::lineDiscount($line),
                taxKind: (string) ($kinds[$variant->item->tax_rate_id] ?? 'taxable'),
            );
        }

        try {
            return InvoiceMath::calculate($inputs, $place !== $companyState, $billDiscount, $data->rounding);
        } catch (InvalidArgumentException) {
            return null;
        }
    }

    private static function lineDiscount(DeviceBillLine $line): ?Discount
    {
        if ($line->discountBasisPoints !== null) {
            return Discount::percent($line->discountBasisPoints);
        }

        return $line->lineDiscountPaise > 0 ? Discount::amount($line->lineDiscountPaise) : null;
    }

    /**
     * How far printed figures an Admin accepts are from adding up: the
     * round-off's move, each line's total and value off, and a round-off
     * beyond its rounding. Above nil whenever the bill was held for its
     * figures (payments that don't match are never accepted).
     */
    private static function acceptedGap(DeviceBillData $data, int $roundOff): int
    {
        $gap = abs($roundOff - $data->roundOffPaise) + max(0, abs($data->roundOffPaise) - DeviceBillFigureCheck::roundOffLimit($data->rounding));

        foreach ($data->lines as $line) {
            $gap += abs($line->totalPaise - $line->taxablePaise - $line->taxPaise());
            $gap += abs(($data->pricesIncludeTax ? $line->totalPaise : $line->taxablePaise) - ($line->grossPaise - $line->lineDiscountPaise - $line->billDiscountPaise));
        }

        return $gap;
    }

    /**
     * The device_bill_figures row: where the server's working differs from
     * the printed figures beyond the tolerance (per line's tax, and the
     * total), or an Admin accepted a gap. Null when neither.
     *
     * @return array{printed_total_paise: int, server_total_paise: int|null, difference_paise: int, reason: string, lines: list<array{line_no: int, field: string, printed: int|string, server: int|string|null}>}|null
     */
    private static function figures(DeviceBillData $data, InvoiceTax $printed, ?InvoiceTax $server, int $tolerance, int $gap): ?array
    {
        $differences = [];
        $lineDifference = 0;
        $beyond = false;

        if ($server !== null) {
            foreach ($data->lines as $index => $line) {
                $ours = $server->lines[$index];
                $off = 0;

                foreach (['cgst' => [$line->cgstPaise, $ours->cgstPaise], 'sgst' => [$line->sgstPaise, $ours->sgstPaise], 'igst' => [$line->igstPaise, $ours->igstPaise], 'cess' => [$line->cessPaise, $ours->cessPaise]] as $field => [$theirs, $mine]) {
                    if ($theirs !== $mine) {
                        $differences[] = ['line_no' => $line->lineNo, 'field' => $field.'_paise', 'printed' => $theirs, 'server' => $mine];
                        $off += abs($theirs - $mine);
                    }
                }

                if (Decimal::trim($line->rate) !== $ours->rate) {
                    $differences[] = ['line_no' => $line->lineNo, 'field' => 'tax_rate', 'printed' => Decimal::trim($line->rate), 'server' => $ours->rate];
                }

                if ($line->taxKind !== $ours->taxKind) {
                    $differences[] = ['line_no' => $line->lineNo, 'field' => 'tax_kind', 'printed' => $line->taxKind, 'server' => $ours->taxKind];
                }

                $lineDifference += $off;
                $beyond = $beyond || $off > $tolerance;
            }

            $totalOff = abs($printed->totalPaise - $server->totalPaise);
            $beyond = $beyond || $totalOff > $tolerance;

            if ($totalOff > 0) {
                $differences[] = ['line_no' => 0, 'field' => 'total_paise', 'printed' => $printed->totalPaise, 'server' => $server->totalPaise];
            }
        }

        if ($gap > 0) {
            $differences[] = ['line_no' => 0, 'field' => 'round_off_paise', 'printed' => $data->roundOffPaise, 'server' => $printed->roundOffPaise];

            return [
                'printed_total_paise' => $printed->totalPaise,
                'server_total_paise' => $server?->totalPaise,
                'difference_paise' => $gap,
                'reason' => DeviceBillFigures::ACCEPTED,
                'lines' => $differences,
            ];
        }

        if ($server === null || ! $beyond) {
            return null;
        }

        return [
            'printed_total_paise' => $printed->totalPaise,
            'server_total_paise' => $server->totalPaise,
            'difference_paise' => max(abs($printed->totalPaise - $server->totalPaise), $lineDifference),
            'reason' => DeviceBillFigures::RECOMPUTED,
            'lines' => $differences,
        ];
    }

    /**
     * A credit note's draft from its printed figures (ADR 0044 amendment),
     * with the bill it returns held under the returns lock, and the new
     * bill an exchange settles.
     *
     * @throws DeviceBillHeld|DeviceNoteWaits
     */
    private function prepareNote(DeviceBill $bill, bool $accepting): PreparedDeviceNote
    {
        $data = $this->readNote($bill);
        $device = Device::query()->findOrFail($bill->device_id);
        $counter = Counter::query()->with('branch.company')->findOrFail($bill->counter_id);
        $branch = $counter->branch;
        $company = $branch->company ?? throw new LogicException('A branch belongs to a company.');
        $invoice = $this->noteInvoice($data, $accepting);

        if ($invoice->company_id !== $company->id) {
            throw new DeviceBillHeld(DeviceBillHold::FIGURES_INCONSISTENT, (string) __('The bill this credit note returns was issued by another company (GSTIN).'));
        }

        // Held to the commit, as at the web counter: two returns of the same
        // bill never both pass the check of what is left (ADR 0041).
        $this->db->connection()->select('SELECT pg_catalog.pg_advisory_xact_lock(?, pg_catalog.hashtext(?))', [SalesReturns::RETURNS_LOCK_CLASS, $invoice->id]);

        $problems = $accepting ? DeviceNoteFigureCheck::blocking($data, $invoice->inter_state) : DeviceNoteFigureCheck::problems($data, $invoice->inter_state);

        if ($accepting && $data->refundedPaise() !== $data->totalPaise) {
            $problems[] = DeviceNoteFigureCheck::refundsProblem($data).' '.(string) __('A credit note is accepted only when its refunds match its total: reject it, with the reason.');
        }

        if ($problems !== []) {
            throw new DeviceBillHeld(DeviceBillHold::FIGURES_INCONSISTENT, implode(' ', $problems));
        }

        $date = $bill->document_date->toDateString();

        if ($date < $invoice->document_date->toDateString()) {
            throw new DeviceBillHeld(DeviceBillHold::FIGURES_INCONSISTENT, (string) __('The credit note is dated before its bill.'));
        }

        $yearId = FinancialYear::query()
            ->where('company_id', $company->id)
            ->where('starts_on', '<=', $date)
            ->where('ends_on', '>=', $date)
            ->value('id');

        if (! is_string($yearId)) {
            throw new DeviceBillHeld(DeviceBillHold::NO_OPEN_YEAR, (string) __('No financial year of this company covers the credit note’s date. Add the year, then accept the note.'));
        }

        $earlier = $this->returns->earlier($invoice);
        $asked = $this->askedLines($data, $invoice, $earlier['returned']);
        [$reduces, $afterCutoff] = $this->returns->gstOf($invoice, $date);

        try {
            $server = SalesReturns::returnTax($invoice, $asked, $earlier, $reduces);
        } catch (LogicException|InvalidArgumentException) {
            // Earlier notes refunded more than their share: nothing to compare with.
            $server = null;
        }

        // Printed as reducing GST after the cutoff (s.34(2)): the server's
        // cutoff wins, the tax goes into the value, and it is flagged.
        $moveTax = $data->gstReduced && ! $reduces && $data->taxPaise() > 0;
        $lineTaxes = [];

        foreach ($data->lines as $index => $line) {
            $tax = $moveTax ? 0 : $line->taxPaise();
            $taxable = $line->taxablePaise + ($moveTax ? $line->taxPaise() : 0);
            $lineTaxes[] = new ReturnLineTax(
                quantity: $line->quantity,
                taxKind: $asked[$index][0]->tax_kind,
                grossPaise: $line->grossPaise,
                lineDiscountPaise: $line->lineDiscountPaise,
                billDiscountPaise: $line->billDiscountPaise,
                taxablePaise: $taxable,
                cgstPaise: $moveTax ? 0 : $line->cgstPaise,
                sgstPaise: $moveTax ? 0 : $line->sgstPaise,
                igstPaise: $moveTax ? 0 : $line->igstPaise,
                cessPaise: $moveTax ? 0 : $line->cessPaise,
                // Accepted figures: each line is its value and tax.
                totalPaise: $accepting ? $taxable + $tax : $line->totalPaise,
            );
        }

        $linesTotal = array_sum(array_map(fn (ReturnLineTax $tax): int => $tax->totalPaise, $lineTaxes));
        $roundOff = $accepting ? $data->totalPaise - $linesTotal : $data->roundOffPaise;
        $gap = $accepting ? self::acceptedNoteGap($data, $roundOff) : 0;
        $sum = fn (string $field, ?string $kind = null): int => array_sum(array_map(
            fn (ReturnLineTax $line): int => $kind === null || $line->taxKind === $kind ? $line->{$field} : 0,
            $lineTaxes,
        ));
        $tax = new ReturnTax(
            lines: $lineTaxes,
            grossPaise: $sum('grossPaise'),
            discountPaise: $sum('lineDiscountPaise') + $sum('billDiscountPaise'),
            taxablePaise: $sum('taxablePaise', 'taxable'),
            exemptPaise: $sum('taxablePaise', 'exempt'),
            nilRatedPaise: $sum('taxablePaise', 'nil_rated'),
            nonGstPaise: $sum('taxablePaise', 'non_gst'),
            cgstPaise: $sum('cgstPaise'),
            sgstPaise: $sum('sgstPaise'),
            igstPaise: $sum('igstPaise'),
            cessPaise: $sum('cessPaise'),
            roundOffPaise: $roundOff,
            totalPaise: $data->totalPaise,
        );
        $gstReduced = $data->gstReduced && $reduces;

        foreach ($data->refunds as $refund) {
            if ($refund->mode === 'credit' && $invoice->party_id === null) {
                throw new DeviceBillHeld(DeviceBillHold::FIGURES_INCONSISTENT, (string) __('Only a bill with a customer can be refunded to the customer’s account.'));
            }
        }

        $draft = new CreditNoteDraft(
            id: $bill->id,
            invoice: $invoice,
            company: $company,
            branch: $branch,
            counter: $counter,
            financialYearId: $yearId,
            documentDate: $date,
            gstReduced: $gstReduced,
            afterCutoff: $afterCutoff,
            awaitsRecipientReversal: $gstReduced && $invoice->buyer_gstin !== null && $tax->cgstPaise + $tax->sgstPaise + $tax->igstPaise + $tax->cessPaise > 0,
            tax: $tax,
            lines: $this->returns->withCost($invoice, $asked, $earlier['returned'], $lineTaxes),
            refundable: [],
        );

        [$exchange, $exchangeNumber] = $this->exchangeOf($bill, $data, $accepting);
        $tolerance = (int) $this->settings->get('sync.figures_tolerance_paise', $company);

        return new PreparedDeviceNote(
            device: $device,
            draft: $draft,
            refunds: $data->refunds,
            issuedAt: $data->issuedAt ?? $bill->created_at ?? $bill->document_date,
            cashierId: $data->cashierMembershipId === null ? null : self::stringOrNull(Membership::query()->whereKey($data->cashierMembershipId)->value('user_id')),
            shiftId: $data->shiftId === null ? null : self::stringOrNull(CounterShift::query()->whereKey($data->shiftId)->where('counter_id', $counter->id)->value('id')),
            shop: $data->shop,
            figures: self::noteFigures($data, $tax, $server, $tolerance, $gap, $moveTax),
            acceptedGapPaise: $gap + ($exchange->acceptedGapPaise ?? 0),
            exchange: $exchange,
            exchangeNumber: $exchangeNumber,
        );
    }

    /**
     * The bill a note returns, in the books: a web bill, or a device's
     * once posted. A device's bill still held holds the note; one rejected
     * holds it for rejection; one waiting (or not received yet) makes it
     * wait.
     *
     * @throws DeviceBillHeld|DeviceNoteWaits
     */
    private function noteInvoice(DeviceNoteData $data, bool $accepting): SalesInvoice
    {
        $invoice = SalesInvoice::query()->with(['lines', 'payments'])->find($data->invoiceId);

        if ($invoice !== null) {
            return $invoice;
        }

        // The bill a counter sent, or an exchange's new bill, sent in its
        // note's entry and held or rejected with it.
        $sent = DeviceBill::query()->find($data->invoiceId);
        $exchange = $sent === null ? DeviceBill::query()->where('exchange_bill_id', $data->invoiceId)->first() : null;
        $entry = $sent ?? $exchange;
        $hold = $entry === null ? null : DeviceBillHold::query()->with('decision')->where('device_bill_id', $entry->id)->first();

        if ($entry !== null && $hold !== null && $hold->decision?->decision === DeviceBillHoldDecision::REJECTED) {
            throw new DeviceBillHeld(DeviceBillHold::BILL_REJECTED, $exchange !== null
                ? (string) __('Its bill was the new bill of exchange :number, which was rejected, so this credit note can only be rejected too.', ['number' => $entry->number])
                : (string) __('Its bill :number was rejected, so this credit note can only be rejected too.', ['number' => $entry->number]));
        }

        if ($entry !== null && $hold !== null && $hold->decision === null) {
            throw new DeviceBillHeld(DeviceBillHold::BILL_HELD, $exchange !== null
                ? (string) __('Its bill is the new bill of exchange :number, which is held. Decide the exchange first, then this credit note.', ['number' => $entry->number])
                : (string) __('Its bill :number is held. Decide the bill first, then this credit note.', ['number' => $entry->number]));
        }

        throw new DeviceNoteWaits;
    }

    /**
     * Each printed line's bill line, once, and what comes back of it, in
     * thousandths of its unit: no more than is left over all notes.
     *
     * @param  array<string, int>  $returned  bill line ID => thousandths back already
     * @return list<array{0: SalesInvoiceLine, 1: int}>
     *
     * @throws DeviceBillHeld
     */
    private function askedLines(DeviceNoteData $data, SalesInvoice $invoice, array $returned): array
    {
        $byNo = $invoice->lines->keyBy('line_no');
        $asked = [];
        $unread = [];
        $taxed = [];
        $beyond = [];
        $seen = [];

        foreach ($data->lines as $line) {
            $sold = $byNo->get($line->invoiceLineNo);

            if (! $sold instanceof SalesInvoiceLine || isset($seen[$sold->id])) {
                $unread[] = $line->lineNo;

                continue;
            }

            $seen[$sold->id] = true;

            if ($sold->tax_kind !== 'taxable' && $line->taxPaise() !== 0) {
                $taxed[] = $line->lineNo;
            }

            $milli = Quantity::toMilli($line->quantity);
            $left = Quantity::toMilli($sold->quantity) - ($returned[$sold->id] ?? 0);

            if ($milli > $left) {
                $unit = Unit::query()->find($sold->unit_id);
                $left = max($left, 0);
                $words = [
                    'line' => $line->lineNo,
                    'item' => $sold->item_name,
                    'asked' => $unit === null ? $line->quantity : Quantity::shown($milli, $unit->system_key, $unit->symbol),
                    'left' => $unit === null ? Quantity::fromMilli($left) : Quantity::shown($left, $unit->system_key, $unit->symbol),
                ];
                $beyond[] = (string) match (true) {
                    $left === 0 => __('Line :line returns :asked of “:item”, but none of it is left on the bill.', $words),
                    $left <= 1000 => __('Line :line returns :asked of “:item”, but only :left is left on the bill.', $words),
                    default => __('Line :line returns :asked of “:item”, but only :left are left on the bill.', $words),
                };
            }

            $asked[] = [$sold, $milli];
        }

        if ($unread !== []) {
            throw new DeviceBillHeld(DeviceBillHold::FIGURES_INCONSISTENT, (string) trans_choice(
                'Line :lines doesn’t name a line of the bill, once.|Lines :lines don’t name lines of the bill, once each.',
                count($unread),
                ['lines' => implode(', ', array_slice($unread, 0, 20))],
            ));
        }

        if ($taxed !== []) {
            throw new DeviceBillHeld(DeviceBillHold::FIGURES_INCONSISTENT, (string) trans_choice(
                'Line :lines carries tax, but the goods were sold without GST.|Lines :lines carry tax, but the goods were sold without GST.',
                count($taxed),
                ['lines' => implode(', ', array_slice($taxed, 0, 20))],
            ));
        }

        if ($beyond !== []) {
            throw new DeviceBillHeld(DeviceBillHold::RETURN_EXCEEDS_SALE, implode(' ', array_slice($beyond, 0, 5)));
        }

        return $asked;
    }

    /**
     * An exchange's new bill, prepared from the note's entry, and the
     * number it printed. What its note sets against it must be what it
     * takes from the note.
     *
     * @return array{0: PreparedDeviceBill|null, 1: string|null}
     *
     * @throws DeviceBillHeld
     */
    private function exchangeOf(DeviceBill $bill, DeviceNoteData $data, bool $accepting): array
    {
        $new = $data->exchange;

        if ($new === null) {
            return [null, null];
        }

        $taken = array_sum(array_map(fn (Payment $payment): int => $payment->mode === SalesInvoicePayment::EXCHANGE ? $payment->amountPaise : 0, $new->payments));

        if ($taken !== $data->exchangePaise() || $taken === 0) {
            throw new DeviceBillHeld(DeviceBillHold::FIGURES_INCONSISTENT, (string) __('The credit note sets ₹:set against the new bill, but the new bill takes ₹:taken from it.', [
                'set' => Rupees::fromPaise($data->exchangePaise()),
                'taken' => Rupees::fromPaise($taken),
            ]));
        }

        try {
            $prepared = $this->prepareBill($bill, $new->bill->id, $new, $accepting);
        } catch (DeviceBillHeld $held) {
            throw new DeviceBillHeld($held->reason, (string) __('The exchange’s new bill :number: :reason', ['number' => $new->bill->number, 'reason' => $held->getMessage()]));
        }

        return [$prepared, $new->bill->number];
    }

    /**
     * The note's payload, from the entry it came in or the held entry an
     * Admin accepted.
     *
     * @throws DeviceBillHeld
     */
    private function readNote(DeviceBill $bill): DeviceNoteData
    {
        try {
            return DeviceNoteData::from($this->payload($bill));
        } catch (OldBillFormat $e) {
            throw new DeviceBillHeld(DeviceBillHold::OLD_FORMAT, $e->getMessage());
        } catch (InvalidArgumentException $e) {
            throw new DeviceBillHeld(DeviceBillHold::FIGURES_INCONSISTENT, $e->getMessage());
        }
    }

    /**
     * The entry's data, as received.
     *
     * @return array<array-key, mixed>
     *
     * @throws DeviceBillHeld
     */
    private function payload(DeviceBill $bill): array
    {
        $payload = $bill->sync_entry_id !== null
            ? SyncEntry::query()->whereKey($bill->sync_entry_id)->value('payload')
            : SyncHeldEntry::query()->whereKey($bill->held_entry_id)->value('payload');

        try {
            $entry = json_decode(is_string($payload) ? $payload : '', true, 32, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw new DeviceBillHeld(DeviceBillHold::FIGURES_INCONSISTENT, (string) __('This bill can’t be read.'));
        }

        return is_array($entry) && is_array($entry['data'] ?? null)
            ? $entry['data']
            : throw new DeviceBillHeld(DeviceBillHold::FIGURES_INCONSISTENT, (string) __('This bill can’t be read.'));
    }

    /**
     * How far a note's printed figures an Admin accepts are from adding up:
     * the round-off's move, a round-off beyond the limit, and each line's
     * total off its value and tax.
     */
    private static function acceptedNoteGap(DeviceNoteData $data, int $roundOff): int
    {
        $gap = abs($roundOff - $data->roundOffPaise) + max(0, abs($data->roundOffPaise) - ReturnMath::MAX_ROUND_OFF);

        foreach ($data->lines as $line) {
            $gap += abs($line->totalPaise - $line->taxablePaise - $line->taxPaise());
        }

        return $gap;
    }

    /**
     * The device_bill_figures row for a note: where the server's working
     * (ReturnMath, the bill's own tax, the server's cutoff) differs beyond
     * the tolerance, an Admin accepted a gap, or the server's cutoff took
     * out GST the note printed as reduced, which is always recorded.
     *
     * @return array{printed_total_paise: int, server_total_paise: int|null, difference_paise: int, reason: string, lines: list<array{line_no: int, field: string, printed: int|string, server: int|string|null}>}|null
     */
    private static function noteFigures(DeviceNoteData $data, ReturnTax $posted, ?ReturnTax $server, int $tolerance, int $gap, bool $movedTax): ?array
    {
        $differences = [];
        $lineDifference = 0;
        $beyond = false;

        if ($server !== null) {
            foreach ($data->lines as $index => $line) {
                $ours = $server->lines[$index];
                $off = 0;

                foreach (['cgst' => [$line->cgstPaise, $ours->cgstPaise], 'sgst' => [$line->sgstPaise, $ours->sgstPaise], 'igst' => [$line->igstPaise, $ours->igstPaise], 'cess' => [$line->cessPaise, $ours->cessPaise]] as $field => [$theirs, $mine]) {
                    if ($theirs !== $mine) {
                        $differences[] = ['line_no' => $line->lineNo, 'field' => $field.'_paise', 'printed' => $theirs, 'server' => $mine];
                        $off += abs($theirs - $mine);
                    }
                }

                $lineDifference += $off;
                $beyond = $beyond || $off > $tolerance;
            }

            $totalOff = abs($data->totalPaise - $server->totalPaise);
            $beyond = $beyond || $totalOff > $tolerance || ($movedTax && $lineDifference > 0);

            if ($totalOff > 0) {
                $differences[] = ['line_no' => 0, 'field' => 'total_paise', 'printed' => $data->totalPaise, 'server' => $server->totalPaise];
            }
        } elseif ($movedTax) {
            foreach ($data->lines as $line) {
                foreach (['cgst' => $line->cgstPaise, 'sgst' => $line->sgstPaise, 'igst' => $line->igstPaise, 'cess' => $line->cessPaise] as $field => $theirs) {
                    if ($theirs !== 0) {
                        $differences[] = ['line_no' => $line->lineNo, 'field' => $field.'_paise', 'printed' => $theirs, 'server' => 0];
                        $lineDifference += $theirs;
                    }
                }
            }

            $beyond = $lineDifference > 0;
        }

        if ($movedTax) {
            $differences[] = ['line_no' => 0, 'field' => 'gst_reduced', 'printed' => 'yes', 'server' => 'no'];
        }

        if ($gap > 0) {
            $differences[] = ['line_no' => 0, 'field' => 'round_off_paise', 'printed' => $data->roundOffPaise, 'server' => $posted->roundOffPaise];

            return [
                'printed_total_paise' => $data->totalPaise,
                'server_total_paise' => $server?->totalPaise,
                'difference_paise' => $gap + $lineDifference,
                'reason' => DeviceBillFigures::ACCEPTED,
                'lines' => $differences,
            ];
        }

        if (! $beyond) {
            return null;
        }

        return [
            'printed_total_paise' => $data->totalPaise,
            'server_total_paise' => $server?->totalPaise,
            'difference_paise' => max(abs($data->totalPaise - ($server->totalPaise ?? $data->totalPaise)), $lineDifference),
            'reason' => DeviceBillFigures::RECOMPUTED,
            'lines' => $differences,
        ];
    }

    private static function stringOrNull(mixed $value): ?string
    {
        return is_string($value) ? $value : null;
    }
}
