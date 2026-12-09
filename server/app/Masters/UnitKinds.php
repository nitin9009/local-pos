<?php

declare(strict_types=1);

namespace App\Masters;

/**
 * Whether a unit counts things (pieces, boxes, dozens) or measures them
 * (weight, volume, length, area), by its GST Unit Quantity Code. A pack of
 * an item counted in pieces is a count unit, and a pack of an item sold by
 * weight is a measure: "1 kg = 1000 pcs" means nothing.
 */
final class UnitKinds
{
    /** UQC codes that measure; every other code counts. */
    public const MEASURES = [
        'CBM', 'CCM', 'CMS', 'GMS', 'GYD', 'KGS', 'KLR', 'KME', 'LTR', 'MLT',
        'MTR', 'MTS', 'QTL', 'SQF', 'SQM', 'SQY', 'TON', 'UGS', 'YDS',
    ];

    public static function measures(string $uqc): bool
    {
        return in_array($uqc, self::MEASURES, true);
    }
}
