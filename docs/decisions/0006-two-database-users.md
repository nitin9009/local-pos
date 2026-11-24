# 0006. Two database users: owner and runtime

- Status: Accepted, pending host check H4
- Date: 2026-11-24
- Deciders: Nitin (product owner)
- Relates to: architecture.md §9, §14 (Phase 1 exit); build-brief.md §2, §6; ADR 0001

## Context

Architecture §9 says the application's database role has INSERT only on `audit_log`. The Phase 1 exit criterion says "audit log cannot be modified by the application role". The brief assumes a single cPanel database user that owns the tables, with `FORCE ROW LEVEL SECURITY` so that owners don't bypass policies.

FORCE stops an owner bypassing row-security **policies**. It doesn't remove ownership **powers**. A table owner can always grant itself UPDATE or DELETE again, disable or drop triggers, and alter or drop the table. With one user, "cannot modify the audit log" can't be enforced.

## Decision

1. Use two cPanel database users:

   | User | Used by | Rights |
   | --- | --- | --- |
   | `adaptiv1_posown` | `php artisan migrate` only (deploy and local) | Owns the schema and all tables |
   | `adaptiv1_posapp` | Web requests, queue workers, scheduler, tinker | SELECT, INSERT, UPDATE, DELETE on business tables; **SELECT and INSERT only** on `audit_log`; USAGE on sequences |

2. Grants are written in migrations: default privileges for new tables plus explicit grants. The audit-log migration revokes UPDATE, DELETE and TRUNCATE from the runtime user.
3. Row security stays ENABLED and FORCED on every tenant table, so isolation still holds if the two roles are ever merged.
4. Neither user may be a superuser, have BYPASSRLS, or be a member of a role that owns the tables.
5. CI mirrors this with `pos_owner` (migrations) and `pos_app` (tests). The `postgres` superuser is used only to create those two roles.
6. Brief §2's `adaptiv1_posapp` remains the runtime user, as created by Nitin. Nitin creates `adaptiv1_posown` in cPanel; credentials go only into the shared `.env` on the server and the local `.env`.

## Precondition

Host check H4 must show that cPanel doesn't grant these users membership of a common owning role, and that neither has superuser or BYPASSRLS. **If it does, work stops before PR-04** and this decision is revisited. The fallback is one user with FORCE row security, triggers blocking UPDATE and DELETE, and the hash chain. That only **detects** tampering, so the Phase 1 exit criterion would have to be reworded.

## Consequences

- Every migration that creates a table must also set its grants. A migration helper does this, and an architecture test fails if the runtime user has rights it shouldn't.
- The deploy runs `migrate --database=<owner connection>`. The application's default connection is the runtime user.
- The shared `.env` holds two sets of database credentials.
