# 0014. Tenancy and row-level security

- Status: Accepted
- Date: 2026-11-24
- Deciders: Nitin (product owner)
- Relates to: architecture.md TDR-3, §7, §9, NFR-4; build-brief.md §6; ADRs 0002, 0006, 0007

## Context

TDR-3 chose one shared database with a `tenant_id` column, stancl/tenancy v3 in single-database mode, and PostgreSQL row-level security written in our own migrations. Brief §6 requires `FORCE ROW LEVEL SECURITY`, the tenant set on the connection per request, and cross-tenant tests on every CI run. ADR 0006 separates the owner and runtime database users; ADR 0007 keeps identity global.

Reading stancl/tenancy v3.10.1 showed four things that shape this design:

1. `Tenant::run()` restores the previous tenant only if the callback returns normally. It has no `finally`, so an exception leaves the process running as that tenant.
2. Its auto-discovered service provider registers multi-database commands. `tenants:migrate-fresh` calls `db:wipe`, and `tenants:rollback` calls `migrate:rollback`.
3. It also loads an unauthenticated `/tenancy/assets/{path}` route that serves tenant storage files.
4. Its global scope only filters while tenancy is initialised. Outside a tenant context, Eloquent applies no tenant filter at all.

## Decision

1. **stancl/tenancy ^3.10, not auto-discovered.**
   - It's listed under `dont-discover` in `composer.json`. `App\Providers\TenancyServiceProvider` registers only what we use: the `Tenancy` singleton, the bootstrappers, UUIDv7 tenant IDs, and the listeners that run the bootstrappers.
   - The multi-database commands and the asset route therefore don't exist in this application.
2. **One way to switch tenants: `App\Tenancy\TenantContext`.**
   - `run()` restores the previous context in a `finally` block. `App\Models\Tenant::run()` is overridden to use it.
   - The `EndTenancy` middleware ends the context after every request, so an Octane worker never carries a tenant into the next request (ADR 0002).
3. **The database tenant is the session setting `app.tenant_id`.**
   - `PostgresTenantBootstrapper` sets it on every open connection when tenancy starts, and clears it when tenancy ends.
   - `ConfigurePostgresSession` sets it on every new connection, so a reconnect keeps the tenant.
   - Policies compare `tenant_id` with `(NULLIF(pg_catalog.current_setting('app.tenant_id', true), ''))::uuid`. An empty or missing setting gives NULL, which matches no row: no tenant means no reads and no writes.
   - The setting follows transaction rules: set inside a transaction that rolls back, it reverts. That fails closed.
4. **There is no bypass.** Any database session can set a custom setting, so a "bypass row security" flag would let the runtime user read every tenant. Platform tables (`tenants`, and the identity tables of ADR 0007) simply have no row-level security.
5. **Policies on every tenant table.**
   - Row-level security is `ENABLE`d and `FORCE`d. FORCE also binds the owner (ADR 0006).
   - A **RESTRICTIVE** policy, `tenant_isolation`, applies to every command, with both `USING` and `WITH CHECK`.
   - A **PERMISSIVE** policy, `tenant_rows`, is `true`.
   - Restrictive policies are always ANDed, so policies added later (by role, by branch) can narrow access but never widen it beyond the tenant.
6. **Schema rules, enforced by `App\Database\TenantSchema` and an architecture test:**
   - `tenant_id` is NOT NULL and references `tenants`.
   - Every tenant table has a unique `(tenant_id, id)` key.
   - Foreign keys between tenant tables are composite, `(tenant_id, x_id) → (tenant_id, id)`. PostgreSQL checks foreign keys without row-level security, so a plain key would let one tenant reference another's rows.
   - Every unique key starts with `tenant_id`. A cross-tenant unique key would reveal, through its error, that another tenant holds a value (a GSTIN, a code).
7. **Queues.** `QueueTenancyBootstrapper` writes the tenant ID into each job's payload. The worker starts that tenant before the job runs and ends it afterwards; a job queued without a tenant runs without one.
8. **Cache and files.**
   - `CacheTenancyBootstrapper` isn't used, because it needs cache tags and the database cache store (ADR 0003) has none. Tenant-specific cache keys must include the tenant ID.
   - Per-tenant file storage is added when the first tenant files exist.
9. **First tenant tables:** `companies`, `branches`, `godowns` and `financial_years`. The database also enforces:
   - **GSTIN** (Nitin, 24 Nov 2026):
     - **Optional**, because unregistered businesses exist.
     - When present: the 15-character format is checked, its first two digits must equal the company's state code, and it is unique within a tenant only. The model stores it trimmed and in upper case, and the database rejects anything else. The check character is verified in the application (PR-10).
     - **For the billing PRs, not enforced here:** a company without a GSTIN can only issue a bill of supply or cash memo, with no GST, e-invoice, e-way bill or returns. Registration is effective-dated: invoices issued before it keep their type. This PR only stores the current GSTIN; registration history comes with billing.
   - **Financial year** (Nitin, 24 Nov 2026):
     - Exactly **1 April to 31 March**: Income Tax, GST and the Companies Act s.2(41).
     - Unique per company and start date, which also rules out overlaps.
     - `books_begin_on`, NOT NULL: the first date books are kept for in the year, for a business that starts mid-year. A `BEFORE INSERT` trigger defaults it to `starts_on`, because a column default can't refer to another column. A check keeps it within the year.
     - **Postings dated before `books_begin_on` are rejected.** `FinancialYear::acceptsPostingsOn()` is the rule, and the Posting Service (PR-13b, ADR 0031) enforces it, with the company's `books_locked_through`.
     - **Out of scope:** the s.2(41) exceptions, namely a first year ending on the following 31 March (longer than twelve months), and a Tribunal-approved different year for a company with a foreign holding or subsidiary. If a customer needs one, a future migration relaxes the April–March check for that case.
10. **Migrations touching tenant rows.** Migrations run as the owner, which FORCE also binds. A data migration over tenant rows therefore either runs per tenant inside `TenantContext::run()`, or switches `NO FORCE` and back to `FORCE` inside the same migration, explained in its pull request.

## Validation V5: cost of row-level security

Measured with the `RLS benchmark` workflow (`.github/ci/rls-benchmark-*.sql`) on PostgreSQL 10.23, on a GitHub runner, on 24 Nov 2026. Each query ran 25 times against a table with the tenant policy and against an identical table without it, filtered by a plain `WHERE tenant_id = …`. The figures are medians, and indicative only.

**First run: the policy expression without a sub-select.** 2 tenants × 500,000 rows:

| Query | With RLS | Plain | Difference |
| --- | --- | --- | --- |
| Count of one tenant's rows | 408 ms | 82 ms | +398 % |
| Sum over one tenant | 416 ms | 88 ms | +371 % |
| Name prefix search | 405 ms | 0.44 ms | about ×900 |

PostgreSQL re-evaluated the stable `NULLIF(current_setting(…))::uuid` for every row and couldn't use it as an index condition. **Fix:** the expression is wrapped in a scalar sub-select, `tenant_id = (SELECT …)`. That makes it an InitPlan, evaluated once per query, which shows in the plans as `Index Cond: (tenant_id = $0)`. `TenantTablesTest` requires the sub-select.

**With the fix:**

| Scenario | Query | With RLS | Plain | Difference |
| --- | --- | --- | --- | --- |
| 2 tenants × 500k (worst case) | Count of one tenant's rows | 79.4 ms | 81.0 ms | −2 % |
| | Lookup by primary key | 0.091 ms | 0.060 ms | +52 % (0.03 ms) |
| | Exact name (`=`) | 0.102 ms | 0.088 ms | +16 % |
| | Name prefix search (`LIKE`) | 78.4 ms | 0.41 ms | about ×190 |
| | Sum over one tenant | 86.2 ms | 85.7 ms | +1 % |
| 100 tenants × 10k (realistic) | Count of one tenant's rows | 0.945 ms | 0.935 ms | +1 % |
| | Lookup by primary key | 0.060 ms | 0.053 ms | +13 % |
| | Exact name (`=`) | 0.106 ms | 0.094 ms | +13 % |
| | Name prefix search (`LIKE`) | 1.24 ms | 0.17 ms | about ×7 |
| | Sum over one tenant | 1.20 ms | 1.12 ms | +7 % |

**What the plans show.**
- Under row-level security, PostgreSQL only uses a query's condition as an index condition when its operator is LEAKPROOF; otherwise it could leak other tenants' rows.
- On PostgreSQL 10:
  - **leakproof, so indexable:** `=` on `uuid`, `text` and `char`; `<`, `>=` on `date`, `timestamptz`, `int4` and `int8`;
  - **not leakproof:** `LIKE` / `ILIKE`, `<` / `>` on `text`, `<` on `numeric`, and full-text `@@`.
- A `LIKE` search therefore uses the tenant index and then filters that tenant's rows. Its cost grows with the size of one tenant, not the whole table: about 1 ms for 10,000 rows.

**Query rule (CLAUDE.md):**
- On tenant tables, filter with equality (IDs, codes, barcodes, GSTIN), date or timestamp ranges, and integer ranges: these use indexes. Money as integer paise (TDR-4) is indexable; `numeric` ranges aren't.
- Text search (`LIKE`, `ILIKE`) scans the tenant's rows. That's acceptable at tens of thousands of rows per tenant. For a tenant table that can grow far beyond that, design an equality-based lookup or a dedicated search structure instead of relying on it.

**Conclusion.** With the sub-select, row-level security costs a few percent on every indexable query, well inside NFR-3. The `LIKE` limit is recorded above and doesn't block Phase 1.

## Consequences

- Every new tenant table must be created with `TenantSchema::create()`. The architecture test names any table that isn't.
- Tests check isolation in the database itself, with raw SQL, as the runtime user: reads, writes, moving rows, foreign keys, unique keys, the owner bound by FORCE, the runtime user unable to switch row security off, exceptions, reconnects and queued jobs.
- Code that runs without a tenant (Super Admin, sign-in, invitations) sees no tenant rows. Support access (ADR 0004) works by entering the tenant through `TenantContext`.
- Upgrading to stancl/tenancy v4, which has its own PostgreSQL row-security integration, needs a new decision.
