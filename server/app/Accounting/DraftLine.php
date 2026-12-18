<?php

declare(strict_types=1);

namespace App\Accounting;

/**
 * One line of a voucher about to be posted: a debit or a credit, in paise,
 * to one account of the company. A line on the customers or suppliers
 * account names the party. The GST fields are what GSTR-1 and GSTR-3B are
 * built from (ADR 0031 §4); a journal usually leaves them empty.
 */
final readonly class DraftLine
{
    public function __construct(
        public string $accountId,
        public int $debitPaise,
        public int $creditPaise,
        public ?string $partyId = null,
        public ?string $taxRate = null,
        public ?string $supplyType = null,
        public ?string $supplyTo = null,
        public ?string $placeOfSupply = null,
    ) {}

    /** The same line the other way round, for a reversal. */
    public function reversed(): self
    {
        return new self($this->accountId, $this->creditPaise, $this->debitPaise, $this->partyId, $this->taxRate, $this->supplyType, $this->supplyTo, $this->placeOfSupply);
    }

    /**
     * What the content hash covers, in a fixed order.
     *
     * @return list<int|string|null>
     */
    public function canonical(): array
    {
        return [$this->accountId, $this->partyId, $this->debitPaise, $this->creditPaise, $this->taxRate, $this->supplyType, $this->supplyTo, $this->placeOfSupply];
    }
}
