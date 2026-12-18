# 0029. Customers and suppliers, and their personal data

- Status: Accepted
- Date: 2026-12-09
- Deciders: Nitin (product owner)
- Relates to: architecture.md §6 (masters), §9 (DPDP); build-brief.md §5 (masters); ADRs 0001 (test data only on the interim host), 0014 (tenant tables, leakproof operators), 0015 (audit log), 0021 (guards), 0026 (GST states), 0028 (item master)

## Context

PR-12b adds customers and suppliers ("parties"). Invoices, purchases, GST returns and later credit control all refer to them, and the counter app will sync them (Phase 2).

Parties are also where the product first stores ordinary people's personal data: a walk-in customer's name, phone number and address. India's Digital Personal Data Protection Act applies to that.

Nitin decided the eight questions of the PR-12b plan on 9 Dec 2026:
1. one table with customer and supplier flags;
2. shared by every company in the business;
3. the registration types;
4. the phone number as a warning, not unique;
5. credit stored now;
6. customer groups;
7. the personal-data rules;
8. GSTIN uniqueness.

He also asked for the place of supply, a PIN-code check and a sync index.

## Decision

### 1. Tables

There are two tenant tables, `parties` and `customer_groups`. Both are created with `TenantSchema::create`, so they get the following:
- FORCE row-level security and the restrictive tenant policy;
- composite `(tenant_id, id)` foreign-key targets;
- `guard_truncate`.

Both are never-delete tables (`TableGuards::NEVER_DELETE`). The runtime user has SELECT, INSERT and UPDATE only, pinned in `PrivilegeGuard` and `RuntimePrivilegesTest`. Each has `(tenant_id, updated_at)` for counter sync, a timestamp range that stays leakproof under row-level security.

`parties` holds the following:
- the name;
- `is_customer` and `is_supplier`, at least one of them;
- the registration type and an optional GSTIN;
- `state_code`, the place of supply, which references `gst_states`;
- an optional customer group;
- phone, email, address, city and PIN code;
- `credit_limit_paise` and `credit_days`;
- `anonymised_at` and `archived_at`.

One row serves both roles: a business that both buys from and sells to a party has one record and, later, one ledger.

A party is shared by every company in the business, like items. GST treatment depends on the party's state and the company's, both known when a document is made.

### 2. Rights

Rights follow the item master (ADR 0028):
- `parties.view` shows the pages.
- `parties.manage` anywhere adds parties and changes their details.
- `parties.manage` for the whole business (`MasterAccess`) is needed to change a credit limit or credit days, and to archive or restore a party. Credit and archiving affect every company.
- A form without whole-business rights shows the credit fields disabled. They aren't sent, and `PartyService` leaves them as they are.
- Customer groups work the same way as categories: adding one needs `parties.manage` anywhere; renaming, archiving and restoring need it for the whole business.

### 3. GST registration and the place of supply

The registration types are Regular, Composition, Unregistered, Consumer, SEZ unit, SEZ developer and Overseas. Deemed exports and UIN holders come later.

| Type | GSTIN | Place of supply (`state_code`) |
| --- | --- | --- |
| Regular, Composition, SEZ unit, SEZ developer | Required: format, check character, and a state code in `gst_states` other than 96 | The GSTIN's first two digits |
| Unregistered, Consumer | None | The address's state, or the business's own state (its main company's) when none is chosen |
| Overseas | None | 96 Foreign Country |

The database enforces each row of this table with CHECK constraints, so no code path can store a GSTIN whose state disagrees with the place of supply.

Only one *active* party may have a given GSTIN. This is enforced by a partial unique index on `(tenant_id, gstin) WHERE archived_at IS NULL`, and checked first in the service so the refusal names the other party. An archived party's GSTIN may be added again; restoring it is refused while another active party holds that GSTIN.

### 4. Phone numbers

A phone number is stored as E.164: `+91` and 10 digits, the first of them 1–9. This covers mobiles and landlines with their STD code. `Phone::normalise` accepts the common ways of typing one (spaces, dashes, a leading 0, 91 or +91), and the database checks the stored form. Numbers outside India are refused for now, so an overseas party's phone is left blank until a later PR handles foreign numbers.

A phone number is not unique: families and small shops share one. Another active party with the same number is a warning shown after saving, not a refusal. The lookup uses `=`, so it uses `(tenant_id, phone)` under row-level security.

### 5. Personal data

These fields are personal data (`Party::PERSONAL`): phone, email, address, city and PIN code. So is the name of a party without a GSTIN, which is usually a person. A registered party's name is a business's.

- **Audit.** Business fields are recorded with their values: the flags, registration type, GSTIN, state, group, credit limit, credit days, and archiving. Personal fields are recorded by *name* only, as `personal_fields: [...]`. The hash-chained audit log, which can never be edited, therefore never holds anyone's contact details.
- **Logs and exception reports.** Every log channel is tapped with `RedactPersonalData`, which adds `PersonalDataProcessor`. That processor does the following:
  - replaces the values of personal keys;
  - replaces phone numbers and email addresses in any text;
  - writes an exception as its class, redacted message, file and line, and trace.

  Database connections set `mask_bindings_in_exception_messages`, so a query error never carries its bound values. The processor also strips the values PostgreSQL repeats in a `DETAIL:` line. A bare 10-digit number starting with 6–9 is redacted too, as a likely mobile number.
- **Session.** Personal fields are left out of the input flashed back after a refused form (`dontFlash`). Inertia forms keep what was typed themselves.
- **Queues.** No queued job carries a party or its contact details; `PersonalDataLoggingTest` lists the queued jobs and checks this. A job that needs a party takes its ID and reads it inside the job.
- **Masking.** Without `parties.manage`, a phone number is shown masked (98xxxxxx21) on every page. Email and address are shown to anyone with `parties.view`.
- **Anonymise.** Only the business's owner can anonymise a party (`party.anonymised`). It does the following:
  - blanks the name (stored as "Anonymised party" and shown translated) and every personal field;
  - archives the party, if it isn't already;
  - keeps the row, its ID and its GST details (registration type, GSTIN, state) for the documents and returns that refer to it.

  It can't be undone, and an anonymised party can never be restored. It is refused while the party has a balance. `PartyBalances` answers "no balance" until PR-13c reads the party ledgers (ADR 0031), and the refusal applies from then.

### 6. PIN codes

A PIN code is 6 digits, the first of them 1–9. `PinCodes` maps the first two digits to the GST states that India Post's circles serve, and lists every state where a circle crosses a border. A PIN code outside its state is a warning, not a refusal. Prefixes that aren't mapped (90–99, the Army Postal Service) are not checked, and an overseas party has no PIN code.

### 7. Lists

The list is newest first, 50 at a time, keyset on the UUIDv7 `id`. Search works as follows:
- a phone number or GSTIN is matched with `=`;
- a name is matched with `ILIKE`, which scans the business's rows (ADR 0014);
- the customer, supplier, group and archived filters use `=`.

A page takes the same number of queries however many parties it shows.

### 8. Customer groups

A business starts with no groups. A customer is in at most one group; a supplier-only party in none. An archived group stays on the customers already in it, but no one else can join it until it is restored. Price lists by group come later (INV-08).

## Consequences

- **Billing (Phase 2)** chooses parties that are not archived, takes the place of supply from `state_code`, and enforces `credit_limit_paise` and `credit_days`. Each document keeps its own copy of the party's name, GSTIN and address at the time, so anonymising later doesn't change what an issued invoice says.
- **PR-13c** implements `PartyBalances::hasOpenBalance` from the party's ledger. Anonymising is then refused while a balance is open.
- **DPDP work still to do:** a notice at collection, retention periods, and an export of a person's data. Anonymise covers erasure. Staff IP addresses and user agents in the audit log are covered by the ADR 0015 amendment of 11 Dec 2026. Until production moves to India, the interim host holds test data only (ADR 0001).
- **Foreign phone numbers** need a wider check and E.164 for other country codes; until then an overseas party's phone is blank.
- A new log channel must have the `RedactPersonalData` tap (`PersonalDataLoggingTest` fails otherwise). A new queued job must not carry personal data, and must be added to that test's list.

## Amendment (2026-12-11, after #67): confirming, and the form's defaults

1. **Anonymising asks for the password.** `parties.anonymise` has the `RequirePassword` middleware, as turning off two-factor sign-in does, because it can't be undone. A password confirmed in this session within `auth.password_timeout` (3 hours by default) counts. The confirmation box says so.
2. **A new party's GST registration follows its boxes** until someone chooses one: Consumer when only Customer is ticked, Regular otherwise. Typing a valid GSTIN (format and check character) changes Consumer or Unregistered to Regular; Composition and SEZ stay. The GSTIN field therefore shows for every type except Overseas. The server still decides (§3), and tells of a mistyped GSTIN first.
3. **On screen, "customer or supplier"** replaces "party" in the list's button, the page title and the link back, to match the menu.
4. **The interim decisions of #67 are approved** (Nitin, 11 Dec 2026): a party without a GSTIN counts as a person; anonymising keeps the GSTIN; phone numbers outside India are refused for now; archiving and restoring need whole-business rights.

## Amendment (2026-12-18, after #81): checking before the password

1. **The refusal comes first.** `CheckAnonymiseFirst` runs before `RequirePassword` on `parties.anonymise` and asks `PartyService::assertMayAnonymise`:
   - only the owner;
   - not a party already anonymised;
   - not a party with a balance in any company.

   A refusal goes back to the party's page without asking for the password. The service asks again under the party's row lock when it anonymises.
2. **Balances on the party's page.** The page shows the party's balance in each company where it has entries: every company to the owner, and otherwise only the companies whose books the user may see (`accounts.view`). Each links to the party ledger where the user may open it. While any balance is open, "Anonymise this party" is disabled, with the reason beside it: the company and the amount, or the number of companies.
