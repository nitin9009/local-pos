# 0025. Settings: typed definitions, scoped values, one resolver

- Status: Accepted, with the document numbering amendment (2026-12-06), immutable issued numbers (2026-12-08), the invoice and state-list amendment (2026-12-08), and device-issued numbers (2026-12-22, ADR 0037)
- Date: 2026-12-08
- Deciders: Nitin (product owner)
- Relates to: build-brief.md §4 ("Nothing a business would reasonably want to change is hard-coded"), §5 (setup wizard), §6, PR-10 in the milestone plan; architecture.md ADM-06, the caching row ("per-tenant masters … cached … invalidated on change"), §8 (offline sync); ADRs 0001, 0003, 0014, 0015, 0018, 0019, 0022, 0024

## Context

The brief asks for a typed settings layer. Each setting has a type, a default, validation, the levels where it can be set, the permission needed to change it, and an audit trail. The levels are:
- platform defaults, set by the Super Admin;
- tenant or company overrides, set by the Admin;
- branch or counter overrides where they make sense.

Things that will be settings include:
- business profile;
- invoice series and format per counter, within the limits of CGST Rule 46;
- rounding rules and payment modes;
- printer and paper settings;
- reorder rules;
- notification channels;
- the e-invoice threshold;
- plan feature toggles.

The milestone plan (PR-10) adds:
- the resolution order: counter, branch, company, tenant, platform;
- changes audited and cached per request;
- validators for the Rule 46 series format and for the GSTIN with its state code;
- a setup wizard skeleton.

What is already in place:
- the permissions `settings.view` and `settings.manage` (Admin; Manager and Accountant can view);
- the company master, which stores `gstin` and `state_code`; database CHECKs already enforce the GSTIN pattern and that its first two digits equal the state code;
- counters (ADR 0022) and the tenant chain (ADR 0015);
- the support write allowlist (ADR 0024), empty for now.

Constraints:
- **The cache is the `database` driver** (ADR 0003), so a cache read is itself a query. Caching saves nothing until Redis arrives.
- **Every query from India crosses to US East**, so a page should resolve all its settings in one query.
- **Migrations are expand/contract.** A release must cope with keys the previous release didn't know, and with keys it no longer uses.
- **The counter (Phase 2) works offline.** It needs resolved values, not the hierarchy.

## Decision

### 1. Definitions live in code

`config/settings.php` is a catalogue like `config/permissions.php`. Each key, such as `billing.rounding`, has:
- **`type`:** `bool`, `int`, `string`, `enum` (with its options), `paise` (integer money), `basis_points`, `list` (of enum values), or `series_format`;
- **`default`:** used when no level sets a value;
- **`scopes`:** the levels where it may be set, a subset of `platform`, `tenant`, `company`, `branch` and `counter`;
- **`permission`:** what changing it needs, `settings.manage` unless a stricter one is named (for example `taxes.manage`);
- **`rules`:** extra Laravel validation rules on top of the type;
- **`label`** and **`group`:** English text, translated like everything else;
- **`counter`:** true when the counter app needs it offline (§6);
- **`retired`:** true for a key no longer used. It's never deleted from the file, so its stored values stay readable for the record.

An architecture test (`SettingsCatalogueTest`) checks that every definition:
- has a known type;
- has a default that passes its own validation;
- lists valid scopes;
- names a permission that exists in the catalogue;
- has Hindi for its label and group.

**Settings never hold secrets.** Integration credentials stay in `.env`, or later in encrypted columns. The test refuses keys that contain `secret`, `password`, `token` or `key_`.

### 2. Values live in two tables

- **`setting_values` (tenant table, `TenantSchema`):**
  - columns: `key`, `scope_type` (`tenant`, `company`, `branch` or `counter`), `scope_id` (null for tenant), `value` (jsonb), `updated_by`, `updated_at`;
  - one row per key and scope, with a unique index on `(tenant_id, key, scope_type, coalesce(scope_id, …))`, the PostgreSQL 10 pattern already used for role assignments;
  - `scope_id` is checked against the scope's table in the service. A polymorphic foreign key can't do it, and the scopes are all tenant rows anyway.
- **`platform_settings` (platform table):**
  - `key` and `value`: the Super Admin's platform defaults, overriding the code default;
  - written through `PlatformAuditLogger`.

**Resetting to inherited deletes the row**, audited with the old value. These tables keep the default rights, so they are not in `NEVER_DELETE`; the audit chain is the record.

### 3. One resolver per request

`App\Settings\Settings` is bound scoped, so it lives for one request and never carries over (ADR 0002).

- **Loading:** it reads all of the tenant's `setting_values` in one query, and `platform_settings` in another, the first time anything asks. A tenant has at most a few hundred rows.
- **Resolution:**
  - `settings()->for($scope)->get('billing.rounding')` walks counter, branch, company, tenant, platform default and code default, then returns the typed value;
  - `$scope` is a Counter, Branch, Company or nothing (the tenant). A counter knows its branch, and a branch its company.
  - `explain()` returns the value together with the level it came from, for the settings page ("inherited from the company").
- **No cross-request cache yet.** With the database cache it would only add a query. When Redis arrives (ADR 0003), the resolver caches the tenant's rows under a tenant-keyed version (`settings:{tenant_id}:v{n}`) that every write bumps. This is a change in one class, through `.env`.
- **Keys the code doesn't know are ignored**, and retired keys resolve to their stored values only for the record. So a rollback to the previous release is safe (expand/contract).

### 4. Changes go through one service

`SettingsService::set($actor, $key, $scope, $value)` and `reset($actor, $key, $scope)`:
- **Definition check:** refuses an unknown or retired key, and a scope the definition doesn't allow.
- **Validation:** checks the type, then the definition's rules, then the special validators (§5). Refusals are translated and name the setting by its label.
- **Authorisation:** checks the definition's permission at that scope, with `Gate` against the Company, Branch or Counter (ADR 0018). Platform scope needs a Super Admin.
- **Audit:** writes `setting.changed` or `setting.reset`, with the old and new values, in the tenant chain and in the same transaction. Platform scope writes to the platform chain.
- **Support access:** a Super Admin in support mode can change a setting only if its permission is on `support.write_permissions` (ADR 0024). See question 3.

### 5. Validators

- **GSTIN** (`Gstin`, used by the company master too):
  - the format the database CHECK already enforces;
  - the state code;
  - the checksum digit (the mod-36 check of the 15th character).

  The checksum is checked on every create or change from now on. Existing rows are left as they are; a report lists any that fail.
- **Invoice series format** (`SeriesFormat`, CGST Rule 46 (1)(b)):
  - A format is a pattern with tokens, for example `{BR}/{FY}/{SEQ:5}`:
    - `{FY}` is the financial year as `2627`, or as `26-27`;
    - `{BR}` is the branch code and `{CTR}` the counter code;
    - `{SEQ:n}` is a running number of at least `n` digits.
  - The validator:
    - expands the longest possible result, with the longest branch and counter codes and the sequence at its maximum width;
    - refuses it above 16 characters;
    - refuses any character other than letters, digits, `-` and `/`;
    - requires `{SEQ}` and `{FY}`, because the series must be unique within a financial year.
  - It also refuses two counters of the same company whose formats could produce the same number in a year. Each must differ by `{CTR}`, or by a fixed part that differs.
  - There is no suffix: `{SEQ:n}` must come last and its width is fixed, so the longest number is the longest prefix plus `n`.
  - Numbers are issued by `DocumentNumbering`, and the database enforces Rule 46 (see the amendment below).

### 6. Offline at the counter (Phase 2 contract)

- **The counter never resolves the hierarchy.** On each pull it receives a flat map, `{key: value}`, of the settings marked `counter: true`, resolved for that counter, plus a settings version.
- **Offline,** the counter uses the last map it received. A change made online reaches it at its next pull. Settings that must never be stale offline (none yet) would need a version check before use; that is decided in the counter phase.
- **The invoice series is special.** The counter owns its own number range for the year (from `{CTR}`), so offline billing never collides with another counter's numbers.

### 7. The Settings page and the setup wizard

- **The Settings page** (`can:settings.view`) shows settings by group.
  - Each setting shows its effective value, where it comes from, and controls to "set here" or "reset to inherited" at the level being viewed: business, company, branch or counter.
  - Controls appear only where the definition's permission allows; the server checks again.
- **The setup wizard skeleton** is for Admins. A dashboard prompt shows until it's finished, and progress is stored as a tenant setting `setup.completed_steps`. The steps are:
  1. **business profile:** the display name and the company's GSTIN and state;
  2. **invoice format:** a series format, with a live preview of the longest number it can produce;
  3. **printer test:** a placeholder until the counter phase;
  4. **first items:** a placeholder until PR-12.

  Steps can be skipped and come back later.

### 8. The first settings

Only these in PR-10; others arrive with the features that use them.

| Key | Type | Scopes | Default |
| --- | --- | --- | --- |
| `business.display_name` | string (≤ 60) | tenant, company | the tenant's name |
| `billing.series_format` | series_format | company, branch, counter | `{CTR}/{FY}/{SEQ:5}` |
| `billing.rounding` | enum: none, 0.50, 1.00 | tenant, company, branch | `1.00` |
| `billing.payment_modes` | list: cash, upi, card, credit | tenant, company, branch, counter | cash, upi, card |
| `printing.paper` | enum: 58mm, 80mm, a4, a5 | tenant, branch, counter | `80mm` |
| `einvoice.threshold_paise` | paise | platform | ₹5 crore |
| `setup.completed_steps` | list | tenant | empty |

## Consequences

- **New tables:**
  - `setting_values`: a tenant table with default rights;
  - `platform_settings`: a platform table with guards, where the runtime user has SELECT, INSERT and UPDATE. Platform defaults are only changed, never deleted; deleting one means reverting to the code default.
- **New code:**
  - `App\Settings\{Settings, SettingsService, SettingsCatalogue}`;
  - the validators `Gstin` and `SeriesFormat`;
  - the Settings page and the wizard skeleton, with Hindi for every label in the same PR;
  - `SettingsCatalogueTest`.
- **Later features** add their settings by adding definitions, plus a test for any special validator. No new tables.
- **When Redis arrives,** the resolver gains a tenant-keyed, versioned cache in one place.
- **Document numbering is in this PR** (see the amendment below). The billing PR calls `DocumentNumbering::issue()` inside the transaction that saves the invoice.

## Amendment (2026-12-06): document numbering, enforced by the database

The #41 review asked for Rule 46 (1)(b) to be enforced by the database, not by the application alone.

- **`document_series`** (tenant table) holds the last number used per company, document type, financial year (by its starting year) and expanded prefix. Inside the caller's transaction, `DocumentNumbering::issue()`:
  - creates the row on first use (`ON CONFLICT DO NOTHING`);
  - locks it `FOR UPDATE`;
  - takes the next number.

  Numbers are therefore consecutive, and a rolled-back document gives its number back.
- **The counter starts again on 1 April**, in two ways:
  - the format must contain `{FY}`;
  - a new financial year is a new series row, starting at 1.

  A document dated in the old year continues the old year's series.
- **`document_numbers`** (tenant table) records every number issued:
  - it is unique on `(tenant_id, company_id, financial_year, doc_type, number)`. A company has one GSTIN, so this means unique per GSTIN and year;
  - `number` is `varchar(16)`, and a CHECK allows only `^[A-Za-z0-9/-]+$`;
  - `doc_type` is checked against the known types (`sales_invoice` for now). Each new type widens the CHECK in its own migration.
- **Never deleted, never changed:**
  - both tables are in `TableGuards::NEVER_DELETE`;
  - the runtime user has SELECT, INSERT and UPDATE on `document_series` (the series moves on), and only SELECT and INSERT on `document_numbers`;
  - the trigger `document_numbers_immutable` (`reject_document_number_change()`: owned by the owner role, invoker's rights, `search_path = pg_catalog`) refuses any change to `id`, `tenant_id`, `company_id`, `counter_id`, `financial_year`, `doc_type`, `number` or `issued_at`. It refuses the owner too, and it holds while cPanel's re-grant of ALL is in place (ADR 0021);
  - nothing links a number to its document yet. When the billing PR needs that, it adds the column and grants UPDATE on that column only;
  - a cancelled invoice keeps its number.
- **`issue()` refuses before the database does:**
  - a prefix plus width over 16, for example from a format stored before these rules;
  - a running number that would outgrow `{SEQ:n}`. It stops rather than lengthen the number.
- **The forms check too.** The Settings page and the setup wizard show length and character problems as you type, and disable Save. The server is still the authority.

## Amendment (2026-12-08): what waits for invoices, and the state list

Agreed in the PR-11 plan review (ADR 0026):

- **Waits for the first invoice PR,** not PR-11:
  - the column linking an issued number to its document, with UPDATE granted to the runtime user on that column only;
  - calling `DocumentNumbering::issue()` inside the transaction that saves an invoice.

  Until then, `document_numbers` has no link column, and nothing in the application issues numbers.
- **The GST state list moved.** It was `config/gst.php`, which §5 used for the GSTIN's state code. It is now the platform table `gst_states` (ADR 0026 §1), and `companies.state_code` references it. Codes 25 and 28 are marked legacy: companies that have them keep them, and new or changed companies can't choose them. 96 Foreign Country is a place of supply only.

## Amendment (2026-12-22): device-issued numbers and credit notes (ADR 0037)

- **Two ways to number a series.**
  - `issue()` stays for server documents and web counters.
  - A counter's device numbers its own bills offline, and the server records each number it printed through `DocumentNumbering::record()`, inside the transaction that saves the bill.
  - `document_series.mode` says which way a series is numbered, and each call refuses the other kind. See ADR 0037 for what `record()` accepts, refuses and quarantines.
- **Credit notes** are numbered by `billing.credit_note_series_format`, default `{CTR}/R{FY}/{SEQ:4}` (CGST Rule 53).
- **Counter codes** are up to 5 letters or digits (Question 5 said 4), so `GWL01/R2627/0001` fits in 16 characters.
- **`SeriesCheck`** (§5) now:
  - checks both formats;
  - judges length by the longest counter and branch codes in the company, with the highest running number;
  - refuses a credit note prefix that overlaps an invoice prefix.
- **A series only moves forward:** the `document_series_fixed` trigger refuses any change but a higher last number.

## Questions for Nitin (my default in brackets)

1. **Where definitions live:** in `config/settings.php`, like the permission catalogue, rather than in a database table [config].
2. **Reset:** reset to inherited deletes the value row, with the audit chain as the record, rather than marking it [delete].
3. **Support write access:** should `settings.manage` go on `support.write_permissions`? It covers the GSTIN and series formats, which matter for compliance [not in PR-10; decide per group later, each with its own reason (ADR 0024)].
4. **GSTIN checksum:** enforced on new and changed GSTINs only, with a report of existing ones that fail [yes].
5. **Series formats:** `{FY}` in both forms (`2627` and `26-27`), `{BR}` and `{CTR}` from the branch and counter codes. Counters need a `code` (≤ 4 characters, unique per branch) added in this PR as an expand migration [yes].
6. **First settings and wizard steps** as in §7 and §8 [yes].
