<?php

declare(strict_types=1);

namespace App\Sales;

/**
 * One refund of a credit note (ADR 0041 §6): the amount given back in one
 * mode. "credit" goes back to the bill's customer's account; "exchange",
 * the part set against a new bill, is made only by an exchange.
 */
final readonly class Refund
{
    public function __construct(
        public string $mode,
        public int $amountPaise,
    ) {}
}
