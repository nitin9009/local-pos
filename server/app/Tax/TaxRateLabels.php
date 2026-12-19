<?php

declare(strict_types=1);

namespace App\Tax;

use App\Masters\DefaultMasters;
use App\Models\TaxRate;
use App\Models\TaxRateVersion;
use App\Support\Decimal;

/**
 * How tax rates are named where one is chosen: the item form's options,
 * the import guide and the names an import accepts. A rate whose name
 * doesn't already say today's rate shows it in brackets ("Exempt (0%)"),
 * as rateOption() does in the item form.
 */
final readonly class TaxRateLabels
{
    public function __construct(private TaxRates $rates) {}

    /**
     * Rates not archived, in TaxRateOrder, each with its name as shown,
     * today's rate and the label the form shows.
     *
     * @return list<array{id: string, name: string, system_key: string|null, stored_name: string, kind: string, rate: string|null, rate_today: string|null, label: string}>
     */
    public function today(): array
    {
        $rates = TaxRate::query()->whereNull('archived_at')->get(['id', 'name', 'kind', 'system_key']);
        $today = $this->rates->onMany(array_values($rates->pluck('id')->all()), TaxRates::today());
        $list = [];

        foreach ($rates as $rate) {
            $name = DefaultMasters::shownName('tax_rates', $rate->system_key, $rate->name);
            $version = $today[$rate->id] ?? null;
            $rateToday = $version === null ? null : self::rateText($version);
            $list[] = [
                'id' => $rate->id,
                'name' => $name,
                'system_key' => $rate->system_key,
                'stored_name' => $rate->name,
                'kind' => $rate->kind,
                'rate' => $version === null ? null : Decimal::trim($version->rate),
                'rate_today' => $rateToday,
                'label' => self::label($name, $rateToday),
            ];
        }

        usort($list, TaxRateOrder::compare(...));

        return $list;
    }

    /** "5%", or "5% / 18%" with a price slab. */
    public static function rateText(TaxRateVersion $version): string
    {
        $rate = Decimal::trim($version->rate).'%';

        return $version->hasSlab() && $version->rate_above !== null
            ? $rate.' / '.Decimal::trim($version->rate_above).'%'
            : $rate;
    }

    /**
     * The name, with today's rate in brackets unless the name already
     * says it ("GST 5%" stays; "Exempt" becomes "Exempt (0%)").
     */
    public static function label(string $name, ?string $rateToday): string
    {
        if ($rateToday === null) {
            return $name;
        }

        foreach (explode(' / ', $rateToday) as $part) {
            if (preg_match('/(^|[^\d.])'.preg_quote($part, '/').'/u', $name) !== 1) {
                return "{$name} ({$rateToday})";
            }
        }

        return $name;
    }
}
