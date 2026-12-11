# 0028. Item master: items, variants, packs and barcodes

- Status: Accepted
- Date: 2026-12-08
- Deciders: Nitin (product owner)
- Relates to: architecture.md §6 (INV-01, INV-02, INV-11); build-brief.md §5 (masters); ADRs 0005 (INV-11 schema pulled forward), 0014 (tenant tables, leakproof operators), 0021 (guards), 0025 (settings), 0026 (tax and unit masters)

## Context

PR-12a part 2 adds the item master. Billing, purchases, stock and price lists all depend on it, so the shape is fixed now, before the counter app syncs it (Phase 2).

Nitin's answers to the PR-12 plan (#60 comment, then the messages of 8 Dec 2026) set the rules this ADR records:
- business-wide rights for price, MRP, cost, tax and HSN changes and archiving;
- 3-decimal quantities;
- the HSN foreign key;
- weighing-scale barcodes noted for later.

## Decision

### 1. Tables

Six tenant tables. All are created with `TenantSchema::create`, so they get `FORCE` row-level security, the restrictive tenant policy, composite `(tenant_id, id)` foreign-key targets and `guard_truncate`. All six are **never-delete** tables (`TableGuards::NEVER_DELETE`, so `guard_delete` too). The runtime user has SELECT, INSERT and UPDATE; DELETE and TRUNCATE are revoked in the migration and pinned in `PrivilegeGuard`. Rows are archived (`archived_at`), never deleted.

| Table | What it holds |
| --- | --- |
| `item_categories` | A name and an optional parent: two levels at most (a category, or a sub-category of a top-level one). Names are unique among active categories under the same parent, ignoring case. |
| `brands` | A name, unique among active brands, ignoring case. |
| `items` | Name, kind (`goods` or `service`), optional category and brand, optional `hsn_code`, `tax_rate_id` (required), `base_unit_id` (required), `prices_include_tax`. |
| `item_variants` | The item, optional SKU, `options` (jsonb: up to 3 name–value pairs such as size and colour; not `attributes`, which Eloquent reserves), `mrp_paise`, `sale_price_paise`, `cost_paise`, `is_default`. |
| `item_packs` | The item, a unit, `factor` (how many base units in one pack), its `purpose` (`sale`, `purchase` or `both`), and an optional pack price. |
| `item_barcodes` | The variant, an optional pack, the barcode and its symbology. |

Every table has an index on `(tenant_id, updated_at)` for counter sync: a timestamp range is leakproof, so it uses the index under row-level security (ADR 0014, V5).

### 2. Variants carry what is sold

Every item has exactly one default variant, created in the same transaction as the item. A partial unique index allows one `is_default` row per item; the service creates it. The default variant can't be archived on its own: archive the item.

Stock, barcodes and prices attach to variants, never to the item:
- an item with no sizes or colours is sold through its default variant;
- the size–colour matrix (Phase 7, INV-11) only adds more variants.

### 3. Rights

| Change | Needs |
| --- | --- |
| Add an item (with its first prices), a variant, a pack or a barcode | `items.manage` anywhere |
| Change an item's name, category or brand; a variant's SKU or attributes; archive a barcode | `items.manage` anywhere |
| Add a category or brand | `items.manage` anywhere |
| Change an existing variant's sale price, MRP or cost, or a pack's price | `items.manage` for the whole business |
| Change an item's tax rate, HSN code or "prices include tax" | `items.manage` for the whole business |
| Archive an item, variant or pack; rename or archive a category or brand | `items.manage` for the whole business |

"For the whole business" means a tenant-wide assignment, or a Super Admin in support mode through an approved elevation (`MasterAccess`, ADR 0026 §4). Items are shared by every company and branch, so a branch role must not reprice or retax them for everyone. A branch Inventory role can still add new stock lines, which is its daily work.

An item's kind and base unit are fixed once it is created. Packs and, later, stock are counted in the base unit. To change either, archive the item and add a new one.

### 4. Prices, tax and cost

- **Money** is integer paise (`bigint`, `CHECK >= 0`). Prices are typed in rupees and paise, for example "49.50".
- **Prices include tax.** The business setting `items.prices_include_tax` (default yes, business-wide) is copied onto each new item, where the form starts from it. The item keeps its own flag, so changing the setting later changes no existing item.
- **MRP.** When an item's prices include tax, no variant's sale price may exceed its MRP (Legal Metrology: the MRP includes all taxes). The service checks this on every save. When prices exclude tax, the check is left to billing, which knows the tax.
- **Cost** is sent to a page only when the user's `see_cost_and_margin` limit allows it (the most generous of their roles). The server refuses a cost sent by anyone else, rather than ignoring it.
- **HSN.** `items.hsn_code` is a nullable foreign key to `hsn_codes`:
  - 4, 6 or 8 digits (the library holds even lengths);
  - goods take an HSN code, services a SAC code;
  - a retired code is refused when it is set or changed;
  - an item whose code is retired later keeps it and is flagged in the list.
  - The library must be loaded (`hsn:import`, runbook `hsn-import.md`) before codes can be set.
- **Rate suggestions** (`HsnCodes::suggestion`) are shown with their source and date. The matching business rate is offered only through a "Use this rate" button. The server never fills in a tax rate.
- **The list** shows each item's rate today, through `TaxRates::onMany` in one query.

### 5. Quantities and packs

Quantities and pack factors are `numeric(15,3)`: three decimal places, handled as strings (`App\Support\Decimal`). This covers grams in a kilogram-based item, and is what the stock ledger (PR-14) will use.

A pack between two units with a fixed conversion (`unit_conversions`) must use that conversion's factor:
- a 500 g pack of an item counted in kg must say 0.5;
- a reverse conversion (1 kg = 1000 g, packing kg of a g-based item) must say 1000;
- a factor that would need more than 3 decimal places is refused, with the conversion named.

Only a direct conversion is checked, not a chain of them. A pack can't be in the item's base unit.

### 6. Barcodes

- **Check digits.** A numeric barcode of 8, 12 or 13 digits is taken as EAN-8, UPC-A or EAN-13, and its check digit must be right. Other barcodes (1–32 printable characters, such as Code 128 or a shop's own codes) are stored as given, with symbology `other`.
- **UPC-A** is stored as its 13-digit EAN form (with a leading 0), and a scanned 12-digit code is looked up the same way, so the two forms never become two items.
- **Uniqueness.** A barcode is unique per business among active barcodes: a partial unique index led by `tenant_id`. An archived barcode may be given to another item.
- **Packs.** A barcode may point to a pack of the same item, so scanning the outer carton sells the carton.
- **Weighing-scale barcodes (for later).** EAN-13 codes starting with 2 (GS1 restricted circulation, 20–29) are printed by shop scales with the weight or price inside the code. Today they are ordinary barcodes, matched exactly. When scales are supported:
  - a business setting will give the layout (prefix, item-code length, weight or price, decimals);
  - the counter will try an exact match first, then the scale layout, so existing prefix-2 barcodes keep working.

### 7. Lookups and lists

- **Exact lookups.** Barcode and SKU lookups use `=` only (leakproof, so they use the index under row-level security). SKUs are stored in upper case, so typed lookups match.
- **Name search** uses `ILIKE` with a limit. It scans the business's rows, an accepted cost at this size (ADR 0014, V5).
- **Keyset pagination.** Lists page on the UUIDv7 `id`, newest first, and never use OFFSET. `uuid` comparison is leakproof, so the next page is an index range under row-level security. A test pins `uuid_lt`/`uuid_gt` as leakproof, and query counts are asserted.

### 8. Audit and the morph map

Every change goes through `ItemService` or `ItemCatalogueService` and is audited in the same transaction, with `AuditLogger::record`/`recordChange`. The actions are:
- `item.created`, `item.changed`, `item.archived`;
- `item_variant.created`, `item_variant.changed`, `item_variant.archived`;
- `item_pack.created`, `item_pack.changed`, `item_pack.archived`;
- `item_barcode.created`, `item_barcode.archived`;
- `item_category.created`, `item_category.changed`, `item_category.archived`;
- `brand.created`, `brand.changed`, `brand.archived`.

The six models are in the enforced morph map.

The migration writes no rows, so it writes no audit entries.

## Consequences

- **Easier.** Billing (PR-13 onwards) reads a variant and its barcode with `=` lookups. Price lists (PR-12c) attach to variants. The counter app syncs on `(tenant_id, updated_at)`.
- **Harder.** Changing a price needs a business-wide role, so a branch manager asks the owner. That is intended.
- **Not in 12a.** These come later:
  - parties (12b) and price lists (12c);
  - CSV import and label printing;
  - batches and expiry, and opening stock (PR-14);
  - the size–colour matrix editor (Phase 7);
  - weighing-scale barcodes (§6).
- **Revisit:**
  - when the counter app syncs (Phase 2), for deletions-as-archives in the sync feed;
  - when a business has more than about 50,000 items, for name search (`pg_trgm` is unavailable, ADR 0014).

## Amendment (2026-12-09, after #64): restore, errors by field, packs by kind of unit, and what a search found

Nitin asked for these after testing 12a on staging. They are fixed before 12b (parties).

1. **Restore.** Archiving is reversible: an item, variant, pack, category, brand, unit or tax rate can be restored. Restoring needs the same rights as archiving: `items.manage` for the whole business for the item master, and `units.manage` or `taxes.manage` for the whole business for units and rates (`MasterAccess`). Each restore is audited in the same transaction: `item.restored`, `item_variant.restored`, `item_pack.restored`, `item_barcode.restored`, `item_category.restored`, `brand.restored`, `unit.restored`, `tax_rate.restored`. The rules:
   - Archiving an item, variant or pack stamps it and its barcodes with one time. Restoring brings back the barcodes stamped with that time (or up to 5 seconds after, for rows archived before this change), unless:
     - another item has the code now: the barcode stays archived, and the page lists it ("Barcode 96385074 is now on “Linen shirt”.");
     - its pack is still archived.
   - A variant whose SKU another variant has taken comes back without the SKU, and the page says so.
   - A pack is refused while the item has the same pack (unit and factor) in use again.
   - A sub-category is refused while its top-level category is archived. Any restore is refused if the name is in use again.
   - A unit comes back without its conversions. They stay archived, because one may have been replaced.
   - A variant or pack can't be restored while its item is archived.
2. **Archiving asks first,** in the page (no browser dialog), and says what happens to the barcodes and how to restore.
3. **An archived item is read-only:** a status bar, its details, variants and packs, and Restore.
4. **Errors by field.** Services refuse with `App\Support\FieldErrors` (field → reason), collected with `App\Support\Refusals`, so a form shows every refused field at once. Controllers send them through `AttemptsChanges`; a refusal that isn't about a field goes under the form's own key. On the page, `FormErrors` shows a summary that links to each field, marks the fields `aria-invalid`, and moves focus to the first one. This now applies to every form in the app (CLAUDE.md, Interface).
5. **The first extra variant asks for the main variant's options** (for example Size: M), in the same change, audited as `item_variant.changed`. It is refused if they equal the new variant's options.
6. **Packs follow the item's kind of unit** (revised 9 Dec 2026, after staging). `App\Masters\UnitKinds` gives each UQC a kind: count, weight, volume, length or area.
   - An item counted in pieces (or any count UQC) takes count packs only (box, dozen): "1 kg = 1000 pcs" means nothing.
   - A measured item also takes count packs, because buying in a count pack and selling loose is normal: rice in a 25 kg bag sold by the kg, oil in a 15 l tin.
   - A pack in the same kind of measure must use the fixed conversion (1 kg = 1000 g).
   - A pack in a different kind of measure is refused (no litre pack for an item sold by the kg).
   - "Bag" (UQC BAG) is one of the default units.
7. **A search that finds a variant or pack** by barcode or SKU shows that variant or pack in the list, with its own price.
8. **Tax rates are ordered by kind, then today's rate as a number** (`App\Tax\TaxRateOrder`), and each version shows its end date. The item form leaves out "(5%)" when the rate's name already says it.
9. **The HSN code** says "The HSN library hasn’t been loaded yet" while `hsn_codes` is empty.

**Later (noted, not built):**
- a compact table view of the items list, for businesses with hundreds of items;
- a search picker for HSN/SAC codes by code and description, once the library is loaded.

## Amendment (2026-12-11, after #67): how units read

After a number, a unit is shown by its symbol ("1 bag = 25 kg"); in a sentence, by its plural name ("Kilograms in one pack"). `DefaultMasters::shownSymbol()` and `shownPlural()` give both in the reader's language for the default units. A unit the business named or renamed is shown as it wrote it, because only the defaults have a plural.
