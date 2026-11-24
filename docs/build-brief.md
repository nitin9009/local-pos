# Build brief: Local POS (Retail POS for Indian retailers)

You are the lead engineer building a multi-tenant Retail POS and accounting product. I (Nitin) am a senior Laravel developer and the product owner. Work with me as a peer: show your plan, explain decisions in plain language, and ask before anything irreversible.

## 1. Source of truth

1. Read `docs/architecture.md` in full before planning. It is the approved architecture and feature specification ("Retail POS Architecture & Features", 16 sections: features with priorities and phases, process flow, requirements, technology decision records TDR-1 to TDR-13, data architecture, offline sync, security and compliance, integrations, DMS, infrastructure, delivery plan, risks, references).
2. This brief adds the **interim hosting profile**, the **role hierarchy**, the **configurability rules** and the **deployment pipeline**. Where this brief and the doc differ, this brief wins for the interim period, and you record the difference as an ADR in `docs/decisions/`.
3. Do not change an architecture decision silently. If you think a decision in the doc is wrong, stop and explain why, with evidence, and wait for my answer.
4. Treat `docs/architecture.md` as read-only. Decisions and deviations go in `docs/decisions/NNNN-title.md` (ADR format: context, decision, consequences).

## 2. Verified environment facts (checked on 24 Nov 2026)

Interim hosting until the product is complete. Do not assume anything beyond this list; verify it instead.

| Item | Fact |
| --- | --- |
| Hosting | Shared cPanel hosting, CloudLinux, LiteSpeed web server. Account user `adaptiv1`, server `s1376.use1.mysecurecloudhost.com` (US East region) |
| Domain | `https://pos.adaptiveenterprisesolutions.com` (HTTPS works). Current document root `/home/adaptiv1/pos.adaptiveenterprisesolutions.com` (empty) |
| PHP | CLI default PHP 8.5.13. PHP 8.0 to 8.6 are available through cPanel "Select PHP Version". Extensions present: `pdo_pgsql`, `pgsql`, `intl`, `bcmath`, `gd`, `zip`. The `redis` PHP extension is **not** loaded |
| Tools on server | Composer 2.8.12, git 2.56. **No Node.js**, so front-end assets must be built in CI, never on the server |
| PostgreSQL | **Version 10.23**, listening on `127.0.0.200:5432`, which is local to the server only. Database `adaptiv1_pos` exists. App user `adaptiv1_posapp` is created by Nitin (credentials are never given to you in chat) |
| Resource limits | 2 GB RAM, 30 entry processes, 100 processes. **No long-running processes**: no Laravel Octane, no Horizon supervisor, no Docker, no WebSockets server on this host |
| Also available | SSH and web Terminal, cPanel Git Version Control, Cron Jobs, a per-account Redis feature (unverified for PHP use), JetBackup |
| Repository | `github.com/nitin9009/local-pos` (private), default branch `main` |
| Laravel support | Laravel 13 requires PHP 8.3 or later and supports PostgreSQL 10.0 or later (Laravel docs) |

Consequences you must design for:

- **PostgreSQL 10 compatibility.** Every migration and raw query must run on PostgreSQL 10.23. Do not use generated columns (PG 12), covering indexes with `INCLUDE` (PG 11), stored procedures with `CREATE PROCEDURE` (PG 11), `MERGE` (PG 15) or `NULLS NOT DISTINCT` (PG 15). Row-level security, declarative partitioning, `numeric`, `jsonb` and deferred constraint triggers are available. PostgreSQL 10 is past end of life: this host is for development and staging only, and production moves to a supported PostgreSQL in an Indian region (NFR-9 in the doc). Keep the code portable to newer versions.
- **Interim runtime profile** (selected purely by `.env`, no code changes to switch later):
  - Web: standard PHP request lifecycle under LiteSpeed. Still write Octane-safe code (no request state in static properties or singletons), because the target profile uses Octane (TDR-1).
  - Queue: `database` driver. Workers run from the scheduler: `queue:work --stop-when-empty --max-time=50`, every minute, `withoutOverlapping()`.
  - Cache and sessions: `database` driver for now; Redis plus Horizon in the target profile (TDR-10).
  - Scheduler: one cPanel cron entry running `php artisan schedule:run` every minute.
- **Assets** are built by GitHub Actions and shipped in the release artifact.

## 3. Role hierarchy

Access follows a strict hierarchy. A user can only manage users and roles **below** their own level and can only grant permissions they hold themselves.

| Level | Role | Scope | Can do (defaults; all editable except Super Admin) |
| --- | --- | --- | --- |
| 1 | Super Admin | Platform (us) | Manage tenants, subscription plans, module toggles per plan, global masters (state codes, HSN library, default GST rates), integration settings, system health. Read tenant data only through time-limited, reason-logged **support access** that the tenant Admin can see |
| 2 | Admin | Tenant (business owner) | Companies and GSTINs, branches, counters and devices, users and roles in the tenant, all settings, all reports, financial-year lock |
| 3 | Manager | Branch(es) | Approve discounts, returns and voids beyond cashier limits; purchases; stock; shift close approval; branch reports |
| 3 | Accountant | Company | Vouchers, ledgers, bank reconciliation, GST returns data, period close if granted. No counter billing by default |
| 3 | Inventory staff | Branch(es) | Items, goods receipts, stock transfers, stock audit |
| 4 | Cashier (end user) | Assigned counter | Billing, payments, returns within limits, own shift. Nothing else is visible |

Rules:

- Admins can create **custom roles** from a permission catalogue and scope them to company or branch. The catalogue is defined in code (seeded from config), never typed into the database by hand.
- Authorisation runs on every route, API endpoint, Inertia page and queued job, through policies and permission checks. Hidden buttons are not security.
- Limits are part of the role, not hard-coded: maximum discount %, bill edit window, return limit, cost and margin visibility, report access.
- I read "end user" as the counter cashier. Customers are not system users in the first phases. Confirm this with me in your plan.

## 4. Everything configurable from the back office

Nothing a business would reasonably want to change is hard-coded. Settings live in a typed settings layer with three levels: platform defaults (Super Admin), tenant or company overrides (Admin), branch or counter overrides where meaningful. Each setting has a type, default, validation, scope, the permission needed to change it, and an audit trail.

Configurable at minimum: business profile and logo; GSTIN and state; invoice series per counter and their format (CGST Rule 46 limits are validated); invoice, receipt and label templates (thermal 58 mm and 80 mm, A4, A5); tax rate master with effective dates; units and conversions; payment modes; rounding rules; discount and return limits per role; language (Hindi and English); feature toggles per tenant from the plan; printer settings; reorder rules; notification templates and channels; e-invoice threshold (a setting, not code).

## 5. Simplicity for the user

The product must be usable by a cashier on day one and set up by a shop owner without help.

- Counter: keyboard-first and scanner-first, search box always focused, a bill completed in three moves (scan, pay, print), large touch targets, plain words, no accounting jargon.
- Back office: a setup wizard (business, GSTIN, invoice format, printer test, first items) with sensible defaults; Excel import for items and parties; plain-language labels with the accounting term beside them for accountants; global search (Ctrl+K); helpful empty states.
- Every screen in Hindi and English, switchable per user.
- Show only what the current role can use. A cashier never sees settings or reports.
- Professional UI: React + TypeScript + Tailwind with an accessible component library (shadcn/ui on Radix is acceptable); one design token set; light and dark themes; WCAG 2.1 AA contrast and full keyboard navigation; consistent tables, forms, validation messages and toasts.

## 6. Standards, security and definition of done

Follow these standards. A task is done only when its checklist passes.

- **Security baseline: OWASP ASVS 4.0 Level 2 and the OWASP Top 10.**
  - Tenant isolation through PostgreSQL row-level security with `FORCE ROW LEVEL SECURITY` on every tenant table, because the single cPanel database user owns the tables and owners otherwise bypass policies. Set the tenant on the connection per request. Automated cross-tenant tests try to read and write another tenant's rows on every CI run.
  - Passwords at least 12 characters with breached-password checks (`Password::uncompromised()`); TOTP two-factor authentication required for Super Admin, Admin and Accountant; login rate limiting and lockout; idle session timeout; secure, HttpOnly, SameSite cookies.
  - Cashier PIN login only on a registered device. Each counter, PWA and connector gets its own revocable Sanctum token.
  - Security headers: CSP, HSTS, `X-Content-Type-Options`, `Referrer-Policy`, `Permissions-Policy`, frame denial.
  - Integration credentials encrypted at application level. Secrets only in `.env`, never committed; `.env.example` holds placeholders only.
  - Append-only audit log with a hash chain (doc section 9); no hard deletes of posted documents; cancellation by reversing entries.
  - `DB::prohibitDestructiveCommands()` is enabled for every environment that points at the hosted database.
  - Card data is never stored. Personal data follows the DPDP Act, 2023 (access, correction and deletion).
- **Accounting correctness:** money in integer paise, rates and quantities in `numeric`; every posting balanced and checked at commit by a deferred constraint trigger; tax resolved by document date; GST invoice numbering per CGST Rule 46.
- **Code quality:** Laravel Pint (PSR-12), Larastan at level 8 or higher, strict TypeScript and ESLint, Pest tests. The Posting Service, tax engine, numbering and tenancy have unit and feature tests covering edge cases (rounding, reversals, period lock, cross-tenant access).
- **Process:** Conventional Commits; small branches merged through pull requests; CI green before merge; `CHANGELOG.md`; ADRs for decisions.
- **Dependencies:** pin versions; `composer audit` and `npm audit` in CI; Dependabot enabled; ask me before adding any package not named in the doc or this brief.

## 7. Repository layout

```
/server        Laravel 13 app (API, back office, Super Admin) — deployed to the host
/counter       Tauri 2 counter app (Phase 2, start only when I approve)
/packages/ui   Shared React + TypeScript components and tokens (back office, counter, PWA)
/docs          architecture.md (read-only), decisions/, runbooks/
/.github       workflows (ci.yml, deploy.yml), dependabot.yml
CLAUDE.md      Short standing rules for future sessions, which you write first
```

Use a modular monolith inside `/server` with domain modules (Tenancy, Identity, Settings, Catalog, Billing, Inventory, Accounting, Tax, Sync, Integrations, Reporting, Platform), as in TDR-13.

## 8. Local development and the hosted database

The hosted PostgreSQL only listens on the server's internal address, so local development reaches it through an **SSH tunnel**:

```
ssh -N -L 5433:127.0.0.200:5432 -p <SSH_PORT> adaptiv1@s1376.use1.mysecurecloudhost.com
```

Local `.env`: `DB_CONNECTION=pgsql`, `DB_HOST=127.0.0.1`, `DB_PORT=5433`, `DB_DATABASE=adaptiv1_pos`, `DB_USERNAME=adaptiv1_posapp`; I fill the password myself. Write `docs/runbooks/local-dev.md` with these steps and a one-command tunnel script.

Rules:

- The hosted database is shared between my local machine and the staging site. Never run `migrate:fresh`, `db:wipe`, `migrate:reset` or seeders that truncate against it.
- Tests never touch the hosted database. Pest runs against a local PostgreSQL 10 in Docker (`postgres:10`) and the same image in CI, so PostgreSQL 10 compatibility is tested on every run.
- If the tunnel turns out to be blocked by the host, tell me, and switch local development to the Docker PostgreSQL until it is solved.
- The server is in US East, so each query from India adds network latency. Keep query counts low (eager loading, no N+1; Larastan and a query counter in tests).

## 9. Deployment pipeline (GitHub → cPanel)

Build zero-downtime release deployments driven by GitHub Actions:

1. `ci.yml` runs on every push and pull request: Composer install, Pint check, Larastan, Pest with a `postgres:10` service, `npm ci`, type check, lint, Vite build, `composer audit`, `npm audit`.
2. `deploy.yml` runs on push to `main` after CI passes, and on manual dispatch:
   - Build production assets and `composer install --no-dev --optimize-autoloader`. Set Composer's `config.platform.php` to the PHP version the site runs on the server.
   - Package a release and upload it over SSH (rsync or scp) to `/home/adaptiv1/apps/local-pos/releases/<git-sha>`.
   - Link the shared `.env` and `storage` from `/home/adaptiv1/apps/local-pos/shared/`.
   - Run `php artisan migrate --force`, then `optimize`.
   - Switch the `current` symlink atomically.
   - Run a health check against `https://pos.adaptiveenterprisesolutions.com/up`; roll back the symlink automatically if it fails.
   - Keep the last 5 releases. Provide a manual `rollback` workflow.
3. Secrets are referenced by name only: `DEPLOY_HOST`, `DEPLOY_PORT`, `DEPLOY_USER`, `DEPLOY_SSH_KEY`, `DEPLOY_KNOWN_HOSTS`. I add their values in GitHub. Never ask me to paste a secret into the chat, never print secrets in logs, and mask everything sensitive.
4. Server setup I will do in cPanel when you tell me the paths are ready:
   - Point the subdomain's document root to `/home/adaptiv1/apps/local-pos/current/public`.
   - Add the cron entry `* * * * * cd /home/adaptiv1/apps/local-pos/current && php artisan schedule:run >> /dev/null 2>&1`. Confirm the PHP CLI path first.
   - Set the site's PHP version to 8.3 or later with `pdo_pgsql` enabled.
   - Enable Force HTTPS.
5. Write `docs/runbooks/deploy.md` covering first-time setup, deploy, rollback, rotating the deploy key, and restoring from backup.

## 10. How we work

1. **Start in plan mode.** Read `docs/architecture.md` and this brief. Do not write code yet.
2. Give me, in this order:
   - a short summary of what you will build first and why;
   - the list of Phase 0 validations (doc section 14) you can run now versus those that need me (SSH port, tunnel test, PHP web version, GSP sandbox, printers);
   - a Phase 1 task breakdown in small, reviewable pull requests, each with its exit criteria;
   - your questions for me, at most 10, most important first.
3. Wait for my approval, then implement one pull request at a time. After each one, report what changed, the test results and anything I must do in cPanel or GitHub.
4. Never take irreversible actions on hosted resources without asking: dropping or truncating tables, changing the database user, deleting releases, or force-pushing `main`.
5. If something in the environment differs from section 2, stop and tell me rather than working around it.

## 11. First milestone: foundation (doc Phase 0 and Phase 1)

Scope:

- Monorepo skeleton, `CLAUDE.md`, CI and deploy workflows, and the first successful deploy of a "hello" release with a health check.
- Tenancy (stancl/tenancy v3 single-database mode) plus PostgreSQL RLS with `FORCE`, and cross-tenant tests.
- Identity: authentication, 2FA, device registration, the role hierarchy and permission catalogue, custom roles, hierarchy enforcement, support access for Super Admin.
- Settings framework (section 4) with the setup wizard skeleton.
- Masters: items and variants, units, HSN, tax rates with effective dates, parties, price lists.
- Posting Service with the accounting ledger and stock ledger, deferred balance check, financial-year lock.
- Append-only audit log with a hash chain.
- Super Admin and Admin panel shells with navigation, theming, Hindi and English.

Exit criteria (doc section 14, Phase 1): cross-tenant tests pass; every posted document balances; the application role cannot modify the audit log; CI is green on PostgreSQL 10; a deploy to `pos.adaptiveenterprisesolutions.com` succeeds and rolls back cleanly.

The counter application (Tauri), offline sync, GST e-invoicing, the DMS and the owner PWA come in later phases, in the order of doc section 14. Do not start them in this milestone.
