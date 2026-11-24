# 0002. Standard PHP request lifecycle, Octane-safe code

- Status: Accepted
- Date: 2026-11-24
- Deciders: Nitin (product owner)
- Relates to: architecture.md TDR-1, §10; build-brief.md §2; ADR 0001

## Context

TDR-1 runs Laravel under Octane with FrankenPHP, which boots the application once and keeps it in memory between requests. The interim host allows no long-running processes, so Octane can't run there. PHP is served by LiteSpeed's lsphp with the normal per-request lifecycle.

## Decision

1. Run the standard PHP request lifecycle under LiteSpeed on the interim host.
2. Write all code as if it already ran under Octane:
   - no request, tenant or user state in static properties or in singletons bound to the container;
   - per-request state lives in scoped bindings (`scoped()`), the request or the session;
   - the tenant context and any database session variables are set at the start of each request, job or command and cleared at the end.
3. Add the Octane package and FrankenPHP only in the target profile, through `.env` and deployment configuration. Application code doesn't change.

## Consequences

- Each request pays the framework boot cost, with OPcache only. NFR-3 is measured on the target profile, not this host.
- Code review and tests check for leaked state, for example by running two tenants' requests back to back in one test process.
- Octane's performance benefit (architecture §10) arrives with the production move, not before.
