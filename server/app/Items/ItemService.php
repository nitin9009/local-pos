<?php

declare(strict_types=1);

namespace App\Items;

use App\Audit\Actor;
use App\Audit\AuditLogger;
use App\Audit\RequestContext;
use App\Masters\DefaultMasters;
use App\Masters\UnitKinds;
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
use App\Support\Refusals;
use App\Tax\HsnCodes;
use Carbon\CarbonImmutable;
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
        $refusals = new Refusals;

        if (! in_array($data['kind'], Item::KINDS, true)) {
            $refusals->add('kind', (string) __('Choose whether this is goods or a service.'));
        }

        $data = $this->validItem($data, null, $refusals);

        if (! Unit::query()->whereKey($data['base_unit_id'])->whereNull('archived_at')->exists()) {
            $refusals->add('base_unit_id', (string) __('Choose a unit in use.'));
        }

        $variant = $this->validVariant($actor, $variant, $data['prices_include_tax'], null, $refusals);
        $code = $barcode === null || trim($barcode) === '' ? null : $refusals->check('barcode', fn (): array => Barcodes::normalise($barcode));

        if ($code !== null) {
            $refusals->check('barcode', fn () => $this->assertBarcodeFree($code['barcode']));
        }

        $refusals->throwIfAny();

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

        $refusals = new Refusals;
        $data = $this->validItem([...$changes, 'kind' => $item->kind, 'base_unit_id' => $item->base_unit_id], $item, $refusals);

        if ($data['prices_include_tax'] && ! $item->prices_include_tax) {
            foreach (ItemVariant::query()->where('item_id', $item->id)->whereNull('archived_at')->get(['mrp_paise', 'sale_price_paise']) as $variant) {
                $refusals->check('prices_include_tax', fn () => self::assertWithinMrp($variant->sale_price_paise, $variant->mrp_paise));
            }
        }

        $refusals->throwIfAny();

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
            // One time for the item and its barcodes, so a restore knows
            // which barcodes went with it.
            $at = now();
            $item->archived_at = $at;
            $item->save();
            $this->audit->recordChange('item.archived', $item, RequestContext::fromRequest(request()), Actor::user($actor->id));

            $variants = ItemVariant::query()->where('item_id', $item->id)->pluck('id')->all();
            $this->archiveBarcodes($actor, ItemBarcode::query()->whereIn('variant_id', $variants), $at);

            return $item;
        });
    }

    /**
     * Brings an archived item back, with the barcodes archived with it
     * that no other item has taken since. Its variants and packs were
     * never archived with it, so their SKUs are still its own.
     *
     * @return list<string> the barcodes that stay archived, and why
     *
     * @throws AuthorizationException|InvalidArgumentException with a translated reason
     */
    public function restore(User $actor, Item $item): array
    {
        $this->access->assertCanManageWholeBusiness($actor);
        $archivedAt = $this->archivedAt($item->archived_at, (string) __('This item is in use.'));

        return $this->saving(function () use ($actor, $item, $archivedAt): array {
            $item->archived_at = null;
            $item->save();
            $this->audit->recordChange('item.restored', $item, RequestContext::fromRequest(request()), Actor::user($actor->id));

            $variants = ItemVariant::query()->where('item_id', $item->id)->whereNull('archived_at')->pluck('id')->all();

            return $this->restoreBarcodes($actor, ItemBarcode::query()->whereIn('variant_id', $variants), $archivedAt);
        });
    }

    /**
     * @param  VariantData  $data
     * @param  array<string, string>  $mainOptions  the main variant's, when it has none yet
     *
     * @throws AuthorizationException|InvalidArgumentException with a translated reason
     */
    public function addVariant(User $actor, Item $item, array $data, array $mainOptions = []): ItemVariant
    {
        $this->access->assertCanManage($actor);
        $this->assertItemInUse($item);
        $refusals = new Refusals;
        $data = $this->validVariant($actor, $data, $item->prices_include_tax, null, $refusals);

        if ($data['options'] === [] && ! $refusals->has('options')) {
            $refusals->add('options', (string) __('Give the variant at least one option, such as Size: M.'));
        }

        // The first extra variant: the main one needs options too, or the
        // two can't be told apart.
        $main = $this->mainNeedingOptions($item);

        if ($main !== null) {
            $mainOptions = $refusals->check('main_options', fn (): array => self::validOptions($mainOptions)) ?? [];

            if ($mainOptions === [] && ! $refusals->has('main_options')) {
                $refusals->add('main_options', (string) __('Give the main variant its options too, such as Size: M.'));
            } elseif ($mainOptions !== [] && $mainOptions == $data['options']) {
                $refusals->add('main_options', (string) __('The main variant and the new one need different options.'));
            }
        }

        $refusals->throwIfAny();

        return $this->saving(function () use ($actor, $item, $data, $main, $mainOptions): ItemVariant {
            $context = RequestContext::fromRequest(request());
            $by = Actor::user($actor->id);

            if ($main !== null) {
                $main->options = $mainOptions;
                $main->save();
                $this->audit->recordChange('item_variant.changed', $main, $context, $by);
            }

            $variant = new ItemVariant(['item_id' => $item->id, ...$data]);
            $variant->save();

            $this->audit->record('item_variant.created', $variant, null, ['item_id' => $item->id, 'is_default' => false, ...$data], $context, $by);

            return $variant;
        });
    }

    /**
     * The item's main variant, when it has no options and no other variant
     * in use: the moment an extra variant needs it to have some.
     */
    public function mainNeedingOptions(Item $item): ?ItemVariant
    {
        $variants = ItemVariant::query()->where('item_id', $item->id)->whereNull('archived_at')->get();
        $main = $variants->firstWhere('is_default', true);

        return $variants->count() === 1 && $main instanceof ItemVariant && $main->options === [] ? $main : null;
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
        $refusals = new Refusals;
        $data = $this->validVariant($actor, $data, $variant->item->prices_include_tax, $variant->id, $refusals);

        if (! $variant->is_default && $data['options'] === [] && ! $refusals->has('options')) {
            $refusals->add('options', (string) __('Give the variant at least one option, such as Size: M.'));
        }

        $refusals->throwIfAny();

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
            $at = now();
            $variant->archived_at = $at;
            $variant->save();
            $this->audit->recordChange('item_variant.archived', $variant, RequestContext::fromRequest(request()), Actor::user($actor->id));
            $this->archiveBarcodes($actor, ItemBarcode::query()->where('variant_id', $variant->id), $at);

            return $variant;
        });
    }

    /**
     * Brings a variant back with the barcodes archived with it that are
     * still free. A SKU another variant has taken since is left off.
     *
     * @return list<string> what stays off, and why
     *
     * @throws AuthorizationException|InvalidArgumentException with a translated reason
     */
    public function restoreVariant(User $actor, ItemVariant $variant): array
    {
        $this->access->assertCanManageWholeBusiness($actor);
        $archivedAt = $this->archivedAt($variant->archived_at, (string) __('This variant is in use.'));
        $this->assertItemInUse($variant->item);

        return $this->saving(function () use ($actor, $variant, $archivedAt): array {
            $left = [];
            // = only (ADR 0028 §7).
            $holder = $variant->sku === null ? null : ItemVariant::query()
                ->where('sku', $variant->sku)
                ->whereNull('archived_at')
                ->with('item:id,name')
                ->first();

            if ($holder !== null) {
                $left[] = (string) __('SKU :sku is now on “:item”, so the variant comes back without it.', ['sku' => $variant->sku, 'item' => $holder->item->name]);
                $variant->sku = null;
            }

            $variant->archived_at = null;
            $variant->save();
            $this->audit->recordChange('item_variant.restored', $variant, RequestContext::fromRequest(request()), Actor::user($actor->id));

            return [...$left, ...$this->restoreBarcodes($actor, ItemBarcode::query()->where('variant_id', $variant->id), $archivedAt)];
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

        $refusals = new Refusals;
        $base = $item->baseUnit;
        $unitRefusal = self::packUnitRefusal($base, $unit);

        if ($unitRefusal !== null) {
            $refusals->add('unit_id', $unitRefusal);
        }

        if (! in_array($purpose, ItemPack::PURPOSES, true)) {
            $refusals->add('purpose', (string) __('Choose whether the pack is for selling, buying or both.'));
        }

        $factor = Decimal::parse($factor, 12, 3);

        if ($factor === null || Decimal::isZero($factor)) {
            $refusals->add('factor', self::packFactorMissing($base));
        } elseif ($unitRefusal === null) {
            $factorRefusal = self::packFactorRefusal($base, $unit, $factor, $this->conversionBetween($base, $unit));

            if ($factorRefusal !== null) {
                $refusals->add('factor', $factorRefusal);
            }
        }

        $refusals->check('price', fn () => $this->assertPrice($pricePaise));

        if ($factor !== null && ! $refusals->has('unit_id') && ! $refusals->has('factor') && $this->packInUse($item->id, $unit->id, $factor)) {
            $refusals->add('factor', (string) __('This item already has that pack.'));
        }

        $refusals->throwIfAny();
        assert($factor !== null);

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
        $refusals = new Refusals;
        $refusals->check('price', fn () => $this->assertPrice($pricePaise));
        $refusals->throwIfAny();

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
            $at = now();
            $pack->archived_at = $at;
            $pack->save();
            $this->audit->recordChange('item_pack.archived', $pack, RequestContext::fromRequest(request()), Actor::user($actor->id));
            $this->archiveBarcodes($actor, ItemBarcode::query()->where('pack_id', $pack->id), $at);

            return $pack;
        });
    }

    /**
     * Brings a pack back with the barcodes archived with it that are still
     * free, unless the item has the same pack in use again.
     *
     * @return list<string> the barcodes that stay archived, and why
     *
     * @throws AuthorizationException|InvalidArgumentException with a translated reason
     */
    public function restorePack(User $actor, ItemPack $pack): array
    {
        $this->access->assertCanManageWholeBusiness($actor);
        $archivedAt = $this->archivedAt($pack->archived_at, (string) __('This pack is in use.'));
        $this->assertItemInUse($pack->item);

        if ($this->packInUse($pack->item_id, $pack->unit_id, $pack->factor)) {
            throw new InvalidArgumentException((string) __('This item has the same pack in use again.'));
        }

        return $this->saving(function () use ($actor, $pack, $archivedAt): array {
            $pack->archived_at = null;
            $pack->save();
            $this->audit->recordChange('item_pack.restored', $pack, RequestContext::fromRequest(request()), Actor::user($actor->id));

            return $this->restoreBarcodes($actor, ItemBarcode::query()->where('pack_id', $pack->id), $archivedAt);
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

        $refusals = new Refusals;

        if ($pack !== null && ($pack->item_id !== $variant->item_id || $pack->isArchived())) {
            $refusals->add('pack_id', (string) __('Choose a pack of this item that is in use.'));
        }

        $code = $refusals->check('barcode', fn (): array => Barcodes::normalise($barcode));

        if ($code !== null) {
            $refusals->check('barcode', fn () => $this->assertBarcodeFree($code['barcode']));
        }

        $refusals->throwIfAny();
        assert($code !== null);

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
        $this->assertBarcodeFree($code['barcode']);

        $barcode = new ItemBarcode(['variant_id' => $variant->id, 'pack_id' => $pack?->id, ...$code]);
        $barcode->save();

        $this->audit->record('item_barcode.created', $barcode, null, [
            'variant_id' => $variant->id,
            'pack_id' => $pack?->id,
            ...$code,
        ], RequestContext::fromRequest(request()), Actor::user($actor->id));

        return $barcode;
    }

    private function assertBarcodeFree(string $code): void
    {
        $holder = $this->barcodeHolder($code);

        if ($holder !== null) {
            throw new InvalidArgumentException((string) __('This barcode is already on “:item”. Archive it there first.', ['item' => $holder]));
        }
    }

    /**
     * The item an active barcode is on, by = only: leakproof, so it uses
     * the index (ADR 0028 §7).
     */
    private function barcodeHolder(string $code): ?string
    {
        return ItemBarcode::query()
            ->where('barcode', $code)
            ->whereNull('archived_at')
            ->with('variant.item:id,name')
            ->first()
            ?->variant->item->name;
    }

    /**
     * @param  Builder<ItemBarcode>  $barcodes
     */
    private function archiveBarcodes(User $actor, Builder $barcodes, CarbonImmutable $at): void
    {
        foreach ($barcodes->whereNull('archived_at')->get() as $barcode) {
            $barcode->archived_at = $at;
            $barcode->save();
            $this->audit->recordChange('item_barcode.archived', $barcode, RequestContext::fromRequest(request()), Actor::user($actor->id));
        }
    }

    /**
     * Brings back the barcodes archived with something at $archivedAt: the
     * same time, or a moment after for those archived before 9 Dec 2026,
     * when each took its own time. A barcode archived on its own before
     * stays archived; one another item has taken since, or whose pack is
     * archived, stays archived and is listed.
     *
     * @param  Builder<ItemBarcode>  $barcodes
     * @return list<string>
     */
    private function restoreBarcodes(User $actor, Builder $barcodes, CarbonImmutable $archivedAt): array
    {
        $left = [];
        $found = $barcodes
            ->where('archived_at', '>=', $archivedAt)
            ->where('archived_at', '<=', $archivedAt->addSeconds(5))
            ->with('pack:id,archived_at')
            ->orderBy('id')
            ->get();

        foreach ($found as $barcode) {
            $holder = $this->barcodeHolder($barcode->barcode);

            if ($holder !== null) {
                $left[] = (string) __('Barcode :barcode is now on “:item”.', ['barcode' => $barcode->barcode, 'item' => $holder]);

                continue;
            }

            if ($barcode->pack !== null && $barcode->pack->isArchived()) {
                continue;
            }

            $barcode->archived_at = null;
            $barcode->save();
            $this->audit->recordChange('item_barcode.restored', $barcode, RequestContext::fromRequest(request()), Actor::user($actor->id));
        }

        return $left;
    }

    private function packInUse(string $itemId, string $unitId, string $factor): bool
    {
        return ItemPack::query()
            ->where('item_id', $itemId)
            ->where('unit_id', $unitId)
            ->where('factor', $factor)
            ->whereNull('archived_at')
            ->exists();
    }

    /**
     * When something was archived, refusing what is in use.
     */
    private function archivedAt(?CarbonImmutable $archivedAt, string $inUse): CarbonImmutable
    {
        return $archivedAt ?? throw new InvalidArgumentException($inUse);
    }

    /** A unit's plural in the middle of a sentence: "kilograms". */
    private static function unitPlural(Unit $unit): string
    {
        return mb_strtolower(DefaultMasters::shownPlural($unit->system_key, $unit->name));
    }

    /** A unit by its name in the reader's language: "Pieces", "पीस". */
    private static function unitName(Unit $unit): string
    {
        return DefaultMasters::shownName('units', $unit->system_key, $unit->name);
    }

    /**
     * Checks what is new or changed against $existing; a category, brand,
     * rate or HSN code the item already has is kept even if retired since.
     *
     * @param  ItemData  $data
     * @return ItemData
     */
    private function validItem(array $data, ?Item $existing, Refusals $refusals): array
    {
        $name = trim((string) preg_replace('/\s+/u', ' ', $data['name']));

        if ($name === '' || mb_strlen($name) > Item::NAME_MAX) {
            $refusals->add('name', (string) __('Give the item a name of up to :max characters.', ['max' => Item::NAME_MAX]));
        }

        $data['name'] = $name;
        $data['hsn_code'] = self::hsnOrNull($data['hsn_code']);

        if ($data['category_id'] !== null && $data['category_id'] !== $existing?->category_id
            && ! ItemCategory::query()->whereKey($data['category_id'])->whereNull('archived_at')->exists()) {
            $refusals->add('category_id', (string) __('Choose a category in use.'));
        }

        if ($data['brand_id'] !== null && $data['brand_id'] !== $existing?->brand_id
            && ! Brand::query()->whereKey($data['brand_id'])->whereNull('archived_at')->exists()) {
            $refusals->add('brand_id', (string) __('Choose a brand in use.'));
        }

        if ($data['tax_rate_id'] !== $existing?->tax_rate_id
            && ! TaxRate::query()->whereKey($data['tax_rate_id'])->whereNull('archived_at')->exists()) {
            $refusals->add('tax_rate_id', (string) __('Choose a tax rate in use.'));
        }

        $hsn = $data['hsn_code'];

        if ($hsn !== null && $hsn !== $existing?->hsn_code) {
            $refusals->check('hsn_code', fn () => $this->assertHsn($hsn, $data['kind']));
        }

        return $data;
    }

    /**
     * @param  VariantData  $data
     * @return VariantData
     */
    private function validVariant(User $actor, array $data, bool $pricesIncludeTax, ?string $except, Refusals $refusals): array
    {
        if (array_key_exists('cost_paise', $data)) {
            $this->access->assertCanSeeCost($actor);
            $cost = $data['cost_paise'];
            $refusals->check('cost', fn () => $this->assertPrice($cost));
        }

        $refusals->check('sale_price', fn () => $this->assertPrice($data['sale_price_paise']));
        $refusals->check('mrp', fn () => $this->assertPrice($data['mrp_paise']));

        if ($pricesIncludeTax && ! $refusals->has('sale_price') && ! $refusals->has('mrp')) {
            $refusals->check('sale_price', fn () => self::assertWithinMrp($data['sale_price_paise'], $data['mrp_paise']));
        }

        $sku = self::skuOrNull($data['sku']) ?? '';
        $data['sku'] = $sku === '' ? null : $sku;

        if ($sku !== '' && ! self::isSku($sku)) {
            $refusals->add('sku', (string) __('A SKU is up to 40 letters, digits or symbols, with no spaces.'));
        } elseif ($sku !== '') {
            // = only (ADR 0028 §7).
            $taken = ItemVariant::query()
                ->where('sku', $sku)
                ->whereNull('archived_at')
                ->when($except !== null, fn ($query) => $query->whereKeyNot($except))
                ->exists();

            if ($taken) {
                $refusals->add('sku', (string) __('Another item already uses this SKU.'));
            }
        }

        $options = $data['options'];
        $data['options'] = $refusals->check('options', fn (): array => self::validOptions($options)) ?? [];

        return $data;
    }

    /**
     * A variant's options, trimmed; the import checks a file's with it too.
     *
     * @param  array<string, string>  $options
     * @return array<string, string>
     *
     * @throws InvalidArgumentException with a translated reason
     */
    public static function validOptions(array $options): array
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
        self::assertHsnFound($code, $kind, $this->hsn->find($code), $this->hsn->isLoaded());
    }

    /** A SKU as stored, in capitals; null when blank. */
    public static function skuOrNull(?string $sku): ?string
    {
        $sku = $sku === null ? '' : strtoupper(trim($sku));

        return $sku === '' ? null : $sku;
    }

    public static function isSku(string $sku): bool
    {
        return preg_match('/^[!-~]{1,40}$/', $sku) === 1;
    }

    /**
     * An HSN or SAC code for goods or a service, as the library has it
     * ($found); the import looks codes up together.
     *
     * @param  array{code: string, kind: string, description: string, retired: bool}|null  $found
     *
     * @throws InvalidArgumentException with a translated reason
     */
    public static function assertHsnFound(string $code, string $kind, ?array $found, bool $loaded): void
    {
        if (preg_match('/^[0-9]{4}([0-9]{2}){0,2}$/', $code) !== 1) {
            throw new InvalidArgumentException((string) __('An HSN or SAC code has 4, 6 or 8 digits.'));
        }

        if ($found === null) {
            throw new InvalidArgumentException($loaded
                ? (string) __('This HSN or SAC code isn’t in the code library.')
                : (string) __('The HSN library hasn’t been loaded yet, so leave this blank for now.'));
        }

        if ($found['retired']) {
            throw new InvalidArgumentException((string) __('This HSN or SAC code has been retired. Choose a code in use.'));
        }

        if ($found['kind'] !== ($kind === 'service' ? 'sac' : 'hsn')) {
            throw new InvalidArgumentException((string) __('Goods take an HSN code; services take a SAC code, which starts with 99.'));
        }
    }

    /**
     * Why $unit can't be a pack of an item counted in $base, or null (§5).
     * A measured item may pack in counts (1 bag = 25 kg) or its own kind of
     * measure, never another kind; a counted item only in counts.
     */
    public static function packUnitRefusal(Unit $base, Unit $unit): ?string
    {
        return match (true) {
            $unit->isArchived() => (string) __('Choose a unit in use.'),
            $unit->id === $base->id => (string) __('A pack is in a different unit from the item’s own unit.'),
            UnitKinds::mayPack($base->uqc_code, $unit->uqc_code) => null,
            UnitKinds::measures($base->uqc_code) => (string) __('This item is sold in :unit, so a pack is either counted, such as a bag or a tin, or measured the same way as :unit. :pack measures something else.', ['unit' => self::unitPlural($base), 'pack' => self::unitName($unit)]),
            default => (string) __('This item is counted in :unit, so its packs are counted too, such as a box or a dozen.', ['unit' => self::unitPlural($base)]),
        };
    }

    public static function packFactorMissing(Unit $base): string
    {
        return (string) __('Enter how many :unit are in one pack, with up to 3 decimal places.', ['unit' => DefaultMasters::shownSymbol($base->system_key, $base->symbol)]);
    }

    /**
     * Why one pack in $unit can't hold $factor (parsed, above zero) of
     * $base, or null. Between the two units, a fixed conversion decides the
     * factor: 1 kg = 1000 g makes a 500 g pack of a kg item 0.5, and a kg
     * pack of a g item 1000. Otherwise it has no more decimals than $base
     * allows.
     *
     * @param  UnitConversion|null  $conversion  the one in use between the two units
     */
    public static function packFactorRefusal(Unit $base, Unit $unit, string $factor, ?UnitConversion $conversion): ?string
    {
        if ($conversion !== null) {
            $stored = Decimal::trim($conversion->factor);
            $required = $conversion->from_unit_id === $unit->id
                ? Decimal::parse($stored, 12, 3)
                : self::reciprocal($stored);

            if ($required === null) {
                return (string) __('A pack in :unit can’t be made for this item: the fixed conversion between :unit and :base needs more than 3 decimal places.', [
                    'unit' => DefaultMasters::shownSymbol($unit->system_key, $unit->symbol),
                    'base' => DefaultMasters::shownSymbol($base->system_key, $base->symbol),
                ]);
            }

            if (Decimal::compare($required, $factor) !== 0) {
                return (string) __('1 :unit is :factor :base by the fixed conversion, so enter :factor.', [
                    'unit' => DefaultMasters::shownSymbol($unit->system_key, $unit->symbol),
                    'factor' => $required,
                    'base' => DefaultMasters::shownSymbol($base->system_key, $base->symbol),
                ]);
            }
        }

        $places = str_contains($factor, '.') ? strlen($factor) - (int) strpos($factor, '.') - 1 : 0;

        if ($places > $base->decimals) {
            return (string) __('A quantity in :unit can have up to :places decimal places, so a pack can’t hold :factor.', [
                'unit' => self::unitPlural($base),
                'places' => $base->decimals,
                'factor' => $factor,
            ]);
        }

        return null;
    }

    /** The fixed conversion in use between two units, either way round. */
    private function conversionBetween(Unit $base, Unit $unit): ?UnitConversion
    {
        return UnitConversion::query()
            ->whereNull('archived_at')
            ->where(fn ($query) => $query
                ->where(fn ($pair) => $pair->where('from_unit_id', $unit->id)->where('to_unit_id', $base->id))
                ->orWhere(fn ($pair) => $pair->where('from_unit_id', $base->id)->where('to_unit_id', $unit->id)))
            ->first();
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

    /**
     * @throws InvalidArgumentException with a translated reason
     */
    public static function assertWithinMrp(int $salePaise, ?int $mrpPaise): void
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

    public static function hsnOrNull(?string $code): ?string
    {
        $code = $code === null ? '' : (string) preg_replace('/\s+/', '', $code);

        return $code === '' ? null : $code;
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
