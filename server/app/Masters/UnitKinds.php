<?php

declare(strict_types=1);

namespace App\Masters;

/**
 * What a unit counts or measures, by its GST Unit Quantity Code: count
 * (pieces, boxes, bags, dozens), weight, volume, length or area.
 *
 * Packs follow the item's unit (ADR 0028): an item counted in pieces packs
 * only in count units ("1 kg = 1000 pcs" means nothing). A measured item
 * packs in count units too (1 bag = 25 kg, 1 tin = 15 l) or in its own
 * kind of measure (1 kg = 1000 g, by the fixed conversion), never in
 * another kind (no litre pack for an item sold by the kg).
 */
final class UnitKinds
{
    public const COUNT = 'count';

    /** UQC codes that measure, by kind; every other code counts. */
    public const MEASURES = [
        'weight' => ['GMS', 'KGS', 'MTS', 'QTL', 'TON'],
        'volume' => ['CBM', 'CCM', 'KLR', 'LTR', 'MLT', 'UGS'],
        'length' => ['CMS', 'GYD', 'KME', 'MTR', 'YDS'],
        'area' => ['SQF', 'SQM', 'SQY'],
    ];

    /** @return 'count'|'weight'|'volume'|'length'|'area' */
    public static function kind(string $uqc): string
    {
        foreach (self::MEASURES as $kind => $codes) {
            if (in_array($uqc, $codes, true)) {
                return $kind;
            }
        }

        return self::COUNT;
    }

    public static function measures(string $uqc): bool
    {
        return self::kind($uqc) !== self::COUNT;
    }

    /** Whether a unit may be a pack of an item sold in $base. */
    public static function mayPack(string $base, string $pack): bool
    {
        $packKind = self::kind($pack);

        return $packKind === self::COUNT || $packKind === self::kind($base);
    }
}
