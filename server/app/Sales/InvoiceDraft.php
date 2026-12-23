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
 * The buyer is the customer chosen, with what was typed on the bill
 * (Rule 46(f), ADR 0035 §13) on this bill only.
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
        public ?Buyer $buyer = null,
    ) {}

    /** The customer's name, else the name typed on the bill. */
    public function buyerName(): ?string
    {
        return $this->party !== null ? $this->party->name : $this->buyer?->name;
    }

    /** The address typed on the bill, else the customer's. */
    public function buyerAddress(): ?string
    {
        if ($this->buyer?->address !== null) {
            return $this->buyer->address;
        }

        if ($this->party === null) {
            return null;
        }

        $address = implode(', ', array_filter(
            [$this->party->address, $this->party->city, $this->party->pin_code],
            fn (?string $part): bool => $part !== null && trim($part) !== '',
        ));

        return $address === '' ? null : $address;
    }

    /** A registered buyer's state; else the state typed on the bill, else the customer's. */
    public function buyerStateCode(): ?string
    {
        if ($this->party?->gstin !== null) {
            return $this->party->state_code;
        }

        return $this->buyer->stateCode ?? $this->party?->state_code;
    }
}
