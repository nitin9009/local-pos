<?php

declare(strict_types=1);

namespace App\Sync\Push;

use Carbon\CarbonImmutable;

/**
 * One entry of a pushed batch (ADR 0039): its UUID (the idempotency key),
 * its place in the device's sequence, its kind, the counter's own time,
 * and its data. $canonical is the whole entry as one JSON text, and
 * $sha256 its hash, which a resent entry must match.
 */
final readonly class PushEntry
{
    public const SALES_INVOICE = 'sales_invoice';

    public const BILL_OF_SUPPLY = 'bill_of_supply';

    public const CREDIT_NOTE = 'credit_note';

    public const PIN_EVENT = 'pin_event';

    public const CUSTOMER = 'customer';

    /** Shifts from the counter app (S7b-3a), applied by DeviceShiftEntries. */
    public const SHIFT_OPEN = 'shift_open';

    public const SHIFT_HANDOVER = 'shift_handover';

    public const CASH_MOVE = 'cash_move';

    public const BILL_CLEARED = 'bill_cleared';

    public const SHIFT_CLOSE = 'shift_close';

    /** A bill reprinted at the counter app (A6-0), by CounterBillEvents. */
    public const BILL_REPRINTED = 'bill_reprinted';

    /** A held bill discarded at the counter app (A6-0), by CounterBillEvents. */
    public const BILL_DISCARDED = 'bill_discarded';

    /** A credit note reprinted at the counter app (A7-1c), by CounterBillEvents. */
    public const CREDIT_NOTE_REPRINTED = 'credit_note_reprinted';

    /** The kinds that name the cashier's membership. */
    public const NAME_MEMBERSHIPS = [self::PIN_EVENT, self::BILL_REPRINTED, self::BILL_DISCARDED, self::CREDIT_NOTE_REPRINTED];

    public const BILLS = [self::SALES_INVOICE, self::BILL_OF_SUPPLY, self::CREDIT_NOTE];

    /**
     * @param  array<array-key, mixed>  $data
     */
    public function __construct(
        public string $id,
        public int $seq,
        public string $kind,
        public ?CarbonImmutable $deviceTime,
        public array $data,
        public string $canonical,
        public string $sha256,
    ) {}

    public function isBill(): bool
    {
        return in_array($this->kind, self::BILLS, true);
    }
}
