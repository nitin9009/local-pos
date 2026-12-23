<?php

declare(strict_types=1);

namespace App\Sync\Push;

use App\Models\Device;
use App\Sales\InvoiceDraft;
use App\Sales\Payment;
use Carbon\CarbonImmutable;

/**
 * A counter's bill, ready to store and post as printed (ADR 0044): the
 * draft built from its printed figures, who billed and in which shift,
 * and, when the server's working differs beyond the tolerance or an Admin
 * accepted a gap, the row for device_bill_figures.
 */
final readonly class PreparedDeviceBill
{
    /**
     * @param  list<Payment>  $payments
     * @param  array{shop_name: string, shop_legal_name: string, shop_address: string, signatory_name: string}|null  $shop
     * @param  array{printed_total_paise: int, server_total_paise: int|null, difference_paise: int, reason: string, lines: list<array{line_no: int, field: string, printed: int|string, server: int|string|null}>}|null  $figures
     */
    public function __construct(
        public Device $device,
        public InvoiceDraft $draft,
        public array $payments,
        public CarbonImmutable $issuedAt,
        public ?string $cashierId,
        public ?string $shiftId,
        public ?array $shop,
        public ?array $figures,
        /** What an Admin's acceptance moves to Round-off beyond what printed; 0 otherwise. */
        public int $acceptedGapPaise,
    ) {}
}
