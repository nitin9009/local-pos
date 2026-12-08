<?php

declare(strict_types=1);

namespace App\Items;

use App\Audit\Actor;
use App\Audit\AuditLogger;
use App\Audit\RequestContext;
use App\Models\Brand;
use App\Models\Item;
use App\Models\ItemBarcode;
use App\Models\ItemCategory;
use App\Models\ItemPack;
use App\Models\ItemVariant;
use App\Models\TaxRate;
use App\Models\Unit;
use App\Models\UnitConversion;
use App\Models\User;
use App\Support\Decimal;
use App\Tax\HsnCodes;
use Closure;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\QueryException;
use InvalidArgumentException;

/**
 * The only way items, variants, packs and barcodes change (ADR 0028).
 * Every change is audited in the same transaction; nothing is deleted.
 *
 * Rights (§3): items.manage anywhere adds things and changes names, SKUs
 * and options; changing an existing price, MRP, cost, tax rate, HSN code
 * or "prices include tax", and archiving, need it for the whole business.
 * A cost is accepted only from someone who may see it (§4).
 *
 * @phpstan-type ItemData array{name: string, kind: string, category_id: string|null, brand_id: string|null, hsn_code: string|null, tax_rate_id: string, base_unit_id: string, prices_include_tax: bool}
 * @phpstan-type ItemChanges array{name: string, category_id: string|null, brand_id: string|null, hsn_code: string|null, tax_rate_id: string, prices_include_tax: bool}
 * @phpstan-type VariantData array{sku: string|null, options: array<string, string>, mrp_paise: int|null, sale_price_paise: int, cost_paise?: int|null}
 */
final readonly class ItemService
{
    /** ₹999,99,99,999.99 */
    public const PAISE_MAX = 99_999_999_999_99;

    public function __construct(
        private ItemAccess $access,
        private AuditLogger $audit,
        private DatabaseManager $db,
        private HsnCodes $hsn,
    ) {}

    /**
     * A new item with its default variant and, if given, its first barcode.
     *
     * @param  ItemData  $data
     * @param  VariantData  $variant
     *
     * @throws AuthorizationException|InvalidArgumentException with a translated reason
     */
    public function create(User $actor, array $data, array $variant, ?string $barcode = null): Item
    {
        $this->access->assertCanManage($actor);

        if (! in_array($data['kind'], Item::KINDS, true)) {
            throw new InvalidArgumentException((string) __('Choose whether this is goods or a service.'));
        }

        $data = $this->validItem($data, null);
        $this->assertActive(Unit::query()->whereKey($data['base_unit_id'])->whereNull('archived_at')->exists(), (string) __('Choose a unit in use.'));
        $variant = $this->validVariant($actor, $variant, $data['prices_include_tax']);
        $code = $barcode === null || trim($barcode) === '' ? null : Barcodes::normalise($barcode);

        return $this->saving(function () use ($actor, $data, $variant, $code): Item {
            $item = new Item($data);
            $item->save();

            $default = new ItemVariant(['item_id' => $item->id, ...$variant]);
            $default->is_default = true;
            $default->save();

            $context = RequestContext::fromRequest(request());
            $by = Actor::user($actor->id);
            $this->audit->record('item.created', $item, null, $data, $context, $by);
            $this->audit->record('item_variant.created', $default, null, ['item_id' => $item->id, 'is_default' => true, ...$variant], $context, $by);

            if ($code !== null) {
                $this->saveBarcode($actor, $default, null, $code);
            }

            return $item;
        });
    }

    /**
     * Name, category and brand need items.manage anywhere; the tax rate,
     * HSN code and "prices include tax" need it for the whole business.
     * Kind and base unit are fixed.
     *
     * @param  ItemChanges  $changes
     *
     * @throws AuthorizationException|InvalidArgumentException with a translated reason
     */
    public function update(User $actor, Item $item, array $changes): Item
    {
        $this->access->assertCanManage($actor);
        $this->assertItemInUse($item);

        $taxChanged = $changes['tax_rate_id'] !== $item->tax_rate_id
            || self::hsnOrNull($changes['hsn_code']) !== $item->hsn_code
            || $changes['prices_include_tax'] !== $item->prices_include_tax;

        if ($taxChanged) {
            $this->access->assertCanManageWholeBusiness($actor);
        }

        $data = $this->validItem([...$changes, 'kind' => $item->kind, 'base_unit_id' => $item->base_unit_id], $item);

        if ($data['prices_include_tax'] && ! $item->prices_include_tax) {
            foreach (ItemVariant::query()->where('item_id', $item->id)->whereNull('archived_at')->get(['mrp_paise', 'sale_price_paise']) as $variant) {
                self::assertWithinMrp($variant->sale_price_paise, $variant->mrp_paise);
            }
        }

        return $this->saving(function () use ($actor, $item, $data): Item {
            $item->fill(array_diff_key($data, ['kind' => true, 'base_unit_id' => true]));

            if ($item->isDirty()) {
                $item->save();
                $this->audit->recordChange('item.changed', $item, RequestContext::fromRequest(request()), Actor::user($actor->id));
            }

            return $item;
        });
    }

    /**
     * Archives the item and every barcode that finds it, so the codes can
     * go to another item.
     *
     * @throws AuthorizationException|InvalidArgumentException with a translated reason
     */
    public function archive(User $actor, Item $item): Item
    {
        $this->access->assertCanManageWholeBusiness($actor);
        $this->assertItemInUse($item);

        return $this->db->connection()->transaction(function () use ($actor, $item): Item {
            $item->archived_at = now();
            $item->save();
            $this->audit->recordChange('item.archived', $item, RequestContext::fromRequest(request()), Actor::user($actor->id));

            $variants = ItemVariant::query()->where('item_id', $item->id)->pluck('id')->all();
            $this->archiveBarcodes($actor, ItemBarcode::query()->whereIn('variant_id', $variants));

            return $item;
        });
    }

    /**
     * @param  VariantData  $data
     *
     * @throws AuthorizationException|InvalidArgumentException with a translated reason
     */
    public function addVariant(User $actor, Item $item, array $data): ItemVariant
    {
        $this->access->assertCanManage($actor);
        $this->assertItemInUse($item);
        $data = $this->validVariant($actor, $data, $item->prices_include_tax);

        if ($data['options'] === []) {
            throw new InvalidArgumentException((string) __('Give the variant at least one option, such as Size: M.'));
        }

        return $this->saving(function () use ($actor, $item, $data): ItemVariant {
            $variant = new ItemVariant(['item_id' => $item->id, ...$data]);
            $variant->save();

            $this->audit->record('item_variant.created', $variant, null, ['item_id' => $item->id, 'is_default' => false, ...$data], RequestContext::fromRequest(request()), Actor::user($actor->id));

            return $variant;
        });
    }

    /**
     * SKU and options need items.manage anywhere; a change to the sale
     * price, MRP or cost needs it for the whole business. A cost left out
     * of $data stays as it is.
     *
     * @param  VariantData  $data
     *
     * @throws AuthorizationException|InvalidArgumentException with a translated reason
     */
    public function updateVariant(User $actor, ItemVariant $variant, array $data): ItemVariant
    {
        $this->access->assertCanManage($actor);
        $this->assertVariantInUse($variant);
        $data = $this->validVariant($actor, $data, $variant->item->prices_include_tax, $variant->id);

        if (! $variant->is_default && $data['options'] === []) {
            throw new InvalidArgumentException((string) __('Give the variant at least one option, such as Size: M.'));
        }

        $priceChanged = $data['sale_price_paise'] !== $variant->sale_price_paise
            || $data['mrp_paise'] !== $variant->mrp_paise
            || (array_key_exists('cost_paise', $data) && $data['cost_paise'] !== $variant->cost_paise);

        if ($priceChanged) {
            $this->access->assertCanManageWholeBusiness($actor);
        }

        return $this->saving(function () use ($actor, $variant, $data): ItemVariant {
            $variant->fill($data);

            if ($variant->isDirty()) {
                $variant->save();
                $this->audit->recordChange('item_variant.changed', $variant, RequestContext::fromRequest(request()), Actor::user($actor->id));
            }

            return $variant;
        });
    }

    /**
     * The default variant goes only with its item.
     *
     * @throws AuthorizationException|InvalidArgumentException with a translated reason
     */
    public function archiveVariant(User $actor, ItemVariant $variant): ItemVariant
    {
        $this->access->assertCanManageWholeBusiness($actor);
        $this->assertVariantInUse($variant);

        if ($variant->is_default) {
            throw new InvalidArgumentException((string) __('The main variant can’t be archived on its own. Archive the item instead.'));
        }

        return $this->db->connection()->transaction(function () use ($actor, $variant): ItemVariant {
            $variant->archived_at = now();
            $variant->save();
            $this->audit->recordChange('item_variant.archived', $variant, RequestContext::fromRequest(request()), Actor::user($actor->id));
            $this->archiveBarcodes($actor, ItemBarcode::query()->where('variant_id', $variant->id));

            return $variant;
        });
    }

    /**
     * A pack of $factor base units, in another unit. Between units with a
     * fixed conversion, the factor must be the conversion's (§5).
     *
     * @throws AuthorizationException|InvalidArgumentException with a translated reason
     */
    public function addPack(User $actor, Item $item, Unit $unit, string $factor, string $purpose, ?int $pricePaise): ItemPack
    {
        $this->access->assertCanManage($actor);
        $this->assertItemInUse($item);

        if ($item->kind !== 'goods') {
            throw new InvalidArgumentException((string) __('Packs are for goods, not services.'));
        }

        $this->assertActive(! $unit->isArchived(), (string) __('Choose a unit in use.'));

        if ($unit->id === $item->base_unit_id) {
            throw new InvalidArgumentException((string) __('A pack is in a different unit from the item’s own unit.'));
        }

        if (! in_array($purpose, ItemPack::PURPOSES, true)) {
            throw new InvalidArgumentException((string) __('Choose whether the pack is for selling, buying or both.'));
        }

        $factor = Decimal::parse($factor, 12, 3);

        if ($factor === null || Decimal::isZero($factor)) {
            throw new InvalidArgumentException((string) __('Enter how many of the item’s unit are in one pack, with up to 3 decimal places.'));
        }

        $base = $item->baseUnit;
        $this->assertConversionFactor($item, $base, $unit, $factor);
        $places = str_contains($factor, '.') ? strlen($factor) - (int) strpos($factor, '.') - 1 : 0;

        if ($places > $base->decimals) {
            throw new InvalidArgumentException((string) __(':unit is counted to :places decimal places, so a pack can’t hold :factor.', [
                'unit' => $base->symbol,
                'places' => $base->decimals,
                'factor' => $factor,
            ]));
        }

        $this->assertPrice($pricePaise);

        $taken = ItemPack::query()
            ->where('item_id', $item->id)
            ->where('unit_id', $unit->id)
            ->where('factor', $factor)
            ->whereNull('archived_at')
            ->exists();

        if ($taken) {
            throw new InvalidArgumentException((string) __('This item already has that pack.'));
        }

        return $this->saving(function () use ($actor, $item, $unit, $factor, $purpose, $pricePaise): ItemPack {
            $pack = new ItemPack(['item_id' => $item->id, 'unit_id' => $unit->id, 'factor' => $factor, 'purpose' => $purpose, 'price_paise' => $pricePaise]);
            $pack->save();

            $this->audit->record('item_pack.created', $pack, null, [
                'item_id' => $item->id,
                'unit_id' => $unit->id,
                'factor' => $factor,
                'purpose' => $purpose,
                'price_paise' => $pricePaise,
            ], RequestContext::fromRequest(request()), Actor::user($actor->id));

            return $pack;
        });
    }

    /**
     * A pack's price is a price: the whole business.
     *
     * @throws AuthorizationException|InvalidArgumentException with a translated reason
     */
    public function changePackPrice(User $actor, ItemPack $pack, ?int $pricePaise): ItemPack
    {
        $this->access->assertCanManageWholeBusiness($actor);
        $this->assertPackInUse($pack);
        $this->assertPrice($pricePaise);

        return $this->db->connection()->transaction(function () use ($actor, $pack, $pricePaise): ItemPack {
            $pack->price_paise = $pricePaise;

            if ($pack->isDirty()) {
                $pack->save();
                $this->audit->recordChange('item_pack.changed', $pack, RequestContext::fromRequest(request()), Actor::user($actor->id));
            }

            return $pack;
        });
    }

    /**
     * Archives the pack and the barcodes that sell it.
     *
     * @throws AuthorizationException|InvalidArgumentException with a translated reason
     */
    public function archivePack(User $actor, ItemPack $pack): ItemPack
    {
        $this->access->assertCanManageWholeBusiness($actor);
        $this->assertPackInUse($pack);

        return $this->db->connection()->transaction(function () use ($actor, $pack): ItemPack {
            $pack->archived_at = now();
            $pack->save();
            $this->audit->recordChange('item_pack.archived', $pack, RequestContext::fromRequest(request()), Actor::user($actor->id));
            $this->archiveBarcodes($actor, ItemBarcode::query()->where('pack_id', $pack->id));

            return $pack;
        });
    }

    /**
     * A barcode for the variant, or for one of its item's packs (§6).
     *
     * @throws AuthorizationException|InvalidArgumentException with a translated reason
     */
    public function addBarcode(User $actor, ItemVariant $variant, string $barcode, ?ItemPack $pack = null): ItemBarcode
    {
        $this->access->assertCanManage($actor);
        $this->assertVariantInUse($variant);

        if ($pack !== null && ($pack->item_id !== $variant->item_id || $pack->isArchived())) {
            throw new InvalidArgumentException((string) __('Choose a pack of this item that is in use.'));
        }

        $code = Barcodes::normalise($barcode);

        return $this->saving(fn (): ItemBarcode => $this->saveBarcode($actor, $variant, $pack, $code));
    }

    /**
     * A wrong or reused barcode is archived; another item may then use it.
     *
     * @throws AuthorizationException|InvalidArgumentException with a translated reason
     */
    public function archiveBarcode(User $actor, ItemBarcode $barcode): ItemBarcode
    {
        $this->access->assertCanManage($actor);

        if ($barcode->isArchived()) {
            throw new InvalidArgumentException((string) __('This barcode is archived.'));
        }

        return $this->db->connection()->transaction(function () use ($actor, $barcode): ItemBarcode {
            $barcode->archived_at = now();
            $barcode->save();
            $this->audit->recordChange('item_barcode.archived', $barcode, RequestContext::fromRequest(request()), Actor::user($actor->id));

            return $barcode;
        });
    }

    /**
     * @param  array{barcode: string, symbology: string}  $code
     */
    private function saveBarcode(User $actor, ItemVariant $variant, ?ItemPack $pack, array $code): ItemBarcode
    {
        // = only: leakproof, so it uses the index (ADR 0028 §7).
        $holder = ItemBarcode::query()
            ->where('barcode', $code['barcode'])
            ->whereNull('archived_at')
            ->with('variant.item:id,name')
            ->first();

        if ($holder !== null) {
            throw new InvalidArgumentException((string) __('This barcode is already on “:item”. Archive it there first.', ['item' => $holder->variant->item->name]));
        }

        $barcode = new ItemBarcode(['variant_id' => $variant->id, 'pack_id' => $pack?->id, ...$code]);
        $barcode->save();

        $this->audit->record('item_barcode.created', $barcode, null, [
            'variant_id' => $variant->id,
            'pack_id' => $pack?->id,
            ...$code,
        ], RequestContext::fromRequest(request()), Actor::user($actor->id));

        return $barcode;
    }

    /**
     * @param  Builder<ItemBarcode>  $barcodes
     */
    private function archiveBarcodes(User $actor, Builder $barcodes): void
    {
        foreach ($barcodes->whereNull('archived_at')->get() as $barcode) {
            $barcode->archived_at = now();
            $barcode->save();
            $this->audit->recordChange('item_barcode.archived', $barcode, RequestContext::fromRequest(request()), Actor::user($actor->id));
        }
    }

    /**
     * Checks what is new or changed against $existing; a category, brand,
     * rate or HSN code the item already has is kept even if retired since.
     *
     * @param  ItemData  $data
     * @return ItemData
     */
    private function validItem(array $data, ?Item $existing): array
    {
        $name = trim((string) preg_replace('/\s+/u', ' ', $data['name']));

        if ($name === '' || mb_strlen($name) > Item::NAME_MAX) {
            throw new InvalidArgumentException((string) __('Give the item a name of up to :max characters.', ['max' => Item::NAME_MAX]));
        }

        $data['name'] = $name;
        $data['hsn_code'] = self::hsnOrNull($data['hsn_code']);

        if ($data['category_id'] !== null && $data['category_id'] !== $existing?->category_id) {
            $this->assertActive(ItemCategory::query()->whereKey($data['category_id'])->whereNull('archived_at')->exists(), (string) __('Choose a category in use.'));
        }

        if ($data['brand_id'] !== null && $data['brand_id'] !== $existing?->brand_id) {
            $this->assertActive(Brand::query()->whereKey($data['brand_id'])->whereNull('archived_at')->exists(), (string) __('Choose a brand in use.'));
        }

        if ($data['tax_rate_id'] !== $existing?->tax_rate_id) {
            $this->assertActive(TaxRate::query()->whereKey($data['tax_rate_id'])->whereNull('archived_at')->exists(), (string) __('Choose a tax rate in use.'));
        }

        if ($data['hsn_code'] !== null && $data['hsn_code'] !== $existing?->hsn_code) {
            $this->assertHsn($data['hsn_code'], $data['kind']);
        }

        return $data;
    }

    /**
     * @param  VariantData  $data
     * @return VariantData
     */
    private function validVariant(User $actor, array $data, bool $pricesIncludeTax, ?string $except = null): array
    {
        if (array_key_exists('cost_paise', $data)) {
            $this->access->assertCanSeeCost($actor);
            $this->assertPrice($data['cost_paise']);
        }

        $this->assertPrice($data['sale_price_paise']);
        $this->assertPrice($data['mrp_paise']);

        if ($pricesIncludeTax) {
            self::assertWithinMrp($data['sale_price_paise'], $data['mrp_paise']);
        }

        $sku = $data['sku'] === null ? '' : strtoupper(trim($data['sku']));

        if ($sku !== '' && preg_match('/^[!-~]{1,40}$/', $sku) !== 1) {
            throw new InvalidArgumentException((string) __('A SKU is up to 40 letters, digits or symbols, with no spaces.'));
        }

        $data['sku'] = $sku === '' ? null : $sku;

        if ($data['sku'] !== null) {
            // = only (ADR 0028 §7).
            $taken = ItemVariant::query()
                ->where('sku', $data['sku'])
                ->whereNull('archived_at')
                ->when($except !== null, fn ($query) => $query->whereKeyNot($except))
                ->exists();

            if ($taken) {
                throw new InvalidArgumentException((string) __('Another item already uses this SKU.'));
            }
        }

        $data['options'] = self::validOptions($data['options']);

        return $data;
    }

    /**
     * @param  array<string, string>  $options
     * @return array<string, string>
     */
    private static function validOptions(array $options): array
    {
        $clean = [];

        foreach ($options as $name => $value) {
            $name = trim((string) $name);
            $value = trim($value);

            if ($name === '' && $value === '') {
                continue;
            }

            if ($name === '' || $value === '' || mb_strlen($name) > ItemVariant::OPTION_LENGTH_MAX || mb_strlen($value) > ItemVariant::OPTION_LENGTH_MAX) {
                throw new InvalidArgumentException((string) __('Each option needs a name and a value of up to :max characters, such as Size: M.', ['max' => ItemVariant::OPTION_LENGTH_MAX]));
            }

            $clean[$name] = $value;
        }

        if (count($clean) > ItemVariant::OPTIONS_MAX) {
            throw new InvalidArgumentException((string) __('A variant can have up to :max options.', ['max' => ItemVariant::OPTIONS_MAX]));
        }

        return $clean;
    }

    private function assertHsn(string $code, string $kind): void
    {
        if (preg_match('/^[0-9]{4}([0-9]{2}){0,2}$/', $code) !== 1) {
            throw new InvalidArgumentException((string) __('An HSN or SAC code has 4, 6 or 8 digits.'));
        }

        $found = $this->hsn->find($code);

        if ($found === null) {
            throw new InvalidArgumentException((string) __('This HSN or SAC code isn’t in the code library.'));
        }

        if ($found['retired']) {
            throw new InvalidArgumentException((string) __('This HSN or SAC code has been retired. Choose a code in use.'));
        }

        if ($found['kind'] !== ($kind === 'service' ? 'sac' : 'hsn')) {
            throw new InvalidArgumentException((string) __('Goods take an HSN code; services take a SAC code, which starts with 99.'));
        }
    }

    /**
     * Between the pack's unit and the item's unit, a fixed conversion
     * decides the factor: 1 kg = 1000 g makes a 500 g pack of a kg item
     * 0.5, and a kg pack of a g item 1000.
     */
    private function assertConversionFactor(Item $item, Unit $base, Unit $unit, string $factor): void
    {
        $conversion = UnitConversion::query()
            ->whereNull('archived_at')
            ->where(fn ($query) => $query
                ->where(fn ($pair) => $pair->where('from_unit_id', $unit->id)->where('to_unit_id', $item->base_unit_id))
                ->orWhere(fn ($pair) => $pair->where('from_unit_id', $item->base_unit_id)->where('to_unit_id', $unit->id)))
            ->first();

        if ($conversion === null) {
            return;
        }

        $stored = Decimal::trim($conversion->factor);
        $required = $conversion->from_unit_id === $unit->id
            ? Decimal::parse($stored, 12, 3)
            : self::reciprocal($stored);

        if ($required === null) {
            throw new InvalidArgumentException((string) __('A pack in :unit can’t be made for this item: the fixed conversion between :unit and :base needs more than 3 decimal places.', [
                'unit' => $unit->symbol,
                'base' => $base->symbol,
            ]));
        }

        if (Decimal::compare($required, $factor) !== 0) {
            throw new InvalidArgumentException((string) __('1 :unit is :factor :base by the fixed conversion, so enter :factor.', [
                'unit' => $unit->symbol,
                'factor' => $required,
                'base' => $base->symbol,
            ]));
        }
    }

    /**
     * 1 ÷ $factor to 3 decimal places, or null when that isn't exact.
     * Integers only: $factor has at most 12 + 6 digits.
     */
    public static function reciprocal(string $factor): ?string
    {
        [$integer, $fraction] = array_pad(explode('.', Decimal::trim($factor), 2), 2, '');
        $millionths = (int) ($integer.str_pad($fraction, 6, '0'));

        if ($millionths <= 0 || 1_000_000_000 % $millionths !== 0) {
            return null;
        }

        $thousandths = intdiv(1_000_000_000, $millionths);

        return Decimal::parse(intdiv($thousandths, 1000).'.'.str_pad((string) ($thousandths % 1000), 3, '0', STR_PAD_LEFT), 12, 3);
    }

    private static function assertWithinMrp(int $salePaise, ?int $mrpPaise): void
    {
        if ($mrpPaise !== null && $salePaise > $mrpPaise) {
            throw new InvalidArgumentException((string) __('The sale price can’t be more than the MRP when prices include tax.'));
        }
    }

    private function assertPrice(?int $paise): void
    {
        if ($paise !== null && ($paise < 0 || $paise > self::PAISE_MAX)) {
            throw new InvalidArgumentException((string) __('Enter an amount in rupees and paise, such as 49.50.'));
        }
    }

    private static function hsnOrNull(?string $code): ?string
    {
        $code = $code === null ? '' : (string) preg_replace('/\s+/', '', $code);

        return $code === '' ? null : $code;
    }

    private function assertActive(bool $ok, string $refusal): void
    {
        if (! $ok) {
            throw new InvalidArgumentException($refusal);
        }
    }

    private function assertItemInUse(Item $item): void
    {
        if ($item->isArchived()) {
            throw new InvalidArgumentException((string) __('This item is archived.'));
        }
    }

    private function assertVariantInUse(ItemVariant $variant): void
    {
        if ($variant->isArchived()) {
            throw new InvalidArgumentException((string) __('This variant is archived.'));
        }

        $this->assertItemInUse($variant->item);
    }

    private function assertPackInUse(ItemPack $pack): void
    {
        if ($pack->isArchived()) {
            throw new InvalidArgumentException((string) __('This pack is archived.'));
        }

        $this->assertItemInUse($pack->item);
    }

    /**
     * @template T
     *
     * @param  Closure(): T  $change
     * @return T
     */
    private function saving(Closure $change): mixed
    {
        try {
            return $this->db->connection()->transaction($change);
        } catch (QueryException $e) {
            // Two people saving the same barcode, SKU or pack at once.
            if ((string) $e->getCode() === '23505') {
                throw new InvalidArgumentException((string) __('Someone has just saved the same barcode, SKU or pack. Reload and check.'));
            }

            throw $e;
        }
    }
}
