<?php

declare(strict_types=1);

namespace App\Pricing;

/**
 * Where a price came from (ADR 0030 §3). An invoice line stores the value,
 * and the offline counter sends it, so a value's meaning never changes and
 * none is ever removed: add a new one instead. PriceResolverTest pins them.
 */
enum PriceSource: string
{
    /** The variant's own sale price. */
    case Item = 'item_price';

    /** The pack's own price. */
    case Pack = 'pack_price';

    /** The variant's sale price × the pack's factor. */
    case ItemTimesPack = 'item_price_times_pack';

    /** The list's fixed price for the variant. */
    case ListItem = 'list_item_price';

    /** The list's fixed price for the pack. */
    case ListPack = 'list_pack_price';

    /** The list's fixed price for the variant × the pack's factor. */
    case ListItemTimesPack = 'list_item_price_times_pack';

    /** The normal price less the list's percentage. */
    case ListPercentage = 'list_percentage';

    /** Whether a price list set it: the line then stores the list too. */
    public function isFromList(): bool
    {
        return match ($this) {
            self::Item, self::Pack, self::ItemTimesPack => false,
            self::ListItem, self::ListPack, self::ListItemTimesPack, self::ListPercentage => true,
        };
    }
}
