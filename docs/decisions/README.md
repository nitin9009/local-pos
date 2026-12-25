# Architecture decision records

`docs/architecture.md` is the approved architecture and is read-only. Every decision that adds to it or departs from it is recorded here, one file per decision, named `NNNN-short-title.md`.

A record is never rewritten once accepted. To change a decision, add a new record that supersedes the old one, and set the old record's status to `Superseded by NNNN`.

## Index

| ADR | Title | Status |
| --- | --- | --- |
| [0001](0001-interim-cpanel-hosting.md) | Interim hosting on the cPanel shared host | Accepted |
| [0002](0002-standard-php-lifecycle-octane-safe.md) | Standard PHP request lifecycle, Octane-safe code | Accepted |
| [0003](0003-database-queue-cache-session.md) | Database driver for queue, cache and sessions; cron-driven workers | Accepted |
| [0004](0004-role-hierarchy.md) | Role hierarchy: six roles in four levels | Accepted |
| [0005](0005-milestone-1-scope.md) | Milestone 1 scope: features pulled forward, spikes deferred | Accepted |
| [0006](0006-two-database-users.md) | Two database users: owner and runtime | Accepted |
| [0007](0007-global-identity-tenant-memberships.md) | Global identity with tenant memberships on one domain | Accepted |
| [0008](0008-starter-kit-and-packages.md) | Laravel React starter kit; permissions built in-house | Accepted |
| [0009](0009-php-84-ci-only-tests.md) | PHP 8.4 everywhere; tests in CI only for now | Accepted |
| [0010](0010-starter-kit-toolchain-adjustments.md) | Starter kit toolchain adjustments | Accepted |
| [0011](0011-prettier-formatting.md) | Prettier for front-end formatting | Accepted |
| [0012](0012-invite-only-tenants.md) | Invite-only tenant sign-up | Accepted |
| [0013](0013-release-deployment.md) | Release deployment to the cPanel host | Accepted |
| [0014](0014-tenancy-and-row-level-security.md) | Tenancy and row-level security | Accepted |
| [0015](0015-audit-log-and-tenant-rights.md) | Append-only audit log, and the runtime user's rights on tenants | Accepted |
| [0016](0016-cpanel-group-role-privileges.md) | Guard against cPanel's per-database group role | Accepted |
| [0017](0017-authentication-and-session-baseline.md) | Authentication, session and HTTP security baseline | Accepted |
| [0018](0018-roles-permissions-and-user-lifecycle.md) | Roles, permissions and the user lifecycle | Accepted |
| [0019](0019-panel-shells-tenant-session-and-languages.md) | Panel shells, the tenant session and languages | Accepted |
| [0020](0020-invitations.md) | Invitations: owners of new businesses and members of existing ones | Accepted |
| [0021](0021-guards-cpanel-cannot-undo.md) | Database guards that cPanel can't undo | Accepted |
| [0022](0022-devices-and-counters.md) | Counters and devices: sign-up, approval, keys and tokens | Accepted |
| [0023](0023-cashier-pin.md) | Cashier PIN sign-in at a registered counter | Accepted |
| [0024](0024-support-access.md) | Super Admin support access | Accepted |
| [0025](0025-settings.md) | Settings: typed definitions, scoped values, one resolver | Accepted |
| [0026](0026-tax-and-unit-masters.md) | Tax and unit masters: GST states, units, dated tax rates, HSN/SAC and e-invoicing | Accepted |
| [0027](0027-optional-two-factor.md) | Two-factor sign-in is each user's choice, except for Super Admins | Accepted |
| [0028](0028-item-master.md) | Item master: items, variants, packs and barcodes | Accepted |
| [0029](0029-parties-and-personal-data.md) | Customers and suppliers, and their personal data | Accepted |
| [0030](0030-price-lists.md) | Price lists by customer group | Accepted |
| [0031](0031-accounting-and-posting.md) | Accounts, financial years and the Posting Service | Accepted |
| [0032](0032-stock-ledger.md) | The stock ledger and opening stock | Accepted |
| [0033](0033-imports.md) | Importing items, customers and suppliers from CSV files | Accepted |
| [0034](0034-ci-minutes.md) | Fewer GitHub Actions minutes, the same checks | Accepted |
| [0035](0035-web-counter.md) | A web counter, online only, in the back office; W1 settles the counter kind, the preview, the key map and the receipt; no billing without a GSTIN, and the document named by its lines (Rules 46, 46A, 49) | Accepted |
| [0036](0036-sales-invoice-tax.md) | Sales invoices: how tax and totals are worked out | Accepted |
| [0037](0037-device-issued-numbers.md) | Device-issued invoice numbers: record, quarantine, one device per counter, handover (amended 24 Dec 2026: a last number in each open year, across a year end) | Accepted |
| [0038](0038-sync-pull.md) | Sync API: what a counter pulls; the cursor, overlap window, revocations, full resync | Accepted |
| [0039](0039-sync-push.md) | Sync API: what a counter pushes; bills stored and numbered on receipt, posting behind `BillPoster` (deviation from architecture §8 step 3), the quarantine, where a counter resends from | Accepted |
| [0040](0040-posting-a-sale.md) | Posting a sale: payments by mode (stored per invoice, adding up exactly), sales by rate and supply, output tax, the cost from Stock at weighted average; never refused for a locked period, a missing cost or a credit limit, only flagged; stock coming in below zero corrects the cost of sales (amends ADR 0032) | Accepted |
| [0041](0041-returns-and-credit-notes.md) | Returns and credit notes: shares by running total, the invoice's own tax, place of supply and rounding; the s.34(2) cutoff and the annual return's date; bill of supply returns and the ITC reversal proviso (provisional); refunds by mode and return limits; stock back at the sale's cost; exchanges through Exchange adjustments | Accepted (parts provisional) |
| [0042](0042-shifts.md) | Shifts at the counter: insert-only shifts, handovers, safe moves, counts, closes and approvals; billing only in a shift the user holds (setting); expected totals from posted documents only; one Cash account, only the difference posts (Cash short or over); blind count, tolerance and approval, self-approval only as the sole approver; cleared bills | Accepted |
| [0043](0043-bills-in-the-back-office.md) | Bills and credit notes in the back office: lists per branch with filters, review flags and keyset pages; rights `sales.view` and `sales.reprint` by branch or counter, support never reprints; the customer filter by POST; Rule 48 marking of the original at the counter and of every reprint, copies counted in the audit log; the shop's details saved on each document | Accepted (marking provisional) |
| [0044](0044-posting-counter-app-bills.md) | Posting the counter app's bills as printed (amends 0039 §1): entry format version 1; holds for figures that don't add up, unknown items, no open year, a refused customer or the old format, decided by an Admin; figures beyond `sync.figures_tolerance_paise` posted and flagged `figures_differ`; cash of ₹2,00,000 or more flagged; `cashier_id` on invoices and credit notes; a rejected bill's number counted as cancelled; the staging test device. Amended 24 Dec 2026 (S7b-2): credit notes and exchanges posted as printed, waiting while their bill waits, held while it is held or if it was rejected or less is left, GST not reduced after the cutoff (flagged), an exchange as one entry. Amended again 24 Dec 2026 (S7b-3a): shift entries v1 (open, handover, safe moves, cleared bills, close), a close recorded at once and settled once its bills have posted or been decided (`device_shift_settlements`, `expected_differs`), one open shift per counter and device, no back-office moves on a device's shift | Accepted (CA question 14 open) |
| [0045](0045-companies-and-branches-page.md) | Adding companies and branches: a page behind `companies.view`; a company added with `companies.manage` for the whole business through `CompanyService::create`, its state from its GSTIN, one company per GSTIN, never in 96 or 97, the books beginning on the first day of the current financial year by default; a branch with `branches.manage` at its company, with its main godown; nothing changed or archived there. Amended 24 Dec 2026: the name on a document is its own company's (`business.display_name` company only), and a company with a GSTIN is added with its address | Accepted |
| [0046](0046-counter-app-shell-tauri.md) | The counter app's shell (TDR-6): Tauri 2, with Electron as the fallback, from the C0 spike; printing, the local database, keys and sync in Rust, the UI from `packages/ui`, commands as the only bridge, signed updates; the shop's default printer kept, deliberate audited reprints, lost keys covered by prompt pushing and a server-held backup, the crates approved on two conditions, the scan gap setting, "Rs." on receipts, a budget per part of name search | Provisional (until the reference-PC measurements) |
| [0047](0047-counter-app-shell-and-key-escrow.md) | The counter app's shell (A1): "Local POS Counter", `com.adaptiveenterprisesolutions.localpos.counter` for the app, its data folder and keys; one app per Windows user; commands named twice, `core:default` only, a strict CSP; logs redacted by field name and by shape, with a test; the print service (the default printer kept, no print without the focused window and a deliberate action, "DUPLICATE / REPRINT" audited, on `/counter` too); the unpushed-bills setting (default 24 hours) with a quiet 1-hour indicator; the offline key escrow (the host holds only the public key), its runbook and threat model; name search budgets per part (provisional); the scan gap setting; Rust and cargo-deny in CI; WebView2 by the bundled online bootstrapper | Accepted (budgets provisional) |

## Template

```markdown
# NNNN. Title

- Status: Proposed | Accepted | Superseded by NNNN
- Date: YYYY-MM-DD
- Deciders: Nitin (product owner)
- Relates to: architecture.md §…, build-brief.md §…

## Context

What forces the decision: facts, constraints, and the part of the architecture it touches.

## Decision

What we will do, stated plainly.

## Consequences

What becomes easier, what becomes harder, what must now be done, and when to revisit.
```
