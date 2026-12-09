<?php

declare(strict_types=1);

namespace App\Http\Controllers\Masters;

use App\Http\Controllers\Concerns\AttemptsChanges;
use App\Http\Controllers\Controller;
use App\Items\ItemAccess;
use App\Items\ItemCatalogueService;
use App\Models\Brand;
use App\Models\ItemCategory;
use App\Models\User;
use Closure;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Item categories and brands (ADR 0028 §1, §3). The page needs items.view;
 * adding needs items.manage anywhere, renaming and archiving need it for
 * the whole business (ItemCatalogueService).
 */
final class ItemCategoriesController extends Controller
{
    use AttemptsChanges;

    public function __construct(
        private readonly ItemCatalogueService $catalogue,
        private readonly ItemAccess $access,
    ) {}

    /**
     * Four queries: categories and brands, in use and archived, and the
     * item counts.
     */
    public function index(#[CurrentUser] User $user): Response
    {
        $counts = $this->catalogue->itemCounts();
        // In use and archived in one query each; archived ones are listed
        // to be restored.
        $all = ItemCategory::query()->orderBy('name')->get(['id', 'name', 'parent_id', 'archived_at']);
        $categories = $all->whereNull('archived_at');
        $brands = Brand::query()->orderBy('name')->get(['id', 'name', 'archived_at']);
        $names = $all->pluck('name', 'id');

        return Inertia::render('masters/item-categories', [
            'categories' => $categories->map(fn (ItemCategory $category): array => [
                'id' => $category->id,
                'name' => $category->name,
                'parent_id' => $category->parent_id,
                'items' => $counts['categories'][$category->id] ?? 0,
            ])->values()->all(),
            'archivedCategories' => $all->whereNotNull('archived_at')->map(fn (ItemCategory $category): array => [
                'id' => $category->id,
                'name' => $category->parent_id === null ? $category->name : $names->get($category->parent_id).' › '.$category->name,
            ])->values()->all(),
            'brands' => $brands->whereNull('archived_at')->map(fn (Brand $brand): array => [
                'id' => $brand->id,
                'name' => $brand->name,
                'items' => $counts['brands'][$brand->id] ?? 0,
            ])->values()->all(),
            'archivedBrands' => $brands->whereNotNull('archived_at')->map(fn (Brand $brand): array => [
                'id' => $brand->id,
                'name' => $brand->name,
            ])->values()->all(),
            'nameMax' => ItemCategory::NAME_MAX,
            'canManage' => $this->access->canManage($user),
            'canManageWholeBusiness' => $this->access->canManageWholeBusiness($user),
        ]);
    }

    public function storeCategory(Request $request, #[CurrentUser] User $user): RedirectResponse
    {
        $input = $request->validate([
            'name' => ['required', 'string', 'max:'.ItemCategory::NAME_MAX],
            'parent_id' => ['nullable', 'uuid'],
        ]);
        $parent = isset($input['parent_id']) ? ItemCategory::query()->findOrFail((string) $input['parent_id']) : null;

        return $this->attempt(fn () => $this->catalogue->createCategory($user, (string) $input['name'], $parent), __('Category added.'));
    }

    public function renameCategory(Request $request, #[CurrentUser] User $user, string $category): RedirectResponse
    {
        $input = $request->validate(['name' => ['required', 'string', 'max:'.ItemCategory::NAME_MAX]]);
        $found = ItemCategory::query()->findOrFail($category);

        return $this->attempt(fn () => $this->catalogue->renameCategory($user, $found, (string) $input['name']), __('Category saved.'));
    }

    public function archiveCategory(#[CurrentUser] User $user, string $category): RedirectResponse
    {
        $found = ItemCategory::query()->findOrFail($category);

        return $this->attempt(fn () => $this->catalogue->archiveCategory($user, $found), __('Category archived.'));
    }

    public function restoreCategory(#[CurrentUser] User $user, string $category): RedirectResponse
    {
        $found = ItemCategory::query()->findOrFail($category);

        return $this->attempt(fn () => $this->catalogue->restoreCategory($user, $found), __('Category restored.'));
    }

    public function storeBrand(Request $request, #[CurrentUser] User $user): RedirectResponse
    {
        $input = $request->validate(['name' => ['required', 'string', 'max:'.Brand::NAME_MAX]]);

        return $this->attempt(fn () => $this->catalogue->createBrand($user, (string) $input['name']), __('Brand added.'));
    }

    public function renameBrand(Request $request, #[CurrentUser] User $user, string $brand): RedirectResponse
    {
        $input = $request->validate(['name' => ['required', 'string', 'max:'.Brand::NAME_MAX]]);
        $found = Brand::query()->findOrFail($brand);

        return $this->attempt(fn () => $this->catalogue->renameBrand($user, $found, (string) $input['name']), __('Brand saved.'));
    }

    public function archiveBrand(#[CurrentUser] User $user, string $brand): RedirectResponse
    {
        $found = Brand::query()->findOrFail($brand);

        return $this->attempt(fn () => $this->catalogue->archiveBrand($user, $found), __('Brand archived.'));
    }

    public function restoreBrand(#[CurrentUser] User $user, string $brand): RedirectResponse
    {
        $found = Brand::query()->findOrFail($brand);

        return $this->attempt(fn () => $this->catalogue->restoreBrand($user, $found), __('Brand restored.'));
    }

    /**
     * @param  Closure(): mixed  $change
     */
    private function attempt(Closure $change, string $done): RedirectResponse
    {
        return $this->attemptChange($change, $done, 'catalogue');
    }
}
