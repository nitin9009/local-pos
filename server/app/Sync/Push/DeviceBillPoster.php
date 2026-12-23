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
use App\Models\FinancialYear;
use App\Models\GstState;
use App\Models\ItemPack;
use App\Models\ItemVariant;
use App\Models\Membership;
use App\Models\Party;
use App\Models\SalesInvoice;
use App\Models\SyncEntry;
use App\Models\SyncHeldEntry;
use App\Models\TaxRate;
use App\Models\TaxRateVersion;
use App\Models\Unit;
use App\Models\Voucher;
use App\Notices\Notices;
use App\Pricing\ResolvedPrice;
use App\Sales\Discount;
use App\Sales\DraftLine;
use App\Sales\InvoiceDraft;
use App\Sales\InvoiceLineInput;
use App\Sales\InvoiceMath;
use App\Sales\InvoiceStore;
use App\Sales\InvoiceTax;
use App\Sales\LineTax;
use App\Sales\Payment;
use App\Sales\TaxTerms;
use App\Settings\Settings;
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
 * S7a's waiting poster. A bill posts as printed: its lines, tax, round-off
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
        private PostingService $posting,
        private Notices $notices,
        private DatabaseManager $db,
    ) {}

    public function post(DeviceBill $bill): BillPosting
    {
        $this->lock($bill);

        // Credit notes post from S7b-2; until then they wait.
        if ($bill->doc_type === PushEntry::CREDIT_NOTE) {
            return new BillPosting(BillPosting::WAITING);
        }

        $posted = $this->posted($bill);

        if ($posted !== null) {
            return $posted;
        }

        $hold = DeviceBillHold::query()->where('device_bill_id', $bill->id)->first();

        if ($hold !== null) {
            return new BillPosting(BillPosting::HELD, null, $hold->reason);
        }

        try {
            $prepared = $this->prepare($bill, false);
        } catch (DeviceBillHeld $held) {
            return $this->hold($bill, $held->reason, $held->getMessage());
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
    public function prepareAccepted(DeviceBill $bill): PreparedDeviceBill
    {
        $this->lock($bill);

        try {
            return $this->prepare($bill, true);
        } catch (DeviceBillHeld $held) {
            throw new InvalidArgumentException($held->getMessage());
        }
    }

    /**
     * Stores the bill's invoice, its figures if any, and posts it, in a
     * savepoint.
     *
     * @throws FieldErrors|QueryException|InvalidArgumentException
     */
    public function postPrepared(DeviceBill $bill, PreparedDeviceBill $prepared): BillPosting
    {
        return $this->db->connection()->transaction(function () use ($bill, $prepared): BillPosting {
            $invoice = $this->store->insert(
                $prepared->draft, $bill->number, null, $prepared->device, $prepared->issuedAt, $prepared->payments,
                $prepared->shiftId, $prepared->cashierId, $prepared->shop,
            );

            if ($prepared->figures !== null) {
                (new DeviceBillFigures)->forceFill([
                    'tenant_id' => $bill->tenant_id,
                    'invoice_id' => $invoice->id,
                    ...$prepared->figures,
                ])->save();
            }

            $voucher = $this->posting->postSale($invoice, null, $prepared->device);

            return new BillPosting(BillPosting::POSTED, $voucher->id);
        });
    }

    private function lock(DeviceBill $bill): void
    {
        $this->db->connection()->select('SELECT pg_advisory_xact_lock(?, hashtext(?))', [self::LOCK_CLASS, $bill->id]);
    }

    private function posted(DeviceBill $bill): ?BillPosting
    {
        if (! SalesInvoice::query()->whereKey($bill->id)->exists()) {
            return null;
        }

        $voucherId = Voucher::query()
            ->where('source_type', 'sales_invoice')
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
            'reason' => $reason,
        ]);

        return new BillPosting(BillPosting::HELD, null, $reason);
    }

    /**
     * @throws DeviceBillHeld
     */
    private function prepare(DeviceBill $bill, bool $accepting): PreparedDeviceBill
    {
        $data = $this->read($bill);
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
            id: $bill->id,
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
        $payload = $bill->sync_entry_id !== null
            ? SyncEntry::query()->whereKey($bill->sync_entry_id)->value('payload')
            : SyncHeldEntry::query()->whereKey($bill->held_entry_id)->value('payload');

        try {
            $entry = json_decode(is_string($payload) ? $payload : '', true, 32, JSON_THROW_ON_ERROR);
            $data = is_array($entry) && is_array($entry['data'] ?? null) ? $entry['data'] : throw new InvalidArgumentException((string) __('This bill can’t be read.'));

            return DeviceBillData::from($data);
        } catch (OldBillFormat $e) {
            throw new DeviceBillHeld(DeviceBillHold::OLD_FORMAT, $e->getMessage());
        } catch (JsonException) {
            throw new DeviceBillHeld(DeviceBillHold::FIGURES_INCONSISTENT, (string) __('This bill can’t be read.'));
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

    private static function stringOrNull(mixed $value): ?string
    {
        return is_string($value) ? $value : null;
    }
}
