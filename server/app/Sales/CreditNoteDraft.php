<?php

declare(strict_types=1);

namespace App\Sales;

use App\Models\Branch;
use App\Models\Company;
use App\Models\Counter;
use App\Models\SalesInvoice;

/**
 * A credit note built by SalesReturns and not yet saved: what CreditNoteStore
 * writes, exactly. refundable is what is left to refund in each mode the
 * bill was paid in, after earlier notes.
 */
final readonly class CreditNoteDraft
{
    /**
     * @param  list<CreditNoteDraftLine>  $lines
     * @param  array<string, int>  $refundable  mode => paise
     */
    public function __construct(
        public string $id,
        public SalesInvoice $invoice,
        public Company $company,
        public Branch $branch,
        public Counter $counter,
        public string $financialYearId,
        public string $documentDate,
        public bool $gstReduced,
        public bool $afterCutoff,
        public bool $awaitsRecipientReversal,
        public ReturnTax $tax,
        public array $lines,
        public array $refundable,
    ) {}

    public function costPaise(): int
    {
        return array_sum(array_map(fn (CreditNoteDraftLine $line): int => $line->costPaise, $this->lines));
    }
}
