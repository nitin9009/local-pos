<?php

declare(strict_types=1);

namespace App\Accounting;

/**
 * One move of a voucher's stock about to be posted (ADR 0032): a quantity
 * of a variant into (positive) or out of (negative) a godown, in the
 * item's base unit with up to three decimals, and its value in paise with
 * the same sign. How it was worked out (the quantity and unit typed, and
 * whether the rate was typed or the saved cost) goes into the audit entry.
 */
final readonly class StockDraftLine
{
    /**
     * @param  string  $quantity  canonical decimal, "-" in front for a move out
     * @param  array{quantity: string, pack_id: string|null, rate: string}|null  $entered  what was typed: the quantity, the pack (null for the base unit), and where the rate came from: "typed", "saved" (the saved cost), "average" (the stock's value on hand ÷ its quantity) or, on a stock adjustment not yet valued, "stock"
     */
    public function __construct(
        public string $godownId,
        public string $variantId,
        public string $quantity,
        public int $valuePaise,
        public ?array $entered = null,
    ) {}

    /** The same move the other way, for a reversal. */
    public function reversed(): self
    {
        $quantity = str_starts_with($this->quantity, '-') ? substr($this->quantity, 1) : '-'.$this->quantity;

        return new self($this->godownId, $this->variantId, $quantity, -$this->valuePaise);
    }

    /**
     * What the content hash covers, in a fixed order.
     *
     * @return list<int|string|null>
     */
    public function canonical(): array
    {
        return [$this->godownId, $this->variantId, $this->quantity, $this->valuePaise, $this->entered['pack_id'] ?? null, $this->entered['rate'] ?? null];
    }
}
