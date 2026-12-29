<?php

declare(strict_types=1);

namespace App\Sync;

/**
 * What a counter pulls (ADR 0038), parents first, so a counter applying a
 * page in order meets a row's parents before the row, as far as one pull
 * can promise (a parent changed during the pull comes in the next one).
 *
 * Each entry: the payload's name => the table and the columns sent, with
 * their types (s string, i integer, b boolean, d decimal as a string,
 * j JSON, t timestamp, date). Never cost or margin, never a party's
 * email, and an address only for a customer with a GSTIN (REGISTERED_ONLY).
 *
 * Every synced table carries `sync_seq` and `sync_xid`, stamped by its
 * `sync_stamp` trigger, and is either archive-only (in
 * TableGuards::NEVER_DELETE, so guard_delete refuses a delete) or
 * tombstoned (an AFTER DELETE trigger records what went). Today every one
 * is archive-only; SyncTablesTest fails for a table that is neither.
 */
final class SyncTables
{
    /**
     * Customers' columns sent only when the customer has a GSTIN: a
     * registered buyer's business address, which their tax invoice prints
     * (Rule 46). Null for everyone else (ADR 0038 amendment of 28 Dec 2026,
     * A5-0).
     */
    public const REGISTERED_ONLY = ['address', 'city', 'pin_code'];

    /**
     * A customer's row with REGISTERED_ONLY blanked unless it has a GSTIN:
     * a null, empty or blank GSTIN withholds the address (A5-1).
     *
     * @param  array<string, mixed>  $row
     * @return array<string, mixed>
     */
    public static function withheldForUnregistered(array $row): array
    {
        $gstin = $row['gstin'] ?? null;

        if (is_string($gstin) && trim($gstin) !== '') {
            return $row;
        }

        return [...$row, ...array_fill_keys(self::REGISTERED_ONLY, null)];
    }

    /**
     * @var array<string, array{table: string, columns: array<string, 's'|'i'|'b'|'d'|'j'|'t'|'date'>}>
     */
    public const PAYLOAD = [
        'units' => ['table' => 'units', 'columns' => [
            'name' => 's', 'symbol' => 's', 'uqc_code' => 's', 'decimals' => 'i', 'system_key' => 's', 'archived_at' => 't',
        ]],
        'unit_conversions' => ['table' => 'unit_conversions', 'columns' => [
            'from_unit_id' => 's', 'to_unit_id' => 's', 'factor' => 'd', 'system_key' => 's', 'archived_at' => 't',
        ]],
        'tax_rates' => ['table' => 'tax_rates', 'columns' => [
            'name' => 's', 'kind' => 's', 'slab_unit' => 's', 'system_key' => 's', 'archived_at' => 't',
        ]],
        'tax_rate_versions' => ['table' => 'tax_rate_versions', 'columns' => [
            'tax_rate_id' => 's', 'effective_from' => 'date', 'rate' => 'd', 'cess_rate' => 'd',
            'slab_threshold_paise' => 'i', 'rate_above' => 'd',
        ]],
        'item_categories' => ['table' => 'item_categories', 'columns' => [
            'name' => 's', 'parent_id' => 's', 'archived_at' => 't',
        ]],
        'brands' => ['table' => 'brands', 'columns' => [
            'name' => 's', 'archived_at' => 't',
        ]],
        'items' => ['table' => 'items', 'columns' => [
            'name' => 's', 'kind' => 's', 'category_id' => 's', 'brand_id' => 's', 'hsn_code' => 's',
            'tax_rate_id' => 's', 'base_unit_id' => 's', 'prices_include_tax' => 'b', 'archived_at' => 't',
        ]],
        'item_variants' => ['table' => 'item_variants', 'columns' => [
            'item_id' => 's', 'sku' => 's', 'options' => 'j', 'mrp_paise' => 'i', 'sale_price_paise' => 'i',
            'is_default' => 'b', 'archived_at' => 't',
        ]],
        'item_packs' => ['table' => 'item_packs', 'columns' => [
            'item_id' => 's', 'unit_id' => 's', 'factor' => 'd', 'purpose' => 's', 'price_paise' => 'i', 'archived_at' => 't',
        ]],
        'item_barcodes' => ['table' => 'item_barcodes', 'columns' => [
            'variant_id' => 's', 'pack_id' => 's', 'barcode' => 's', 'symbology' => 's', 'archived_at' => 't',
        ]],
        'price_lists' => ['table' => 'price_lists', 'columns' => [
            'name' => 's', 'discount_basis_points' => 'i', 'round_to_rupee' => 'b', 'archived_at' => 't',
        ]],
        'price_list_prices' => ['table' => 'price_list_prices', 'columns' => [
            'price_list_id' => 's', 'variant_id' => 's', 'pack_id' => 's', 'price_paise' => 'i', 'archived_at' => 't',
        ]],
        'customer_groups' => ['table' => 'customer_groups', 'columns' => [
            'name' => 's', 'price_list_id' => 's', 'archived_at' => 't',
        ]],
        // A party that is not a customer goes as {id, is_customer: false}, so the counter drops it.
        'customers' => ['table' => 'parties', 'columns' => [
            'is_customer' => 'b', 'name' => 's', 'registration_type' => 's', 'gstin' => 's', 'state_code' => 's',
            'customer_group_id' => 's', 'phone' => 's', 'credit_limit_paise' => 'i', 'credit_days' => 'i',
            'anonymised_at' => 't', 'archived_at' => 't',
            // Only for a customer with a GSTIN (REGISTERED_ONLY): null otherwise.
            'address' => 's', 'city' => 's', 'pin_code' => 's',
        ]],
        // A company's directors, for the owner's cash (ADR 0044 D3): never the DIN.
        'company_directors' => ['table' => 'company_directors', 'columns' => [
            'company_id' => 's', 'name' => 's', 'archived_at' => 't',
        ]],
    ];

    /** Rows are archived, never deleted: guard_delete refuses a delete. */
    public const ARCHIVE_ONLY = [
        'units', 'unit_conversions', 'tax_rates', 'tax_rate_versions', 'item_categories', 'brands', 'items',
        'item_variants', 'item_packs', 'item_barcodes', 'price_lists', 'price_list_prices', 'customer_groups', 'parties',
        'company_directors',
    ];

    /**
     * Rows may be deleted; an AFTER DELETE trigger must record a tombstone
     * the pull sends (ADR 0038 §3). None yet: the first one brings the
     * tombstone table and its trigger.
     *
     * @var list<string>
     */
    public const TOMBSTONED = [];

    /** Every synced table: each carries the sync_stamp trigger. */
    public const TABLES = [...self::ARCHIVE_ONLY, ...self::TOMBSTONED];
}
