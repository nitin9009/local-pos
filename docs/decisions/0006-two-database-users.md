# 0006. Two database users: owner and runtime

- Status: Accepted (host check H4 done on 2026-11-24, see below)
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

## Host check H4 results (2026-11-24)

| Finding | Effect |
| --- | --- |
| Neither user is a superuser or has BYPASSRLS | Row security applies to both |
| cPanel created a group role `adaptiv1_pos` that **owns the database**, and made both `posapp` and `posown` inheriting members of it | `posapp` gets database-owner rights (see below). It is not a member of `posown`, so it gets no rights over tables `posown` owns |
| Schema `public` is owned by `postgres`, and PUBLIC has CREATE on it (the PostgreSQL 10 default) | Any user, `posapp` included, can create objects in `public` |
| No extensions are installed or available apart from `plpgsql` | `pg_trgm` and `pgcrypto` can't be used (CLAUDE.md fallbacks apply) |
| The server is shared with other hosting customers. Their databases also grant CONNECT to PUBLIC by default | Never connect to another database on this server |
| `pg_hba.conf` refuses logins to databases outside the account (`no pg_hba.conf entry` for `posapp` on another database of the account) | `posapp` can only reach `adaptiv1_pos` |
| `REVOKE CONNECT, TEMPORARY ON DATABASE adaptiv1_pos FROM PUBLIC` was run as `posown`, with Nitin's approval | Other users on the server lose default access. The POS users and the cPanel user still connect through `adaptiv1_pos`. Undo: `GRANT CONNECT, TEMPORARY ON DATABASE adaptiv1_pos TO PUBLIC` |

The decision stands. The audit log is protected, because tables belong to `posown` and `posapp` has no route to `posown`'s ownership rights.

**Remaining risk.** Through `adaptiv1_pos`, `posapp` still holds database-owner rights: creating schemas, and in theory dropping the database. It can't be removed on shared hosting. Dropping the database also needs a connection to another database, which `pg_hba.conf` refuses. Tested JetBackup restores cover what remains.

**Mitigations, written into CLAUDE.md:**

1. Migrations run as `posown` and never `SET ROLE adaptiv1_pos`, so every object belongs to `posown`.
2. The application's connection pins `search_path` to `public`. A schema named after `posapp` would otherwise come first and could shadow real tables.
3. Functions used by triggers and policies use schema-qualified names and set their own `search_path`.
4. An architecture test fails if `posapp` owns any object or holds UPDATE, DELETE or TRUNCATE on `audit_log`.
5. The production host must not repeat this layout. Owner and runtime roles there get no shared owning role.

If the two users are ever merged, the fallback is one user with FORCE row security, triggers that block UPDATE and DELETE, and the hash chain. That only **detects** tampering, so the Phase 1 exit criterion would have to be reworded.

## Consequences

- Every migration that creates a table must also set its grants. A migration helper does this, and an architecture test fails if the runtime user has rights it shouldn't.
- The deploy runs `migrate --database=<owner connection>`. The application's default connection is the runtime user.
- The shared `.env` holds two sets of database credentials.
