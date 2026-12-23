<?php

declare(strict_types=1);

namespace App\Sales;

/**
 * What the person taking a return may do (ADR 0041 §6): the most one
 * credit note may come to (their roles' most generous return limit at
 * the counter), and whether they may refund more in a mode than the bill
 * took in it (sales.approve at the counter).
 */
final readonly class ReturnLimits
{
    public function __construct(
        public int $maxReturnPaise,
        public bool $mayExceedModeCaps,
    ) {}
}
