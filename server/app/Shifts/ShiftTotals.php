<?php

declare(strict_types=1);

namespace App\Shifts;

/**
 * What a shift's posted documents and cash moves add up to (ADR 0042 §3),
 * in paise. Cash is expected in the drawer; UPI and card are what reached
 * their clearing accounts; credit is shown, never counted.
 */
final readonly class ShiftTotals
{
    /**
     * @param  array<string, int>  $paid  by mode: cash, upi, card, credit, exchange
     * @param  array<string, int>  $refunded  by mode
     */
    public function __construct(
        public int $floatPaise,
        public array $paid,
        public array $refunded,
        public int $cashInPaise,
        public int $cashOutPaise,
        public int $billCount,
        public int $billsPaise,
        public int $noteCount,
        public int $notesPaise,
        public int $exchangeCount,
    ) {}

    public function paid(string $mode): int
    {
        return $this->paid[$mode] ?? 0;
    }

    public function refunded(string $mode): int
    {
        return $this->refunded[$mode] ?? 0;
    }

    public function expectedCashPaise(): int
    {
        return $this->floatPaise + $this->paid('cash') - $this->refunded('cash') + $this->cashInPaise - $this->cashOutPaise;
    }

    public function expectedUpiPaise(): int
    {
        return $this->paid('upi') - $this->refunded('upi');
    }

    public function expectedCardPaise(): int
    {
        return $this->paid('card') - $this->refunded('card');
    }

    /** Sold on credit less credit given back: shown, never counted. */
    public function creditPaise(): int
    {
        return $this->paid('credit') - $this->refunded('credit');
    }
}
