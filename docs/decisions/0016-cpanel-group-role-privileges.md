# 0016. Guard against cPanel's per-database group role

- Status: Accepted
- Date: 2026-11-26
- Deciders: Nitin (product owner)
- Relates to: ADRs 0006, 0013, 0014, 0015; architecture.md §9, NFR-4

## Context

Nitin checked the hosted database after PR-05 (deploy #8) and found a privilege hole that CI couldn't see:

- **Every database user belongs to a group role.** cPanel makes every database user an inheriting member of a group role named after the database (`adaptiv1_pos`), which also holds the database's CONNECT (H4).
- **cPanel grants that role everything.** On the hosted database, `adaptiv1_pos=arwdDxt` (granted, as far as PostgreSQL records it, by the owner) appeared on `branches`, `cache`, `cache_locks`, `companies`, `failed_jobs`, `financial_years`, `godowns`, `job_batches`, `jobs`, `migrations`, `password_reset_tokens`, `sessions`, `tenants` and `users`.
- **The grants are re-applied over time.** They were missing only on the two audit tables created that day, so cPanel evidently re-grants from time to time, or on "Synchronize Grants".
- **The runtime user's effective rights are therefore far wider than the pinned matrix.** `has_table_privilege('adaptiv1_posapp', 'tenants', …)` returned SELECT, INSERT, UPDATE, DELETE and TRUNCATE.
- **`TRUNCATE` ignores row-level security.** One statement by the runtime user could empty every tenant's companies, or the tenants table itself.

CI didn't see it because CI's group role had never been granted anything. `RuntimePrivilegesTest` used the right function, but against a database that didn't reproduce cPanel.

## Decision

1. **`php artisan db:privileges:enforce`** runs as the owner. It revokes every grant the group role holds on tables, sequences and functions in `public`: `REVOKE ALL ON ALL TABLES / SEQUENCES / FUNCTIONS IN SCHEMA public`.
   - It doesn't touch database-level rights, so CONNECT stays.
   - It's idempotent, and it records what it removed in the platform audit log.
   - The role name comes from `DB_CPANEL_GROUP_ROLE`, which defaults to `DB_DATABASE`. Empty disables it, and a role that doesn't exist is a no-op, as on managed PostgreSQL.
   - It refuses to treat the owner, the runtime user, `postgres` or `public` as the group.
2. **`php artisan db:privileges:check`** compares the runtime user's **effective** privileges, inherited ones included, with one pinned matrix in `App\Database\Privileges\PrivilegeGuard`. It uses `has_table_privilege(role, …)`, `has_sequence_privilege` and `has_function_privilege` for:
   - **tables:** SELECT, INSERT, UPDATE and DELETE by default; `tenants` SELECT; the audit tables SELECT and INSERT; `migrations` nothing; TRUNCATE, REFERENCES and TRIGGER never;
   - **sequences:** USAGE and SELECT; `migrations_id_seq` nothing;
   - **ownership:** no relation in `public` may be owned by the runtime user or by any role it inherits;
   - **roles:** the runtime user is neither superuser nor BYPASSRLS;
   - **functions:** the tenant functions are executable, and no `SECURITY DEFINER` function is executable by PUBLIC.

   On drift it logs CRITICAL, writes a `database.privileges.drift` entry to the platform audit log, and exits 1.
3. **Every deploy** runs `migrate`, then `enforce`, then `check` in `prepare`. **A failed check stops the release before it is activated** (deploy runbook, ADR 0013).
4. **Every hour** the scheduler runs `db:privileges:check --repair`. On drift it alerts as above, then runs the revoke, checks again, and audits `database.privileges.repaired` or `database.privileges.repair_incomplete`; an incomplete repair exits 1 and logs CRITICAL. The repair isn't in the original request. It's here so that a cPanel re-grant doesn't leave TRUNCATE open for up to an hour, and it's a single flag to drop if only alerting is wanted.
5. **CI reproduces cPanel.**
   - The CI group role is named after the database (`local_pos_test`) and owns it, and both users are inheriting members.
   - After migrations, `postgres` grants it ALL on every table, sequence and function.
   - CI then asserts that `db:privileges:check` **fails**, `db:privileges:enforce` fixes it, and `check` **passes**, before the tests run.
6. **`RuntimePrivilegesTest`:**
   - checks the effective matrix through the same guard, and pins the matrix itself;
   - asserts that the runtime user really is an inheriting member of the group role;
   - proves detection and revoke against a live re-grant, inside a rolled-back owner transaction.

## Consequences

- There's still a window between a cPanel re-grant and the next hourly check or deploy. Asking the host to stop granting the group role would close it, and is worth asking.
- Production on managed PostgreSQL won't have this role. The guard stays anyway: `check` protects against any other source of extra rights, and `enforce` is a no-op.
- Any table or sequence that needs non-default rights must be added to the matrix deliberately. The tests and every deploy enforce it.
- Rights are only ever revoked from the group role, never from the runtime user. If the runtime user gains direct grants, `check` fails, the deploy stops, and a person decides.
