<?php

declare(strict_types=1);

namespace App\Sales;

use App\Models\Counter;

/**
 * A return as the counter sends it (ADR 0041): the credit note's UUID, made
 * when the return starts (its idempotency key), the counter taking it, the
 * invoice it credits, the note's date and what comes back of which line.
 */
final readonly class ReturnRequest
{
    /**
     * @param  list<ReturnRequestLine>  $lines
     */
    public function __construct(
        public string $id,
        public Counter $counter,
        public string $invoiceId,
        public string $documentDate,
        public array $lines,
    ) {}
}
