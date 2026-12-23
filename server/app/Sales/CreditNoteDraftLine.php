<?php

declare(strict_types=1);

namespace App\Sales;

use App\Models\SalesInvoiceLine;

/**
 * One line of a credit note about to be saved: the invoice line, its share
 * of the line's amounts, what comes back in the base unit, and the cost
 * the stock comes back at (the sale's own).
 */
final readonly class CreditNoteDraftLine
{
    public function __construct(
        public SalesInvoiceLine $invoiceLine,
        public ReturnLineTax $tax,
        public string $baseQuantity,
        public int $costPaise,
    ) {}
}
