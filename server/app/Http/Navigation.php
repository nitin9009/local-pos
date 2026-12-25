<?php

declare(strict_types=1);

namespace App\Http;

use App\Models\User;
use App\Tenancy\TenantContext;
use Illuminate\Contracts\Auth\Access\Gate;

/**
 * The sidebar and command palette entries for the signed-in user, filtered
 * on the server by the same permission checks as the routes (ADR 0019).
 * Hiding an entry is only a convenience: every route still has its own
 * `can:` check (RouteAuthorizationTest).
 *
 * Groups and titles are translated here, in the user's language.
 */
final class Navigation
{
    /**
     * Each entry: [group, title, route name, icon, permission or null].
     * Platform entries are for Super Admins outside any tenant.
     */
    private const TENANT = [
        ['Business', 'Dashboard', 'dashboard', 'layout-grid', null],
        ['Business', 'Settings', 'business-settings.index', 'settings', 'settings.view'],
        ['Business', 'Companies and branches', 'companies.index', 'building', 'companies.view'],
        // sales.view somewhere; each list shows only the branches it covers (S8).
        ['Sales', 'Bills', 'bills.index', 'receipt', 'sales.view'],
        ['Sales', 'Credit notes', 'bills.credit-notes', 'receipt-text', 'sales.view'],
        ['People and access', 'People', 'people.index', 'users', 'users.view'],
        ['People and access', 'Roles', 'roles.index', 'shield', 'roles.view'],
        ['People and access', 'Invitations', 'people.invitations.index', 'mail', 'users.manage'],
        ['Masters', 'Items', 'items.index', 'package', 'items.view'],
        ['Masters', 'Categories and brands', 'item-categories.index', 'tags', 'items.view'],
        ['Masters', 'Customers and suppliers', 'parties.index', 'contact', 'parties.view'],
        ['Masters', 'Customer groups', 'customer-groups.index', 'users-round', 'parties.view'],
        ['Masters', 'Price lists', 'price-lists.index', 'indian-rupee', 'price_lists.view'],
        ['Masters', 'Units', 'units.index', 'ruler', 'units.view'],
        ['Masters', 'Tax rates', 'tax-rates.index', 'percent', 'taxes.view'],
        ['Masters', 'E-invoicing', 'einvoicing.index', 'file-check', 'taxes.view'],
        ['Masters', 'Import items', 'imports.items.index', 'file-up', 'items.manage'],
        ['Masters', 'Import packs', 'imports.packs.index', 'file-up', 'items.manage'],
        ['Masters', 'Import customers and suppliers', 'imports.parties.index', 'file-up', 'parties.manage'],
        ['Stock', 'Stock summary', 'stock.index', 'warehouse', 'stock.view'],
        ['Stock', 'Opening stock', 'opening-stock.create', 'boxes', 'stock.adjust'],
        ['Stock', 'Import opening stock', 'imports.opening_stock.index', 'file-up', 'stock.adjust'],
        ['Stock', 'Adjust stock', 'stock-adjustments.create', 'clipboard-pen', 'stock.adjust'],
        ['Stock', 'Stock adjustments', 'stock-adjustments.index', 'clipboard-list', 'stock.view'],
        ['Stock', 'Write down to net realisable value', 'stock-write-downs.create', 'trending-down', 'stock.adjust'],
        ['Stock', 'Write back a write-down', 'stock-write-backs.create', 'trending-up', 'stock.adjust'],
        ['Accounts', 'Chart of accounts', 'accounts.index', 'book-open', 'accounts.view'],
        ['Accounts', 'Financial years', 'financial-years.index', 'calendar', 'accounts.view'],
        ['Accounts', 'Vouchers', 'vouchers.index', 'notebook-pen', 'accounts.view'],
        ['Accounts', 'Import opening balances', 'imports.opening_balances.index', 'file-up', 'vouchers.post'],
        ['Accounts', 'Trial balance', 'trial-balance.index', 'scale', 'accounts.view'],
        // shifts.approve or shifts.own somewhere; the page shows only the branches it covers (S5-2).
        ['Counters and devices', 'Shifts', 'shifts.index', 'clock', 'viewShifts'],
        ['Counters and devices', 'Devices', 'devices.index', 'monitor', 'devices.manage'],
        ['People and access', 'Support access', 'support-access.index', 'life-buoy', 'support.view'],
    ];

    private const PLATFORM = [
        ['Platform', 'Dashboard', 'dashboard', 'layout-grid', null],
        ['Platform', 'Tenants', 'platform.tenants.index', 'building', 'platform.tenants.manage'],
        ['Platform', 'Platform defaults', 'platform.settings.index', 'settings', 'platform.settings.manage'],
    ];

    public function __construct(
        private readonly TenantContext $tenants,
        private readonly Gate $gate,
    ) {}

    /**
     * @return list<array{group: string, title: string, href: string, icon: string}>
     */
    public function for(?User $user): array
    {
        if ($user === null) {
            return [];
        }

        $entries = match (true) {
            $this->tenants->isInitialized() => self::TENANT,
            $user->is_super_admin => self::PLATFORM,
            default => [['Business', 'Dashboard', 'dashboard', 'layout-grid', null]],
        };

        $items = [];
        foreach ($entries as [$group, $title, $route, $icon, $permission]) {
            if ($permission !== null && ! $this->gate->forUser($user)->allows($permission)) {
                continue;
            }

            $items[] = [
                'group' => __($group),
                'title' => __($title),
                'href' => route($route, absolute: false),
                'icon' => $icon,
            ];
        }

        return $items;
    }
}
