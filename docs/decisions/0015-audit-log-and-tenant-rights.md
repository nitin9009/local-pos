# 0015. Append-only audit log, and the runtime user's rights on tenants

- Status: Accepted
- Date: 2026-11-25
- Deciders: Nitin (product owner)
- Relates to: architecture.md §9, NFR-5, GST-02, ADM-02; build-brief.md §6; ADRs 0006, 0012, 0014

## Context

Architecture §9 and brief §6 require:
- an audit log of every creation, change and cancellation in the books, with user, device and time, that can't be switched off (Companies Act audit trail, CGST Rule 56(15));
- INSERT-only rights for the application;
- a hash chain that reveals tampering.

PostgreSQL 10 has no `sha256()`, and no extensions are available (host check H4).

Before this PR, `adaptiv1_posapp` had SELECT, INSERT, UPDATE and DELETE on `tenants`, from the default privileges in the first migration. Any runtime code, or anyone holding the runtime credentials, could create, rename, suspend or delete a tenant without leaving a trace (Nitin's review of PR-04, 25 Nov 2026).

## Decision

### Rights on `tenants`

1. **The runtime user has SELECT only** on `tenants`. INSERT, UPDATE, DELETE and TRUNCATE are revoked.
2. Tenants are written only through two owner-owned functions:
   - `public.platform_create_tenant(id, name, data)` always creates an **active** tenant;
   - `public.platform_update_tenant(id, name, status, data)` changes only those columns.

   Both are `SECURITY DEFINER` with `search_path = pg_catalog` and fully qualified names, `EXECUTE` is revoked from PUBLIC, and only the runtime user is granted it. **There is no delete function:** tenants are suspended, never deleted.
3. The `Tenant` model routes inserts and updates through these functions, so `Tenant::create()`, factories and `save()` keep working. Changing a tenant's ID throws, and so does `delete()`.
4. **`App\Platform\Tenants\TenantService` is the audited path:** `create`, `rename`, `suspend` and `reactivate`, with a required reason for suspending and reactivating. Each records the change in the platform chain and in the tenant's own chain, in the same transaction. Creating a tenant starts its chain. The Super Admin panel (PR-07) and invitations (ADR 0012) call it. That auditing is enforced in the application, not the database: a function can't write a hash chain computed in PHP.
5. **`RuntimePrivilegesTest`** pins the runtime user's exact rights on every table:

   | Tables | Runtime user's rights |
   | --- | --- |
   | Default | SELECT, INSERT, UPDATE, DELETE |
   | `tenants` | SELECT |
   | `audit_log`, `platform_audit_log` | SELECT, INSERT |
   | `migrations` | none |

   It also checks that the tenant functions are callable only by the runtime user, and that every `SECURITY DEFINER` function pins its search path.

### Audit log

6. **Two chains, one design:**
   - **`audit_log`**: one chain per tenant. It's a `TenantSchema` table, so row security is forced and a tenant only sees its own entries.
   - **`platform_audit_log`**: one chain for actions that belong to no tenant (Super Admin tenant changes, anchors).
7. **Columns:**
   - `seq`: 1, 2, 3 …, unique per chain;
   - `occurred_at`, with microseconds;
   - the actor: `actor_type` (user, device, system, support), `actor_id`, `device_id`;
   - `action`, and the subject: `subject_type` (from the morph map) and `subject_id`;
   - `old_values`, `new_values` and `context` (request ID, IP address, reason), as `jsonb`;
   - `prev_hash` and `hash`.
8. **Hash:**
   - SHA-256, computed in PHP, over a canonical JSON form of the scope (the tenant ID, or `platform`), the sequence number, the time, the actor, the action, the subject, the values, the context and `prev_hash`.
   - The first entry's `prev_hash` is 64 zeros.
   - Values are normalised before they're stored and again before they're hashed, so the hash survives `jsonb`: object keys sorted, floats as strings, dates as UTC ISO 8601 with microseconds, enums as their values.
9. **Appending:**
   - `AuditLogger::record()` and `recordChange()` write to the current tenant's chain, and fail outside a tenant context. `PlatformAuditLogger::record()` writes to the platform chain.
   - Each append takes a transaction-level advisory lock on its chain, reads the last entry and inserts the next. The unique `seq` key is the backstop.
   - Call the logger inside the same transaction as the change, so both commit or neither does.
10. **Append-only, in two layers:**
    - the runtime user may only SELECT and INSERT;
    - a trigger rejects UPDATE, DELETE and TRUNCATE for **everyone, including the owner**. Only the owner can drop the trigger, and the chain would reveal any change made after that.
11. **Verification** (`php artisan audit:verify`) checks each chain:
    - the sequence runs from 1 with no gaps, so nothing has been removed or reordered;
    - each `prev_hash` matches the entry before it;
    - each hash matches its entry's content, so nothing has been changed.

    It exits 1 on any break.
12. **Anchors:**
    - A hash chain can't reveal entries removed from its end. So every night (02:30 IST), `audit:verify --anchor` records each intact tenant chain's latest sequence number and hash in the platform chain.
    - Later runs fail if a tenant chain no longer reaches its anchor, or if the entry there no longer matches.
    - A failed nightly run is logged as an error.
13. **Morph map.** Polymorphic types use an enforced morph map (`tenant`, `company`, …), so renaming a class never orphans audit history.

## Consequences

- From PR-06 on, every change to the books, users, roles and settings must call `AuditLogger` in its own transaction. The rule is in `CLAUDE.md`.
- **Appends to one chain are serialised.** The lock is held until commit, so long transactions that audit slow down that tenant's other writers.
- **What the chain can and can't prove.**
  - The runtime user can still **append** entries, including forged ones. The chain doesn't prove that every entry is genuine; it proves that entries already written were never changed or removed.
  - A forged entry with a wrong hash is caught. A well-formed forged entry is indistinguishable from a real one, because the runtime user is the application.
  - Protecting against a fully compromised application needs an external anchor, such as exporting anchors off the host. That's a candidate for production.
- **The owner (`posown`) can drop the trigger and rewrite rows.** It would then also have to rewrite every later hash and every anchor in the platform chain, and the next verification of any anchored chain would fail. Production should keep anchors off the database host, too.
- **Tenant creation is audited by application code.** `RuntimePrivilegesTest` guarantees that the database allows nothing but the two functions.

## Amendment (2026-12-11, after #67): staff IP addresses and user agents

`RequestContext::fromRequest()` records the IP address and browser user agent of a web or API request in the audit entry's `context`. They belong to the people who use the product (owners, staff, Super Admins, and whoever tries to sign in), not to a business's customers, who never sign in. Under the Digital Personal Data Protection Act (DPDP) they are personal data, so this records why they are kept and for how long.

**Why: security only.** They show which network and browser a sign-in, a PIN reset, a price change or a cancelled bill came from, so that misuse of an account can be noticed and investigated. They are not used for anything else, such as tracking attendance or location.

**How long: as long as the audit entry they are part of.** An entry is never edited or deleted, and its hash covers `context`, so the two can't be removed without breaking the chain. No entry expires today. The law sets the least time:

| Rule | At least |
| --- | --- |
| DPDP Rules 2025, rule 6(1)(e): logs for detecting and investigating unauthorised access (in force from May 2027) | 1 year |
| CGST Act, section 36: books and records | 72 months from the due date of the year's annual return |
| Companies Act, section 128(5): books of account, with their audit trail (companies only) | 8 financial years |

So the audit log is kept for at least 8 financial years. A CA or lawyer should confirm these periods before production.

**Who sees them.** The audit log has no page yet. When one is built, IP addresses and user agents are shown only to people who may read the audit log.

**Other copies, which don't last:** the `sessions` row of a signed-in user (removed after it expires), `devices.last_seen_ip` (overwritten at the device's next request), and the application log's "Device request refused" lines.

**Consequences:**
- A request to erase these from the audit log is answered with the reason above: the law requires the record. The notice staff see (ADR 0029, DPDP work still to do) must mention it.
- Keeping them for less time than the rest of the entry, for example one year, needs a design change: the entry would hold a reference, and the values would sit in a separate table outside the hash, with its own expiry. It can apply only to entries written after the change. No code changes now.
