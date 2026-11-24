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
   - **GSTIN:** optional (unregistered businesses exist). Format checked, state code checked against the company's state, and unique within a tenant only. The check character is verified in the application (PR-10).
   - **Financial year:** exactly 1 April to 31 March, the statutory Indian year for GST and the Companies Act. Unique per company and start date, which also rules out overlaps.
10. **Migrations touching tenant rows.** Migrations run as the owner, which FORCE also binds. A data migration over tenant rows therefore either runs per tenant inside `TenantContext::run()`, or switches `NO FORCE` and back to `FORCE` inside the same migration, explained in its pull request.

## Validation V5: cost of row-level security

To be filled from the `RLS benchmark` workflow run in PR-04. The workflow compares 2 tenants × 500,000 rows with the policy against the same queries using a plain `WHERE tenant_id = …`, on PostgreSQL 10.23.

## Consequences

- Every new tenant table must be created with `TenantSchema::create()`. The architecture test names any table that isn't.
- Tests check isolation in the database itself, with raw SQL, as the runtime user: reads, writes, moving rows, foreign keys, unique keys, the owner bound by FORCE, the runtime user unable to switch row security off, exceptions, reconnects and queued jobs.
- Code that runs without a tenant (Super Admin, sign-in, invitations) sees no tenant rows. Support access (ADR 0004) works by entering the tenant through `TenantContext`.
- Upgrading to stancl/tenancy v4, which has its own PostgreSQL row-security integration, needs a new decision.
