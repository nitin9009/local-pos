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

## Amendment, 8 December 2026: the repair must not undo a newer release

**What happened.** After Deploy #45 (12:44–12:45 UTC), `db:privileges:check` failed on the host: `table einvoice_coverage_withdrawals has no guard_delete trigger`. Its CRITICAL "drift remains after repair" repeated every 5 minutes from 12:46. The runtime user has no DELETE on that table, so nothing was exposed.

**Why.** The scheduler runs the repair from `current`. `prepare` migrates first, and the switch comes about a minute later, so in between `current` is still the previous release. That release's repair saw `guard_delete` on a table missing from its own `NEVER_DELETE`, took it for a trigger outside the allowlist, and dropped it. The new release could only report the missing guard, because the repair had no way to put it back. CI didn't catch this: it migrates from scratch and checks with one release's code, and that passed. A rollback causes the same race: the old code runs against the newer schema indefinitely.

**Decision.**

1. **`--repair` installs missing guards** (`TableGuards::installMissing()`, as the owner). Guards only refuse, so adding one is always safe, whichever release adds it.
2. **`--repair` never drops a trigger while the database has migrations the running release lacks** (`PrivilegeGuard::migrationsUnknownToThisRelease()`). It logs a warning and still reports the triggers, and the CRITICAL line says the code is older than the schema.
3. **The CRITICAL line names the fix** (`fix` in its context): the command and the migration that reinstall missing guards.
4. **The migration `2026_12_14_100000_reinstall_missing_guards`** reinstalls them on deploy, as the owner.
5. **`activate` and `rollback` run the live release's `db:privileges:check --repair` straight after the switch**, warning only. The health gate still decides.
6. **CI runs `main`'s repair against the branch's schema,** as the host's cron would between `prepare` and `activate`, and then the branch's own check must pass. CI also drops a guard and checks that the repair reinstalls it.

**Consequences.**

- Point 2 protects a deploy only once the release being replaced has it, so from the deploy after this one. Until then, points 1, 4 and 5 put a dropped guard back within the same deploy.
- A PR that adds a trigger fails CI if `main`'s repair would drop it. That is the deploy race, caught before merge.
- After a rollback, the CRITICAL repeats every 5 minutes until the newer release is live again. That is deliberate: a rollback is a state to resolve, not to forget.

## Amendment, 19 December 2026: every minute, a record of each window, and guards for UPDATE and INSERT

**What happened.** `laravel.log` on the host has 132 "Database privilege drift" CRITICAL lines since 8 Dec, mostly at 06:20 and 18:20 UTC, sometimes between 00:00 and 00:30. Each is followed by "Database privilege drift repaired" with `grants_removed: 441`, no guard installed and no trigger dropped. The re-grant is now ALL on every table: DELETE, TRUNCATE, REFERENCES and TRIGGER came back on every table (for example `account_groups`), and so did UPDATE and INSERT where the matrix withholds them. The repair works, and `guard_truncate` and `guard_delete` held in between.

**What the re-grant exposed.** Several tables were kept insert-only or read-only by their missing grants alone, so during a window the runtime user could have:

- **updated** `device_enrolments`, `pin_peppers`, `turnover_declarations`, `einvoice_coverage` and `einvoice_coverage_withdrawals`;
- **inserted into or updated** `tenants`, `gst_states`, `uqc_codes`, `hsn_codes`, `migrations` and `user_tenant_directory`;
- **deleted** from `migrations` and `user_tenant_directory`, the two tables the runtime user may not write that had no `guard_delete`.

The books (`vouchers`, `voucher_lines`, `stock_moves`, `stock_adjustments`), `document_numbers` and both audit logs were safe: their own BEFORE UPDATE triggers refuse everyone, the owner included.

**Decision.**

1. **Repair every minute** instead of every 5 minutes. When nothing has changed, the check is a few catalog queries and one cache write.
2. **Record each window.** Every detection records:
   - `clean_at`, the last clean check; the cPanel job ran after it;
   - `detected_at` and `repaired_at`, in UTC;
   - the rights that came back by kind, with the number of tables for each (`{"DELETE": <tables>, "TRIGGER": <tables>, …}`), not every table;
   - any other problem in full.

   The record goes into the platform audit entries `database.privileges.drift` and `database.privileges.repaired`, and the log line. `php artisan db:privileges:history` lists the windows for the host, from the audit chain, which outlives the rotating log.
3. **CRITICAL only for something new.** A repaired drift whose kinds of right all appear in the last 20 repairs is a known recurrence and logs one WARNING, "Database privilege drift repaired (known recurrence)". Three cases still log CRITICAL:
   - a new kind of right ("… a new kind of right", naming it);
   - any problem other than a right gained, such as an unknown trigger, an owner or a missing guard, even when the repair fixed it;
   - a drift the repair can't fix, or a failed repair.

   Without `--repair` (the deploy), drift stays CRITICAL and fails as before.
4. **New guards that cPanel can't undo**, owned by the table owner, statement-level, refusing anyone but the owner, like `guard_truncate`:
   - `guard_update` on `TableGuards::NEVER_UPDATE` (the five insert-only tables above) and `TableGuards::OWNER_WRITES`;
   - `guard_insert` on `OWNER_WRITES` (`migrations`, `tenants`, `user_tenant_directory`, `gst_states`, `uqc_codes`, `hsn_codes`);
   - `guard_delete` now also on `OWNER_WRITES`.

   The owner writes those tables by migration, by `hsn:import`, or through SECURITY DEFINER functions and triggers it owns, so nothing the application does changes. `TableGuardsTest` derives from the matrix that every INSERT, UPDATE or DELETE it withholds has a BEFORE trigger that refuses it, and proves the refusals under a full re-grant.
5. **The TRIGGER privilege can't undo a trigger.** On PostgreSQL, TRIGGER only lets a role create a trigger. Disabling, dropping or renaming a trigger, disabling row-level security, and replacing or renaming a trigger function all need the owner. `session_replication_role` needs a superuser, and `CREATE OR REPLACE TRIGGER` doesn't exist before PostgreSQL 14. `TableGuardsTest` checks each refusal with TRIGGER granted. A trigger the runtime user creates is flagged and dropped by the next repair, now within a minute. A function it creates stays flagged, CRITICAL, until someone removes it.

**Consequences.**

- The rights a window still exposes are SELECT and REFERENCES; a trigger created in a window lasts until the next repair, within a minute. SELECT on tenant tables stays filtered by row-level security. Three tables have no row-level security and no SELECT for the runtime user. None of them holds a secret:
  - `device_enrolments`: code hashes and IDs;
  - `user_tenant_directory`: user and tenant IDs;
  - `migrations`: migration names.
- The CRITICAL lines stop for the twice-daily recurrence once it has been repaired with this release: the first drift after the deploy has no earlier record of its kinds and logs CRITICAL once.
- `migrations` refuses writes from anyone but the owner. Deploys and CI migrate as the owner (ADR 0006), so nothing changes.
- The host is asked which job re-grants at 06:20 and 18:20 UTC, and whether it can skip the application's runtime user (runbook `deploy.md`).
