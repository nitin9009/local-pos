<?php

declare(strict_types=1);

namespace App\Sales;

use App\Models\TaxRateVersion;
use App\Support\Decimal;
use InvalidArgumentException;

/**
 * What one tax rate version charges, as plain values (ADR 0026 §3 and its
 * slab amendment): `rate` up to the slab's threshold a piece, `rateAbove`
 * beyond it, plus cess. Rates are percent strings: "5", "0.25".
 */
final readonly class TaxTerms
{
    public function __construct(
        public string $rate,
        public string $cessRate = '0',
        public ?int $slabThresholdPaise = null,
        public ?string $rateAbove = null,
    ) {
        if (($slabThresholdPaise === null) !== ($rateAbove === null)) {
            throw new InvalidArgumentException('A slab has both a threshold and a rate above it.');
        }
    }

    public static function of(TaxRateVersion $version): self
    {
        return new self($version->rate, $version->cess_rate, $version->slab_threshold_paise, $version->rate_above);
    }

    /**
     * The rate for one piece worth $piecePaise after discount, before tax:
     * `rate` up to and including the threshold, `rateAbove` beyond it.
     * Trimmed: "5", "18", "0.25".
     */
    public function rateFor(int $piecePaise): string
    {
        if ($piecePaise < 0) {
            throw new InvalidArgumentException('A piece\'s value is never negative.');
        }

        if ($this->slabThresholdPaise !== null && $this->rateAbove !== null && $piecePaise > $this->slabThresholdPaise) {
            return Decimal::trim($this->rateAbove);
        }

        return Decimal::trim($this->rate);
    }
}
