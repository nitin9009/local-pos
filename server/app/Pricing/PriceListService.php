<?php

declare(strict_types=1);

namespace App\Pricing;

use App\Audit\Actor;
use App\Audit\AuditLogger;
use App\Audit\RequestContext;
use App\Items\ItemService;
use App\Models\CustomerGroup;
use App\Models\Item;
use App\Models\ItemPack;
use App\Models\ItemVariant;
use App\Models\PriceList;
use App\Models\PriceListPrice;
use App\Models\User;
use App\Support\Decimal;
use App\Support\FieldErrors;
use App\Support\Refusals;
use App\Support\Rupees;
use Closure;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\QueryException;
use InvalidArgumentException;

/**
 * The only way price lists, their prices, and a customer group's list
 * change (ADR 0030). Every change needs price_lists.manage for the whole
 * business and is audited in the same transaction, prices with the old
 * and the new; nothing is deleted.
 */
final readonly class PriceListService
{
    public const NAME_MAX = 60;

    public function __construct(
        private PriceListAccess $access,
        private AuditLogger $audit,
        private DatabaseManager $db,
    ) {}

    /**
     * @param  string|null  $discount  percent off the normal price: "10", "7.5"; null for none
     *
     * @throws AuthorizationException|FieldErrors|InvalidArgumentException with a translated reason
     */
    public function create(User $actor, string $name, ?string $discount, bool $roundToRupee): PriceList
    {
        $this->access->assertCanManage($actor);
        $data = $this->validList($name, $discount, $roundToRupee);

        return $this->saving(function () use ($actor, $data): PriceList {
            $list = new PriceList($data);
            $list->save();
            $this->audit->record('price_list.created', $list, null, $data, RequestContext::fromRequest(request()), Actor::user($actor->id));

            return $list;
        });
    }

    /**
     * @throws AuthorizationException|FieldErrors|InvalidArgumentException with a translated reason
     */
    public function update(User $actor, PriceList $list, string $name, ?string $discount, bool $roundToRupee): PriceList
    {
        $this->access->assertCanManage($actor);
        self::assertInUse($list);
        $data = $this->validList($name, $discount, $roundToRupee, $list->id);

        return $this->saving(function () use ($actor, $list, $data): PriceList {
            $list->fill($data);

            if ($list->isDirty()) {
                $list->save();
                $this->audit->recordChange('price_list.changed', $list, RequestContext::fromRequest(request()), Actor::user($actor->id));
            }

            return $list;
        });
    }

    /**
     * Refused while a customer group is on the list, an archived group
     * too: its customers still pay by it.
     *
     * @throws AuthorizationException|InvalidArgumentException with a translated reason
     */
    public function archive(User $actor, PriceList $list): PriceList
    {
        $this->access->assertCanManage($actor);

        return $this->db->connection()->transaction(function () use ($actor, $list): PriceList {
            $list = self::locked($list);
            self::assertInUse($list);
            $groups = CustomerGroup::query()->where('price_list_id', $list->id)->orderBy('name')->pluck('name')->all();

            if ($groups !== []) {
                throw new InvalidArgumentException((string) __('Customer groups still use this price list: :groups. Take them off it first.', ['groups' => implode(', ', $groups)]));
            }

            $list->archived_at = now()->toImmutable();
            $list->save();
            $this->audit->recordChange('price_list.archived', $list, RequestContext::fromRequest(request()), Actor::user($actor->id));

            return $list;
        });
    }

    /**
     * Brings a list back with the prices it had, unless one in use has its
     * name now.
     *
     * @throws AuthorizationException|FieldErrors|InvalidArgumentException with a translated reason
     */
    public function restore(User $actor, PriceList $list): PriceList
    {
        $this->access->assertCanManage($actor);

        if (! $list->isArchived()) {
            throw new InvalidArgumentException((string) __('This is in use.'));
        }

        $this->assertNameFree($list->name, $list->id);

        return $this->saving(function () use ($actor, $list): PriceList {
            $list->archived_at = null;
            $list->save();
            $this->audit->recordChange('price_list.restored', $list, RequestContext::fromRequest(request()), Actor::user($actor->id));

            return $list;
        });
    }

    /**
     * Sets or takes off the list's fixed prices for one item: each row a
     * variant, or a pack of it, and its price, null for no fixed price.
     * Rows left out, and rows that are the same, stay as they are. A price
     * refused is reported under its row: "prices.2.price".
     *
     * @param  array<int, array{variant_id: string, pack_id: string|null, price_paise: int|null}>  $rows
     * @return int how many prices changed
     *
     * @throws AuthorizationException|FieldErrors|InvalidArgumentException with a translated reason
     */
    public function setPrices(User $actor, PriceList $list, Item $item, array $rows): int
    {
        $this->access->assertCanManage($actor);

        return $this->db->connection()->transaction(function () use ($actor, $list, $item, $rows): int {
            $list = self::locked($list);
            self::assertInUse($list);

            if ($item->isArchived()) {
                throw new InvalidArgumentException((string) __('This item is archived.'));
            }

            $variants = ItemVariant::query()->where('item_id', $item->id)->whereNull('archived_at')->get()->keyBy('id');
            $packs = ItemPack::query()->where('item_id', $item->id)->whereNull('archived_at')->where('purpose', '<>', 'purchase')->get()->keyBy('id');
            // Archived ones too: a price set again is its old row.
            $existing = PriceListPrice::query()
                ->where('price_list_id', $list->id)
                ->whereIn('variant_id', $variants->modelKeys())
                ->get()
                ->keyBy(fn (PriceListPrice $price): string => self::key($price->variant_id, $price->pack_id));
            $refusals = new Refusals;
            $changes = [];

            foreach ($rows as $number => ['variant_id' => $variantId, 'pack_id' => $packId, 'price_paise' => $paise]) {
                $variant = $variants->get($variantId);
                $pack = $packId === null ? null : $packs->get($packId);

                if ($variant === null || ($packId !== null && $pack === null)) {
                    throw new InvalidArgumentException((string) __('This item has changed since you opened the page. Reload it and try again.'));
                }

                $row = $existing->get(self::key($variantId, $packId));
                $current = $row === null || $row->isArchived() ? null : $row->price_paise;

                if ($paise === $current) {
                    continue;
                }

                if ($paise !== null) {
                    $refusals->check("prices.{$number}.price", fn () => self::assertPrice($paise, $item, $variant, $pack));
                }

                $changes[] = [$variantId, $packId, $row, $current, $paise];
            }

            $refusals->throwIfAny();

            foreach ($changes as [$variantId, $packId, $row, $current, $paise]) {
                $row ??= new PriceListPrice(['price_list_id' => $list->id, 'variant_id' => $variantId, 'pack_id' => $packId]);

                if ($paise === null) {
                    $row->archived_at = now()->toImmutable();
                } else {
                    $row->price_paise = $paise;
                    $row->archived_at = null;
                }

                $row->save();
                $this->audit->record(match (true) {
                    $paise === null => 'price_list.price_removed',
                    $current === null => 'price_list.price_set',
                    default => 'price_list.price_changed',
                }, $row, ['price_paise' => $current], [
                    'price_list_id' => $list->id,
                    'variant_id' => $variantId,
                    'pack_id' => $packId,
                    'price_paise' => $paise,
                ], RequestContext::fromRequest(request()), Actor::user($actor->id));
            }

            return count($changes);
        });
    }

    /**
     * Its customers pay by the list from now on, instead of any list the
     * group was on.
     *
     * @throws AuthorizationException|FieldErrors|InvalidArgumentException with a translated reason
     */
    public function addGroup(User $actor, PriceList $list, CustomerGroup $group): CustomerGroup
    {
        $this->access->assertCanManage($actor);

        if ($group->isArchived()) {
            throw FieldErrors::of('group_id', (string) __('Choose a customer group in use.'));
        }

        return $this->db->connection()->transaction(function () use ($actor, $list, $group): CustomerGroup {
            $list = self::locked($list);
            self::assertInUse($list);

            return $this->putOn($actor, $group, $list->id);
        });
    }

    /**
     * Its customers pay normal prices from now on. An archived group's
     * too, which is how a list they hold can be archived.
     *
     * @throws AuthorizationException|InvalidArgumentException with a translated reason
     */
    public function removeGroup(User $actor, PriceList $list, CustomerGroup $group): CustomerGroup
    {
        $this->access->assertCanManage($actor);

        if ($group->price_list_id !== $list->id) {
            throw new InvalidArgumentException((string) __('This customer group isn’t on this price list.'));
        }

        return $this->db->connection()->transaction(fn (): CustomerGroup => $this->putOn($actor, $group, null));
    }

    private function putOn(User $actor, CustomerGroup $group, ?string $listId): CustomerGroup
    {
        $group->price_list_id = $listId;

        if ($group->isDirty()) {
            $group->save();
            $this->audit->recordChange('customer_group.price_list_changed', $group, RequestContext::fromRequest(request()), Actor::user($actor->id));
        }

        return $group;
    }

    /**
     * @return array{name: string, discount_basis_points: int|null, round_to_rupee: bool}
     */
    private function validList(string $name, ?string $discount, bool $roundToRupee, ?string $except = null): array
    {
        $refusals = new Refusals;
        $name = trim((string) preg_replace('/\s+/u', ' ', $name));

        if ($name === '' || mb_strlen($name) > self::NAME_MAX) {
            $refusals->add('name', (string) __('Give the price list a name of up to :max characters.', ['max' => self::NAME_MAX]));
        } else {
            $refusals->check('name', fn () => $this->assertNameFree($name, $except));
        }

        $points = $refusals->check('discount', fn (): ?int => self::basisPoints($discount));
        $refusals->throwIfAny();

        return ['name' => $name, 'discount_basis_points' => $points, 'round_to_rupee' => $roundToRupee];
    }

    /**
     * "10" → 1000, "7.5%" → 750; blank and 0 → none.
     */
    private static function basisPoints(?string $percent): ?int
    {
        $text = trim(str_replace('%', '', $percent ?? ''));

        if ($text === '') {
            return null;
        }

        // Two digits before the point: up to 99.99%.
        $value = Decimal::parse($text, 2, 2)
            ?? throw new InvalidArgumentException((string) __('Enter a percentage below 100, with up to 2 decimal places, such as 10 or 7.5.'));
        $points = Decimal::scaled($value, 2);

        return $points === 0 ? null : $points;
    }

    /**
     * A price that includes tax is never above the MRP; a pack's, never
     * above the MRP of what it holds. Without tax, billing checks (it
     * knows the tax), and the page marks it.
     */
    private static function assertPrice(int $paise, Item $item, ItemVariant $variant, ?ItemPack $pack): void
    {
        if ($paise > ItemService::PAISE_MAX) {
            throw new InvalidArgumentException((string) __('Enter an amount in rupees and paise, such as 49.50.'));
        }

        $mrp = PriceRows::forPack($variant->mrp_paise, $pack);

        if ($item->prices_include_tax && $mrp !== null && $paise > $mrp) {
            throw new InvalidArgumentException((string) __('This can’t be more than the MRP, ₹:mrp.', ['mrp' => Rupees::fromPaise($mrp)]));
        }
    }

    private function assertNameFree(string $name, ?string $except): void
    {
        $taken = PriceList::query()
            ->whereNull('archived_at')
            ->whereRaw('lower(name) = lower(?)', [$name])
            ->when($except !== null, fn ($query) => $query->whereKeyNot($except))
            ->exists();

        if ($taken) {
            throw FieldErrors::of('name', (string) __('There is already a price list with that name.'));
        }
    }

    /**
     * The list's row, locked: so a group can't join a list while it is
     * being archived, nor two people set one price at once.
     */
    private static function locked(PriceList $list): PriceList
    {
        return PriceList::query()->lockForUpdate()->findOrFail($list->id);
    }

    private static function assertInUse(PriceList $list): void
    {
        if ($list->isArchived()) {
            throw new InvalidArgumentException((string) __('This is archived.'));
        }
    }

    private static function key(string $variantId, ?string $packId): string
    {
        return $variantId.'|'.($packId ?? '');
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
            if ((string) $e->getCode() === '23505') {
                throw new InvalidArgumentException((string) __('Someone has just saved one with this name. Reload and check.'));
            }

            throw $e;
        }
    }
}
