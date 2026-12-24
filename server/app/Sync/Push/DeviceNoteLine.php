<?php

declare(strict_types=1);

namespace App\Sync\Push;

/**
 * One line of a counter app's credit note as printed (ADR 0044 amendment):
 * which line of the bill comes back, how much of it, and its printed
 * share of that line's amounts.
 */
final readonly class DeviceNoteLine
{
    public function __construct(
        public int $lineNo,
        /** The bill's line_no: 1 for its first line. */
        public int $invoiceLineNo,
        /** In the bill line's own unit, as the bill sold it. */
        public string $quantity,
        public int $grossPaise,
        public int $lineDiscountPaise,
        public int $billDiscountPaise,
        public int $taxablePaise,
        public int $cgstPaise,
        public int $sgstPaise,
        public int $igstPaise,
        public int $cessPaise,
        public int $totalPaise,
    ) {}

    public function taxPaise(): int
    {
        return $this->cgstPaise + $this->sgstPaise + $this->igstPaise + $this->cessPaise;
    }
}
