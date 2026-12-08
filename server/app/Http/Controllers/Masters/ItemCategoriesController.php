<?php

declare(strict_types=1);

namespace App\Http\Controllers\Masters;

use App\Http\Controllers\Controller;
use App\Items\ItemAccess;
use App\Items\ItemCatalogueService;
use App\Models\Brand;
use App\Models\ItemCategory;
use App\Models\User;
use Closure;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use InvalidArgumentException;

/**
 * Item categories and brands (ADR 0028 §1, §3). The page needs items.view;
 * adding needs items.manage anywhere, renaming and archiving need it for
 * the whole business (ItemCatalogueService).
 */
final class ItemCategoriesController extends Controller
{
    public function __construct(
        private readonly ItemCatalogueService $catalogue,
        private readonly ItemAccess $access,
    ) {}

    /**
     * Four queries: categories, brands, and the item counts.
     */
    public function index(#[CurrentUser] User $user): Response
    {
        $counts = $this->catalogue->itemCounts();
        $categories = ItemCategory::query()->whereNull('archived_at')->orderBy('name')->get(['id', 'name', 'parent_id']);

        return Inertia::render('masters/item-categories', [
            'categories' => $categories->map(fn (ItemCategory $category): array => [
                'id' => $category->id,
                'name' => $category->name,
                'parent_id' => $category->parent_id,
                'items' => $counts['categories'][$category->id] ?? 0,
            ])->all(),
            'brands' => Brand::query()->whereNull('archived_at')->orderBy('name')->get(['id', 'name'])->map(fn (Brand $brand): array => [
                'id' => $brand->id,
                'name' => $brand->name,
                'items' => $counts['brands'][$brand->id] ?? 0,
            ])->all(),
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

    /**
     * @param  Closure(): mixed  $change
     */
    private function attempt(Closure $change, string $done): RedirectResponse
    {
        try {
            $change();
        } catch (AuthorizationException|InvalidArgumentException $e) {
            return back()->withErrors(['catalogue' => $e->getMessage()]);
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => $done]);

        return back();
    }
}
