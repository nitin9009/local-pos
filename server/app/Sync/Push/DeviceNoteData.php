<?php

declare(strict_types=1);

namespace App\Sync\Push;

use App\Models\SalesInvoicePayment;
use App\Sales\Refund;
use App\Stock\Quantity;
use App\Support\Decimal;
use Carbon\CarbonImmutable;
use InvalidArgumentException;

/**
 * A counter app's credit note as printed (ADR 0044 amendment, entry
 * format version 1): the bill it returns, each line's printed share of
 * that bill's line, whether it printed GST as reduced, the round-off, the
 * total and the refunds. An exchange's note also carries the new bill it
 * settles, in the bill's own format (DeviceBillData), as one entry.
 *
 * from() checks shape only. Whether the figures add up is
 * DeviceNoteFigureCheck's question; whether the bill and its lines exist,
 * and how much of each is left, the poster's.
 */
final readonly class DeviceNoteData
{
    public const VERSION = 1;

    private const MAX_LINES = 1000;

    private const MAX_REFUNDS = 20;

    /**
     * @param  list<DeviceNoteLine>  $lines
     * @param  list<Refund>  $refunds
     * @param  array{shop_name: string, shop_legal_name: string, shop_address: string, signatory_name: string}|null  $shop
     */
    private function __construct(
        public BillData $note,
        public string $invoiceId,
        public ?CarbonImmutable $issuedAt,
        public ?string $cashierMembershipId,
        public ?string $shiftId,
        /** Whether the note printed GST as reduced (CGST s.34). */
        public bool $gstReduced,
        public array $lines,
        public int $roundOffPaise,
        public int $totalPaise,
        public array $refunds,
        public ?array $shop,
        public ?DeviceBillData $exchange,
    ) {}

    public function refundedPaise(): int
    {
        return array_sum(array_map(fn (Refund $refund): int => $refund->amountPaise, $this->refunds));
    }

    /** What the note sets against an exchange's new bill. */
    public function exchangePaise(): int
    {
        return array_sum(array_map(fn (Refund $refund): int => $refund->mode === SalesInvoicePayment::EXCHANGE ? $refund->amountPaise : 0, $this->refunds));
    }

    public function taxPaise(): int
    {
        return array_sum(array_map(fn (DeviceNoteLine $line): int => $line->taxPaise(), $this->lines));
    }

    /**
     * @param  array<array-key, mixed>  $data
     *
     * @throws OldBillFormat when the note predates version 1 (S7a)
     * @throws InvalidArgumentException with a translated reason
     */
    public static function from(array $data): self
    {
        $note = BillData::from($data);

        if (! array_key_exists('v', $data) && ! array_key_exists('lines', $data)) {
            throw new OldBillFormat((string) __('This credit note was sent before the format was fixed: it has no lines to post.'));
        }

        if (($data['v'] ?? null) !== self::VERSION) {
            throw new InvalidArgumentException((string) __('This credit note’s format version isn’t one this server reads.'));
        }

        if ($note->invoiceId === null) {
            throw new InvalidArgumentException((string) __('The credit note names its bill by the bill’s UUID.'));
        }

        if (! is_bool($data['gst_reduced'] ?? null)) {
            throw new InvalidArgumentException((string) __('The credit note needs to say whether it printed GST as reduced.'));
        }

        $lines = $data['lines'] ?? null;

        if (! is_array($lines) || ! array_is_list($lines) || $lines === [] || count($lines) > self::MAX_LINES) {
            throw new InvalidArgumentException((string) __('The credit note needs its lines, from 1 to 1,000.'));
        }

        $refunds = $data['refunds'] ?? null;

        if (! is_array($refunds) || ! array_is_list($refunds) || count($refunds) > self::MAX_REFUNDS) {
            throw new InvalidArgumentException((string) __('The credit note needs its refunds, at most 20.'));
        }

        $exchange = $data['exchange'] ?? null;

        return new self(
            note: $note,
            invoiceId: $note->invoiceId,
            issuedAt: DeviceBillData::time($data['issued_at'] ?? null),
            cashierMembershipId: DeviceBillData::uuid($data, 'cashier_membership_id'),
            shiftId: DeviceBillData::uuid($data, 'shift_id'),
            gstReduced: (bool) $data['gst_reduced'],
            lines: array_map(fn (mixed $line, int $index): DeviceNoteLine => self::line($line, $index + 1), $lines, array_keys($lines)),
            roundOffPaise: DeviceBillData::paise($data, 'round_off_paise', true),
            totalPaise: DeviceBillData::paise($data, 'total_paise'),
            refunds: array_map(fn (mixed $refund): Refund => self::refund($refund, $exchange !== null), $refunds),
            shop: DeviceBillData::shop($data['shop'] ?? null),
            // BillData::from checked its UUID, number, date and type.
            exchange: is_array($exchange) ? DeviceBillData::from($exchange, $note->id) : null,
        );
    }

    private static function line(mixed $line, int $lineNo): DeviceNoteLine
    {
        if (! is_array($line)) {
            throw new InvalidArgumentException((string) __('Line :line of the credit note can’t be read.', ['line' => $lineNo]));
        }

        $invoiceLine = $line['invoice_line_no'] ?? null;
        $quantity = is_string($line['quantity'] ?? null) ? Decimal::parse($line['quantity'], 12, 3) : null;

        if (! is_int($invoiceLine) || $invoiceLine < 1 || $invoiceLine > self::MAX_LINES || $quantity === null || Quantity::toMilli($quantity) <= 0) {
            throw new InvalidArgumentException((string) __('Line :line of the credit note needs the bill’s line it returns, and how much comes back.', ['line' => $lineNo]));
        }

        try {
            return new DeviceNoteLine(
                lineNo: $lineNo,
                invoiceLineNo: $invoiceLine,
                quantity: Decimal::trim($quantity),
                grossPaise: DeviceBillData::paise($line, 'gross_paise'),
                lineDiscountPaise: DeviceBillData::paise($line, 'line_discount_paise'),
                billDiscountPaise: DeviceBillData::paise($line, 'bill_discount_paise'),
                taxablePaise: DeviceBillData::paise($line, 'taxable_paise'),
                cgstPaise: DeviceBillData::paise($line, 'cgst_paise'),
                sgstPaise: DeviceBillData::paise($line, 'sgst_paise'),
                igstPaise: DeviceBillData::paise($line, 'igst_paise'),
                cessPaise: DeviceBillData::paise($line, 'cess_paise'),
                totalPaise: DeviceBillData::paise($line, 'total_paise'),
            );
        } catch (InvalidArgumentException) {
            throw new InvalidArgumentException((string) __('Line :line of the credit note needs each of its amounts, in paise.', ['line' => $lineNo]));
        }
    }

    private static function refund(mixed $refund, bool $exchange): Refund
    {
        $mode = is_array($refund) ? ($refund['mode'] ?? null) : null;
        $amount = is_array($refund) ? ($refund['amount_paise'] ?? null) : null;
        // Only an exchange's note is settled partly against its new bill.
        $modes = $exchange ? [...SalesInvoicePayment::MODES, SalesInvoicePayment::EXCHANGE] : SalesInvoicePayment::MODES;

        if (! is_string($mode) || ! in_array($mode, $modes, true) || ! is_int($amount) || $amount <= 0) {
            throw new InvalidArgumentException((string) __('Each refund on the credit note needs a mode (cash, UPI, card, the customer’s account or an exchange) and an amount above zero.'));
        }

        return new Refund($mode, $amount);
    }
}
