<?php

declare(strict_types=1);

namespace App\Sales;

/**
 * One payment towards a bill (ADR 0040 §3): the amount applied in one mode,
 * and for cash what was handed over. A split payment is several. The
 * change (tendered less the amount) is never posted.
 */
final readonly class Payment
{
    public function __construct(
        public string $mode,
        public int $amountPaise,
        public ?int $tenderedPaise = null,
    ) {}
}
