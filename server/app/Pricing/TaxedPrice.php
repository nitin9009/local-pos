<?php

declare(strict_types=1);

namespace App\Pricing;

use App\Models\TaxRateVersion;
use App\Support\Decimal;
use App\Support\Ratio;

/**
 * A price both with and without tax, at one version of its tax rate (ADR
 * 0030 §5), for reading: quotes, margin. Billing works out an invoice's
 * tax itself, from the document's date. Pure, like PriceResolver.
 *
 * A price slab goes by the value of one piece before tax, so a pack's
 * price is divided by its factor, and a price that includes tax is taken
 * at the lower rate first: ₹2,600 with tax is ₹2,476.19 at 5%, inside a
 * ₹2,500 slab.
 *
 * With no version in force, only the side the price is already on is
 * known.
 */
final readonly class TaxedPrice
{
    /** 100% in ten-thousandths of a percent, the scale of a rate. */
    private const WHOLE = 1_000_000;

    private function __construct(
        public ?int $withPaise,
        public ?int $withoutPaise,
    ) {}

    public static function of(int $paise, bool $includesTax, ?TaxRateVersion $version, string $factor = '1'): self
    {
        if ($version === null) {
            return $includesTax ? new self($paise, null) : new self(null, $paise);
        }

        $cess = Decimal::scaled($version->cess_rate, 4);
        $pieces = Decimal::scaled($factor, 3);
        $rateFor = fn (int $beforeTax): int => Decimal::scaled($version->rateFor(Ratio::halfUp($beforeTax, 1000, $pieces)), 4) + $cess;

        if ($includesTax) {
            $lower = Decimal::scaled($version->rate, 4) + $cess;
            $rate = $rateFor(Ratio::halfUp($paise, self::WHOLE, self::WHOLE + $lower));

            return new self($paise, Ratio::halfUp($paise, self::WHOLE, self::WHOLE + $rate));
        }

        return new self(Ratio::halfUp($paise, self::WHOLE + $rateFor($paise), self::WHOLE), $paise);
    }
}
