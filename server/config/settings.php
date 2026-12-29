<?php

declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| Settings catalogue (ADR 0025)
|--------------------------------------------------------------------------
|
| Every setting the product reads, with its type, default, the levels where
| it can be set, the permission needed to change it, extra validation, and
| a label and group (English; Hindi in lang/hi.json). Values set by the
| business live in setting_values; the Super Admin's platform defaults in
| platform_settings. App\Settings\Settings resolves counter → branch →
| company → tenant → platform → default.
|
| Types: bool, int, string, enum (with options), list (of options), paise,
| basis_points, series_format. `counter: true` marks what the counter app
| needs offline (ADR 0025 §6). Retire a key with `retired: true`; never
| remove it, so stored values stay readable. Never put a secret here
| (SettingsCatalogueTest refuses suspicious keys).
|
*/

return [

    'groups' => [
        'business' => 'Business',
        'billing' => 'Billing',
        'items' => 'Items',
        'shifts' => 'Shifts',
        'printing' => 'Printing',
        'einvoice' => 'E-invoicing',
        'security' => 'Security',
        'setup' => 'Setup',
    ],

    'definitions' => [

        'business.display_name' => [
            'label' => 'Name shown on bills and screens',
            'group' => 'business',
            'type' => 'string',
            'default' => '',
            // Each company's own: never another company's (ADR 0045 amendment).
            // Unset, a document shows its company's name.
            'scopes' => ['company'],
            'permission' => 'settings.manage',
            'rules' => ['max:60'],
        ],

        // Who owns the company (ADR 0044 amendment, S7b-3b; provisional until
        // the CA confirms): a company's cash taken out or put in by a director
        // is a director's loan, never drawings or capital. Not recorded, the
        // owner's drawings and capital are used, as before.
        'business.constitution' => [
            'label' => 'Constitution of the business',
            'group' => 'business',
            'type' => 'enum',
            'options' => [
                'not_recorded' => 'Not recorded',
                'proprietorship' => 'Sole proprietorship',
                'partnership' => 'Partnership firm',
                'llp' => 'Limited liability partnership (LLP)',
                'huf' => 'Hindu undivided family (HUF)',
                'private_company' => 'Private limited company',
                'one_person_company' => 'One person company',
                'public_company' => 'Public limited company',
                'other' => 'Other (trust, society and others)',
            ],
            'default' => 'not_recorded',
            'scopes' => ['company'],
            'permission' => 'settings.manage',
            'rules' => [],
        ],

        // CGST Rule 46(a): the supplier's address on every tax invoice. A
        // branch sets its own where it differs from the company's.
        'business.address' => [
            'label' => 'Address printed on bills',
            'group' => 'business',
            'type' => 'string',
            'default' => '',
            'scopes' => ['company', 'branch'],
            'permission' => 'settings.manage',
            'rules' => ['max:200'],
        ],

        // Printed under "Authorised signatory" on every receipt and A4 or A5
        // copy (ADR 0035 §11, question 6); left blank, the line is left out.
        'business.signatory_name' => [
            'label' => 'Signatory name printed on bills',
            'group' => 'business',
            'type' => 'string',
            'default' => '',
            'scopes' => ['company', 'branch'],
            'permission' => 'settings.manage',
            'rules' => ['max:60'],
        ],

        'billing.series_format' => [
            'label' => 'Invoice number format',
            'group' => 'billing',
            'type' => 'series_format',
            'default' => '{CTR}/{FY}/{SEQ:5}',
            'scopes' => ['company', 'branch', 'counter'],
            'permission' => 'settings.manage',
            'rules' => [],
            'counter' => true,
        ],

        // CGST Rule 53: credit notes have their own consecutive series
        // (ADR 0037). "R" for return; the printed title says "Credit note".
        'billing.credit_note_series_format' => [
            'label' => 'Credit note number format',
            'group' => 'billing',
            'type' => 'series_format',
            'default' => '{CTR}/R{FY}/{SEQ:4}',
            'scopes' => ['company', 'branch', 'counter'],
            'permission' => 'settings.manage',
            'rules' => [],
            'counter' => true,
        ],

        // CGST Rule 49: bills of supply have their own consecutive series
        // per counter (ADR 0035 §11). "B" for bill of supply; four digits,
        // so a 5-character counter code still fits in 16 characters.
        'billing.bill_of_supply_series_format' => [
            'label' => 'Bill of supply number format',
            'group' => 'billing',
            'type' => 'series_format',
            'default' => '{CTR}/B{FY}/{SEQ:4}',
            'scopes' => ['company', 'branch', 'counter'],
            'permission' => 'settings.manage',
            'rules' => [],
            'counter' => true,
        ],

        'billing.rounding' => [
            'label' => 'Round bill totals to',
            'group' => 'billing',
            'type' => 'enum',
            'options' => ['none' => 'No rounding', '0.50' => 'Nearest 50 paise', '1.00' => 'Nearest rupee'],
            'default' => '1.00',
            'scopes' => ['tenant', 'company', 'branch'],
            'permission' => 'settings.manage',
            'rules' => [],
            'counter' => true,
        ],

        'billing.payment_modes' => [
            'label' => 'Payment modes accepted',
            'group' => 'billing',
            'type' => 'list',
            'options' => ['cash' => 'Cash', 'upi' => 'UPI', 'card' => 'Card', 'credit' => 'Credit (pay later)'],
            'default' => ['cash', 'upi', 'card'],
            'scopes' => ['tenant', 'company', 'branch', 'counter'],
            'permission' => 'settings.manage',
            'rules' => ['min:1'],
            'counter' => true,
        ],

        // The shop's UPI ID, put in the QR the counter shows with the bill's
        // amount (ADR 0035 §12). Empty: UPI is taken without a QR.
        'billing.upi_id' => [
            'label' => 'UPI ID for the payment QR code',
            'group' => 'billing',
            'type' => 'string',
            'default' => '',
            'scopes' => ['company', 'branch', 'counter'],
            'permission' => 'settings.manage',
            'rules' => ['max:100', 'regex:/^$|^[A-Za-z0-9._-]{2,64}@[A-Za-z][A-Za-z0-9.-]{1,63}$/'],
            'counter' => true,
        ],

        // How far a counter app's printed figures may differ from the
        // server's working of the same lines before the bill is flagged
        // "Figures that differ" (ADR 0044, S7b): per line's tax and the
        // total. The bill posts as printed either way. Set per company.
        'sync.figures_tolerance_paise' => [
            'label' => 'Flag a counter app’s bill when its figures differ from the server’s by more than (₹)',
            'group' => 'billing',
            'type' => 'paise',
            'default' => 0,
            'scopes' => ['tenant', 'company'],
            'permission' => 'settings.manage',
            'rules' => ['min:0', 'max:10000'],
        ],

        // Shifts (ADR 0042). On: a web counter bills, takes returns and
        // exchanges only in an open shift held by the user.
        'shifts.required' => [
            'label' => 'Bill only in an open shift',
            'group' => 'shifts',
            'type' => 'bool',
            'default' => true,
            'scopes' => ['tenant', 'company', 'branch', 'counter'],
            'permission' => 'settings.manage',
            'rules' => [],
            'counter' => true,
        ],

        // On: the cashier counts the cash before seeing what was expected.
        // The mid-shift figures then need shifts.approve (S5-2's X report).
        'shifts.blind_count' => [
            'label' => 'Count the cash before seeing what was expected',
            'group' => 'shifts',
            'type' => 'bool',
            'default' => true,
            'scopes' => ['tenant', 'company', 'branch', 'counter'],
            'permission' => 'settings.manage',
            'rules' => [],
            'counter' => true,
        ],

        // A cash difference beyond this, short or over, waits for a holder of
        // shifts.approve at the branch; within it the close is final.
        'shifts.close_tolerance_paise' => [
            'label' => 'Close without approval when the cash is short or over by at most (₹)',
            'group' => 'shifts',
            'type' => 'paise',
            'default' => 0,
            'scopes' => ['tenant', 'company', 'branch', 'counter'],
            'permission' => 'settings.manage',
            'rules' => ['min:0', 'max:10000000'],
            'counter' => true,
        ],

        // The expense accounts a drawer may pay petty expenses to (S5-2): a
        // company's own accounts, so set per company; checked by
        // App\Shifts\PettyExpenseAccounts. Empty until an Admin chooses.
        'shifts.petty_expense_accounts' => [
            'label' => 'Petty expenses the drawer may pay',
            'group' => 'shifts',
            'type' => 'expense_accounts',
            'default' => [],
            'scopes' => ['company'],
            'permission' => 'settings.manage',
            'rules' => ['max:10'],
        ],

        'items.prices_include_tax' => [
            'label' => 'Prices of new items include tax',
            'group' => 'items',
            'type' => 'bool',
            // Copied onto each new item, which keeps its own flag (ADR 0028 §4):
            // changing this changes no existing item.
            'default' => true,
            'scopes' => ['tenant'],
            'permission' => 'settings.manage',
            'rules' => [],
        ],

        'printing.paper' => [
            'label' => 'Receipt paper',
            'group' => 'printing',
            'type' => 'enum',
            'options' => ['58mm' => '58 mm thermal', '80mm' => '80 mm thermal', 'a4' => 'A4', 'a5' => 'A5'],
            'default' => '80mm',
            'scopes' => ['tenant', 'branch', 'counter'],
            'permission' => 'settings.manage',
            'rules' => [],
            'counter' => true,
        ],

        // How a counter tells a barcode scanner from typing (ADR 0046 §10,
        // ADR 0047): a scan's keys come at most this far apart. C0 measured
        // simulated scanners at 4 to 15 ms a key; a slow or Bluetooth
        // scanner may need more. The bounds are SCAN_GAP_MS in
        // packages/ui (ScanGapSettingTest keeps them equal).
        'counter.scan_max_gap_ms' => [
            'label' => 'Longest gap between a barcode scanner’s keys (milliseconds, 20 to 80)',
            'group' => 'billing',
            'type' => 'int',
            'default' => 35,
            'scopes' => ['tenant', 'branch', 'counter'],
            'permission' => 'settings.manage',
            'rules' => ['min:20', 'max:80'],
            'counter' => true,
        ],

        // When a counter app warns that bills haven't reached the server
        // (ADR 0047 §6, A6): beyond this many hours since the oldest one
        // was saved, plainly and until they go. Before it, from one hour,
        // the app only shows how many wait, quietly. The counter keeps the
        // value within 2 to 72 (store::settings).
        'sync.unpushed_warning_hours' => [
            'label' => 'Warn at the counter app when bills haven’t reached the server for (hours, 2 to 72)',
            'group' => 'billing',
            'type' => 'int',
            'default' => 24,
            'scopes' => ['tenant', 'branch', 'counter'],
            'permission' => 'settings.manage',
            'rules' => ['min:2', 'max:72'],
            'counter' => true,
        ],

        'einvoice.threshold_paise' => [
            'label' => 'E-invoicing applies once yearly turnover exceeds (₹)',
            'group' => 'einvoice',
            'type' => 'paise',
            // ₹5 crore, the aggregate turnover limit in force since 1 August 2023.
            'default' => 5_000_000_000,
            'scopes' => ['platform'],
            'permission' => 'platform.settings.manage',
            // Whole rupees: the Platform defaults page takes rupees, not paise.
            'rules' => ['min:0', 'multiple_of:100'],
        ],

        'security.require_two_factor' => [
            'label' => 'Require two-factor sign-in for Admins and Accountants',
            'group' => 'security',
            'type' => 'bool',
            // Off: each user chooses (ADR 0027). On: TwoFactorRule sends them to set
            // it up and keeps it on; an owner only once theirs is confirmed.
            'default' => false,
            'scopes' => ['tenant'],
            'permission' => 'settings.manage',
            'rules' => [],
        ],

        'setup.completed_steps' => [
            'label' => 'Setup steps completed',
            'group' => 'setup',
            'type' => 'list',
            'options' => ['business' => 'Business profile', 'invoice' => 'Invoice format', 'printer' => 'Printer test', 'items' => 'First items'],
            'default' => [],
            'scopes' => ['tenant'],
            'permission' => 'settings.manage',
            'rules' => [],
        ],

    ],

];
