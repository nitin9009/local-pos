<?php

declare(strict_types=1);

namespace App\Sync\Push;

use App\Models\SalesInvoicePayment;
use App\Pricing\PriceSource;
use App\Sales\Buyer;
use App\Sales\Payment;
use App\Support\Decimal;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * A counter app's bill as it printed (ADR 0044, entry format version 1):
 * who billed, the buyer, every line with its figures, the round-off, the
 * total and the payments. The server stores these figures as they are and
 * works the bill out again only to compare (DeviceBillPoster).
 *
 * from() checks shape only: types, UUIDs, signs and sizes. Whether the
 * figures add up is DeviceBillFigureCheck's question, and whether the
 * items exist the poster's.
 */
final readonly class DeviceBillData
{
    public const VERSION = 1;

    /** The most lines a bill has (InvoiceBuilder::MAX_LINES). */
    private const MAX_LINES = 1000;

    private const TAX_KINDS = ['taxable', 'exempt', 'nil_rated', 'non_gst'];

    private const ROUNDING = ['none', '0.50', '1.00'];

    private const MODES = ['cash', 'upi', 'card', 'credit'];

    /** Shop details as printed: the columns ShopDetails::columns() fills. */
    private const SHOP = ['name' => 200, 'legal_name' => 200, 'address' => 500, 'signatory' => 60];

    /**
     * @param  list<DeviceBillLine>  $lines
     * @param  list<Payment>  $payments
     * @param  array{shop_name: string, shop_legal_name: string, shop_address: string, signatory_name: string}|null  $shop
     */
    private function __construct(
        public BillData $bill,
        public ?CarbonImmutable $issuedAt,
        public ?string $cashierMembershipId,
        public ?string $shiftId,
        /** The counter's own ID for a customer it made (counter_customer_links). */
        public ?string $counterCustomerId,
        /** A customer the counter pulled from the server. */
        public ?string $partyId,
        /** The buyer's GSTIN as printed: a B2B bill. */
        public ?string $buyerGstin,
        public ?Buyer $buyer,
        public string $placeOfSupply,
        public bool $interState,
        public bool $pricesIncludeTax,
        public string $rounding,
        public ?string $priceListId,
        public ?int $billDiscountBasisPoints,
        public array $lines,
        public int $roundOffPaise,
        public int $totalPaise,
        public array $payments,
        /** The marking it printed: "original" for a tax invoice's first print. */
        public ?string $copy,
        public ?array $shop,
    ) {}

    /** Whether the bill names a customer (a counter's or the server's). */
    public function namesCustomer(): bool
    {
        return $this->counterCustomerId !== null || $this->partyId !== null;
    }

    public function cashPaise(): int
    {
        return array_sum(array_map(fn (Payment $payment): int => $payment->mode === 'cash' ? $payment->amountPaise : 0, $this->payments));
    }

    public function paidPaise(): int
    {
        return array_sum(array_map(fn (Payment $payment): int => $payment->amountPaise, $this->payments));
    }

    public function hasCredit(): bool
    {
        foreach ($this->payments as $payment) {
            if ($payment->mode === 'credit') {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  array<array-key, mixed>  $data
     * @param  string|null  $exchangeNoteId  for an exchange's new bill: the credit note it is settled by, which its "exchange" payment names
     *
     * @throws OldBillFormat when the bill predates version 1 (S7a)
     * @throws InvalidArgumentException with a translated reason
     */
    public static function from(array $data, ?string $exchangeNoteId = null): self
    {
        $bill = BillData::from($data);

        if (! array_key_exists('v', $data) && ! array_key_exists('lines', $data)) {
            throw new OldBillFormat((string) __('This bill was sent before the bill format was fixed: it has no lines to post.'));
        }

        if (($data['v'] ?? null) !== self::VERSION) {
            throw new InvalidArgumentException((string) __('This bill’s format version isn’t one this server reads.'));
        }

        $lines = $data['lines'] ?? null;

        if (! is_array($lines) || ! array_is_list($lines) || $lines === [] || count($lines) > self::MAX_LINES) {
            throw new InvalidArgumentException((string) __('The bill needs its lines, from 1 to 1,000.'));
        }

        $payments = $data['payments'] ?? null;

        if (! is_array($payments) || ! array_is_list($payments) || $payments === [] || count($payments) > 20) {
            throw new InvalidArgumentException((string) __('The bill needs its payments, from 1 to 20.'));
        }

        $customer = $data['customer'] ?? null;

        if ($customer !== null && ! is_array($customer)) {
            throw new InvalidArgumentException((string) __('The bill’s customer can’t be read.'));
        }

        $buyer = $data['buyer'] ?? null;

        if ($buyer !== null && ! is_array($buyer)) {
            throw new InvalidArgumentException((string) __('The buyer’s details on the bill can’t be read.'));
        }

        $place = $data['place_of_supply'] ?? null;
        $rounding = $data['rounding'] ?? null;

        if (! is_string($place) || preg_match('/^\d{2}$/', $place) !== 1 || ! is_bool($data['inter_state'] ?? null) || ! is_bool($data['prices_include_tax'] ?? null)) {
            throw new InvalidArgumentException((string) __('The bill needs its place of supply and its tax basis.'));
        }

        if (! is_string($rounding) || ! in_array($rounding, self::ROUNDING, true)) {
            throw new InvalidArgumentException((string) __('The bill needs its rounding: none, 0.50 or 1.00.'));
        }

        $gstin = self::text($data, 'buyer_gstin', 15);

        if ($gstin !== null && strlen($gstin) !== 15) {
            throw new InvalidArgumentException((string) __('The buyer’s GSTIN on the bill can’t be read.'));
        }

        $copy = $data['copy'] ?? null;

        if ($copy !== null && $copy !== 'original') {
            throw new InvalidArgumentException((string) __('The bill’s copy marking can’t be read.'));
        }

        return new self(
            bill: $bill,
            issuedAt: self::time($data['issued_at'] ?? null),
            cashierMembershipId: self::uuid($data, 'cashier_membership_id'),
            shiftId: self::uuid($data, 'shift_id'),
            counterCustomerId: is_array($customer) ? self::uuid($customer, 'counter_id') : null,
            partyId: is_array($customer) ? self::uuid($customer, 'party_id') : null,
            buyerGstin: $gstin === null ? null : strtoupper($gstin),
            buyer: is_array($buyer) ? new Buyer(
                self::text($buyer, 'name', 200),
                self::text($buyer, 'address', 500),
                self::text($buyer, 'delivery_address', 500),
                self::text($buyer, 'state_code', 2),
            ) : null,
            placeOfSupply: $place,
            interState: (bool) $data['inter_state'],
            pricesIncludeTax: (bool) $data['prices_include_tax'],
            rounding: $rounding,
            priceListId: self::uuid($data, 'price_list_id'),
            billDiscountBasisPoints: self::basisPoints($data, 'bill_discount_basis_points'),
            lines: array_map(fn (mixed $line, int $index): DeviceBillLine => self::line($line, $index + 1), $lines, array_keys($lines)),
            roundOffPaise: self::paise($data, 'round_off_paise', true),
            totalPaise: self::paise($data, 'total_paise'),
            payments: array_map(fn (mixed $payment): Payment => self::payment($payment, $exchangeNoteId), $payments),
            copy: $copy,
            shop: self::shop($data['shop'] ?? null),
        );
    }

    private static function line(mixed $line, int $lineNo): DeviceBillLine
    {
        if (! is_array($line)) {
            throw new InvalidArgumentException((string) __('Line :line of the bill can’t be read.', ['line' => $lineNo]));
        }

        $variant = self::uuid($line, 'variant_id');
        $quantity = is_string($line['quantity'] ?? null) ? Decimal::parse($line['quantity'], 12, 3) : null;
        $factor = is_string($line['factor'] ?? null) ? Decimal::parse($line['factor'], 12, 3) : null;
        $source = is_string($line['price_source'] ?? null) ? PriceSource::tryFrom($line['price_source']) : null;
        $kind = $line['tax_kind'] ?? null;
        $rate = is_string($line['tax_rate'] ?? null) ? Decimal::parse($line['tax_rate'], 3, 4) : null;
        $cess = is_string($line['cess_rate'] ?? null) ? Decimal::parse($line['cess_rate'], 3, 4) : null;

        if ($variant === null || $quantity === null || Decimal::isZero($quantity) || $factor === null || Decimal::isZero($factor)
            || $source === null || ! is_string($kind) || ! in_array($kind, self::TAX_KINDS, true) || $rate === null || $cess === null) {
            throw new InvalidArgumentException((string) __('Line :line of the bill needs its item, quantity, price source and tax terms.', ['line' => $lineNo]));
        }

        try {
            return new DeviceBillLine(
                lineNo: $lineNo,
                variantId: $variant,
                packId: self::uuid($line, 'pack_id'),
                quantity: $quantity,
                factor: $factor,
                unitPricePaise: self::paise($line, 'unit_price_paise'),
                priceSource: $source,
                taxKind: $kind,
                rate: $rate,
                cessRate: $cess,
                discountBasisPoints: self::basisPoints($line, 'discount_basis_points'),
                grossPaise: self::paise($line, 'gross_paise'),
                lineDiscountPaise: self::paise($line, 'line_discount_paise'),
                billDiscountPaise: self::paise($line, 'bill_discount_paise'),
                taxablePaise: self::paise($line, 'taxable_paise'),
                cgstPaise: self::paise($line, 'cgst_paise'),
                sgstPaise: self::paise($line, 'sgst_paise'),
                igstPaise: self::paise($line, 'igst_paise'),
                cessPaise: self::paise($line, 'cess_paise'),
                totalPaise: self::paise($line, 'total_paise'),
            );
        } catch (InvalidArgumentException) {
            throw new InvalidArgumentException((string) __('Line :line of the bill needs each of its amounts, in paise.', ['line' => $lineNo]));
        }
    }

    private static function payment(mixed $payment, ?string $exchangeNoteId): Payment
    {
        $mode = is_array($payment) ? ($payment['mode'] ?? null) : null;
        $amount = is_array($payment) ? ($payment['amount_paise'] ?? null) : null;
        $tendered = is_array($payment) ? ($payment['tendered_paise'] ?? null) : null;
        // Only an exchange's new bill is paid partly by its credit note.
        $modes = $exchangeNoteId === null ? self::MODES : [...self::MODES, SalesInvoicePayment::EXCHANGE];

        if (! is_string($mode) || ! in_array($mode, $modes, true) || ! is_int($amount) || $amount <= 0 || ($tendered !== null && ! is_int($tendered))) {
            throw new InvalidArgumentException((string) __('Each payment on the bill needs a mode (cash, UPI, card or credit) and an amount above zero.'));
        }

        return new Payment($mode, $amount, $mode === 'cash' ? $tendered : null, $mode === SalesInvoicePayment::EXCHANGE ? $exchangeNoteId : null);
    }

    /**
     * @return array{shop_name: string, shop_legal_name: string, shop_address: string, signatory_name: string}|null
     */
    public static function shop(mixed $shop): ?array
    {
        if ($shop === null) {
            return null;
        }

        if (! is_array($shop)) {
            throw new InvalidArgumentException((string) __('The shop’s details on the bill can’t be read.'));
        }

        $read = [];

        foreach (self::SHOP as $key => $max) {
            $value = $shop[$key] ?? '';

            if (! is_string($value) || mb_strlen($value) > $max) {
                throw new InvalidArgumentException((string) __('The shop’s details on the bill can’t be read.'));
            }

            $read[$key] = trim($value);
        }

        if ($read['name'] === '') {
            return null;
        }

        return [
            'shop_name' => $read['name'],
            'shop_legal_name' => $read['legal_name'] === '' ? $read['name'] : $read['legal_name'],
            'shop_address' => $read['address'],
            'signatory_name' => $read['signatory'],
        ];
    }

    /**
     * @param  array<array-key, mixed>  $data
     */
    public static function uuid(array $data, string $key): ?string
    {
        $value = $data[$key] ?? null;

        if ($value === null) {
            return null;
        }

        if (! is_string($value) || ! Str::isUuid($value)) {
            throw new InvalidArgumentException((string) __('The bill’s :field must be a UUID.', ['field' => $key]));
        }

        return strtolower($value);
    }

    /**
     * @param  array<array-key, mixed>  $data
     */
    private static function text(array $data, string $key, int $max): ?string
    {
        $value = $data[$key] ?? null;

        if ($value === null) {
            return null;
        }

        if (! is_string($value) || mb_strlen($value) > $max) {
            throw new InvalidArgumentException((string) __('The bill’s :field can’t be read.', ['field' => $key]));
        }

        $value = trim($value);

        return $value === '' ? null : $value;
    }

    /**
     * @param  array<array-key, mixed>  $data
     */
    public static function paise(array $data, string $key, bool $signed = false): int
    {
        $value = $data[$key] ?? null;

        if (! is_int($value) || (! $signed && $value < 0) || abs($value) > 9_000_000_000_000) {
            throw new InvalidArgumentException((string) __('The bill’s :field must be a whole number of paise.', ['field' => $key]));
        }

        return $value;
    }

    /**
     * @param  array<array-key, mixed>  $data
     */
    private static function basisPoints(array $data, string $key): ?int
    {
        $value = $data[$key] ?? null;

        if ($value === null) {
            return null;
        }

        if (! is_int($value) || $value < 0 || $value > 10_000) {
            throw new InvalidArgumentException((string) __('The bill’s :field must be from 0 to 10,000 basis points.', ['field' => $key]));
        }

        return $value;
    }

    public static function time(mixed $value): ?CarbonImmutable
    {
        if (! is_string($value) || $value === '') {
            return null;
        }

        // In UTC: Eloquent writes a time without its offset, so a device's
        // "+05:30" would otherwise be stored 5½ hours late.
        try {
            return CarbonImmutable::parse($value)->utc();
        } catch (\Throwable) {
            throw new InvalidArgumentException((string) __('The bill’s time of issue must be a date and time.'));
        }
    }
}
