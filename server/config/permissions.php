<?php

declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| Permission catalogue (ADR 0004, ADR 0018)
|--------------------------------------------------------------------------
|
| The only source of permission keys. `php artisan permissions:sync` copies
| it into the `permissions` table on every deploy; nobody types a permission
| into the database. Removing a key retires it: existing grants stay in the
| database for the record but stop working at once, because only keys listed
| here are ever checked.
|
| Keys are "<group>.<action>". Platform keys belong to Super Admins only and
| can never be granted to a tenant role.
|
| Each system role lists its default permissions. An Admin can change the
| defaults of system roles below their level, and build custom roles from the
| same catalogue. The Admin role itself always holds every tenant permission.
|
*/

return [

    'tenant' => [
        // Identity and access
        'users.view' => 'See the people who belong to this business',
        'users.manage' => 'Invite, deactivate and assign roles to people at lower levels',
        'roles.view' => 'See roles and what they allow',
        'roles.manage' => 'Create and change roles below your own level',
        'audit.view' => 'Read the audit log',

        // Business structure
        'companies.view' => 'See companies, GSTINs and branches',
        'companies.manage' => 'Add and change companies and GSTINs',
        'branches.manage' => 'Add and change branches and godowns',
        'financial_years.manage' => 'Open financial years',
        'financial_years.lock' => 'Lock and unlock the books',
        'devices.manage' => 'Register and revoke counters and devices',
        'devices.handover' => 'Record the last numbers a replaced counter PC printed',
        'support.view' => 'See and end support access to this business; the owner also approves it',
        'settings.view' => 'See business settings',
        'settings.manage' => 'Change business settings',

        // Masters
        'items.view' => 'See items, variants and barcodes',
        'items.manage' => 'Add and change items, variants and barcodes',
        'parties.view' => 'See customers and suppliers',
        'parties.manage' => 'Add and change customers and suppliers',
        'price_lists.view' => 'See price lists',
        'price_lists.manage' => 'Add and change price lists',
        'taxes.view' => 'See tax rates and their history',
        'taxes.manage' => 'Change tax rates and HSN/SAC codes',
        'units.view' => 'See units and conversions',
        'units.manage' => 'Add and change units and conversions',

        // Selling (counter)
        'sales.bill' => 'Create bills and take payments',
        'sales.return' => 'Accept returns within the role\'s return limit',
        'sales.void' => 'Void a bill within the role\'s edit window',
        'sales.approve' => 'Approve discounts, returns and voids beyond a cashier\'s limits',
        'sales.view' => 'See bills and credit notes',
        'sales.reprint' => 'Print copies of bills and credit notes',
        'shifts.own' => 'Open and close your own shift',
        'shifts.approve' => 'Approve shift closes',
        'shifts.pay_expenses' => 'Pay petty expenses out of the drawer',
        'shifts.owner_cash' => 'Record the owner taking cash out or putting it in',

        // Buying and stock
        'purchases.manage' => 'Record purchases and purchase returns',
        'stock.view' => 'See stock levels and movements',
        'stock.adjust' => 'Adjust and transfer stock',

        // Accounts
        'accounts.view' => 'See the chart of accounts and ledgers',
        'accounts.manage' => 'Add and change accounts',
        'vouchers.post' => 'Post journals and opening balances',
        'vouchers.reverse' => 'Reverse posted documents',

        // Reports
        'reports.sales' => 'Sales reports',
        'reports.stock' => 'Stock reports',
        'reports.accounts' => 'Financial statements and ledgers',
        'reports.gst' => 'GST reports and returns data',
    ],

    /*
    | Headings for the role editor: the part of each key before the first dot.
    | Every tenant permission's group needs one (PermissionCatalogue::problems).
    */
    'groups' => [
        'users' => 'People',
        'roles' => 'Roles',
        'audit' => 'Audit log',
        'companies' => 'Companies',
        'branches' => 'Branches and godowns',
        'financial_years' => 'Financial years',
        'devices' => 'Counters and devices',
        'support' => 'Support access',
        'settings' => 'Settings',
        'items' => 'Items',
        'parties' => 'Customers and suppliers',
        'price_lists' => 'Price lists',
        'taxes' => 'Taxes',
        'units' => 'Units',
        'sales' => 'Selling',
        'shifts' => 'Shifts',
        'purchases' => 'Purchases',
        'stock' => 'Stock',
        'accounts' => 'Accounts',
        'vouchers' => 'Vouchers',
        'reports' => 'Reports',
    ],

    'platform' => [
        'platform.tenants.manage' => 'Create, rename, suspend and reactivate tenants',
        'platform.users.manage' => 'Deactivate and reactivate users; grant and revoke Super Admin',
        'platform.support.access' => 'Open time-limited, reason-logged support access to a tenant',
        'platform.masters.manage' => 'Global masters: state codes, HSN library, default GST rates',
        'platform.settings.manage' => 'Change platform defaults for every business',
    ],

    /*
    | Permissions only the Admin role may hold, whatever an Admin would like
    | to give: locking and unlocking the books (ADR 0031), and recording a
    | replaced counter PC's last numbers (ADR 0037), and the owner's own cash in
    | and out of a drawer (ADR 0042, S5-2).
    */
    'admin_only' => ['financial_years.lock', 'devices.handover', 'shifts.owner_cash'],

    /*
    | Role limits (brief §3). Every role stores every limit. When a member has
    | several roles that apply, the most generous value wins. Nobody can give
    | a role a limit more generous than their own.
    |
    | Integers only (CLAUDE.md: no floats): a discount is in basis points
    | (1000 = 10%), a return limit in paise.
    */
    'limits' => [
        'max_discount_basis_points' => ['type' => 'integer', 'min' => 0, 'max' => 10000, 'label' => 'Maximum discount'],
        'bill_edit_window_minutes' => ['type' => 'integer', 'min' => 0, 'max' => 525600, 'label' => 'Bill edit window'],
        'max_return_paise' => ['type' => 'integer', 'min' => 0, 'max' => 9_000_000_000_000, 'label' => 'Return limit'],
        'see_cost_and_margin' => ['type' => 'boolean', 'label' => 'Cost and margin visibility'],
    ],

    /*
    | System roles, installed in every tenant (TenantService::create, and
    | permissions:sync for tenants created earlier). Levels and scopes follow
    | ADR 0004. 'permissions' => '*' means every tenant permission.
    */
    'system_roles' => [
        'admin' => [
            'name' => 'Admin',
            'level' => 2,
            'scope_type' => 'tenant',
            'permissions' => '*',
            'limits' => [
                'max_discount_basis_points' => 10000,
                'bill_edit_window_minutes' => 525600,
                'max_return_paise' => 9_000_000_000_000,
                'see_cost_and_margin' => true,
            ],
        ],
        'manager' => [
            'name' => 'Manager',
            'level' => 3,
            'scope_type' => 'branch',
            'permissions' => [
                'users.view', 'roles.view', 'companies.view', 'settings.view',
                'items.view', 'parties.view', 'parties.manage', 'price_lists.view', 'taxes.view', 'units.view',
                'sales.bill', 'sales.return', 'sales.void', 'sales.approve', 'sales.view', 'sales.reprint', 'shifts.own', 'shifts.approve', 'shifts.pay_expenses',
                'purchases.manage', 'stock.view', 'stock.adjust',
                'reports.sales', 'reports.stock',
            ],
            'limits' => [
                'max_discount_basis_points' => 2000,
                'bill_edit_window_minutes' => 1440,
                'max_return_paise' => 5_000_000,
                'see_cost_and_margin' => true,
            ],
        ],
        'accountant' => [
            'name' => 'Accountant',
            'level' => 3,
            'scope_type' => 'company',
            'permissions' => [
                'companies.view', 'settings.view', 'items.view', 'parties.view', 'parties.manage', 'price_lists.view', 'taxes.view', 'taxes.manage', 'units.view',
                'sales.view', 'sales.reprint', 'stock.view', 'accounts.view', 'accounts.manage', 'vouchers.post', 'vouchers.reverse',
                'reports.sales', 'reports.stock', 'reports.accounts', 'reports.gst',
            ],
            'limits' => [
                'max_discount_basis_points' => 0,
                'bill_edit_window_minutes' => 0,
                'max_return_paise' => 0,
                'see_cost_and_margin' => true,
            ],
        ],
        'inventory' => [
            'name' => 'Inventory staff',
            'level' => 3,
            'scope_type' => 'branch',
            'permissions' => [
                'items.view', 'items.manage', 'price_lists.view', 'taxes.view', 'units.view', 'units.manage', 'purchases.manage', 'stock.view', 'stock.adjust', 'reports.stock',
            ],
            'limits' => [
                'max_discount_basis_points' => 0,
                'bill_edit_window_minutes' => 0,
                'max_return_paise' => 0,
                'see_cost_and_margin' => true,
            ],
        ],
        'cashier' => [
            'name' => 'Cashier',
            'level' => 4,
            'scope_type' => 'counter',
            'permissions' => ['sales.bill', 'sales.return', 'shifts.own'],
            'limits' => [
                'max_discount_basis_points' => 500,
                'bill_edit_window_minutes' => 15,
                'max_return_paise' => 200_000,
                'see_cost_and_margin' => false,
            ],
        ],
    ],

];
