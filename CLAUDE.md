# Local POS: standing rules

Multi-tenant retail POS and accounting product for Indian retailers. Nitin is the product owner and a senior Laravel developer. Work with him as a peer: plan first, explain decisions in plain language, and ask before anything irreversible.

## Read first

1. `docs/architecture.md`: the approved architecture. **Read-only. Never edit it.**
2. `docs/build-brief.md`: the build brief. During the interim period, it wins where it differs from the architecture.
3. `docs/decisions/`: ADRs. Every deviation or new decision is recorded here (context, decision, consequences). Never change an architecture decision silently. If something looks wrong, stop, explain with evidence and wait.

## Process

- One pull request at a time, on a small branch. Use Conventional Commits. "CI passed" must be green before merge; merge with a merge commit, after "Update branch" if the branch is behind, or Deploy runs CI again (ADR 0034). Update `CHANGELOG.md`. Never merge your own pull request, and never force-push `main`.
- Ask before adding any package that isn't named in the architecture, the brief or ADR 0008. Pin versions.
- If the environment differs from brief §2, stop and report it. Don't work around it.

## Hosted resources (shared by local development and staging)

- Never run `migrate:fresh`, `migrate:reset`, `migrate:refresh`, `migrate:rollback`, `db:wipe`, or a seeder that truncates, against the hosted database. `DB::prohibitDestructiveCommands()` is keyed on the database target, not on `APP_ENV`.
- Ask before dropping or truncating tables, changing database users, or deleting releases. Standing exception: the deploy workflow prunes releases older than the newest 5, never `current` and never the previous one.
- Secrets live only in `.env` files (never committed) and in GitHub secrets, referred to by name: `DEPLOY_HOST`, `DEPLOY_PORT`, `DEPLOY_USER`, `DEPLOY_SSH_KEY`, `DEPLOY_KNOWN_HOSTS`. Never ask for a secret in chat, and never print one in a log.
- Only test or anonymised data on the interim host (ADR 0001).

## Runtime profile (ADRs 0001–0003, 0009)

- PHP 8.4 for web, cron, CI and Composer's `config.platform.php`. Locally it is at `D:\php84`, beside XAMPP. Agent shell sessions don't get the VS Code terminal PATH, so call `D:/php84/php.exe` explicitly. Never modify `D:\php\php` or the machine PATH.
- Standard PHP lifecycle under LiteSpeed for now, Octane later. Keep no request, tenant or user state in static properties or singletons.
- Queue, cache and sessions use the `database` driver; Redis and Horizon come later through `.env` only. No long-running processes on the host. The scheduler runs from one cron entry.
- There is no Node.js on the server. Assets are built in CI only.

## PostgreSQL 10.23 compatibility (every migration and raw query)

- Not available: generated columns (PG 12), `INCLUDE` indexes (11), `CREATE PROCEDURE` (11), `MERGE` (15), `NULLS NOT DISTINCT` (15), `CREATE OR REPLACE TRIGGER` (14), `EXECUTE FUNCTION` in triggers (11; write `EXECUTE PROCEDURE`), `sha256()` (11), jsonpath (12), core `gen_random_uuid()` (13), and primary or unique keys on partitioned tables (11).
- Assume no extensions (`pg_trgm`, `pgcrypto`) until host check H4 proves otherwise. UUIDv7 and hashing are done in PHP.
- Keep SQL portable to current PostgreSQL versions.

## Data and tenancy

- Every tenant-owned table has `tenant_id`, `ENABLE` and `FORCE ROW LEVEL SECURITY`, and a policy on `current_setting('app.tenant_id', true)`. It has a composite `(tenant_id, id)` foreign-key target, and `tenant_id` leads every unique index. Create it with `App\Database\TenantSchema::create()`, `::foreignUuid()` and `::unique()`; never hand-roll this. The architecture test `TenantTablesTest` names any table that breaks a rule (ADR 0014).
- Switch tenants only through `App\Tenancy\TenantContext` (`run()` always restores the previous context). Never add a setting or policy that bypasses tenant isolation: any session can set a custom setting. New policies may only narrow access; the tenant policy is RESTRICTIVE.
- Controllers take a tenant row's ID as a `string` and load it themselves: route-model binding runs before `InitializeTenantFromSession`, so it sees no tenant's rows and answers 404.
- Tenant-specific cache keys include the tenant ID; there is no cache bootstrapper (ADR 0014).
- Under row-level security, only leakproof operators use indexes (ADR 0014, V5). On tenant tables:
  - filter with `=`, date or timestamp ranges, and integer ranges;
  - `LIKE`, `ILIKE`, text `<` / `>` and `numeric` ranges scan the whole tenant's rows.
  - Never write the tenant policy without its `(SELECT …)` wrapper.
- A migration that changes tenant rows runs per tenant inside `TenantContext::run()`, because FORCE binds the owner too.
- Set the tenant context with `set_config` at the start of every request, job and command, and clear it at the end. No tenant set means no rows.
- Two database users (ADR 0006): the owner (`posown`) runs migrations only, and the runtime user (`posapp`) does everything else. The runtime user has INSERT and SELECT only on `audit_log`.
  - cPanel re-grants ALL on every table to its per-database group role (`adaptiv1_pos`), which the runtime user inherits (ADR 0016).
  - `db:privileges:enforce` revokes those grants, and `db:privileges:check` compares the runtime user's effective rights with the matrix in `App\Database\Privileges\PrivilegeGuard`. Every deploy runs both, and the scheduler runs the check every minute with `--repair` (ADR 0021). A repaired drift of known kinds logs a WARNING; anything new or unrepaired logs CRITICAL. `db:privileges:history` lists the windows.
  - A table or sequence with non-default rights goes into that matrix, deliberately.
  - Never `SET ROLE adaptiv1_pos`; every object must belong to `posown`.
  - Pin the connection's `search_path` to `public`.
  - Table-owner triggers hold while grants drift (ADR 0021): `guard_truncate` on every table; `guard_delete` on never-delete tables (`TableGuards::NEVER_DELETE`); `guard_update` on insert-only tables (`NEVER_UPDATE`); and all three write guards on tables only the owner writes (`OWNER_WRITES`). A table never relies on a missing grant alone for append-only or read-only rows: give it a guard or its own BEFORE trigger (`TableGuardsTest` derives this from the matrix). `TenantSchema::create` adds them; a platform table's migration calls `TableGuards::protect()`. A new trigger goes into `PrivilegeGuard::TRIGGERS` in the same PR, or the repair drops it within a minute. Repair installs missing guards as the owner, and never drops a trigger while the database has migrations the running release lacks (a deploy in progress, or a rollback).
  - Schema-qualify names in trigger and policy functions, and give those functions their own `search_path`.
- The database server is shared with other hosting customers. Never connect to, list or query any database except `adaptiv1_pos`.
- Identity is global, with tenant memberships (ADR 0007).
- Migrations are expand/contract: each one must work with the previous release's code, because a rollback switches the symlink and never rolls back the schema.
- Money is integer paise (`bigint`); rates and quantities are `numeric`. No floats. Primary keys are UUIDv7, generated by the device that creates the record.
- Companies and branches (ADR 0045): add them only through `CompanyService::create` (`companies.manage` for the whole business, `canCreate`) and `createBranch` (`branches.manage` at the company), on `/companies`. A GSTIN decides the state (send state `''` with it); one company per GSTIN; no new company in 96 or 97 (`NOT_FOR_NEW_COMPANIES`). A company with a GSTIN is added with its address. The name on a document comes only from its own company (`business.display_name` is company only, else the company's name); a setting printed on a document is never business-wide.
- Accounts and the books (ADR 0031):
  - Each company (GSTIN) has its own. Change accounts and groups only through `App\Accounting\AccountService`, and financial years and the lock only through `FinancialYears`; check rights at the company with `AccountingAccess`.
  - Find an account by `system_key` (`ChartOfAccounts`), never by name, and show it by `Account::shownName()` / `AccountGroup::shownName()` (built-in names in the reader's language). Never rename or remove a key. Nothing is added under Sundry Debtors or Creditors: customers and suppliers are parties, named on the voucher line.
  - `companies.books_locked_through` locks the books; `permissions.admin_only` lists what only the Admin role may hold (`financial_years.lock`).
  - `document_date` decides GST and tax rates; `posting_date` decides the ledgers and the lock.
  - Support never changes the books, whatever write access is approved.
- Postings go only through the Posting Service, in one transaction. A deferred constraint trigger makes every voucher balance. Posted documents are never edited or hard-deleted; they are reversed. Tax is resolved by document date.
  - Post and reverse only through `App\Accounting\PostingService`, with a `VoucherDraft` whose source type and ID name the document: with the company and the action they are the idempotency key. Never write `vouchers` or `voucher_lines` any other way; the runtime user has SELECT and INSERT only.
  - Voucher numbers come from `DocumentNumbering::issueForCompany()`. Read ledger lines and their totals through `App\Accounting\Ledgers` (keyset on posting date and ID), and balances as on a day through `App\Accounting\TrialBalance`. Both go by posting date; income and expense accounts start each financial year at nil.
  - A line names a party exactly on the customers and suppliers accounts. Audit lines by account and party ID, never a party's name.
  - Opening balances are dated the day the books begin, which is fixed from the first posting, and never include Stock (opening stock comes from the stock ledger). An account with a balance is never archived.
- The stock ledger (ADR 0032):
  - `stock_moves` is written only by the Posting Service, with the voucher that values it (`StockDraftLine`s on the `VoucherDraft`). Quantities are in the base unit, `numeric(15,3)`; values in paise. A deferred trigger keeps every voucher's moves worth what it moves the Stock account by, and as many as `vouchers.stock_move_count`, failing closed without a tenant. Journals and opening balances never touch the Stock account, and journals never touch Difference in opening balances.
  - Write-offs, damage and shortages are stock adjustments with a reason, never journals: `App\Stock\StockAdjustments`, valued by `AdjustmentValue` (weighted average per variant per branch on the posting date, else the saved cost, else a typed rate), fixed when posted and never revalued.
  - Stock coming in below zero (opening stock, stock found, later purchases) comes in at its incoming cost; the hole's difference from what was already expensed goes to Cost of goods sold in the same voucher (`AdjustmentValue::holeCorrection`, ADR 0040 §5), flagged `cost_corrected`. A write-off below zero needs the "I know" box, for users who can see the stock. Show quantities through `formatQuantity` / `Quantity::shown` ("−2 kg", "1 pc"). Reasons are `AdjustmentReasons` keys; never rename one.
  - Write-downs to net realisable value (ADR 0032 amendment of 25 Dec 2026, #121, provisional until the CA confirms) go only through `App\Stock\StockWriteDowns` and `PostingService::postStockWriteDown` (`stock.adjust` at the branch and `see_cost_and_margin`), with a typed reason, as vouchers of kind `stock_write_down` (`WD`) with value-only moves (quantity 0) to `stock_nrv_written_down`. Work NRV out only through `NetRealisableValue` (pure). A backdated run posts the departed units' share back from Cost of goods sold, dated today, in the same run: the share the moves out since took under weighted average (`NetRealisableValue::departedShare`, from `StockLedger::outflows`), never held then less held now. Never reverse one; a write-back corrects it.
  - Write-backs (#121 part 2, same rights) go only through `App\Stock\StockWriteBacks` and `PostingService::postStockWriteBack`, with a typed reason, as vouchers of kind `stock_write_back` (`WB`), each line linked to the write-down it draws on (`writes_back_line_id`, newest first). Each line is capped at what is left of its write-downs (`NetRealisableValue::leftToWriteBack`), so stock never goes back above cost; a backdated one takes the departed share to Cost of goods sold, dated today. Never reverse one. No run of an item is dated before a later run of it at the branch (`StockWriteDowns::laterRun`). Show a voucher's kind by `Voucher::shownKind()`, which labels the correction vouchers.
  - A quantity-0 move belongs only to those two kinds (the `check_stock_move` trigger), counts as neither in nor out, and shows as "Value written down" or "Value written back".
  - Enter stock only with `stock.adjust` at the branch (`StockAccess`); accept a rate and show values only where `see_cost_and_margin` allows. Opening stock goes through `App\Stock\OpeningStock`, never on a locked day.
  - Every branch has a main godown (`App\Stock\Godowns`, code `MAIN`). Stock may go below zero; outward valuation (weighted average by default) is decided before the first outward move.
  - Read stock only through `App\Stock\StockLedger` (by company and the branch's godowns, `=` and `IN`; keyset pages). See it with `stock.view` at the branch (`StockAccess::canView`); show a rate after "/" with `DefaultMasters::shownPerSymbol` ("₹300 / pc").
- The audit log is append-only, with a hash chain per tenant (ADR 0015).
  - Write it only through `App\Audit\AuditLogger`, or `PlatformAuditLogger` for actions that belong to no tenant, inside the same transaction as the change.
  - Never write `audit_log` or `platform_audit_log` with SQL.
  - `php artisan audit:verify` checks the chains.
- Tenants change only through `App\Platform\Tenants\TenantService`, which audits every change. The runtime user has SELECT only on `tenants`. `RuntimePrivilegesTest` pins every table's rights: update it deliberately when a table needs non-default rights.
- Polymorphic types use the enforced morph map in `AppServiceProvider`. Add every new morphed model to it.
- Seeders are idempotent upserts.

## Security and authorisation

- Baseline: OWASP ASVS 4.0 Level 2 and the OWASP Top 10 (brief §6). Keep `docs/security/asvs-l2.md` up to date with every security-relevant PR.
- Sign-in and sessions (ADR 0017):
  - passwords via `Password::defaults()` (12–128 characters, breach-checked, no composition rules);
  - no "remember me"; 30-minute idle timeout and 12-hour absolute limit;
  - two-factor sign-in is each user's choice, except Super Admins, and Admins and Accountants of a business that turns on `security.require_two_factor` (`TwoFactorRule`, ADR 0027). The rule never shuts out an owner without it;
  - `is_super_admin` is never mass-assignable.
- Every inline `<script>` in Blade needs `nonce="{{ Vite::cspNonce() }}"`. Never add `'unsafe-inline'` or `'unsafe-eval'` to `script-src`.
- Tests never reach external hosts (`Http::preventStrayRequests()` in `TestCase`). Use `markPasswordAsBreached()` for breach cases.
- User IDs are UUIDv7, like every other key.
- Authorise every route, API endpoint, Inertia page and queued job through policies and permission checks. Hidden buttons are not security.
- Users manage only levels below their own and grant only permissions they hold (ADR 0004, ADR 0018).
  - The catalogue is `config/permissions.php`, synced by `permissions:sync` on deploy. Never insert permissions by hand. Remove a key to retire it.
  - Change roles and memberships only through `RoleService` and `MembershipService`, and users' status or Super Admin only through `UserAdministration`.
  - Check permissions with `can:` / `Gate` against the company or branch concerned. A check with no model only means "held somewhere": filter the query to the user's scopes too.
  - Every new route goes behind `can:`, or into `App\Http\RouteAccess` with a reason in the PR. `RouteAuthorizationTest` enforces this.
- Users, memberships, roles and permissions are never deleted: deactivate, archive or retire them. The last active Super Admin can't be deactivated or demoted.
- Refusals a user can read are translated at the source: `Hierarchy` and the services throw `__()` sentences that name permissions by their description and limits by their label.
- Tenant pages go behind `tenant` middleware, then `can:`. The session's tenant is re-checked every request by `InitializeTenantFromSession`. List a user's tenants only through `App\Tenancy\UserTenants` (ADR 0019).
- Pages receive only the props they need. Never share a whole model.
- Access is granted by invitation only (ADR 0012, ADR 0020), through `OwnerInvitations` and `MemberInvitations`:
  - store tokens only as hashes, and create them where they are sent (never in a queued payload);
  - check a member invitation like assigning its role, both when it's sent and when it's accepted.
- Devices (ADR 0022):
  - Change counters and devices only through `CounterService`, `DeviceEnrolments` and `DeviceService`, checked with `devices.manage` at the branch.
  - The server stores only a device's public key (ECDSA P-256; the host has no sodium). Tokens come only from a signed, one-use challenge (`DeviceTokens`) and last an hour.
  - Device API routes go behind `device:<ability>` (`AuthenticateDevice`), never `auth:sanctum`; abilities live in `DeviceAbility`.
  - Before a device proves its key, refuse with the same `DeviceRefused` answer whatever the cause. Never log codes, nonces, signatures or tokens.
  - A counter's database key escrow (ADR 0047 §7) is stored only through `App\Devices\KeyEscrows` (`POST /api/v1/device/key-escrow`, `device:device`): insert-only (`device_key_escrows`, one row per device, escrow key and database key; a new key adds a row), bound to the device by its label, for the current key only. Only escrow public keys come into the repository (`resources/escrow`, fingerprints in `config/escrow.php`); the private key stays offline with Nitin (runbook `counter-key-escrow.md`). Never log, return or audit a blob, only its SHA-256.
  - The counter app's database (A3-1, ADR 0047 §7) opens only through `store::Store`: SQLCipher under a raw key wrapped by the TPM, or DPAPI only when the key is first made without one, and unwrapped only by the method in `db-key.json`. A key that can't be had moves the whole set aside (`store::aside`), never deleting it. CNG and DPAPI calls go only in `store/win.rs`. No key, wrapped key or blob in a log line. No release reaches a real shop without an escrow key in place (`check-escrow.mjs`).
  - The counter's local data (A3-2, ADR 0047 §8): pull pages are applied only through `store::pull::apply`, one transaction a page with its cursor, in any order, with no foreign keys; a full pull drops what it didn't bring. `store::synced::TABLES` mirrors `SyncTables::PAYLOAD`, held together by the recorded answers in `server/tests/Fixtures/sync/pull-answers.json` (`PullFixtureTest`): a change to the pull changes them in the same PR. Items are found only through `store::search` (barcode and SKU by `=`, names by FTS5 with `categories 'L* N* Co M*'`, 20 at most), and settings read only through `store::settings::CounterSettings` (defaults in `counter-settings.json`, `CounterSettingsFixtureTest`). Never log what was searched for.
  - The counter app's sale screen (A4-1b, ADR 0035 amendment of 28 Dec 2026) works a bill out only with `buildBill` on what `billing`'s commands read locally (`store::bill`), never by calling the server, and only as the pulled shop (`store::shop`; `shop::refusal` says why not: no shop, GSTIN or state). Its commands need a signed-in cashier who needn't change their PIN. Customers only by `=` on phone or GSTIN, the phone masked. Never log a command's text or what it found.
  - The counter app's held and open bills (A4-2, ADR 0047 §12) are kept only through `store::held` and the billing commands, in the encrypted database: up to 10 held (the open bill doesn't count), any cashier at the counter holds, recalls or discards, who held and recalled recorded, re-priced by `buildBill` on recall with what changed shown, no number until saved. The open bill comes back only to its cashier; anyone else gets it as a held bill, held first even past the limit, and the recall list warns while more than 10 are held. A discard is confirmed in the page and records who, when, the line count and the total, never the lines or the customer. Held and open bills are never logged and are wiped with the pulled data on revoke; discard records stay, for a revoked device's last batches (ADR 0039 §4). The web counter keeps Shift+F2 and Shift+F9 reserved.
  - The counter's device (A2-1, ADR 0022 amendment of 28 Dec 2026): its key is made and used only through `store/win.rs` (`ecdsa_*`: the TPM first, else software with export off), behind `device::keys::DeviceKeys`, and our server is called only through `device::server::Server` (HTTPS only, certificate checks on, connect, read and request time limits; `reqwest` from the updater's own build, never rustls). Tokens stay in memory. A 403 `revoked` or `rejected` wipes everything pulled through `store::pull::wipe` before anything else, keeping the database, its escrow blobs and the device's key and record (retired on the next sign-up, for A6). The lease fails closed on a clock behind a time already seen (`device::lease`). Never log a code, nonce, signature, token, cursor or blob.
  - The counter's cashiers (A2-2, ADR 0023 amendment "the offline check as built"): PIN sign-in only through `cashiers::Cashiers`, online first; the offline check only when the server can't be reached (no answer or a 5xx), only for a cashier who signed in online here within 7 days, while the lease is valid. Its verifier comes only from `cashiers::check::verifier` with the device's PIN key (`DeviceKeys::pin_*`, CNG in `store/win.rs`: HMAC where the store can, else RSA PKCS#1 v1.5, never PSS), with Argon2id under it on a software-key PC; its rows only through `store::pins`. An RSA verifier is the signature's SHA-256, never the signature. 5 wrong PINs offline lock that cashier offline until an online sign-in clears it (`cashiers::lockout`; no timer); the device's pause runs on the monotonic clock. No check for a session that must change its PIN; PIN changes only through the server. Never log or store a PIN, a session token or a verifier.
  - The counter app's saved bills (A5-1, ADR 0047 §13) are saved only through `store::bills::save` (`bill_save`), in one transaction with their outbox entry (ADR 0044 format v1) and the counter's own series (migration 6; kept through a revoke, never logged beyond the document type, year and running number). Rebuilt with `buildBill`'s `terms` before the save. Numbered by document kind and the PC's India day from the pulled series, one above the higher of the PC's and the server's last number; no series refuses by name, quoting the back office's labels (Business → Settings, "Settings for", "Invoice number format" / "Bill of supply number format"). Refused on a PC day before the last bill's, a clock behind (`device::lease`) or a lease run out. The UUID is kept with the open bill from its first line; the same UUID gives back the first bill, and the screen, not `bill_save`, clears the open bill. No credit until A8.
  - The counter app's printing of saved bills (A5-2, ADR 0047 §14): saved first, then printed, only through `PrintService::print_bill` (`bill_print`, a signed-in cashier), off the screen's thread, one job at a time (`busy`), the printer checked before (`GetPrinterW`) and the job watched after (`GetJobW`), a job that reports a problem or stays queued deleted (`SetJobW`). A print counts only once it left the queue (a page copy as its dialog opens), as an insert-only `bill_prints` row with `bills.print_count` in one transaction (migration 7; never logged; kept through a revoke). It prints `bills.receipt`, the receipt the screen saved with the bill under the pulled shop's header, never today's data. The original once, then reprints marked "DUPLICATE / REPRINT", even after "Nothing came out" (recorded with the reprint). The drawer opens only on the original of a bill that took cash. The last bill on the PC reprints there (`last_bill`); older ones from the back office after A6. The log names a bill by ID, type, year and running number; the spooler's job is named "receipt". Text mode until #195.
  - The counter app's push (A6-1, ADR 0047 §15): the outbox is written and read only through `store::outbox` (bills with their save; PIN events, discards and reprints adopted from their own tables once, by `source` and `source_id`), and sent only by `device::push` through `Server::push`. An entry belongs to the device signed up when it was written and is numbered for that device from 1 (`device_seq`, migration 8), never renumbered. Batches up to 200 entries and under 1 MiB, signed over `local-pos/sync-batch/v1\n` and the body; the token for the device signed up now, the signature alone for a revoked or retired one. Every `accepted_through` settles the outbox (`outbox::settle`): what the server lacks goes again. A 409 stops that device's push (`outbox.attention`). Sent entries are never deleted. Never log a body, an entry's data or a signature.
  - A counter has one approved device at a time (ADR 0037). A replacement is approved only after the old one is revoked and an Admin has recorded its last numbers through `CounterHandovers` (`devices.handover`, Admin only): one per document type in each open year, this year and the year before.
- Counter sync (ADR 0038):
  - What a counter pulls is listed in `App\Sync\SyncTables`, and served only by `SyncPull` (`GET /api/v1/sync/pull`, `device:sync`).
  - Each synced table has `sync_seq` and `sync_xid` (set by its `sync_stamp` trigger, never by code), indexes on both, and an entry in `PrivilegeGuard::TRIGGERS`. It is either archive-only (`NEVER_DELETE`) or tombstoned. `SyncTablesTest` enforces this.
  - Never send cost or margin to a counter, nor a party's email, nor an address except a GSTIN customer's (`SyncTables::REGISTERED_ONLY`, for Rule 46; null for anyone else; ADR 0038 amendment "the counter's series and registered buyers' addresses"). Cashiers (the revocations), settings, the shop (`CounterShop`: the company of the counter's own branch, its printed details, GSTIN, state, branch and counter codes, 6-digit HSN by year and when e-invoicing starts, never the turnover; ADR 0038 amendment of 28 Dec 2026) and the counter's series (`CounterSeries`: per document type, this year and next, the prefix and width its format gives and the server's last number, a handover's cutoff included; a series the device can't number is left out) go in full on every pull's first page. The counter app keeps the series only through `store::series` and numbers from the higher of the server's last number and its own (A5-1).
  - Cursors are sealed by `SyncCursors` (a key derived from `APP_KEY` with the label "sync-cursor") and bound to the device and the business's sync epoch. Anything else gets `full_resync`. After a database restore, run `sync:reset --all` (deploy runbook §5).
- Counter push (ADR 0039, a deviation from architecture §8 step 3):
  - What a counter sends is received only by `App\Sync\Push\SyncPush` (`POST /api/v1/sync/push`, `device.push`): batches signed with the device's key over the whole body, each entry with its UUID and its place in the device's sequence. Never log a batch's body or signature.
  - A bill is stored as received and numbered on receipt, then handed to `BillPoster` (`DeviceBillPoster`, ADR 0044; `sync:post-waiting` posts what waits). Its acknowledgement means "stored and numbered", not "posted".
  - Never refuse what a counter printed: what can't be applied is held in the quarantine (`sync_held_entries`), acknowledged, and noticed. Only an Admin (`devices.handover`) accepts or rejects it, through `SyncHeldEntries`.
  - A sequence number resent with other content refuses the batch and marks the device as needing attention; recovery is revoke and hand over. A revoked device pushes by its signature alone, for 90 days, into the quarantine.
  - Counter customers go through `PartyService::createForCounter()`, keyed by the counter's UUID (`counter_customer_links`). PIN events are audited with the device's time and the receipt time, never a PIN.
  - Every push and pull answer to a proven device carries `accepted_through` from `AcceptedThrough::settle()`: contiguous, received or held, only walked forward. The counter resends from the next one (A6).
  - Until S3 posts them, counter bills aren't in the books: every report on the books shows `CounterBillsNotice` (from `PendingCounterBills`) whenever any wait or are held.
- Posting counter bills (ADR 0044, S7b-1):
  - A counter's bill posts **as printed** (entry format v1, `DeviceBillData`), only through `DeviceBillPoster` under advisory lock class 7217 on the bill, with the device as actor and the printed cashier as `cashier_id`. The server works it out again with `InvoiceMath` only to compare; it never reprices or refuses a printed bill.
  - Beyond the company's `sync.figures_tolerance_paise` (per line's tax and the total) it still posts, flagged `figures_differ`, with both sets of figures in `device_bill_figures`. Cash of ₹2,00,000 or more posts flagged `cash_receipt_limit`.
  - What can't post is held (`device_bill_holds`, reasons in `DeviceBillHold::REASONS`), noticed, and decided only by an Admin (`devices.handover`) through `DeviceBillHolds`: accept posts as printed with the gap to Round-off and flagged (a reason needed over ₹1), reject needs a reason. A rejected bill's number counts as cancelled by its decision. Holds, decisions and figures are insert-only; a bill's status is derived, never stored.
  - `sales_invoices.cashier_id` and `sales_credit_notes.cashier_id` name who billed, for web documents too.
  - Credit notes and exchanges (ADR 0044 amendment, S7b-2):
    - A counter's note (format v1, `DeviceNoteData`) posts as printed through the same poster, `CreditNoteStore` and `PostingService::postReturn`, under the returns lock as well. The server compares with `SalesReturns::returnTax` only; return limits and refund caps aren't applied to what printed.
    - It waits while its bill waits, and posts when the bill does. It is held as `bill_held` while the bill is held, as `bill_rejected` once the bill is rejected (then only rejected), and as `return_exceeds_sale` when less is left.
    - Whether it reduces GST comes only from `CreditNoteCutoff`. Printed as reducing after the cutoff, its tax goes into its value, flagged `gst_not_reduced` and `figures_differ`.
    - An exchange is one entry, the note's (`device_bills.exchange_bill_id`): both numbers are recorded together or neither is, and one hold or decision covers both documents.
  - Shifts from the counter app (ADR 0044 amendment, S7b-3a):
    - Receive them only through `App\Sync\Push\DeviceShiftEntries` (format v1: `shift_open`, `shift_handover`, `cash_move`, `bill_cleared`, `shift_close`), under the shift lock, stored as recorded. Hold (`invalid_entry`) only what can't be read, names an unknown cashier or shift, or contradicts the device's shifts; never refuse it.
    - A close is recorded at once with the device's difference. It settles only through `DeviceShiftSettling` (one `device_shift_settlements` row, `expected_differs` from `ShiftTotals`) once every bill and note of the shift has posted or been decided; then a difference within tolerance posts by the device, dated the close day (first open day if locked, reported late). Approval waits for the settlement. No timeout.
    - One open shift per counter and device. No back-office pay-outs or undo on a device's shift.
  - Pay-outs from the counter app (S7b-3b, provisional until the CA confirms):
    - A device's `owner_drawings`, `owner_capital` and `petty_expense` (with `account_id`) post at once by the device through `postShiftCashMove`, dated the day recorded, flagged `without_right` when the cashier lacked the right. Never refused.
    - One it can't post is stored and held (`shift_cash_move_holds`), noticed (`shifts.pay_held`), and decided once only through `HeldPayOuts` by an Admin (`devices.handover`), with a reason: as recorded (flagged `account_not_chosen`), another petty expense account, or Cash short or over. Never a plain reject. A device's correction reverses a posted move or settles a held one (`corrected`).
    - The owner's cash follows `business.constitution` only through `OwnerCash`. A company's names its director and goes both ways to that director's own account (S7b-3c, ADR 0044 D2 to D6).
      - Change directors only through `App\Business\CompanyDirectors` (`companies.manage` at the company). Each has an account in `directors_loans`, opened, archived (at nil only) and reopened only through it; `AccountService` refuses to change one otherwise.
      - The web refuses a company's owner's cash without a director in use. A device's move naming none, or one not in use, is held (`director_not_named`, `unknown_director`), and the Admin chooses the director.
      - Nothing new posts to the shared `directors_loan`. While it isn't nil, every director's-loan warning adds `OwnerCash::sharedNote()`.
      - `OwnerCash::checks()` / `checksOn()` test that director's balance as on the move's day, before it. Taken in cash: what is owed plus the move reaches ₹20,000 (`cash_loan_limit`). Repaid in cash: ₹20,000 or more owed before it (`cash_repayment_limit`). Their account left in debit (Companies Act, 2013 s.185, `director_loan_debit`). The second tick on the web, a flag from a device or an Admin's decision. Never refused; never for a proprietor's or partner's own cash.
      - Undoing a director's cash in that leaves their account in debit gets the debit check only (`OwnerCash::undoChecks()`), with the same tick on the web and the flag on the reversal; a device's undo is flagged, never refused (ADR 0044 amendment of 25 Dec 2026, provisional).
  - The staging test device (`sync:test-device`) runs only outside production with `SYNC_TEST_DEVICE=true`; its key stays in `storage/app/sync-test`, never in a package (`deploy/tests/package-test.sh`) or a backup (runbook `sync-test-device.md`).
- Cashier PINs (ADR 0023):
  - Hash only through `PinHasher`: bcrypt over hex HMAC, never raw binary. Change PINs only through `CashierPins` and sign in only through `CounterSessions`.
  - Peppers are `PIN_PEPPER_V{n}` in `.env` only. Never change or remove one outside the rotation in the deploy runbook.
  - Counter routes go behind `device:pin-login` and `counter.session`. Use `counter.session:any` only where a temporary PIN may act (the session itself, changing the PIN, signing out).
  - A PIN session carries only `CounterAccess::PERMISSIONS`. Never log or audit a PIN.
  - Only an explicit counter role for that counter or branch opens a counter (`CounterAccess::mayUse`), Admins included.
- The web counter (ADR 0035):
  - A counter is a device counter or a web counter (`counters.kind`), chosen at creation and never changed. A web counter never gets a sign-up code or a device, and `/counter` never offers a device counter.
  - Who may bill there, and with what limit, only through `App\Counter\WebCounters` (`sales.bill` covering the counter); a user holding only `CounterAccess::PERMISSIONS` lands on `/counter`.
  - A company without a GSTIN doesn't bill at `/counter` (ADR 0035 §9). Name the document (tax invoice, bill of supply, invoice-cum-bill of supply) only through `App\Sales\DocumentKind`, with its cases in `tests/Fixtures/document-kind.json`.
  - `LandAfterSignIn` decides the first page after sign-in: `/counter` for counter-only users, the dashboard instead of a 403 for anyone else.
  - `/counter/preview` works a bill out with `InvoiceBuilder` and saves nothing. A bill is saved only through `App\Counter\WebCounterSales` (W2a, ADR 0035 §13): built, numbered by `issue()` in its document's series, stored and posted in one transaction, keyed by the UUID the browser made when the bill started. Its receipt comes from the stored invoice (`ReceiptBill`). The open bill is kept in the tab's session storage, never with a customer's details. A customer is found only by `=` on phone or GSTIN (`GET /counter/customers`), never by name. Credit over a customer's limit is refused at the web counter only (posting never refuses). HSN length goes only through `App\Sales\HsnRule` and Rule 46(f) only through `InvoiceBuilder::requireBuyerDetails` (ADR 0035 §14); typed buyer details are saved on the invoice only. The place of supply is decided only in `InvoiceBuilder`: a registered buyer's state; otherwise the state recorded on the bill (typed, else the customer's, else the shop's; IGST Act s.10(1)(ca), ADR 0035 §15). A notice names a customer by ID, never by name. Billing components, the key map (`COUNTER_KEYS`), the receipt and the A4 and A5 copies (`InvoicePage`) live in `packages/ui`; they translate through `UiTextProvider`, and no key with Ctrl, Alt or Meta, nor one the browser keeps, joins the map.
- Support access (ADR 0024):
  - Change support sessions and elevations only through `App\SupportAccess\SupportAccess`. The Gate answers a Super Admin in support mode from `SupportContext`: reads (`*.view`, `reports.*`), plus a current approved elevation's permissions, nothing else.
  - Exports and downloads are always their own permission, never part of a `.view`. Add each to `support.excluded_permissions`; `SupportPermissionsTest` fails otherwise.
  - `support.write_permissions` may never contain people, roles, devices, support, PIN, sales or platform permissions; boot refuses it. A PR that changes `config/support.php` says why under `Support write access:` (CI checks).
  - The Tenants list reads support status from the platform audit chain only (`PlatformSupportStatus`), never a business's tables.
  - `SupportModeGuard` records every support-mode request and sets READ ONLY without an elevation. A new self-service route that writes to the user's own account goes into its `EXEMPT` list. A refused request (403) is recorded again as `support.denied`: method, route and permission, never the body.
  - Never name a page prop after a shared prop (`tenant`, `auth`, `support`, `navigation`, …): the page's value replaces the shared one.
- Settings (ADR 0025):
  - Declare every setting in `config/settings.php` (type, default, scopes, permission, label); never hard-code a value a business might change, and never store a secret as a setting.
  - Read through `App\Settings\Settings` (scoped, one load per request) and change only through `SettingsService`. Retire a key with `retired: true`; never delete it.
  - Invoice, bill of supply and credit note number formats go through `SeriesFormat` and `SeriesCheck` (CGST Rules 46, 49 and 53): every possible number ≤ 16 characters with the company's longest codes, unique per year across the company's counters, and no prefix of one document's series overlapping another's. A bill of supply is numbered from `billing.bill_of_supply_series_format` (ADR 0035 §11); a tax invoice and an invoice-cum-bill of supply from the invoice series. Counter codes are up to 5 characters.
  - Number documents only through `DocumentNumbering`, inside the transaction that saves the document: `issue()` for server documents and web counters, `record()` for a number a counter's device printed (ADR 0037), in the transaction that stores the received bill, before it is posted (ADR 0039). A series is one or the other (`document_series.mode`). `record()` never refuses what a printed bill carries: a taken number or one after a handover goes to the quarantine (`document_number_conflicts`), with an Admin notice and an audit entry. Read gaps and the quarantine through `NumberGaps`.
  - A held bill is accepted only through `recordCorrected()`, and a rejected bill's number is marked cancelled only through `cancel()` (a `cancelled` gap, for GSTR-1 Table 13).
  - `document_numbers` enforces Rule 46 in the database. Never delete a number or a series, and never change an issued number: the runtime user has no UPDATE on `document_numbers`, and the `document_numbers_immutable` trigger refuses it anyway. A series only moves forward (`document_series_fixed`).
- Tax and unit masters (ADR 0026):
  - GST states (`gst_states`) and UQC codes (`uqc_codes`) are platform tables, changed only by migration; the runtime user may only read them.
  - Read what a tax rate is on a date only through `App\Tax\TaxRates` (a calendar date in India). Change rates only through `TaxRateService` and units only through `UnitService`; changes need the manage key for the whole business (`MasterAccess`).
  - Never change a tax rate version in effect, or add a past-dated version between or after a rate's existing versions: that would change what older documents resolve to. The `tax_rate_versions_frozen` and `tax_rate_versions_not_backdated` triggers refuse both. A past date earlier than all of a rate's versions extends its history backwards (`TaxRateService::extendHistory`, under the rate's lock, audited as `tax_rate.history_extended`). Billing must refuse a line whose rate has no version in force on the document date.
  - A version may carry a price slab (`slab_threshold_paise`, `rate_above`): billing takes each piece's rate after discount from `TaxRateVersion::rateFor()`, never by comparing prices itself. The item form's warning for a price in the band above a slab comes from `App\Sales\SlabBand`, never from fixed figures.
  - The HSN/SAC library (`hsn_codes`) is a platform table, loaded only by `hsn:import` as the owner role (runbook `hsn-import.md`); read it through `App\Tax\HsnCodes`. The master is bundled in `server/database/data/hsn/` (with its README of source and hashes) and every deploy imports it with `--if-changed`; update it only by `scripts/hsn-xlsx-to-csv.php` and a new README entry. Codes are retired, never deleted. A suggested rate is only offered, with its source and date; never apply it automatically.
  - E-invoicing is decided per PAN through `App\EInvoicing\EInvoicing`. Turnover declarations, coverage and withdrawals are append-only. A correction needs a reason and may withdraw coverage (a row in `einvoice_coverage_withdrawals`) only while it is provisional; from the first document dated on or after its start it is permanent (`EInvoicing::isFinal()`, to be completed by the first invoice PR), and a later correction is saved and audited as `einvoice.correction_after_final` without touching coverage.
  - A manage key includes its view key (`PermissionCatalogue::includedBy`); `RoleService` stores both.
  - Rates, factors and quantities are `numeric`, handled as strings (`App\Support\Decimal`), never floats.
  - Defaults for every business live in `DefaultMasters`, installed by `TenantService::create` and `permissions:sync`; keyed on `system_key`, never overwriting the business's own changes.
- Item master (ADR 0028):
  - Change items, variants, packs and barcodes only through `App\Items\ItemService`, and categories and brands only through `ItemCatalogueService`. Read lists and lookups through `ItemList`.
  - Every item has exactly one default variant. Prices, barcodes and stock attach to variants, never to the item.
  - Rights (`ItemAccess`): `items.manage` anywhere adds things. Changing an existing price, MRP, cost, tax rate, HSN code or "prices include tax", and archiving, need it for the whole business.
  - Send or accept a cost only where `see_cost_and_margin` allows it.
  - Barcodes go through `Barcodes::normalise()` (check digits; UPC-A stored as EAN-13). Barcode and SKU lookups use `=` only. Lists page on `id` (keyset), never OFFSET.
  - Prices are typed as rupees and paise (`App\Support\Rupees`, `formatRupees` in `@/lib/money`). Pack factors are `numeric(15,3)` and must equal a fixed unit conversion where one applies.
- Customers and suppliers (ADR 0029):
  - Change parties only through `App\Parties\PartyService` and customer groups only through `CustomerGroupService`; read lists through `PartyList`.
  - One `parties` table with customer and supplier flags, shared by every company. Credit limit and days, archiving and restoring need `parties.manage` for the whole business; only the owner anonymises.
  - The place of supply (`state_code`) comes from the GSTIN for a registered party, the address (or the business's own state) for an unregistered party or a consumer, and is 96 for an overseas one. Never set it any other way.
  - Phones are E.164 (`Phone::normalise`), compared with `=`, and not unique. One active party per GSTIN.
  - Personal fields (`Party::PERSONAL`, and the name of a party without a GSTIN) are audited by name only, never by value. Mask the phone for roles without `parties.manage`.
  - Never log, report or queue a party's contact details. Every log channel has the `RedactPersonalData` tap; a queued job takes a party's ID, never its data.
- Price lists (ADR 0030):
  - Change lists, their prices and a group's list only through `App\Pricing\PriceListService`; every change needs `price_lists.manage` for the whole business and is audited with old and new prices.
  - Find a price only through `PriceResolver`, with the list loaded by `PriceListReader`. The resolver stays pure (no queries): the offline counter runs the same rules. A rule changes only with its cases in `tests/Fixtures/price-rules.json`.
  - Never rename or remove a `PriceSource` value: invoice lines and counters store them.
  - A fixed price is never rounded. Other list prices round half up, once, to the paisa or the list's ₹1 (`App\Support\Ratio`).
  - Show a list price both with and without tax (`TaxedPrice`, for display only; billing uses the document's date). Send margin, like cost, only where `see_cost_and_margin` allows it.
- Sales invoices (ADR 0036):
  - Work out an invoice's tax and totals only through `App\Sales\InvoiceMath`, which stays pure (no queries): the counters run the same rules. A rule changes only with its cases in `tests/Fixtures/invoice-tax.json`.
  - The counter's calculators (`packages/ui/src/calc`, ADR 0035 §16) port `InvoiceMath`, `ReturnMath`, `PriceResolver`, `DocumentKind`, `CreditNoteCutoff`, the tax rate version by date, and `InvoiceBuilder` with `ReceiptBill::ofDraft` as `buildBill` (cases in `bill-builder.json`; the states in `gst-states.json`, held to `gst_states`; unit symbols as `unitShown` / `unitPerShown`, in `unit-symbols.json`, held to `DefaultMasters`; ADR 0035 amendment of 28 Dec 2026). A rule changes on both sides in one PR, with its cases. Pest and Vitest read the same fixtures in `server/tests/Fixtures`; a new shared fixture goes into `SharedFixturesTest`.
  - The taxable value is only what GST is charged on: exempt, nil-rated and non-GST values are totalled and stored apart, and each line keeps its `tax_kind` (ADR 0035 §10).
  - Tax is per line, each component half up to the paisa. A price that includes tax keeps its total, and the bill rounds by `billing.rounding`, with the difference to Round-off. A bill's prices all include tax, or none do.
  - Build a bill only through `App\Sales\InvoiceBuilder`, which refuses what a save would refuse; save it only through `App\Sales\InvoiceStore`, inside the transaction that numbers and posts it. `sales_invoices`, `sales_invoice_lines` and `sales_invoice_payments` are insert-only: an issued invoice is credited, never edited, and its lines keep what they were taxed at.
  - A role's discount limit holds per line (its own discount plus its share of the bill's, against its gross) and for the bill.
- Posting a sale (ADR 0040):
  - Post a saved invoice only through `PostingService::postSale`, in the transaction that saved it, by the user or device that issued it. The voucher (kind `sale`, numbered with the invoice's own number) is built only from the stored invoice, lines and payments; a sale is never reversed, only credited (S4).
  - Payments are rows of `sales_invoice_payments` (cash, UPI, card, credit naming the bill's party); a deferred trigger makes them add up to the total exactly. Change is never posted.
  - A bill is never refused for a locked period (first open day, reported late, a notice to the owner and Accountants with its number and tax period), a missing cost (moved out at ₹0, flagged `sold_without_cost`) or a credit limit (flagged `over_credit_limit`).
  - Flags go only into `voucher_flags`, written with the voucher; read them through `App\Accounting\VoucherFlags`.
- Returns and credit notes (ADR 0041):
  - Take a return only through `App\Counter\WebCounterReturns` (`sales.return` covering the counter), built by `SalesReturns`, saved by `CreditNoteStore`, numbered by `issue()` in the counter's credit note series and posted by `PostingService::postReturn`, in one transaction. `sales_credit_notes`, their lines and refunds are insert-only.
  - Work out a return only through `App\Sales\ReturnMath`, which stays pure: shares by running total, the invoice's own tax, place of supply and rounding. A rule changes only with its cases in `tests/Fixtures/credit-note-tax.json`.
  - Whether a note reduces GST comes only from `CreditNoteCutoff` (30 November after the year, or the annual return's date) and the document kind; a bill of supply's return never does. Never post output tax on a note without `gst_reduced`.
  - Refunds add up to the note exactly, credit only to the bill's party, each mode capped unless `sales.approve`; the return limit is the role's `max_return_paise`. Stock comes back at the sale's own cost.
  - Lock a return with `pg_advisory_xact_lock(SalesReturns::RETURNS_LOCK_CLASS, hashtext(invoice_id))`, never a row lock. An exchange goes through Exchange adjustments (`exchange_clearing`), which journals never touch.
  - At `/counter` (W2b-1): find the bill only through `App\Counter\ReturnBills` (`=` on the number, within the counter's company, the customer by name only). The preview (`SalesReturns::preview()`) writes nothing: no lock, insert, update or `nextval`. UPI and card refunds need the cashier's tick, and the save refuses whatever the preview and the refund panel refuse.
  - An exchange at `/counter` (W2b-2) needs `sales.bill` and `sales.return` at the counter, goes only through `WebCounterReturns::exchange()` (`POST /counter/returns/exchange`), and is keyed by the note's UUID. The new bill's customer is the returned bill's, fetched with ID, name, GSTIN and state, never the phone. The return's refusals come under `return.`.
- Shifts (ADR 0042, S5-1 and S5-2):
  - Change shifts only through `App\Shifts\CounterShifts` (open, take over, move cash, close, approve, clear a bill). Its seven tables (`counter_shifts` through `cleared_bills`) are insert-only; a mistake is an opposite move or a recount, never an edit. One open shift per counter (`counter_shifts_one_open`); shift changes hold advisory lock class 7216 on the counter, and a document's save holds it shared through `shiftFor()`.
  - A bill, return or exchange at the web counter gets its shift only from `CounterShifts::shiftFor()`, inside the transaction, before numbering. With `shifts.required` on, only the holder of the open shift bills.
  - Expected totals come only from posted documents and cash moves (`ShiftTotals`); credit is shown, never counted. Blind counting keeps expected figures out of the page's props until the count is saved.
  - One Cash account (option A): the float and safe moves are notes, never posted. Only the close's difference posts, through `PostingService::postShiftDifference` to Cash short or over (`cash_short_over`), numbered in the `cash_diff_voucher` series and never reversed. Beyond `shifts.close_tolerance_paise` it waits for `shifts.approve`; the closer approves only when nobody else at the branch may (`PermissionHolders::at`), recorded as self-approved.
  - A cleared bill records its line count and total, never lines or a customer.
  - Pay-outs and pay-ins (S5-2): the owner's drawings and cash in (`shifts.owner_cash`, admin only) and petty expenses (`shifts.pay_expenses`) post only through `CounterShifts::pay()` and `PostingService::postShiftCashMove`, in the move's transaction, keyed by its UUID, as `cash_payment` / `cash_receipt` in the company's `CP` and `CR` series. Petty expenses go only to `shifts.petty_expense_accounts` (`PettyExpenseAccounts`: company level, up to 10, never an account the software posts to itself nor one in `NEVER_CASH`, such as Depreciation), at the amount paid, with no input tax credit. Undo only while the shift is open (`CounterShifts::undo`, reversing the voucher); the vouchers page never reverses them.
  - Cash limits: cash of ₹2,00,000 or more on one bill or exchange balance is refused at the web counter only through `App\Sales\CashReceiptLimit`, in the payment panel (which then opens with no mode chosen) and on save; a petty expense above ₹10,000 needs the second tick, never a refusal. A device's printed bill is never refused.
  - Income-tax sections (ADR 0044 D1, provisional until the CA confirms): cite one only through `App\Tax\IncomeTaxSections::cite()` (`citeIncomeTax` in `packages/ui`), by the transaction's day in India: the 1961 Act before 1 April 2026, the 2025 Act from it. Never write a section number in code or a translation; a sentence takes it as `:act`. A null number (s.40A(3), s.2(22)(e) under the 2025 Act) names the Act alone until confirmed. A Companies Act section always names its Act. The table changes with its cases in `tests/Fixtures/income-tax-sections.json`.
  - Shift reports come only from `App\Shifts\ShiftReport` (fixed queries; never a customer or lines). The X report needs `shifts.approve`, or with blind counting off the holder with `shifts.own`; the Z report, whoever opened, took over or closed it, and approvers (`CounterShifts::mayReport`). The Shifts page (`/shifts`, `can:viewShifts`) shows approvers every shift at the branch and anyone else their own.
- Bills in the back office (ADR 0043, S8):
  - Read bills and credit notes only through `App\Sales\BillList` (keyset on document date and ID, 50 a page, fixed queries) and `BillView`; check `sales.view` and `sales.reprint` at the document's branch or counter through `BillAccess`. Support views but never reprints (`sales.reprint` is excluded).
  - A document's kind is never stored: work it out from its lines' tax kinds, in SQL as `DocumentKind` does (`tests/Fixtures/document-kind.json`).
  - A credit note's GST kind comes only from `BillList::noteKind()` ("No GST to reduce" when nothing on it is taxable), and its filter matches it in SQL.
  - A list never redirects on a refused filter: it leaves the value out and shows the refusal under its field (`list.refused`).
  - The customer filter's lookup is a POST (`=` on phone or GSTIN); a list's URL carries only the party's ID.
  - Rule 48 marking only through `CopyMark` (`packages/ui`): "Original for recipient" only when `/counter` saves a tax invoice or invoice-cum-bill of supply (and on the bill page's "As it printed", by `BillView::printedOriginal()`); a reprint is a duplicate for the transporter (A4 or A5 only), triplicate for the supplier or a copy, never the original, with the "DUPLICATE / REPRINT · printed" band at the server's time. Record a copy through `BillCopies::record()` (audited) before the print dialog opens. At `/counter` (A1b-1, ADR 0047 §5) a saved document prints by itself only into a window in front with the keyboard (`mayPrintNow`), focus goes to "New bill" or "New return", and "Print again" asks first (`ReprintConfirm`, with the print count) and records a `copy` through `POST /counter/copies` (the saver only, at that counter) before it prints.
  - A new document saves the shop's details through `ShopDetails::columns()`; show them through `ShopDetails::of()`, which marks an older document's as today's.
- Imports (ADR 0033):
  - Change imports only through `App\Imports\Imports`: check, then confirm (the uploader only, within 24 hours), then `RunImport` saves 100 records a chunk. A new kind is an `ImportKind`, and it saves each record through that record's own service, never by inserting rows.
  - Imports only create, never update: a record already there is skipped, with the columns that differ.
  - A kind checks in the preview what its service would refuse, through the service's own public checks (such as `ItemService::packUnitRefusal()`), never a copy of them.
  - Read files only through `CsvFile` (CSV UTF-8, 1 MB, 2,000 lines). Never store the file, only its name, size and SHA-256.
  - The job takes IDs only. Audit entries hold names and counts, never a line's values; a record's own entry carries `import_id` through `AuditSource::during()`.
  - Support access never imports. `imports:prune` clears a parties or opening balances file's details 7 days after it finishes.
  - Opening entries (opening stock, party opening balances) are `StopsOnFailure` kinds: one voucher per branch or company, in parts of up to 500 lines, each with its entry ID fixed at the check, posted only through `OpeningStock` or `PostingService`. A refused part stops the import; Carry on posts it again, never twice. Adding to opening entries already there needs the uploader's tick (`acknowledge`). Refusals of party lines name no party.
- In-app notices go only through `App\Notices\Notices` into the tenant table `notices` (never Laravel's `notifications` table). Data holds names and counts, never a secret.

## Interface (ADR 0019)

- Every string a user can read is translated, in the same PR:
  - the front end uses `t('English text')`, or `tk()` for strings outside components; a string with a number goes through `tc()` (`trans_choice` format, `:count` in every form);
  - the server uses `__('English text')`;
  - add the Hindi to `lang/hi.json`, or to `lang/hi/*.php` for framework messages.
  - this includes `aria-label`, `title`, `placeholder`, `alt`, `sr-only` text and dialog titles;
  - write the Hindi by `docs/i18n/glossary.md`, which prefers everyday retail words (सप्लायर, प्राइस लिस्ट, एडजस्ट);
  - the English text is the key, so one word in two meanings shares one Hindi: give a meaning its own key when the Hindi doesn't fit ("Price basis", not "From"). A word in `tests/Fixtures/i18n/short-words.json` lists every file that uses it and its Hindi (`ShortWordsTest`); add a file only after checking the Hindi fits there;
  - every validated field has a name in `lang/en/validation.php` and `lang/hi/validation.php`, so no message shows a raw field name (`ValidationMessagesTest`);
  - units: the symbol after a number, the plural in a sentence (`DefaultMasters::shownSymbol`, `shownPlural`);
  - `TranslationsTest` enforces this. The Hindi should be reviewed by a native speaker before customers see it.
- Colours come from the tokens in `packages/ui/src/tokens.css`. `DesignTokensContrastTest` checks AA in light and dark: 4.5:1 for text, 3:1 for focus rings and field borders.
- Everything works from the keyboard: labelled controls, visible focus, `role="status"` for messages, and no `tabIndex={-1}` on controls.
- Form errors show by their fields, all at once (ADR 0028 amendment of 9 Dec 2026):
  - every form has `<FormErrors />` first (it reads its `<Form>`'s errors; pass `errors` otherwise). It lists each problem with a link to its field and moves focus to the first;
  - each field has its error under it: `FormField`, or `InputError` with the id `<control id>-error`. A control not found by its `name` gets `data-field="<key>"`;
  - no page-level error banners;
  - what a save wants checked (a warning, not a refusal) is flashed and shown with `SaveWarnings`, which scrolls to it and focuses it;
  - services refuse with `FieldErrors` (collected with `Refusals`), and controllers pass them on through `AttemptsChanges`.
- Destructive actions ask first in the page (`ConfirmAction`), never with a browser dialog. Whatever can be archived can be restored, audited, with the same rights.
- Front-end tests are Vitest in jsdom, with Inertia mocked by `resources/js/test/inertia.tsx`; axe checks the masters pages. Run `npm test` from the repository root.
  - Page tests live in `resources/js/test/pages/`, mirroring the page's path; never put a test (or any non-page file) under `resources/js/pages/`: every file there is built as a page.
  - CI fails unless every page has its own entry in the Vite manifest and no test is built (`scripts/check-vite-manifest.mjs`), and unless every page name the server renders has its file (`InertiaPagesTest`).
- Dates go only through `@/lib/dates` ("4 Dec 2026, 7:07 pm", never 4/12/2026; `DateFormatsTest`). Whole-rupee amounts are typed and shown with Indian grouping through `@/lib/money` and stored as paise.
- Shared components and tokens go in `packages/ui`.
- Fonts are self-hosted woff2 under `server/resources/fonts` (with their licence), declared with `@font-face`; never fetch fonts or other assets at build time. CI and the deploy package build assets with no network (`scripts/offline.sh`), and the CSP keeps `font-src 'self'`.

## Quality gates

- Pint, Larastan level 8 or higher, Pest, strict TypeScript, ESLint, `composer audit` and `npm audit`.
- Tests run in CI only for now, on `postgres:10.23-bullseye`, connected as the non-superuser runtime role (ADRs 0009, 0010). CI migrates once as the owner role. Tests use `DatabaseTransactions`, never `RefreshDatabase`.
- Run npm from the repository root (workspaces `server` and `packages/*`). Lint with ESLint, not Vite+ (ADR 0010). Run `npm run format` (Prettier) before pushing; CI checks it (ADR 0011).
- Tenants are invite-only (ADR 0012). Never re-enable Fortify registration.
- No N+1 queries: eager-load, and assert query counts in tests. The hosted database is in US East, so every query from India costs latency.
- Definition of done: brief §6.

## Layout

`/server` (Laravel 13), `/counter` (Tauri; Phase 2, start only when approved), `/packages/ui` (shared React UI), `/docs` (architecture, brief, decisions, runbooks), `/.github` (workflows, Dependabot).

Not in this milestone: the counter app, offline sync, GST e-invoicing, the DMS and the owner PWA.
