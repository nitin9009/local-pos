# 0026. Tax and unit masters: GST states, units, dated tax rates, HSN/SAC and e-invoicing

- Status: Proposed
- Date: 2026-12-08
- Deciders: Nitin (product owner)
- Relates to: build-brief.md §4 ("Tax is resolved by document date"), §6; PR-11 in the milestone plan; architecture.md INV-01 (items and units), GST-01 to GST-03, the caching row ("per-tenant masters"); ADRs 0005, 0014, 0015, 0018, 0021, 0025

## Context

PR-11 in the milestone plan covers units and conversions, the platform HSN/SAC library and state codes, and tax rates with `effective_from` and a resolver by document date. Its exit criteria are date-boundary tests, and that a rate change doesn't alter past resolutions.

The plan review (2026-12-08) settled these points:
- **Split.** PR-11 is two pull requests:
  - **11a:** GST states, units, tax rates and the resolver;
  - **11b:** the HSN/SAC library and e-invoicing applicability.
- **Invoices.** Two things that ADR 0025 left for "the billing PR" move to the first PR that creates invoices, not PR-11:
  - the column linking an issued number to its document;
  - calling `DocumentNumbering::issue()` on save.
- **Facts the masters must follow:**
  - GST rates changed on 22 Sep 2025 (the "GST 2.0" notifications): the 12% and 28% slabs went, and a 40% slab arrived;
  - GST compensation cess ended on 1 Feb 2026;
  - the state code list has two codes no longer used for new registrations: 25 (Daman and Diu, merged into 26) and 28 (Andhra Pradesh before 2014, replaced by 37). GSTINs issued under them still exist.

## Decision

### 1. GST states: a platform table, changed only by migration (11a)

- **`gst_states`** replaces `config/gst.php`, which is removed. Each row has:
  - `code` (two digits, the primary key) and `name`;
  - `intra_state_levy`: `SGST` or `UTGST`, the levy in a sale within the state. It is null for 96;
  - `legacy`: true for 25 and 28. Existing companies keep them; new or changed companies can't choose them;
  - `place_of_supply_only`: true for 96 Foreign Country. It is a place of supply for exports, never a company's state.

  It includes 97 Other Territory, a company state with UTGST.
- **Rights.** The runtime user has SELECT only, and the table is in `TableGuards::NEVER_DELETE`. Rows change only through a migration, reviewed like code.
- **Foreign key.** `companies.state_code` references `gst_states (code)`. It is added `NOT VALID` and then validated in the same migration, so existing rows are checked once. PostgreSQL checks foreign keys without row-level security, and `gst_states` is a platform table, so this reveals nothing between tenants.
- **Where it's used.** `CompanyService` and the setup wizard read the table. A company may keep its current legacy state when it is saved unchanged.

### 2. Units (11a)

- **`uqc_codes`** (platform, SELECT only, never deleted): the GST portal's Unit Quantity Codes (`KGS`, `PCS`, `BOX`, … and `OTH`). Seeded by migration.
- **`units`** (tenant): `name`, `symbol`, `uqc_code` (references `uqc_codes`), and `decimals` (0–3, the decimal places a quantity may have).
  - Names are unique per business among units in use.
  - Units are archived, never deleted.
- **`unit_conversions`** (tenant): fixed conversions only, for example "1 kg = 1000 g". Each has:
  - a `factor` as `numeric(18,6)` greater than zero;
  - two different units.

  There is at most one conversion in use between two units, in either direction. A wrong conversion is archived and added again; it is never edited, because later item packs and stock will depend on it.
- **Item packs** (a box of 24 of this item) come with items in PR-12.

### 3. Tax rates with dated versions (11a)

- **`tax_rates`** (tenant) is a named rate, such as "GST 18%" or "Garments up to ₹2,500". Its `kind` is one of:
  - `taxable`;
  - `exempt`;
  - `nil_rated`;
  - `non_gst`.

  Only taxable rates have a rate above zero. Rates are archived, never deleted. Archived rates still resolve, so older documents can be replayed.
- **`tax_rate_versions`** (tenant) holds:
  - `effective_from` (a date, 1 Jul 2017 or later);
  - `rate` and `cess_rate`, both `numeric(7,4)`;
  - who added it.

  A rate has at most one version per date.
- **What resolution means.** The version in force on a document date is the one with the latest `effective_from` on or before that date. `App\Tax\TaxRates`:
  - `on($rate, $date)` resolves one rate;
  - `onMany($rateIds, $date)` resolves many in one query, for a whole bill;
  - a date before a rate's first version resolves to nothing, and billing will refuse it.

  Every date is a calendar date in India (`Asia/Kolkata`). The server runs in UTC.
- **A rate change never alters a past resolution:**
  - **First version.** A rate's first version may have any date from 1 Jul 2017, because nothing has used the rate yet.
  - **Later versions.** Each later version must take effect today or later, and after the latest existing one. That is how a notification like the one of 22 Sep 2025 is entered.
  - **In effect.** A version in effect (dated today or earlier) can't be changed. A future version can be changed, to another future date or rate, until it takes effect. Versions are never deleted.
  - **The database enforces it too.** The trigger `tax_rate_versions_frozen` (`reject_tax_rate_version_change()`: owned by the owner role, invoker's rights, `search_path = pg_catalog`) refuses:
    - an update of a version dated on or before today in India;
    - an update that moves a version to such a date;
    - any change to its `id`, `tenant_id` or `tax_rate_id`.

    It holds while cPanel's re-grant is in place (ADR 0021), and is listed in `PrivilegeGuard::TRIGGERS`.
- **Cess.** Cess ended on 1 Feb 2026:
  - `cess_rate` stays only on versions, defaulting to 0, for importing or replaying older documents;
  - there is no screen for it, and no fixed per-unit cess.
- **Defaults for every business.** Every business starts with:
  - GST 0%, 5%, 18% and 40%;
  - GST 3% and 0.25% (precious metals and stones);
  - Exempt, Nil-rated and Non-GST.

  The 40% rate takes effect from 22 Sep 2025; the others from 1 Jul 2017.

  There is also a default unit set: pieces, numbers, kilogram, gram, litre, millilitre, metre, centimetre, dozen, box, pack, pair, set and bottle. It comes with the conversions kg→g, l→ml, m→cm and dozen→pieces.

  `App\Masters\DefaultMasters` installs these:
  - idempotently, keyed on `system_key`, like `SystemRoles`;
  - from `TenantService::create`, and for existing businesses from `permissions:sync` on every deploy;
  - each creation is audited.

  A default that the business renamed, changed or archived is left as it is.

### 4. Who may see and change them (11a)

- **Keys.** The catalogue already has `taxes.manage` and `units.manage` (PR-07). This PR adds `taxes.view` and `units.view`, and keeps those keys rather than introducing `tax.*`, because the Accountant role already holds `taxes.manage`.
- **Changes need a role for the whole business,** as for business-wide settings (ADR 0025). Tax rates and units belong to the whole business, so a role scoped to one company or branch may see them but not change them.
- **Default roles:**
  - Admin holds all four;
  - Manager, Accountant and Inventory staff gain `taxes.view` and `units.view` in new businesses;
  - existing businesses keep their roles as their Admin left them. The Admin adds the view keys where wanted.
- **Support access.** The view keys are reads, open to support access (ADR 0024). The manage keys are not on `support.write_permissions`.

### 5. HSN/SAC library (11b)

- **`hsn:import <file>`:**
  - runs as the owner role and is idempotent;
  - records each run in the platform audit log: the file's SHA-256, and the rows added, changed and retired.
- **Codes:**
  - stored as full 8-digit codes, with prefix lookups (`=` on stored 2-, 4- and 6-digit prefixes, so the lookups stay indexable under row-level security);
  - never deleted: a code no longer in the master is marked retired.
- **Suggested rates.** Rates for codes are suggestions only. Each is shown with its source and effective date, using the slabs in force since 22 Sep 2025. A suggestion is never applied automatically.
- **Billing's part.** Printing 4 or 6 digits of the HSN on an invoice, depending on the previous year's turnover, is a billing rule. It belongs to the billing phase.

### 6. E-invoicing applicability (11b)

- **Coverage.** A PAN is covered from 1 April after the first financial year, from 2017-18 onwards, whose declared aggregate turnover exceeds the threshold. It stays covered.
- **Declarations.** Turnover declarations are recorded in the audit log, with who declared them and when.
- **Label.** The setting's label becomes "E-invoicing applies once yearly turnover exceeds (₹)".

### 7. Left to the billing phase

- **Tobacco goods** at 40%, some valued on the retail price printed on the pack, and other valuation rules.
- **On invoices:**
  - the HSN digit requirement;
  - linking an issued number to its document;
  - issuing numbers on save (see Context).
- **Place of supply.** Whether a sale is within the state (CGST with SGST or UTGST) or between states (IGST), using `intra_state_levy` and 96.

## Consequences

- Tax depends on dates, not on whoever last edited a rate. A rate's history is kept for good, and a document dated before a change keeps resolving to the old rate.
- Units, rates and states are data that every later master points at. Items (PR-12) reference `units` and `tax_rates`, and billing resolves through `TaxRates`.
- Rights change:
  - `PrivilegeGuard`: SELECT only on `gst_states` and `uqc_codes`; SELECT, INSERT and UPDATE on `units`, `unit_conversions`, `tax_rates` and `tax_rate_versions`;
  - `TableGuards::NEVER_DELETE` gains all six tables;
  - one new trigger.

  `RuntimePrivilegesTest` and `TableGuardsTest` pin these.
- A scheduled rate change can be corrected until it takes effect, and not after. A mistaken change that has already taken effect is corrected by a further version.
- Revisit when HSN codes become mandatory on every line, or if a rate ever has to change with retrospective effect. That would need its own reviewed path.
