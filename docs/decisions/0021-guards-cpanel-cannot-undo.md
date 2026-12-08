# 0021. Database guards that cPanel can't undo

- Status: Accepted
- Date: 2026-12-08
- Deciders: Nitin (product owner)
- Relates to: ADRs 0006, 0014, 0015, 0016, 0018, 0020

## Context

ADR 0016 found that cPanel grants ALL on every table to its per-database group role (`adaptiv1_pos`), and that the runtime user inherits it. `db:privileges:enforce` revokes this on every deploy, and `db:privileges:check --repair` ran hourly.

`laravel.log` on the host shows the re-grant runs **on a schedule**:
- drift was detected 14 times since 26 Nov, always at 01:00, 07:00 or 19:00 UTC;
- each repair removed 154 grants within a second;
- the drift included UPDATE, DELETE, TRUNCATE, REFERENCES and TRIGGER on `audit_log`, and TRUNCATE, REFERENCES and TRIGGER on every other table.

With an hourly check, each window could last up to about an hour, during which the runtime user could:
- `TRUNCATE` any table. TRUNCATE ignores row-level security, so that means every tenant's rows;
- `DELETE` rows that must never go;
- create a trigger, for example on `users`, running a function it created itself. PostgreSQL 10 lets PUBLIC create in the `public` schema (`=UC/postgres`), so a backdoor would outlive the grant.

The `audit_log` append-only trigger (ADR 0015) already held through these windows. The other tables had only grants, and grants are what cPanel rewrites.

## Decision

1. **Table-owner triggers** (`App\Database\TableGuards`). They belong to the owner role, and only the owner can remove them.
   - **`guard_truncate`** sits on every table in `public`. It's a statement-level `BEFORE TRUNCATE` trigger that raises `insufficient_privilege` unless `current_user` owns the table, read from `pg_class`, so it works under any role names.
   - **`guard_delete`** sits on the tables whose rows are never deleted: `users`, `tenants`, `memberships`, `roles`, `permissions`, `tenant_invitations`, `member_invitations`. It's a statement-level `BEFORE DELETE` trigger with the same rule. Being statement-level, it refuses even a DELETE that would match no rows.
   - New tables get the guards:
     - `TenantSchema::create` adds them itself;
     - a platform table's migration calls `TableGuards::protect()`;
     - `TableGuardsTest` and `db:privileges:check` name any table without them.
2. **`db:privileges:check` covers more**, at every deploy and every scheduled run. It now fails on:
   - any function in `public` owned by the runtime user or a role it inherits. Relations were already covered;
   - any relation (table, view, sequence, index) or function in `public` not owned by the owner role;
   - any trigger outside the allowlist pinned in `PrivilegeGuard::TRIGGERS`: name, function, and allowed tables;
   - any table missing `guard_truncate`, or `guard_delete` where it's required.
3. **`--repair`** still revokes the group role's grants. It now also **drops triggers outside the allowlist**: the owner owns every table, so it may. Each step is audited (`database.privileges.repaired`, with `grants_removed` and `triggers_dropped`). Objects the runtime user created stay flagged until someone removes them, because only their owner can.
4. **Every 5 minutes**, instead of hourly. The check is a handful of catalog queries. The triggers hold in between, so a window now exposes only what grants alone allow: SELECT on rows that row-level security already filters, and REFERENCES.
5. **Ask the host** to stop PostgreSQL grant synchronisation for `adaptiv1_pos`. In cPanel this is the "Synchronize Grants" behaviour, triggered by its scheduled maintenance. The runbook records the request. Production moves to managed PostgreSQL (ADR 0001), where nothing rewrites grants, but these guards stay: they cost nothing and defend against any future grant mistake.

## Consequences

- The runtime user can't truncate any table, or delete from the never-delete tables, whatever grants it holds.
- A new table without guards fails both CI and the deploy, before activation.
- A new trigger needs an entry in `PrivilegeGuard::TRIGGERS` in the same PR. Otherwise the scheduled repair drops it within 5 minutes.
- The owner can still truncate, for example in a future migration. That's deliberate: migrations run as the owner, and FORCE row-level security already binds it (ADR 0014).
