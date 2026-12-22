<?php

declare(strict_types=1);

namespace App\Sales;

use App\Models\Branch;
use App\Models\Company;
use App\Models\Counter;
use App\Models\Party;

/**
 * A bill that passed every check a save makes, with its figures (ADR
 * 0036). Saved, with its number and voucher, by App\Sales\InvoiceStore.
 */
final readonly class InvoiceDraft
{
    /**
     * @param  list<DraftLine>  $lines
     */
    public function __construct(
        public string $id,
        public Company $company,
        public Branch $branch,
        public Counter $counter,
        public string $financialYearId,
        public string $documentDate,
        public ?Party $party,
        public string $placeOfSupply,
        public bool $interState,
        public bool $pricesIncludeTax,
        public ?string $priceListId,
        public string $rounding,
        public ?Discount $billDiscount,
        public array $lines,
        public InvoiceTax $tax,
    ) {}
}
