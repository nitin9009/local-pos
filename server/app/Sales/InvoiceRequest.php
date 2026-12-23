<?php

declare(strict_types=1);

namespace App\Sales;

use App\Models\Counter;

/**
 * A bill as a counter or the web counter asks for it (ADR 0036). `id` is
 * the invoice's UUID, made where the bill was made: the idempotency key.
 * `maxDiscountBasisPoints` is the biller's limit at the counter: from the
 * role (TenantAccess::limits) or the PIN session (CounterSessions::limits).
 * `buyer` is what was typed of the buyer on the bill (Rule 46(f)).
 */
final readonly class InvoiceRequest
{
    /**
     * @param  list<InvoiceRequestLine>  $lines
     */
    public function __construct(
        public string $id,
        public Counter $counter,
        public string $documentDate,
        public array $lines,
        public int $maxDiscountBasisPoints,
        public ?string $partyId = null,
        public ?Discount $billDiscount = null,
        public ?Buyer $buyer = null,
    ) {}
}
