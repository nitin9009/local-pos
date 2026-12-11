<?php

/*
 * English validation messages (ADR 0019): sentences for a shopkeeper, over
 * the framework's own. The Hindi is in lang/hi/validation.php, with the
 * same keys.
 *
 * Every field the application validates has a name here, under
 * "attributes", and a field that is chosen rather than typed says so under
 * "custom". ValidationMessagesTest fails on a field or rule left out, and
 * on any message that shows a raw field name.
 */

return [
    'array' => 'Choose the :attribute again.',
    'between' => [
        'numeric' => 'The :attribute must be from :min to :max.',
    ],
    'boolean' => 'Choose yes or no for the :attribute.',
    'confirmed' => 'Type the same :attribute both times.',
    'current_password' => 'That password is wrong.',
    'email' => 'Enter a valid email address.',
    'exists' => 'Choose the :attribute from the list.',
    'in' => 'Choose the :attribute from the list.',
    'integer' => 'Enter the :attribute as a whole number.',
    'lowercase' => 'Use small letters in the :attribute.',
    'max' => [
        'array' => 'The :attribute can be :max at most.',
        'numeric' => 'The :attribute can be :max at most.',
        'string' => 'Keep the :attribute to :max characters or fewer.',
    ],
    'min' => [
        'array' => 'Choose at least :min of the :attribute.',
        'numeric' => 'The :attribute must be :min or more.',
        'string' => 'The :attribute must have at least :min characters.',
    ],
    'password' => [
        'letters' => 'Use at least one letter in the :attribute.',
        'mixed' => 'Use at least one capital and one small letter in the :attribute.',
        'numbers' => 'Use at least one number in the :attribute.',
        'symbols' => 'Use at least one symbol in the :attribute.',
        'uncompromised' => 'This :attribute has appeared in a data leak. Please choose a different :attribute.',
    ],
    'present' => 'Enter the :attribute.',
    'required' => 'Enter the :attribute.',
    'size' => [
        'string' => 'The :attribute must be exactly :size characters.',
    ],
    'string' => 'Enter the :attribute as text.',
    'unique' => 'This :attribute is already in use.',
    'uuid' => 'Choose the :attribute from the list.',

    'custom' => [
        'base_unit_id' => [
            'required' => 'Choose the unit the item is counted in.',
        ],
        'branch_id' => [
            'required' => 'Choose the branch.',
        ],
        'company_id' => [
            'required' => 'Choose the company.',
        ],
        'device_id' => [
            'required' => 'Choose the device.',
        ],
        'financial_year' => [
            'required' => 'Choose the financial year.',
        ],
        'from_unit_id' => [
            'required' => 'Choose the first unit.',
        ],
        'group_id' => [
            'required' => 'Choose a customer group.',
        ],
        'kind' => [
            'required' => 'Choose the kind.',
        ],
        'level' => [
            'required' => 'Choose the level.',
        ],
        'limits' => [
            'required' => 'Enter the limits.',
            'see_cost_and_margin' => [
                'required' => 'Choose whether this role sees cost and margin.',
            ],
        ],
        'locale' => [
            'required' => 'Choose a language.',
        ],
        'membership_id' => [
            'required' => 'Choose the cashier.',
        ],
        'permissions' => [
            'min' => 'Choose at least one permission.',
            'present' => 'Choose the permissions.',
            'required' => 'Choose at least one permission.',
        ],
        'prices_include_tax' => [
            'required' => 'Choose whether the prices include tax.',
        ],
        'purpose' => [
            'required' => 'Choose what the pack is used for.',
        ],
        'registration_type' => [
            'required' => 'Choose the GST registration.',
        ],
        'role_id' => [
            'required' => 'Choose a role.',
        ],
        'scope_type' => [
            'required' => 'Choose where the role applies.',
        ],
        'state_code' => [
            'required' => 'Choose the state.',
            'size' => 'Choose the state.',
        ],
        'tax_rate_id' => [
            'required' => 'Choose a tax rate.',
        ],
        'tenant_id' => [
            'required' => 'Choose the business.',
        ],
        'to_unit_id' => [
            'required' => 'Choose the second unit.',
        ],
        'unit_id' => [
            'required' => 'Choose a pack unit.',
        ],
        'uqc_code' => [
            'required' => 'Choose the GST unit code (UQC).',
            'size' => 'Choose the GST unit code (UQC).',
        ],
    ],

    'attributes' => [
        'account_group_id' => 'group',
        'address' => 'address',
        'after' => 'page',
        'app_version' => 'app version',
        'archived' => 'archived filter',
        'barcode' => 'barcode',
        'base_unit_id' => 'unit the item is counted in',
        'books_begin_on' => 'day the books begin',
        'branch_code' => 'branch code',
        'branch_id' => 'branch',
        'branch_name' => 'branch name',
        'brand' => 'brand',
        'brand_id' => 'brand',
        'business_name' => 'business name',
        'category' => 'category',
        'category_id' => 'category',
        'city' => 'city',
        'code' => 'code',
        'company' => 'company',
        'company_id' => 'company',
        'cost' => 'cost',
        'counter_id' => 'counter',
        'credit_days' => 'credit days',
        'credit_limit' => 'credit limit',
        'current_password' => 'current password',
        'current_pin' => 'current PIN',
        'customer_group_id' => 'customer group',
        'decimals' => 'decimal places in a quantity',
        'device_id' => 'device',
        'discount' => 'discount percentage',
        'effective_from' => 'date the rate takes effect',
        'email' => 'email address',
        'factor' => 'number of units',
        'financial_year' => 'financial year',
        'fingerprint_start' => 'first characters of the key code',
        'format' => 'invoice number format',
        'fixed' => 'fixed price filter',
        'from_unit_id' => 'first unit',
        'group' => 'customer group',
        'group_id' => 'customer group',
        'gstin' => 'GSTIN',
        'hsn_code' => 'HSN/SAC code',
        'is_customer' => '“Customer” box',
        'is_supplier' => '“Supplier” box',
        'key' => 'setting',
        'key_protection' => 'key storage',
        'item' => 'item',
        'kind' => 'kind',
        'legal_name' => 'legal name',
        'level' => 'level',
        'limits' => 'limits',
        'limits.bill_edit_window_minutes' => 'bill edit window',
        'limits.max_discount_basis_points' => 'maximum discount',
        'limits.max_return_paise' => 'return limit',
        'limits.see_cost_and_margin' => 'cost and margin setting',
        'locale' => 'language',
        'locked_through' => 'day to lock up to',
        'main_options' => 'main variant’s options',
        'main_options.*.name' => 'option’s name',
        'main_options.*.value' => 'option’s value',
        'membership_id' => 'cashier',
        'minutes' => 'length in minutes',
        'mrp' => 'MRP',
        'name' => 'name',
        'new_pin' => 'new PIN',
        'nonce' => 'sign-in challenge',
        'options' => 'options',
        'options.*.name' => 'option’s name',
        'options.*.value' => 'option’s value',
        'pack_id' => 'pack',
        'parent_group_id' => 'group it goes inside',
        'parent_id' => 'main category',
        'password' => 'password',
        'password_confirmation' => 'password again',
        'permissions' => 'permissions',
        'permissions.*' => 'permission',
        'phone' => 'phone number',
        'pin' => 'PIN',
        'pin_code' => 'PIN code',
        'price' => 'price',
        'prices' => 'prices',
        'prices.*.pack_id' => 'pack',
        'prices.*.price' => 'price',
        'prices.*.variant_id' => 'variant',
        'prices_include_tax' => '“prices include tax” choice',
        'public_key' => 'device’s key',
        'purpose' => 'use of the pack',
        'q' => 'search text',
        'rate' => 'rate',
        'rate_above' => 'rate above the price',
        'reason' => 'reason',
        'recovery_code' => 'recovery code',
        'registration_type' => 'GST registration',
        'role_id' => 'role',
        'round_to_rupee' => 'rounding choice',
        'sale_price' => 'sale price',
        'scope_type' => 'place the role applies to',
        'signature' => 'device’s signature',
        'sku' => 'SKU',
        'slab_threshold' => 'price for the slab',
        'slab_unit' => 'price slab',
        'state_code' => 'state',
        'symbol' => 'symbol',
        'tax_rate_id' => 'tax rate',
        'tenant_id' => 'business',
        'to_unit_id' => 'second unit',
        'token' => 'link',
        'turnover' => 'turnover',
        'unit_id' => 'pack unit',
        'unlocked_to' => 'day to keep locked up to',
        'uqc_code' => 'GST unit code (UQC)',
        'value' => 'value',
    ],
];
