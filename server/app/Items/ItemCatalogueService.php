<?php

declare(strict_types=1);

namespace App\Items;

use App\Audit\Actor;
use App\Audit\AuditLogger;
use App\Audit\RequestContext;
use App\Models\Brand;
use App\Models\Item;
use App\Models\ItemCategory;
use App\Models\User;
use App\Support\FieldErrors;
use Closure;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\QueryException;
use InvalidArgumentException;

/**
 * Item categories (two levels) and brands (ADR 0028 §1, §3). Adding one
 * needs items.manage anywhere, so a branch can file a new item; renaming
 * or archiving changes it for everyone, so it needs items.manage for the
 * whole business. Audited; never deleted.
 */
final readonly class ItemCatalogueService
{
    public function __construct(
        private ItemAccess $access,
        private AuditLogger $audit,
        private DatabaseManager $db,
    ) {}

    /**
     * @throws AuthorizationException|InvalidArgumentException with a translated reason
     */
    public function createCategory(User $actor, string $name, ?ItemCategory $parent = null): ItemCategory
    {
        $this->access->assertCanManage($actor);
        $name = self::name($name, ItemCategory::NAME_MAX, (string) __('Give the category a name of up to :max characters.', ['max' => ItemCategory::NAME_MAX]));

        if ($parent !== null && ($parent->isArchived() || $parent->parent_id !== null)) {
            throw FieldErrors::of('parent_id', (string) __('A sub-category goes under a top-level category in use.'));
        }

        $this->assertCategoryNameFree($name, $parent?->id);

        return $this->saving(function () use ($actor, $name, $parent): ItemCategory {
            $category = new ItemCategory(['name' => $name, 'parent_id' => $parent?->id]);
            $category->save();

            $this->audit->record('item_category.created', $category, null, ['name' => $name, 'parent_id' => $parent?->id], RequestContext::fromRequest(request()), Actor::user($actor->id));

            return $category;
        });
    }

    /**
     * @throws AuthorizationException|InvalidArgumentException with a translated reason
     */
    public function renameCategory(User $actor, ItemCategory $category, string $name): ItemCategory
    {
        $this->access->assertCanManageWholeBusiness($actor);
        self::assertInUse($category->isArchived());
        $name = self::name($name, ItemCategory::NAME_MAX, (string) __('Give the category a name of up to :max characters.', ['max' => ItemCategory::NAME_MAX]));
        $this->assertCategoryNameFree($name, $category->parent_id, $category->id);

        return $this->saving(function () use ($actor, $category, $name): ItemCategory {
            $category->name = $name;

            if ($category->isDirty()) {
                $category->save();
                $this->audit->recordChange('item_category.changed', $category, RequestContext::fromRequest(request()), Actor::user($actor->id));
            }

            return $category;
        });
    }

    /**
     * Items keep an archived category, and still show it; a category with
     * sub-categories in use can't be archived.
     *
     * @throws AuthorizationException|InvalidArgumentException with a translated reason
     */
    public function archiveCategory(User $actor, ItemCategory $category): ItemCategory
    {
        $this->access->assertCanManageWholeBusiness($actor);
        self::assertInUse($category->isArchived());

        if (ItemCategory::query()->where('parent_id', $category->id)->whereNull('archived_at')->exists()) {
            throw new InvalidArgumentException((string) __('Archive this category’s sub-categories first.'));
        }

        return $this->db->connection()->transaction(function () use ($actor, $category): ItemCategory {
            $category->archived_at = now();
            $category->save();
            $this->audit->recordChange('item_category.archived', $category, RequestContext::fromRequest(request()), Actor::user($actor->id));

            return $category;
        });
    }

    /**
     * Brings a category back, unless one in use has its name now, or its
     * top-level category is archived.
     *
     * @throws AuthorizationException|InvalidArgumentException with a translated reason
     */
    public function restoreCategory(User $actor, ItemCategory $category): ItemCategory
    {
        $this->access->assertCanManageWholeBusiness($actor);

        if (! $category->isArchived()) {
            throw new InvalidArgumentException((string) __('This is in use.'));
        }

        $parent = $category->parent_id === null ? null : ItemCategory::query()->find($category->parent_id);

        if ($parent !== null && $parent->isArchived()) {
            throw new InvalidArgumentException((string) __('Restore its top-level category, “:name”, first.', ['name' => $parent->name]));
        }

        $this->assertCategoryNameFree($category->name, $category->parent_id, $category->id);

        return $this->saving(function () use ($actor, $category): ItemCategory {
            $category->archived_at = null;
            $category->save();
            $this->audit->recordChange('item_category.restored', $category, RequestContext::fromRequest(request()), Actor::user($actor->id));

            return $category;
        });
    }

    /**
     * @throws AuthorizationException|InvalidArgumentException with a translated reason
     */
    public function createBrand(User $actor, string $name): Brand
    {
        $this->access->assertCanManage($actor);
        $name = self::name($name, Brand::NAME_MAX, (string) __('Give the brand a name of up to :max characters.', ['max' => Brand::NAME_MAX]));
        $this->assertBrandNameFree($name);

        return $this->saving(function () use ($actor, $name): Brand {
            $brand = new Brand(['name' => $name]);
            $brand->save();

            $this->audit->record('brand.created', $brand, null, ['name' => $name], RequestContext::fromRequest(request()), Actor::user($actor->id));

            return $brand;
        });
    }

    /**
     * @throws AuthorizationException|InvalidArgumentException with a translated reason
     */
    public function renameBrand(User $actor, Brand $brand, string $name): Brand
    {
        $this->access->assertCanManageWholeBusiness($actor);
        self::assertInUse($brand->isArchived());
        $name = self::name($name, Brand::NAME_MAX, (string) __('Give the brand a name of up to :max characters.', ['max' => Brand::NAME_MAX]));
        $this->assertBrandNameFree($name, $brand->id);

        return $this->saving(function () use ($actor, $brand, $name): Brand {
            $brand->name = $name;

            if ($brand->isDirty()) {
                $brand->save();
                $this->audit->recordChange('brand.changed', $brand, RequestContext::fromRequest(request()), Actor::user($actor->id));
            }

            return $brand;
        });
    }

    /**
     * Items keep an archived brand, and still show it.
     *
     * @throws AuthorizationException|InvalidArgumentException with a translated reason
     */
    public function archiveBrand(User $actor, Brand $brand): Brand
    {
        $this->access->assertCanManageWholeBusiness($actor);
        self::assertInUse($brand->isArchived());

        return $this->db->connection()->transaction(function () use ($actor, $brand): Brand {
            $brand->archived_at = now();
            $brand->save();
            $this->audit->recordChange('brand.archived', $brand, RequestContext::fromRequest(request()), Actor::user($actor->id));

            return $brand;
        });
    }

    /**
     * Brings a brand back, unless one in use has its name now.
     *
     * @throws AuthorizationException|InvalidArgumentException with a translated reason
     */
    public function restoreBrand(User $actor, Brand $brand): Brand
    {
        $this->access->assertCanManageWholeBusiness($actor);

        if (! $brand->isArchived()) {
            throw new InvalidArgumentException((string) __('This is in use.'));
        }

        $this->assertBrandNameFree($brand->name, $brand->id);

        return $this->saving(function () use ($actor, $brand): Brand {
            $brand->archived_at = null;
            $brand->save();
            $this->audit->recordChange('brand.restored', $brand, RequestContext::fromRequest(request()), Actor::user($actor->id));

            return $brand;
        });
    }

    /**
     * How many items use each category and brand in use, in two queries:
     * shown on the page, so nothing is archived by surprise.
     *
     * @return array{categories: array<string, int>, brands: array<string, int>}
     */
    public function itemCounts(): array
    {
        return ['categories' => self::itemsBy('category_id'), 'brands' => self::itemsBy('brand_id')];
    }

    /**
     * @param  'category_id'|'brand_id'  $column
     * @return array<string, int>
     */
    private static function itemsBy(string $column): array
    {
        $counts = [];

        foreach (Item::query()->whereNull('archived_at')->whereNotNull($column)->groupBy($column)->selectRaw("{$column} AS id, count(*) AS items")->get() as $row) {
            $counts[(string) $row->getAttribute('id')] = (int) $row->getAttribute('items');
        }

        return $counts;
    }

    /** Trimmed, with runs of spaces made one. */
    private static function name(string $name, int $max, string $refusal): string
    {
        $name = trim((string) preg_replace('/\s+/u', ' ', $name));

        if ($name === '' || mb_strlen($name) > $max) {
            throw FieldErrors::of('name', $refusal);
        }

        return $name;
    }

    private static function assertInUse(bool $archived): void
    {
        if ($archived) {
            throw new InvalidArgumentException((string) __('This is archived.'));
        }
    }

    private function assertCategoryNameFree(string $name, ?string $parentId, ?string $except = null): void
    {
        $taken = ItemCategory::query()
            ->whereNull('archived_at')
            ->when($parentId === null, fn ($query) => $query->whereNull('parent_id'), fn ($query) => $query->where('parent_id', $parentId))
            ->whereRaw('lower(name) = lower(?)', [$name])
            ->when($except !== null, fn ($query) => $query->whereKeyNot($except))
            ->exists();

        if ($taken) {
            throw FieldErrors::of('name', (string) __('There is already a category with that name here.'));
        }
    }

    private function assertBrandNameFree(string $name, ?string $except = null): void
    {
        $taken = Brand::query()
            ->whereNull('archived_at')
            ->whereRaw('lower(name) = lower(?)', [$name])
            ->when($except !== null, fn ($query) => $query->whereKeyNot($except))
            ->exists();

        if ($taken) {
            throw FieldErrors::of('name', (string) __('There is already a brand with that name.'));
        }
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
