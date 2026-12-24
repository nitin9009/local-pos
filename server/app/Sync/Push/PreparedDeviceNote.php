<?php

declare(strict_types=1);

namespace App\Sync\Push;

use App\Models\Device;
use App\Sales\CreditNoteDraft;
use App\Sales\Refund;
use Carbon\CarbonImmutable;

/**
 * A counter's credit note, ready to store and post as printed (ADR 0044
 * amendment): the draft built from its printed shares of the bill's lines,
 * with stock coming back at the sale's own cost; its refunds; who issued
 * it; the device_bill_figures row if the server's working differs; and,
 * for an exchange, the new bill it settles, posted with it.
 */
final readonly class PreparedDeviceNote
{
    /**
     * @param  list<Refund>  $refunds
     * @param  array{shop_name: string, shop_legal_name: string, shop_address: string, signatory_name: string}|null  $shop
     * @param  array{printed_total_paise: int, server_total_paise: int|null, difference_paise: int, reason: string, lines: list<array{line_no: int, field: string, printed: int|string, server: int|string|null}>}|null  $figures
     */
    public function __construct(
        public Device $device,
        public CreditNoteDraft $draft,
        public array $refunds,
        public CarbonImmutable $issuedAt,
        public ?string $cashierId,
        public ?string $shiftId,
        public ?array $shop,
        public ?array $figures,
        /** What an Admin's acceptance moves to Round-off beyond what printed, on the note and its new bill; 0 otherwise. */
        public int $acceptedGapPaise,
        public ?PreparedDeviceBill $exchange = null,
        /** The number the exchange's new bill printed. */
        public ?string $exchangeNumber = null,
    ) {}
}
