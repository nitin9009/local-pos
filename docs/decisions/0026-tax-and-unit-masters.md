# 0026. Tax and unit masters: GST states, units, dated tax rates, HSN/SAC and e-invoicing

- Status: Accepted (2026-12-08)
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

## Amendment (2026-12-08, PR-11b): manage includes view, no backdated changes, and how §5–6 were built

Nitin asked for points 1 and 2 after #54 was merged.

1. **A manage key includes its view key.** This replaces §4's "existing businesses keep their roles as their Admin left them".
   - `TenantAccess` treats X.manage, held for a company or branch, as granting X.view there too (`PermissionCatalogue::includedBy()`), for every pair in the catalogue. A view key never grants its manage key.
   - `RoleService` stores the view key with the manage key when a role is made or changed, so a role reads true. The role editor shows the view key ticked and disabled while its manage key is ticked: "(comes with the manage permission)".
   - The migration `2026_12_12_100000_grant_view_with_manage`, in every business:
     - gives each role the view keys of the manage keys it holds;
     - gives the built-in Manager, Accountant and Inventory staff roles `taxes.view` and `units.view` where the business hasn't edited them, meaning there is no `role.updated` entry for the role in its audit chain;
     - records one `role.permissions_granted` entry per role it changed, as the system actor. It only adds rows and is idempotent.
2. **No backdated later versions.** §3 already required a later version to take effect today or later. The database now enforces this too.
   - The trigger `tax_rate_versions_not_backdated` (BEFORE INSERT, function `reject_backdated_tax_rate_version()`: invoker's rights, `search_path = pg_catalog`, listed in `PrivilegeGuard::TRIGGERS`) refuses a version dated before today in India when the rate already has one. A rate's first version may still have any date from 1 Jul 2017.
   - The trigger locks the parent rate (`FOR UPDATE`) and `TaxRateService::addVersion` reads the latest version under the same lock, so two changes at once can't both pass.
   - **Consequence:** a business can't key in a rate's history. A rate that changed in the past (such as garments, 12% until 21 Sep 2025) can only be entered as its current rate. If older documents must be imported with their old rates (the Tally import, Phase 6), that needs its own reviewed path, as the Consequences section already says.
3. **HSN/SAC library, as built (§5).**
   - **Input.** The master spreadsheet the GST portal publishes, saved as CSV: one file per sheet (HSN_MSTR, SAC_MSTR), with a header row. No spreadsheet package was added.
   - Spreadsheets drop leading zeros, so an odd-length code gets one back ("101" is 0101). Codes starting 99 are SAC.
   - **`hsn_codes`** is a platform table:
     - `code` (2, 4, 6 or 8 digits) is the key, with `chapter`, `heading` and `subheading` stored for `=` lookups;
     - checks keep these consistent with the code;
     - the runtime user may only read it, and it is never deleted;
     - a code no longer in the files is retired, only for the kinds (HSN or SAC) the run includes, and comes back if it reappears.
   - **Suggested rates** come only from a separate rates file (code, rate, source, effective_from on or after 22 Sep 2025). A rates file names every suggestion: codes it doesn't list lose theirs, and a file naming a code that isn't in the master is refused.
   - `App\Tax\HsnCodes` reads the library. `suggestion()` offers the nearest rate (the code's own, else its subheading's, heading's or chapter's) with its source and date, and nothing applies it.
   - **`hsn:import`** runs as the owner role, in one transaction. Any bad row fails the whole run, naming the lines. Each run is recorded as `hsn.imported` in the platform audit chain, with each file's name and SHA-256 and the counts. `--dry-run` writes nothing. See `docs/runbooks/hsn-import.md`.
4. **E-invoicing, as built (§6).**
   - **`turnover_declarations`** (tenant): a PAN, a financial year (2017 for 2017-18), the aggregate turnover in paise, and who declared it.
     - Declarations are append-only; the latest for a PAN and year counts.
     - Declaring needs `taxes.manage` for the company, and the company needs a GSTIN. The year runs from 2017-18 to the current one.
     - Each declaration is audited as `turnover.declared`, with the turnover it replaced.
   - **`einvoice_coverage`** (tenant): the date a PAN is covered from (always 1 April), written when a declaration exceeds the threshold and nothing earlier is recorded. It is audited as `einvoice.covered`. A recorded date never moves later: not on a correction, and not if the threshold rises.
   - **The answer** (`App\EInvoicing\EInvoicing::coverage()` / `applies()`) is the earlier of the recorded dates and the latest declarations checked against today's threshold. A lower platform threshold therefore covers a PAN without waiting for a new declaration. Turnover exactly at the threshold doesn't exceed it.
   - Both tables are INSERT and SELECT only for the runtime user, and never deleted.
   - **The page** Masters → E-invoicing (`taxes.view`) lists the companies with a GSTIN that the user may see, grouped by PAN, with each PAN's declarations and coverage. The form appears where the user holds `taxes.manage` for one of the PAN's companies.

**Consequences.**
- **Rights.** `PrivilegeGuard` gains SELECT on `hsn_codes`, and SELECT and INSERT on `turnover_declarations` and `einvoice_coverage`. `TableGuards::NEVER_DELETE` gains all three, and there is one more trigger.
- **Audit entries on deploy.** The migration in point 1 writes one entry per role it changes. On an existing business that is typically 3: Manager, Accountant and Inventory staff, unless the business edited them.

## Amendment (2026-12-08, after #57): past rate versions, and corrections to turnover

Nitin decided point 1 after #57 was merged, and asked for point 2 to be confirmed.

1. **Past tax-rate versions come with the Tally import (Phase 6).**
   - A rate's past changes will be entered only by a separate command run as the owner role. Each version it writes is audited.
   - The command refuses to run once the business has issued its first document, because from then on a past version could change what an issued document resolves to.
   - Until then, the `tax_rate_versions_not_backdated` trigger and `TaxRateService` stay as they are. The command will need its own reviewed path past the trigger. That path is designed in the Phase 6 PR, not here.
2. **Corrections to turnover.** `turnover_declarations` is insert-only, so a correction is a new declaration for the same PAN and year.
   - **The latest declaration for a PAN and year is the one in force.** "Latest" is by `created_at`, then by the UUIDv7 `id`. `EInvoicing::declare` holds a transaction advisory lock for the business, PAN and year (class 7214), so declarations for one year are made one at a time and each one's audit entry names the one it replaced.
   - **`coverage()` and `applies()` read only the declaration in force** for each year, plus any coverage already recorded in `einvoice_coverage`.
   - **A correction below the threshold uncovers the PAN only if no coverage was recorded,** which happens when the coverage came from a lowered platform threshold rather than a declaration. A declaration over the threshold records coverage in the same transaction, and a recorded date stays (§6).
   - **Masters → E-invoicing** shows each year's declaration in force, with the corrections it replaced beneath it ("Replaced by a correction"), each with who declared it and when. There is still one query for all of them.

## Amendment (2026-12-08, after #58): coverage is provisional until a document is issued under it

Nitin decided this after #58, to deal with mistyped declarations (₹50 crore typed for ₹50 lakh). It replaces "coverage stays once recorded" in §6, and the corrections point of the previous amendment.

1. **Provisional until the first document.**
   - Until the business issues its first document dated on or after a coverage's start date, the coverage follows the declarations in force and isn't final.
   - From that document on, it is permanent. `EInvoicing::isFinal()` answers this. **The first invoice PR must make it return true once such a document exists** (a `TODO` marks it); until then no documents exist, so it returns false.
   - **A correction after coverage is final is still saved,** because declared turnover must stay accurate for audits and the annual return. The coverage stays, the audit log records `einvoice.correction_after_final` with both declarations, and Masters → E-invoicing shows "Coverage stays because documents were issued under it" against that year (`EInvoicing::coverageHeld()`). A skipped test names the first invoice PR.
2. **A correction needs a reason.** A declaration for a PAN and year that already has one is a correction. Its reason (up to 500 characters) is stored on the declaration (`turnover_declarations.reason`) and audited with `turnover.declared`.
3. **Withdrawal, never by changing a row.**
   - When a correction leaves a recorded coverage unsupported, `EInvoicing::declare` withdraws it in the same transaction. "Unsupported" means the year's declaration in force no longer exceeds the threshold the coverage was recorded under.
   - A withdrawal is a row in the new tenant table `einvoice_coverage_withdrawals` (at most one per coverage row), holding the correction, its reason and who made it. It is audited as `einvoice.coverage_withdrawn`, with the coverage, the declaration that recorded it and the correction.
   - `einvoice_coverage` stays insert-only. The new table is INSERT and SELECT only for the runtime user, and never deleted.
4. **Coverage is reconciled on every declaration.** After each declaration, if the declarations in force show coverage earlier than any still recorded (and not withdrawn), that coverage is recorded. For example, when an earlier year is corrected below the threshold and a later year still exceeds it, coverage from the later year is recorded afresh.
5. **A rise in the threshold never withdraws coverage.**
   - Each coverage row now keeps the threshold it was recorded under (`einvoice_coverage.threshold_paise`, NOT NULL), and support is checked against that. Today's threshold is never used as a stand-in.
   - The migration fills existing rows from each row's `einvoice.covered` audit entry, which recorded the threshold in force at the time (₹5 crore, the only one so far; ₹5 crore if an entry were missing). It runs per business inside `TenantContext::run`, then sets NOT NULL.
   - **The column's default is the threshold in force at migration time,** only so that the previous release, which doesn't set the column, can still record coverage after a rollback. This release always sets it. A later release drops the default (contract).
6. **Declarations are serialised per PAN,** not per PAN and year, because reconciling reads all of a PAN's years.
7. **The page.** Masters → E-invoicing shows each declaration's reason, and the form has a "Reason for a correction" field. A missing reason is reported on that field.

## Amendment (2026-12-08, PR-12a): price slabs, and extending a rate's history backwards

Nitin decided this after #62. It narrows point 1 of the amendment after #57: past versions *between* or *after* existing ones still wait for the Phase 6 import.

1. **A version may carry a price slab.**
   - `tax_rate_versions.slab_threshold_paise` (bigint) and `rate_above` (numeric) are optional, but must be set together (a CHECK).
   - Up to and including the threshold, per piece or pair after discount, the version's `rate` applies; above it, `rate_above`. `TaxRates::on()` returns the version, and `TaxRateVersion::rateFor($piecePaise)` gives the rate for one piece. Billing applies it to each piece's value after discount.
   - The threshold is dated with the version, because it changes too.
2. **Two default rates, because apparel and footwear share only their current slab.**
   - **"Apparel (5% up to ₹2,500 a piece, 18% above)"** has two versions: from 1 Jul 2017, 5% up to ₹1,000 and 12% above; from 22 Sep 2025, 5% up to ₹2,500 and 18% above. `DefaultMasters` installs the 22 Sep 2025 version first, as the rate's first version, then the older one as a backwards extension (point 3).
   - **"Footwear (5% up to ₹2,500 a pair, 18% above)"** has only the 22 Sep 2025 version.
     - Footwear's earlier limits differed from apparel's: ₹500, later ₹1,000, with 18% above; and from 1 Jan 2022, 12% up to ₹1,000 and 18% above.
     - That history is **not** installed. A business adds it with "Add an earlier rate", or the Phase 6 import does, each checked against the notifications.
     - Until then, a footwear line dated before 22 Sep 2025 has no rate in force, and billing refuses it (point 4).
   - **A slab's unit is the rate's,** not a version's: `tax_rates.slab_unit` is `piece` (the default) or `pair`. It is chosen when a rate is created, can be changed with the name (audited as `tax_rate.slab_unit_changed` when only the unit changes), and makes the page say "a piece" or "a pair", in English and Hindi.
   - Both names fit in 60 characters; `tax_rates.name` is unchanged.
3. **A past-dated version is allowed if it is earlier than every version the rate has.** This extends the rate's history backwards.
   - **Why it changes no document.** Before a rate's first version, `TaxRates::on()` resolves nothing, and billing must refuse such a line (point 4). So no document can have used the rate on those dates.
   - **Still refused:** a past date between or after existing versions, for the owner too.
   - **Serialised.** `tax_rate_versions_not_backdated` locks the rate's `tax_rates` row (`SELECT … FOR UPDATE`) before reading `MIN(effective_from)`. `TaxRateService::extendHistory` does the same before its own check. Two concurrent "earliest" inserts are therefore taken one after the other, and the second sees the first. A test with two connections proves it.
   - **Audited** as `tax_rate.history_extended`, with `previous_earliest` and `earliest` (the new one).
   - **The earliest date allowed is still 1 Jul 2017** (the CHECK constraint and `TaxRateService::GST_START`).
   - Needs `taxes.manage` for the whole business, like every other rate change.
4. **Acceptance test for the first invoice PR.** A line whose tax rate has no version in force on the document's date is refused, and nothing is saved. Point 3 is safe only because of this rule. `TaxRateSlabsTest` names it in a skipped test until then.

## Amendment (2026-12-22, before W2): the master is bundled and imported by the deploy

**Context.** Staging never had the library loaded, because the runbook's manual run needs files uploaded and SSH access, and the deploy key stays with the deploy pipeline. W2 refuses a B2B line without an HSN code, so without the library every B2B bill would be blocked.

**Decision.**

- The GST portal's published HSN/SAC master is committed as the two CSVs `hsn:import` reads, under `server/database/data/hsn/`. They are converted from the portal's workbook by `scripts/hsn-xlsx-to-csv.php`, which uses no packages. A README records the source URL, the portal's date, the SHA-256 of the workbook and of each CSV, and the code counts. No licence is claimed: it is the portal's published master.
- `hsn:import --if-changed` skips a run whose files match, by name and SHA-256, the files of the last recorded `hsn.imported` run. A skipped run writes nothing, not even an audit entry.
- Every deploy runs `hsn:import` with the bundled files and `--if-changed`, as the owner. It runs after the migrations and before the release goes live. A failure stops the release like a failed migration. The release must contain both files (`REQUIRED_RELEASE_PATHS`).
- The portal's file is checked every quarter and after any GST rate change. An update is a PR with the new CSVs and a new dated entry in the README (runbook §6).
- Suggested rates aren't bundled. A rates file still needs each rate's notification, and is run by hand (runbook §1–2).

**Consequences.**

- The first deploy with the bundle imports about 22,600 codes in one transaction. Later deploys skip in one query.
- Codes that leave a later master are retired by the deploy that brings it, never deleted.
