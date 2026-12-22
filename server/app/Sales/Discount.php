<?php

declare(strict_types=1);

namespace App\Sales;

use App\Support\Ratio;
use InvalidArgumentException;

/**
 * A discount on a line or a bill: a percentage in basis points (500 is 5%)
 * or an amount in paise, never both.
 */
final readonly class Discount
{
    private function __construct(
        public ?int $basisPoints,
        public ?int $paise,
    ) {}

    public static function percent(int $basisPoints): self
    {
        if ($basisPoints < 0 || $basisPoints > 10_000) {
            throw new InvalidArgumentException('A percentage discount is 0 to 100%.');
        }

        return new self($basisPoints, null);
    }

    public static function amount(int $paise): self
    {
        if ($paise < 0) {
            throw new InvalidArgumentException('A discount is never negative.');
        }

        return new self(null, $paise);
    }

    /** The discount on $paise, half up to the paisa for a percentage. */
    public function of(int $paise): int
    {
        return $this->basisPoints === null ? (int) $this->paise : Ratio::halfUp($paise, $this->basisPoints, 10_000);
    }
}
