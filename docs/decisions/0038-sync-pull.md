# 0038. Sync API: what a counter pulls

- Status: Accepted, amended 2026-12-22 (§7 apply order, §8 customers decided), and `accepted_through` (ADR 0039); 2026-12-28 (the shop); 2026-12-28 (the series, registered buyers' addresses)
- Date: 2026-12-22
- Deciders: Nitin (product owner)
- Relates to: architecture.md §8 (offline counter and synchronisation, step 4: `GET /sync/pull?since=<cursor>`), security table; ADRs 0014 (tenancy), 0021 (privilege drift and table guards), 0022 (devices), 0023 (cashier PINs, §6 offline sign-in), 0025 (settings), 0029 (parties), 0037 (device-issued numbers); the Phase 2 plan, S6

## Context

A counter bills offline from its own copy of the masters: items, prices, tax rates, units, customers, and who may sign in. Step 4 of §8 says the counter fetches what changed since its cursor, but not how a cursor can be trusted. The difficult parts are:

- **Commits land out of order.** `updated_at` is set by PHP when a row is saved, not when its transaction commits. A row saved at 10:00:00 in a transaction that commits at 10:00:05 can be passed over by a pull at 10:00:02. A fixed overlap window (say 10 minutes) still misses any transaction longer than the window, such as an import or a bulk price change.
- **Ties.** Many rows written by one transaction share their timestamp, so paging on a timestamp can skip or repeat rows at a page boundary.
- **Deletes leave nothing to find.** A deleted row can't show up in "what changed".
- **Some state isn't a row per change.** Cashier rights come from role assignments and role permissions, which are deleted when removed. A setting reset to "inherit" deletes its row.
- **The database is shared.** Another hosting customer's long transaction holds back PostgreSQL's oldest-open-transaction mark (`xmin`) for the whole server.
- **A restore moves time backwards.** After a database restore, the sequences and transaction IDs the counters remember no longer match the server.

## Decision

### 1. Every synced row carries a version stamp from the database

- Each synced table has two columns:
  - **`sync_seq`**: from one sequence, `public.sync_seq`, unique per row write, so rows never tie;
  - **`sync_xid`**: `txid_current()` of the writing transaction (64-bit and epoch-safe, never the 32-bit `xid`).
- The **`sync_stamp`** trigger (`BEFORE INSERT OR UPDATE`, function `stamp_sync_version()`) sets both on every write, whatever the writer sends: services, imports, migrations and the previous release alike. PHP's clock plays no part.
- The function is `SECURITY DEFINER`, owned by the owner role, with its own `search_path`. The runtime user has **no rights on the sequence** (`PrivilegeGuard::SEQUENCE_EXCEPTIONS`): it can't read how fast the sequence moves, which would hint at other businesses' activity, or move it.
- Indexes `(tenant_id, sync_seq)` and `(tenant_id, sync_xid)` on each synced table. Both filters are integer ranges, which stay index-friendly under row-level security (ADR 0014, V5).
- `sync_stamp` is in `PrivilegeGuard::TRIGGERS`. `db:privileges:check` reports a synced table without it, because counters would never hear of that table's changes.

The synced tables are listed in `App\Sync\SyncTables`, parents first. That order is a convenience, not a promise: the counter must not rely on it (§7).

1. units and conversions, then tax rates and their versions;
2. categories, brands, items, variants, packs and barcodes;
3. price lists and their prices, then customer groups;
4. customers (from `parties`).

### 2. The cursor and the overlap window

A pull begins by reading the database's snapshot, `txid_current_snapshot()` (`xmin:xmax:in-progress list`). When the pull is over, the cursor holds:

- the highest `sync_seq` the pull sent, and
- the full snapshot it began with.

The next pull sends each table's rows where:

```sql
sync_seq > :last_seq
OR (sync_xid >= xmin(:snapshot) AND NOT txid_visible_in_snapshot(sync_xid, :snapshot))
```

The second part is the overlap window. It sends again exactly the rows written by transactions that hadn't finished when the last pull began: those still open then, and those begun since. Such a row may carry a `sync_seq` the last pull passed, so this is what catches a late commit.

The window is set by the database, not by a number of minutes, so a long import can't outrun it. It is also exact: a transaction open elsewhere (another business, or another hosting customer on the same server) lowers `xmin`, but rows written by transactions that had finished aren't visible-in-progress, so they aren't sent again. A long transaction somewhere else costs nothing.

**Why this misses nothing.** A row version not sent by a pull was either written by a transaction that hadn't finished at the pull's snapshot, which the next pull sends again, or was replaced by a newer version, which comes the same way. Every version committed before the snapshot is visible to every page read after it. The first part, `sync_seq > :last_seq`, is then strictly needed only within one transaction, as in the tests, but it costs little and keeps the rule easy to see.

**Pages.**
- At most `sync.page_size` rows (500 by default) across all tables, one table after another in `sync_seq` order.
- A page token carries the table and the last `sync_seq` read in it.
- Queries per page are fixed: the snapshot, the cashiers and settings on a pull's first page, and at most one query per table.
- A row changed during a pull may come twice in it; the later copy is the newer. The counter saves rows by ID, so receiving a row again is harmless.

### 3. Deletes: archive-only or tombstoned

Every synced table is exactly one of the following, and `SyncTablesTest` fails for a table that is neither or both:

- **Archive-only** (`SyncTables::ARCHIVE_ONLY`): rows are archived, never deleted. The table is in `TableGuards::NEVER_DELETE`, so `guard_delete` refuses a delete, for the runtime user and a cPanel re-grant alike. An archived row is sent with `archived_at`, and the counter stops offering it.
- **Tombstoned** (`SyncTables::TOMBSTONED`): an `AFTER DELETE` trigger, `sync_tombstone`, writes `(table, id, tenant_id, sync_seq, sync_xid)` to a tombstone table, and the pull sends each tombstone as a deletion under the same cursor rule.

Today **all 14 synced tables are archive-only**, so nothing writes a tombstone yet. The tombstone table, its trigger and its section of the pull come with the first synced table that needs deletes. `SyncTablesTest` already requires `sync_tombstone` on any table listed there.

**Cashiers and settings are sent in full**, at the start of every pull, so they need neither:

- `cashiers`: everyone who may sign in at this counter now, with their `pin_version` (`CounterSessions::cashiersFor`, the same list as `GET /counter/cashiers`). Anyone missing, or whose `pin_version` changed, is revoked on the counter: it wipes their offline PIN check before anything else (ADR 0023 §6). This catches a removed role assignment, a permission taken off a role, a deactivated membership or user, and a PIN reset, none of which leaves a row to find.
- `settings`: every setting marked `counter: true`, as it applies at this counter.

### 4. Full resync and the sync epoch

The server answers `{"full_resync": true}`, and the counter starts again from zero, when the cursor:

- won't open (tampered with, or sealed under another key);
- is malformed or of another version;
- belongs to another device or another business; or
- carries another sync epoch.

**The sync epoch** is per business, kept in the tenant's `data` (`Tenant::syncEpoch()`). It is empty until the first reset, and changed only through `TenantService::resetSync()`, which is audited as `tenant.sync_reset` in both chains with the reason.

- Each reset sets a **new UUIDv7, never a count**. Restoring an older backup restores an older epoch, so with a count, a later reset could produce an epoch a counter already holds. A UUIDv7 can't repeat.
- **`php artisan sync:reset {tenant | --all} --reason=…`** runs the reset. The deploy runbook's restore steps (§5) now include `sync:reset --all` after a database restore.

### 5. Cursors are sealed and bound to the device

- **Sealed** with AES-256-GCM (Laravel's `Encrypter`) under a key derived from `APP_KEY` for this one purpose: `HKDF-SHA256(APP_KEY, 32 bytes, info "sync-cursor")`. A cursor can't be read or forged, and nothing sealed for another purpose opens as a cursor, nor a cursor as anything else. The text is URL-safe base64.
- **Contents:** a version, the device ID, the tenant ID, the epoch, the last finished pull (its highest `sync_seq` and snapshot), and, during a pull, its snapshot and position.
- **Bound:** a cursor is accepted only from the device it was issued to.
- **Key rotation:** rotating `APP_KEY` makes every cursor fail to open, so every counter resyncs from zero. That is safe, and it is the only cost.

### 6. Migration (PostgreSQL 10, expand-only)

1. Create `sync_seq` and revoke the runtime user's rights on it.
2. Add `sync_seq` and `sync_xid` as **nullable columns without defaults**, so PostgreSQL 10 doesn't rewrite the tables.
3. Stamp existing rows in batches of 1,000, one business at a time inside `TenantContext::run()` (FORCE binds the owner too). `tax_rate_versions_frozen` refuses updates to versions in effect, for the owner too, so it is disabled for the backfill alone, inside the migration's transaction, as in the stock move count migration.
4. Install `sync_stamp`, then stamp again, for rows the running release wrote in between.
5. Add the indexes.

The previous release neither reads nor writes the columns, and the trigger stamps its writes. **NOT NULL is a later contract step.**

### 7. API contract (version 1)

| Method and path | Access | Purpose |
| --- | --- | --- |
| `GET /api/v1/sync/pull?cursor=…` | `device:sync`; 120 a minute | One page of a pull |

- The `sync` ability is added to counter tokens (`DeviceAbility::SYNC`). Tokens issued before then gain it at their next hourly refresh.
- **Request:** no cursor for a first, full pull; otherwise the last `cursor` received. The counter may keep any cursor it receives, including one from the middle of a pull, and resume from it later.
- **Response:**
  - `{"full_resync": true}`, alone (§4); or
  - on a pull's first page, `cashiers` and `settings` first; then on every page, `changes` (payload name → rows; only tables with rows), `has_more`, and `cursor`. While `has_more` is true, the cursor continues this pull; otherwise it starts the next one.
- **Rows** are sent with their IDs and only the columns in `SyncTables::PAYLOAD`:
  - Never cost or margin. Billing doesn't need them, and a device has no role to check `see_cost_and_margin` against.
  - Customers with name, registration type, GSTIN, state, customer group, phone in full (E.164; cashiers look customers up by it), credit limit and days, and when anonymised or archived. **Never their email, address, city or PIN code** (amended 28 Dec 2026: the address, city and PIN code of a customer with a GSTIN, below). A party that isn't a customer is sent as `{"id": …, "is_customer": false}`, so the counter drops it.
- Numbers are integers (paise), decimals are strings, timestamps are UTC ISO 8601.
- **The counter applies pulled rows without enforcing parent-before-child order** (amendment of 22 Dec 2026). A child can arrive a pull before its parent: a parent changed during a pull comes in the next one. So the counter's local tables don't enforce foreign keys between synced rows, and a child whose parent hasn't arrived waits until it does (for example, a variant isn't sold until its item is there). Phase 2 plan, A3.

### 8. Customers and companies (decided 22 Dec 2026)

The S6 answers asked that customers be limited to the counter's company. **A party has no company:** ADR 0029 makes one `parties` table, shared by every company in the business, like items, and no table links a party to a company. So this pull sends every customer of the business to each of its counters, which is what billing at any company's counter needs today.

**Decision:** keep sending every customer of the business to each of its counters. Parties stay shared across companies, as ADR 0029 decides.

**Revisit only if** a pilot business has several companies with separate customer bases, or the pull gets slow. The options then:

- link parties to companies, which would amend ADR 0029;
- send only customers with entries in the counter's company, but then a customer added at the back office wouldn't reach the counter until their first bill.

## Consequences

**Easier**
- A counter can trust its copy: no row is missed when commits land out of order or rows tie, and no time window needs tuning.
- Revocations reach the counter on its next pull, whatever caused them.
- A restore or a lost cursor recovers by resyncing, never by guessing.

**Harder**
- Every new synced table needs:
  - the two columns, the trigger and the indexes;
  - an entry in `SyncTables` and in `PrivilegeGuard::TRIGGERS`;
  - archive-only rows, or the tombstone path.

  `SyncTablesTest` and `db:privileges:check` catch an omission.
- Each write to a synced table takes the next value of a sequence, which is cheap. The backfill takes the tables' row locks once, during the deploy's migration.
- After a restore, `sync:reset --all` must not be forgotten. It is in the runbook.

**Later**
- NOT NULL on the two columns (contract step).
- The tombstone table, with the first synced table that deletes rows.
- Stock snapshots and batches for the counter (§8 "Data held on the counter").
- `POST /sync/push` (S7), signed with the device key.


## Amendment (2026-12-22): `accepted_through` on every pull (ADR 0039 §11)

- Every pull answer, `{"full_resync": true}` included, also carries `accepted_through`: the highest sequence number up to which the server has every entry the device pushed. A counter that has sent beyond it resends from the next one.

## Amendment (2026-12-28): the shop on every pull's first page (A4-0)

**Context.** The counter app is about to work bills out offline (A4, on A4a's calculators). It needs to know which shop it bills as: the shop's state decides CGST and SGST or IGST, the GSTIN decides whether it may bill at all (ADR 0035 §9), and HSN length and e-invoicing decide what a B2B bill needs. Until now a pull sent the cashiers, the counter's settings and the escrow key, and nothing about the company. The device's own answer (`GET /api/v1/device`) names the branch and counter, but without their codes, which the invoice numbers need (`{BR}`, `{CTR}`, ADR 0025).

**Decision** (approved by Nitin, 28 Dec 2026):

- Every pull's first page carries `shop` after `settings`, in full, from `App\Sync\CounterShop`. A later page doesn't carry it, and `{"full_resync": true}` stays alone.
- The shop is the company of the counter's own branch, never another company of the business. It carries only what that shop prints or bills by:
  - `company_id`;
  - `name`, `legal_name`, `address` and `signatory` (`ShopDetails::current()`, as a bill prints them);
  - `gstin` (or null) and `state_code`;
  - `branch_code` and `counter_code` (or null), for invoice numbers;
  - `six_digit_hsn`: for this financial year and the next, whether every line needs a 6-digit HSN code (`HsnRule`, from the turnover declared before that year, as `InvoiceBuilder` reads it). It carries `financial_year` (2026 for 2026-27) and `required`. The turnover itself is never sent. Two years, so a counter offline over 31 March still knows;
  - `einvoicing_from`: the day e-invoicing applies to the company's PAN, or null.
- Never cost, margin or customer data. The signatory's name is sent because every bill prints it.
- A counter that has no shop, or whose shop has no GSTIN, refuses to bill and says why, rather than guessing the tax (A4-1).
- The recorded answers (`server/tests/Fixtures/sync/pull-answers.json`) carry the block, and `PullFixtureTest` holds its keys and types to what the pull sends. A counter built before A4-1 ignores it.

**Consequences.**

- A change to the company, its GSTIN, the shop's printed details, a turnover declaration or e-invoicing coverage reaches the counter on its next pull, not at once. A turnover declared after a counter last pulled can leave its `six_digit_hsn` out of date until the next pull. Bills still post as printed (ADR 0044).
- The first page costs a few more queries: the company with the counter, the turnover declarations and the e-invoicing coverage. That is still fixed per page.

## Amendment (2026-12-28): the counter's series and registered buyers' addresses (A5-0)

**Context.** The counter app numbers and prints bills from A5 (ADR 0037: `record()` keeps what a device printed). It needs to know where its own series stands: the prefix its format gives, and the last number the server has. That includes a replacement PC after a handover, which must start after the Admin's cutoff (ADR 0037 §5). And a tax invoice to a registered buyer must print the buyer's address (CGST Rule 46(1)(e)), but §7 sent no customer's address.

**Decision** (approved by Nitin, 28 Dec 2026):

- **`series` on every pull's first page,** after `shop`, in full, from `App\Sync\CounterSeries`. It covers each document type the device numbers (`DocumentNumbering::TYPES`: `sales_invoice`, `bill_of_supply` and `credit_note`), in this financial year and the next. Each entry has:
  - `doc_type` and `financial_year` (2026 for 2026-27);
  - `prefix` and `width`, from the counter's format now (`DocumentNumbering::prefixFor()`);
  - `last_number`: the server's last number in that series, a handover's cutoff included; 0 when the series has none yet.
- The counter numbers from the higher of `last_number` and its own last number, never lower (A5-1). Next year's entry lets a counter offline over 31 March start the new year at 1.
- **A type and year the device can't number is left out.** That happens when its format doesn't expand, or when a series of that prefix is numbered by the server or by another counter. The counter doesn't bill that document until a pull brings it.
- **Registered buyers' addresses (option C, Nitin's starting point).** Customers gain `address`, `city` and `pin_code`, sent only for a customer with a GSTIN (`SyncTables::REGISTERED_ONLY`), and null for everyone else. A registered buyer's address is a business address, public on the GST portal, and their tax invoice prints it.
  - Never a party's email.
  - Never the address of a customer without a GSTIN. A consumer's details for a bill of ₹50,000 or more stay typed on the bill (Rule 46(1)(f)).
  - When a GSTIN customer has no address on file (one made at the counter, say), the cashier types it on the bill. It is saved on that bill only, as at the web counter (A5-1).
- **On the counter,** the series are kept like the shop: replaced by each first page, forgotten by a first page without them, and wiped on revoke (`store::series`). The addresses are a synced table's columns, wiped with it, and never logged. The app's migration 5 adds the columns and forgets the cursor, so the next pull is a full one and customers already kept get their addresses.
- The recorded answers carry both, and `PullFixtureTest` holds them to the pull.

**Consequences.**

- §7's "never their email, address, city or PIN code" now reads: never their email, and an address only with a GSTIN.
- A format changed at the back office reaches the counter with the settings, and its new prefix in `series`, on the same first page.
- A number recorded or handed over after a counter last pulled isn't in its `last_number` until the next pull. The counter's own last number covers what it printed itself. A handover only follows a revoke, and the replacement's first pull brings the cutoff.
- One more query on a first page (the company's series for the two years), still fixed per page.

## Amendment (2026-12-30): cashiers' counter rights and the annual returns (A7-0)

**Context.** From A7 the counter app takes returns, offline too (Nitin approved the plan, 30 Dec 2026; ADR 0047 §18). A return is held to the cashier's `sales.return` and their role's return limit (`max_return_paise`, ADR 0041). Offline, the app knew a cashier's rights only from their last online sign-in on that PC, up to 7 days old (ADR 0023 amendment "the offline check as built"). And whether a credit note may reduce GST depends on the annual return's filing date for the bill's year (CGST s.34(2), `CreditNoteCutoff`), which no pull sent.

**Decision** (decision 2 of the A7 plan, approved by Nitin, 30 Dec 2026):

- **Each cashier on a first page carries `permissions` and `limits`:** the counter permissions and limits their roles give them at this counter, exactly as a sign-in there would (`CounterAccess::permissionsAt`, `limitsAt`). A role changed at the back office reaches the counter with the next pull, not only at the cashier's next online sign-in. The sign-in list (`GET /api/v1/counter/cashiers`), before any PIN, carries neither.
- **The shop carries `annual_returns`:** for each of the company's financial years ending on or after 1 April of last year, `ends_on` and `annual_return_filed_on` (null until filed). The counter works the cutoff out with `creditNoteReducesGst`, the port of `CreditNoteCutoff`. A year not listed has no return filed, or its cutoff (30 November after it) has passed.
- The recorded answers carry both, and `PullFixtureTest` holds them to the pull. The counter app ignores them until A7-1 keeps them.

**Consequences.**

- A cashier's limits now leave the server on every pull, not only at sign-in. They are the counter limits of their own roles; nothing about other people or other counters.
- One more query on a first page (the company's financial years), still fixed per page. The cashiers' rights come from the roles already loaded for the list.
- An annual return recorded after the counter's last pull reaches it with the next one. Until then a return offline may print GST as reduced after the earlier cutoff; the server decides by `CreditNoteCutoff` only and flags the difference (`gst_not_reduced`, ADR 0044 amendment S7b-2).

## Amendment (2026-12-31): credit balances, pay-out rights and petty expense accounts (A8-0)

**Context.** From A8 the counter app gives credit within a customer's limit and runs shifts with pay-outs, offline too (Nitin approved the A8 plan, 31 Dec 2026; ADR 0047 §19). The plan's acceptance limits credit "by the last-synced balance less unsynced credit". A pay-out the device records is judged on the server by the cashier's own rights at the counter (ADR 0044 amendment, S7b-3b) and flagged `without_right` without them, so the app needs those rights to offer only what the cashier holds, and the petty expense accounts the company allows.

**Decision** (decision 1 of the A8 plan, option a, approved by Nitin, 31 Dec 2026):

- **`credit` on every first page:** `as_of` (when the pull read it, UTC) and `balances`, one `{party_id, balance_paise}` for each customer with a credit limit (archived and anonymised ones left out): debits less credits on the counter's company's Customers account for that party, over every posting date, as the web counter sums one customer's (`CounterCredit`, through `Ledgers::partyBalances`, one grouped query). A customer with a limit and no lines owes 0. By ID only; the limit comes with the customer's synced row.
- **Each cashier on a first page carries `pay_outs`:** which of `CounterAccess::PAY_OUT_PERMISSIONS` (`shifts.pay_expenses`, `shifts.owner_cash`) they hold at the counter, as the Gate answers there (`TenantAccess::membershipAllows` on the roles already loaded). Not part of a PIN session, which still carries only `CounterAccess::PERMISSIONS`.
- **`expense_accounts` on every first page:** the company's chosen petty expense accounts (`PettyExpenseAccounts::chosen`), in the order chosen, each `{id, system_key, name}`; a built-in one by its key too, so the app shows its name in the cashier's language.
- The recorded answers carry all three, and `PullFixtureTest` holds them to the pull. The counter app ignores them until A8-2 and A8-3b keep them.

**Consequences.**

- What credit customers owe leaves the server on every pull, by party ID, to a device whose database is encrypted (ADR 0047 §7). Nothing about suppliers, other companies' balances or anyone without a credit limit.
- Three more queries on a first page (the credit customers, the Customers account and their balances) and two for the expense accounts, still fixed per page however many customers.
- A balance is as of the pull: a payment or a credit bill posted since reaches the counter with the next one. The app subtracts its own unacknowledged credit bills (A8-2), so what it allows errs on the cautious side; the server flags an over-limit bill and never refuses it (ADR 0040).
