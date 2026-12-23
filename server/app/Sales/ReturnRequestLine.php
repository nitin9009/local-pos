<?php

declare(strict_types=1);

namespace App\Sales;

/**
 * What comes back of one invoice line: a quantity in the line's own unit.
 */
final readonly class ReturnRequestLine
{
    public function __construct(
        public string $invoiceLineId,
        public string $quantity,
    ) {}
}
