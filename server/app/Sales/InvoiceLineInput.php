<?php

declare(strict_types=1);

namespace App\Sales;

/**
 * One line, as InvoiceMath takes it: a quantity of the unit sold (the base
 * unit, or a pack holding `factor` pieces), its price for that unit, and
 * the tax terms in force on the document's date.
 */
final readonly class InvoiceLineInput
{
    public function __construct(
        public string $quantity,
        public int $unitPricePaise,
        public bool $pricesIncludeTax,
        public TaxTerms $terms,
        public string $factor = '1',
        public ?Discount $discount = null,
        /** The tax rate's kind: taxable, exempt, nil_rated or non_gst. */
        public string $taxKind = 'taxable',
    ) {}
}
