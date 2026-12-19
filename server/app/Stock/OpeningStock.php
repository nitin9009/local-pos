<?php

declare(strict_types=1);

namespace App\Stock;

use App\Accounting\PostingService;
use App\Accounting\StockDraftLine;
use App\Accounting\VoucherDraft;
use App\Audit\Actor;
use App\Items\ItemAccess;
use App\Masters\DefaultMasters;
use App\Models\Branch;
use App\Models\Item;
use App\Models\ItemPack;
use App\Models\ItemVariant;
use App\Models\User;
use App\Models\Voucher;
use App\Support\Decimal;
use App\Support\FieldErrors;
use App\Support\Ratio;
use App\Support\Refusals;
use App\Support\Rupees;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * Opening stock (ADR 0032): what each item had in a branch's main godown
 * on the day the books begin, with its cost. Each saving is one voucher,
 * posted through PostingService: Stock Dr, Difference in opening balances
 * Cr, with a stock move for each line.
 *
 *  - stock.adjust at the branch (StockAccess); nothing else.
 *  - A quantity is typed in the item's base unit or one of its packs, and
 *    stored in the base unit with at most three decimals, and no more than
 *    the unit allows (a piece isn't split).
 *  - The rate is per unit typed. Only a role with see_cost_and_margin may
 *    type one; otherwise the variant's saved cost (per base unit) is used,
 *    and a line without one is refused. The audit entry says which.
 *  - Goods only: a service has no stock.
 */
final readonly class OpeningStock
{
    /** Digits before the point in a quantity typed. */
    public const QUANTITY_DIGITS = 9;

    /** numeric(15,3): the largest base quantity, in thousandths. */
    private const MAX_MILLI = 999_999_999_999_999;

    public function __construct(
        private PostingService $posting,
        private StockAccess $access,
        private ItemAccess $items,
        private Godowns $godowns,
    ) {}

    /**
     * @param  list<mixed>  $rows  each ['variant_id' => …, 'quantity' => …, 'pack_id' => …, 'rate' => …]
     *
     * @throws AuthorizationException|InvalidArgumentException|FieldErrors with translated reasons
     */
    public function post(User $actor, Branch $branch, string $entryId, array $rows, ?string $narration = null): Voucher
    {
        $this->access->assertCanAdjust($actor, $branch);

        if ($branch->archived_at !== null) {
            throw new InvalidArgumentException((string) __('This branch is archived.'));
        }

        if ($rows === [] || count($rows) > PostingService::MAX_LINES) {
            throw FieldErrors::of('lines', (string) __('Enter at least one item, and at most 500.'));
        }

        $rows = array_map(fn (mixed $row): array => is_array($row) ? $row : [], $rows);
        $variants = $this->variants($rows);
        $packs = $this->packs($rows);
        $seeCost = $this->items->canSeeCost($actor);
        $refusals = new Refusals;
        $lines = [];
        $godown = null;

        foreach ($rows as $i => $row) {
            $variantId = trim(self::text($row['variant_id'] ?? null));
            $variant = $variants[$variantId] ?? null;

            if (! $variant instanceof ItemVariant) {
                $refusals->add("lines.{$i}.variant_id", (string) __('Choose an item.'));

                continue;
            }

            $item = $variant->item;

            if ($item->kind !== 'goods') {
                $refusals->add("lines.{$i}.variant_id", (string) __('“:name” is a service, so it has no stock.', ['name' => $item->name]));

                continue;
            }

            if ($item->archived_at !== null || $variant->archived_at !== null) {
                $refusals->add("lines.{$i}.variant_id", (string) __('“:name” is archived. Restore it, or choose another item.', ['name' => $item->name]));

                continue;
            }

            $packId = trim(self::text($row['pack_id'] ?? null));
            $pack = null;

            if ($packId !== '') {
                $pack = $packs[$packId] ?? null;

                if (! $pack instanceof ItemPack || $pack->item_id !== $item->id || $pack->archived_at !== null) {
                    $refusals->add("lines.{$i}.pack_id", (string) __('Choose one of this item’s units.'));

                    continue;
                }
            }

            $baseMilli = $refusals->check("lines.{$i}.quantity", fn (): int => $this->baseQuantity(self::text($row['quantity'] ?? null), $pack, $item));
            $typed = trim(self::text($row['rate'] ?? null));

            if ($typed !== '' && ! $seeCost) {
                $refusals->add("lines.{$i}.rate", (string) __('Your role doesn’t allow “:limit”, so the saved cost is used. Leave the rate empty.', [
                    'limit' => __((string) config('permissions.limits.see_cost_and_margin.label')),
                ]));

                continue;
            }

            if (! is_int($baseMilli)) {
                continue;
            }

            $value = $refusals->check("lines.{$i}.rate", fn (): int => $this->value($typed, self::text($row['quantity'] ?? null), $baseMilli, $variant, $seeCost));

            if (! is_int($value)) {
                continue;
            }

            $godown ??= $this->godowns->main($branch, Actor::user($actor->id));
            $lines[] = new StockDraftLine($godown->id, $variant->id, self::fromMilli($baseMilli), $value, [
                'quantity' => (string) Decimal::parse(self::text($row['quantity'] ?? null), self::QUANTITY_DIGITS, 3),
                'pack_id' => $pack?->id,
                'rate' => $typed === '' ? 'saved' : 'typed',
            ]);
        }

        $refusals->throwIfAny();

        return $this->posting->postOpeningStock($actor, $branch, new VoucherDraft(
            kind: 'opening_stock',
            sourceType: 'opening_stock',
            sourceId: $entryId,
            documentDate: '',
            lines: [],
            narration: $narration,
            stockLines: $lines,
        ));
    }

    /**
     * The quantity in the base unit, in thousandths.
     *
     * @throws InvalidArgumentException with a translated reason
     */
    private function baseQuantity(string $typed, ?ItemPack $pack, Item $item): int
    {
        $quantity = Decimal::parse($typed, self::QUANTITY_DIGITS, 3);

        if ($quantity === null || Decimal::isZero($quantity)) {
            throw new InvalidArgumentException((string) __('Enter a quantity above zero, with up to three decimal places.'));
        }

        $milli = Decimal::scaled($quantity, 3);
        $factor = $pack === null ? 1000 : Decimal::scaled($pack->factor, 3);

        if ($milli > intdiv(PHP_INT_MAX, max($factor, 1)) || intdiv($milli * $factor, 1000) > self::MAX_MILLI) {
            throw new InvalidArgumentException((string) __('That quantity is too large.'));
        }

        $product = $milli * $factor;
        $unit = $item->baseUnit;
        $symbol = DefaultMasters::shownSymbol($unit->system_key, $unit->symbol);

        if ($product % 1000 !== 0) {
            throw new InvalidArgumentException((string) __('That comes to more than three decimal places of :unit. Enter it in :unit instead.', ['unit' => $symbol]));
        }

        $base = intdiv($product, 1000);
        $step = 10 ** (3 - max(0, min(3, $unit->decimals)));

        if ($base % $step !== 0) {
            throw new InvalidArgumentException($unit->decimals === 0
                ? (string) __('That comes to part of a :unit, which isn’t split. Enter a whole number.', ['unit' => $symbol])
                : (string) __('Use at most :places decimal places of :unit.', ['places' => $unit->decimals, 'unit' => $symbol]));
        }

        return $base;
    }

    /**
     * The line's value in paise: the rate typed per unit typed, or the
     * saved cost per base unit; rounded half up, once.
     *
     * @throws InvalidArgumentException with a translated reason
     */
    private function value(string $typed, string $quantity, int $baseMilli, ItemVariant $variant, bool $seeCost): int
    {
        if ($typed !== '') {
            $rate = Rupees::toPaise($typed) ?? throw new InvalidArgumentException((string) __('Enter a rate in rupees, such as 12.50.'));
            $value = Ratio::halfUp($rate, Decimal::scaled((string) Decimal::parse($quantity, self::QUANTITY_DIGITS, 3), 3), 1000);
        } else {
            $cost = $variant->cost_paise;

            if ($cost === null || $cost === 0) {
                throw new InvalidArgumentException($seeCost
                    ? (string) __('This item has no saved cost. Enter its rate.')
                    : (string) __('This item has no saved cost. Ask someone who can see costs to enter its rate.'));
            }

            $value = Ratio::halfUp($cost, $baseMilli, 1000);
        }

        if ($value <= 0) {
            throw new InvalidArgumentException((string) __('Enter a rate above zero.'));
        }

        if ($value > PostingService::MAX_PAISE) {
            throw new InvalidArgumentException((string) __('That line is worth more than one voucher can hold. Enter it in parts.'));
        }

        return $value;
    }

    /**
     * The variants the rows name, with their items and base units: two
     * queries at most, whatever the number of lines.
     *
     * @param  list<array<mixed>>  $rows
     * @return array<string, ItemVariant>
     */
    private function variants(array $rows): array
    {
        $ids = self::ids($rows, 'variant_id');

        return $ids === [] ? [] : ItemVariant::query()
            ->with('item:id,tenant_id,name,kind,base_unit_id,archived_at', 'item.baseUnit:id,symbol,system_key,decimals')
            ->whereIn('id', $ids)
            ->get()
            ->keyBy('id')
            ->all();
    }

    /**
     * @param  list<array<mixed>>  $rows
     * @return array<string, ItemPack>
     */
    private function packs(array $rows): array
    {
        $ids = self::ids($rows, 'pack_id');

        return $ids === [] ? [] : ItemPack::query()->whereIn('id', $ids)->get()->keyBy('id')->all();
    }

    /**
     * @param  list<array<mixed>>  $rows
     * @return list<string>
     */
    private static function ids(array $rows, string $field): array
    {
        return array_values(array_unique(array_filter(
            array_map(fn (array $row): string => trim(self::text($row[$field] ?? null)), $rows),
            fn (string $id): bool => Str::isUuid($id),
        )));
    }

    private static function text(mixed $value): string
    {
        return is_string($value) || is_int($value) ? (string) $value : '';
    }

    /** Thousandths as a canonical decimal: 12500 → "12.5". */
    private static function fromMilli(int $milli): string
    {
        $fraction = rtrim(str_pad((string) ($milli % 1000), 3, '0', STR_PAD_LEFT), '0');

        return intdiv($milli, 1000).($fraction === '' ? '' : '.'.$fraction);
    }
}
