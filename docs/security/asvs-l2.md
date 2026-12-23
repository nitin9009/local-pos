# OWASP ASVS 4.0.3, Level 2: coverage

The security baseline is OWASP ASVS 4.0 Level 2 (brief §6). This file maps the requirements to the code and tests that meet them, and to the PRs that will cover the rest. Update it with every security-relevant PR.

Status: **Met** (with evidence), **Partial**, **Planned** (PR named), **N/A**.

## V2 Authentication

| ASVS | Requirement | Status | Evidence |
| --- | --- | --- | --- |
| 2.1.1 | Passwords of at least 12 characters | Met | `AppServiceProvider` `Password::defaults()`; `PasswordPolicyTest` |
| 2.1.2 | Passwords of 64 characters or more allowed, at most 128 | Met | `Password::max(128)`; `PasswordPolicyTest` |
| 2.1.4 | Any printable Unicode, including spaces | Met | No character restrictions |
| 2.1.7 | Checked against breached passwords | Met | `->uncompromised()` (HIBP k-anonymity); `PasswordPolicyTest`, `CreateSuperAdminCommandTest` |
| 2.1.9 | No composition rules | Met | `PasswordPolicyTest` "no special characters" |
| 2.1.12 | Masked password entry with an option to show it | Met | Starter-kit `PasswordInput` |
| 2.2.1 | Anti-automation against credential stuffing and brute force | Met | `FortifyServiceProvider` limits; `LoginThrottleTest` |
| 2.2.2 | Weak authenticators (SMS, email) not the only factor | Met | TOTP only |
| 2.2.3 | User notified of changes to authentication details | Planned | PR-10 (notification templates); changes are audited now |
| 2.4.1 | Passwords stored with an adaptive, salted hash | Met | Laravel `hashed` cast (bcrypt) |
| 2.5.2 | No password hints or security questions | Met | None exist |
| 2.5.4 | No shared or default accounts | Met | First Super Admin created by the CLI with an individual password |
| 2.5.6 | Password reset by a time-limited token | Met | Fortify / Laravel password broker (60-minute tokens) |
| 2.3.1 / 2.5.1 | Activation and invitation secrets: random, time-limited, single use, stored hashed | Met | Invitations: 48-character random token kept only as SHA-256, signed link, 72-hour expiry, locked and cleared on acceptance, bound to the invited email (`OwnerInvitationTest`, `MemberInvitationTest`, ADR 0020) |
| 2.3.1 / 2.5.1 (devices) | Device sign-up codes: random, short-lived, single use, stored hashed | Met | 8 characters (about 40 bits), 15 minutes, used up atomically, kept only as an HMAC under the application key and read only through owner-owned functions, rate-limited per IP and overall; then an Admin approves by typing the start of the key code shown on the device (`DeviceApiTest`, `DevicesPageTest`, ADR 0022) |
| 2.1 / 2.4 (cashier PIN) | Short PINs only where compensated: a registered device, lockout, peppered hash | Met | 6–8 digits with a denylist (runs, repeats, dates, common PINs, branch code, last 3); bcrypt over hex HMAC-SHA256 under a versioned `.env` pepper, bound to the membership; 5 wrong in a row lock 5 minutes doubling to 60, Admin unlock audited; 10 failures pause the device; same answer and timing for every refusal (`CounterSignInTest`, `PinHasherTest`, `PinPolicyTest`, ADR 0023) |
| 2.7–2.8 | Time-based one-time passwords | Met | Fortify TOTP with confirmation; `TwoFactorRequirementTest` |
| 2.8.3 | Brute-force protection on the second factor | Met | Fortify `two-factor` limiter (5 a minute) |
| 2.5.x / 3.7.1 | Recovery codes protected like credentials | Met | Shown once, right after setup or regeneration, never fetched or rendered on load; regenerating needs a password confirmation from the last 5 minutes; "regenerated" and "shown" audited (`RecoveryCodesTest`, ADR 0017 amendment) |
| — | Two-factor required for Super Admin | Met | `RequireTwoFactor`, which also refuses turning it off; `TwoFactorRequirementTest` |
| — | Two-factor required for Admin and Accountant | Deviation (configurable) | Each user's choice by default (ADR 0027, replacing brief §6). A business can require it with `security.require_two_factor`; the owner is bound once theirs is confirmed (`BusinessTwoFactorTest`) |

## V3 Session management

| ASVS | Requirement | Status | Evidence |
| --- | --- | --- | --- |
| 3.2.1 | New session token at authentication | Met | Fortify regenerates the session at sign-in; switching business regenerates it too (`TenantSelectionTest`, ADR 0019) |
| 3.2.3 | Tokens only in cookies, not URLs | Met | Database sessions, cookie only |
| 3.3.1 | Sign-out invalidates the session | Met | Fortify sign-out invalidates and regenerates the token |
| 3.3.2 | Re-authentication after idle time (30 min) and an absolute limit (12 h) | Met | `SESSION_LIFETIME=30`; `EnforceAbsoluteSessionLifetime`; `SessionSecurityTest` |
| — | A deactivated user loses access at once | Met | `UserAdministration` deletes their session rows; `EnsureUserIsActive` ends any other session at its next request; sign-in refused with the generic error (`UserAdministrationTest`, ADR 0018) |
| 3.4.1 | `Secure` cookie attribute | Met (staging/production) | `SESSION_SECURE_COOKIE=true` (deploy runbook) |
| 3.4.2 | `HttpOnly` cookie attribute | Met | `SessionSecurityTest` |
| 3.4.3 | `SameSite` cookie attribute | Met | `SameSite=Lax`; `SessionSecurityTest` |
| 3.4.4 | `__Host-` cookie prefix | Met (staging/production) | `SESSION_COOKIE=__Host-local_pos_session` (deploy runbook) |
| 3.5.1 | Users can revoke sessions and tokens | Met (devices) | Revoking a device deletes its tokens in the same transaction; its next request is refused (`DeviceApiTest`, `DevicesPageTest`, ADR 0022) |
| 3.5.2 / 3.5.3 | Static API secrets avoided; tokens resist tampering | Met (devices) | Device tokens last an hour and are issued only for a challenge signed with the device's non-exportable ECDSA P-256 key; one-use 60-second nonces bound to tenant and device; tokens stored as SHA-256 (ADR 0022) |
| 3.7.1 | Re-authentication before sensitive changes | Met | Fortify password confirmation before two-factor changes; `RequirePassword` before anonymising a party, after the refusals that need no password (owner only, no balance), so a password is never asked for in vain (`PartiesTest`) |
| — | No "remember me" that outlasts the session limits | Met | `IgnoreRememberMe`; `SessionSecurityTest` |

## V4 Access control

| ASVS | Requirement | Status | Evidence |
| --- | --- | --- | --- |
| 4.1.1 | Access rules enforced on the server | Met | `Gate::before` answers every catalogue permission from the user's roles in the current tenant (ADR 0018); `RouteAuthorizationTest` fails on any route that isn't public, self-service or behind `can:` |
| 4.1.2 | Attributes used by access control can't be changed by users | Met | `is_super_admin`, membership status, owner flag and `system_key` are never mass-assignable; roles and memberships change only through `RoleService` and `MembershipService` (`HierarchyTest`) |
| — | Granting access by invitation follows the same rules as assigning a role | Met | Invitations are checked with `Hierarchy::assertCanAssign` when sent and again when accepted; a deactivated inviter's invitations stop working (`MemberInvitationTest`) |
| — | Role and membership changes are authorised on the server, with reasons | Met | People page and role editor act only through `MembershipService` and `RoleService` (Hierarchy); controls hidden where not allowed but checked again; refusals translated (`PeopleTest`, `RoleEditorTest`, `HierarchyTest`) |
| 4.1.3 | Least privilege | Met | Users grant only permissions they hold, where they hold them, and limits no wider than theirs; Super Admins hold no tenant permission by status (`HierarchyTest`, `TenantAccessTest`); business-wide masters (units, tax rates) change only with a role for the whole business (`MasterAccess`, ADR 0026); an item's prices, tax and HSN code change, and items are archived or restored, only with `items.manage` for the whole business (restoring any master needs the rights archiving does, and is audited), while adding needs it anywhere; cost is neither sent nor accepted without the role's cost visibility limit (`ItemAccess`, ADR 0028, `ItemMasterTest`, `ItemPagesTest`); a company's accounts change only with `accounts.manage` there, and only Admins lock or unlock its books, whatever a role stores (`AccountingAccess`, ADR 0031, `ChartOfAccountsTest`, `FinancialYearsTest`); vouchers are posted and reversed only with `vouchers.post` / `vouchers.reverse` at the company, and never in support mode, even with an approved elevation (`PostingService`, `PostingTest`); ledgers and the trial balance need `accounts.view` at the company, and a party's ledger offers only the companies where the user holds it (`LedgersTest`); opening stock is entered only with `stock.adjust` at the branch, a rate is accepted and values are shown only with the role's cost visibility limit, and support mode never enters it (`StockAccess`, ADR 0032, `OpeningStockTest`); stock on hand and stock ledgers are read only with `stock.view` at the branch, other branches are not found, and values only with the cost visibility limit (`StockLedger`, `StockReadsTest`); stock is adjusted (written off or found) only with `stock.adjust` at the branch, a rate is typed only where neither the stock nor the saved cost values the line and only with the cost visibility limit, the reason is kept SELECT and INSERT only, and support mode never adjusts; a write-off below zero is refused without "I know, write it off anyway" only for users with `stock.view` there, so the refusal never tells anyone else how much stock there is, and the value of stock below zero is sent only with both `stock.view` and the cost visibility limit; the adjustments list needs `stock.view` at the branch (`StockAdjustments`, `StockAdjustmentsTest`); e-invoicing turnover is declared only with `taxes.manage` for the company (`EInvoicingTest`); a manage key implies only its own view key (`ManageIncludesViewTest`); the HSN/SAC library is loaded only as the owner role, read-only to the runtime user; database privileges pinned (ADR 0016), repaired within a minute of cPanel's twice-daily re-grant, and every write the matrix withholds refused by a table-owner trigger meanwhile, never by a missing grant alone (`guard_update`, `guard_insert`, `guard_delete`, `guard_truncate`; ADR 0021 amendment of 19 Dec 2026, `TableGuardsTest`) |
| — | Privileged support access is approved, bounded and recorded | Met | Super Admin support access (ADR 0024): the business owner approves each request after a password confirmation; entering and asking for write access need a password and TOTP step-up within 5 minutes; read-only (`*.view`, `reports.*`, never exports or `support.*`) unless a separate write elevation from an allowlist is approved; the database session is READ ONLY as a backstop; every request recorded in the business's chain first; time-limited, ended by the business or expired automatically; one open request per business and 3 a day (`SupportAccessTest`, `SupportPermissionsTest`) |
| — | Counter sync sends only what billing needs, revocations first, under cursors that can't be forged | Met | `GET /api/v1/sync/pull` needs the `sync` device ability. Each pull starts with the full list of cashiers who may sign in, with PIN versions, so a removed role or a PIN reset revokes the offline check on the counter's next pull. Never cost, margin, or a customer's email or address. Cursors are AES-256-GCM under an HKDF key derived from `APP_KEY` for this purpose alone, bound to the device, business and sync epoch; anything else gets `full_resync`. Rows are read under row-level security (`SyncPullTest`, ADR 0038) |
| — | A counter has one approved device at a time; a replacement waits for an Admin's handover | Met | Approving a second device for a counter is refused under the counter's row lock; after a revoke, the replacement is approved only once an Admin (`devices.handover`, Admin only) has recorded the old PC's last printed numbers or confirmed none are missing, audited as `device.handed_over` (ADR 0037, `DeviceNumbersTest`) |
| — | What a counter pushes is proven, can't be replayed or altered, and is never silently dropped | Met | `POST /api/v1/sync/push` (ADR 0039): batches are signed with the device's key over the whole body (tenant, device, sequence numbers, every entry's content) and checked before parsing; an unproven batch gets one answer whatever the cause. Body capped at 1 MiB and 200 entries; rate-limited per IP and per device; body and signature never logged. A sequence number resent with other content refuses the batch, marks the device as needing attention, is audited and noticed. A revoked device is heard only by its signature, for 90 days, and everything it sends is held. What can't be applied is held for an Admin (`devices.handover`) to accept or reject, audited; a rejected number is marked cancelled. Tests: `SyncPushTest`, `PushBatchTest`. |
| — | Business settings change only with the setting's permission at the level changed, and are audited | Met | `SettingsService` checks each definition's permission against the company, branch or counter (tenant-wide for the business, Super Admin for platform defaults) and writes old and new values to the audit chain in the same transaction; settings never hold secrets (`SettingsTest`, ADR 0025) |
| — | The web counter bills only where the user may, and support never bills | Met | `/counter` and its lookups, customer search, preview, save and UPI QR are behind `can:sales.bill`, and each request checks the counter named in it: a web counter, not archived, covered by the user's roles (`WebCounters::mayBill`); a device counter or another counter answers 403. Discounts are limited by the user's own limit there, worked out on the server (`InvoiceBuilder`). A save is built, its payments checked, numbered and posted on the server in one transaction (`WebCounterSales`, W2a), refusing whatever the preview refuses; the bill's UUID returns the first invoice only to the same user at the same counter. JSON calls carry the XSRF token and are rate-limited. The customer search matches a whole phone number or GSTIN only (`=`, at most 10 results), so it can't list customers, and masks the phone for roles without `parties.manage` (W2a-2). Support access can never hold a `sales.` permission (`SupportPermissions`). Tests: `WebCounterTest`. |
| 4.1.5 | Access control fails securely | Met | No tenant, no membership, a deactivated user or membership, an archived role or a retired permission all deny (`TenantAccessTest`) |
| 4.2.1 | Protection against insecure direct object references | Partial | Row-level security across tenants; the session's business is re-checked on every request and only the user's own can be chosen (`TenantSelectionTest`, `TenantDirectoryTest`); permission checks against a company or branch (`TenantAccessTest`), also for each branch or company named in an opening stock or opening balances file, checked when the file is checked and again as each voucher posts (`OpeningImportsTest`); per-record policies arrive with the first editable tenant pages (PR-07b onwards) |
| — | Sensitive data not exposed to the client beyond need | Met | Pages receive a minimal user object, never the model (`TenantSelectionTest`); the tenant directory is unreadable by the runtime user (ADR 0019) |
| — | Every control has an accessible name | Met | ESLint `local/no-icon-only-control` fails CI on icon-only buttons and links; `AccessibleNamesTest`; labels translated (`TranslationsTest`) |
| 4.3.1 | Administrative interfaces use multi-factor authentication | Partly met | Platform administration: met, since Super Admins must use two-factor sign-in and can't turn it off (`TwoFactorRequirementTest`). A business's own Admins choose for themselves unless the business turns on `security.require_two_factor` (ADR 0027 amendment). Owners and Admins without it see a suggestion, and the Tenants page shows each owner's status. The default is an accepted deviation, to revisit before customer data arrives |

## V7 Error handling and logging

| ASVS | Requirement | Status | Evidence |
| --- | --- | --- | --- |
| 7.1.1 | No credentials or session tokens in logs | Met | `AuthenticationAuditTest` (no password in entries) |
| 7.1.2 | No sensitive personal data in logs | Met | Every log channel is tapped with `PersonalDataProcessor` (ADR 0029 §5): personal keys, phone numbers and email addresses are redacted, and an exception is logged as its class, redacted message, file and trace. Database errors never carry their bound values (`mask_bindings_in_exception_messages`), and PostgreSQL's DETAIL values are stripped. The audit log records phone, email, address and a person's name by field name only. `PersonalDataLoggingTest`, `PartiesTest` |
| 7.1.3 | Security events logged (sign-in success and failure, lockouts) | Met | `AuthenticationAuditor`; `AuthenticationAuditTest`, `LoginThrottleTest` |
| 7.2.2 | Access control failures logged | Partly met | In support mode, every refused request is recorded as `support.denied` (method, route, permission; never the body) in the business's chain (ADR 0024 amendment, `SupportAccessTest`). Refusals of a business's own users are not yet logged |
| 7.3.1–7.3.3 | Logs protected from change | Met | Append-only, hash-chained audit log (ADR 0015). Issued GST document numbers are also immutable: no UPDATE or DELETE for the runtime user, plus table-owner triggers that hold while cPanel re-grants (ADR 0025 amendment). Posted vouchers and their lines likewise: SELECT and INSERT only, a trigger refusing UPDATE for everyone, and `guard_delete` (ADR 0031 amendment, `PostingTest`). Stock moves too (ADR 0032, `OpeningStockTest`). Numbers a counter's device printed are recorded, never refused or rewritten: a clash goes to an insert-only quarantine with an Admin notice and an audit entry, and series only move forward (`document_series_fixed`; ADR 0037, `DeviceNumbersTest`). Each privilege drift window is recorded in the platform audit chain with its times and the rights by kind (`db:privileges:history`, ADR 0021 amendment of 19 Dec 2026) |
| 7.4.1 | Generic error message for unexpected errors | Met | `APP_DEBUG=false` in staging and production. 403, 404 and 419 are a translated page of the app (`App\Http\ErrorPage`), with their status codes and no detail of the refusal; API and JSON requests keep JSON; anything else (500) stays Laravel's plain page. Unknown addresses reach it through the `not-found` fallback route, which needs no permission (`RouteAccess::PUBLIC`) |

## V8 Data protection, V9 Communications

| ASVS | Requirement | Status | Evidence |
| --- | --- | --- | --- |
| 8.3.4 | Personal data identified and protected | Partly met | Customers' and suppliers' contact details are identified (`Party::PERSONAL`, ADR 0029 §5): kept out of logs, flashed input and queue payloads; masked to roles without `parties.manage`; anonymised for good by the owner, after confirming the password. A notice about a customer (a sale over their credit limit) stores their ID only, and the Notices page looks the name up when shown. An opening balances import keeps no phone with its lines, names no party in its refusals, and its lines are cleared 7 days after it finishes, as a parties file’s are (ADR 0033, amendment of 20 Dec 2026). Why staff IP addresses and user agents are in the audit log, and for how long, is in the ADR 0015 amendment of 11 Dec 2026. The rest of DPDP handling (notices, retention, export) is planned (architecture §9) |
| 9.1.1 | TLS for all client connections | Met | Force HTTPS (cPanel), HSTS, `upgrade-insecure-requests` |

## V11 Business logic

| ASVS | Requirement | Status | Evidence |
| --- | --- | --- | --- |
| 11.1.2–11.1.3 | Business limits enforced on the server | Met | The books, in the service and again in the database (ADR 0031 amendment): every voucher balances at commit, failing closed without a tenant; nothing is posted on a locked day or before the books begin; a party only on customer and supplier lines; a voucher reversed once at most (`PostingTest`); every voucher's stock moves are worth what it moves the Stock account by, checked at commit with row-level security and failing closed without a tenant, a move's godown is in its company and its item is goods, and journals can't touch the Stock account (ADR 0032, `OpeningStockTest`); every company's trial balance is checked nightly by `books:check`, which logs a difference by ID only, as it does stock left with a value at nil quantity (`StockAdjustmentsTest`); a sales invoice's payments add up to its total exactly and a credit payment names the bill's own party, checked by the store and again at commit, and payments and review flags are insert-only (ADR 0040, `SalePostingTest`); a sale is posted only by the user or device that issued it, never reversed, and never by support access (`SalePostingTest`); a credit note never returns more than was sold over all its invoice's notes, refunds exactly its total, and an exchange's two halves match, checked by the service and again at commit; the service also keeps a note in its invoice's company, credit refunds to the bill's party, each mode within what the bill took unless `sales.approve`, and the note within the role's return limit; credit notes are insert-only (ADR 0041, `SalesReturnsTest`), and fails at CRITICAL if a business isn't on the database session (`LedgersTest`, run as the runtime role under FORCE row-level security; `SchedulerTest`) |
| 11.1.6 | No time-of-check to time-of-use races in business logic | Met | Posting holds the company row, its accounts and its parties `FOR SHARE`, so the books can't be locked, an account archived or a party anonymised between the check and the commit, and anonymising checks the party's balance under its row lock (`LedgersTest`); the idempotency key (company, document, post or reverse) is unique, so a document sent twice posts once (`PostingTest`, `VouchersPageTest`) |

## V12 Files and resources

| ASVS | Requirement | Status | Evidence |
| --- | --- | --- | --- |
| 12.1.1 | Refuse files larger than needed | Met | Imports take 1 MB and 2,000 lines at most, checked by validation and by `CsvFile` (ADR 0033; `CsvFileTest`) |
| 12.1.2 | Check compressed files before they are opened | Met | Imports never unpack anything: a workbook (a zip) is refused by its first bytes, with how to save CSV UTF-8 (`CsvFileTest`) |
| 12.2.1 | Accept only files of the expected type | Met | Imports read only CSV UTF-8. A workbook, UTF-16, invalid UTF-8, and semicolons or tabs between columns are each refused with a reason, as are unknown columns (`CsvFileTest`) |
| 12.3.1 | Never use a file name a user gives as a path | Met | An uploaded file is read in memory and never stored. Only its base name (up to 255 characters) is kept, for display (`Imports::upload`) |
| 12.4.1 | Keep uploaded files outside the web root | Met | Not stored at all: only the name, size and SHA-256 are kept (ADR 0033) |
| 12.4.2 | Scan uploaded files | N/A | Imports keep only the values read from a CSV file, through the same checks as the forms; nothing uploaded is ever served |

## V14 Configuration

| ASVS | Requirement | Status | Evidence |
| --- | --- | --- | --- |
| 14.2.1 | Components up to date, vulnerability-checked | Met | `composer audit` and `npm audit` in CI; Dependabot |
| 14.3.2 | Debug modes off in production | Met | `APP_DEBUG=false` (deploy runbook) |
| 14.4.1 | Content-Type with a safe charset | Met | Laravel responses |
| 14.4.3 | Content-Security-Policy | Met | `SecurityHeaders`, script nonce; `font-src 'self'` only, fonts self-hosted (ADR 0019 amendment); `SecurityHeadersTest` |
| 14.4.4 | `X-Content-Type-Options: nosniff` | Met | `SecurityHeadersTest` |
| 14.4.5 | Strict-Transport-Security | Met | HTTPS only; `SecurityHeadersTest` |
| 14.4.6 | Referrer-Policy | Met | `SecurityHeadersTest` |
| 14.4.7 | Framing denied | Met | `X-Frame-Options: DENY`, `frame-ancestors 'none'` |
| 14.5.3 | CORS: no wildcard origins | Met | No CORS headers sent |
