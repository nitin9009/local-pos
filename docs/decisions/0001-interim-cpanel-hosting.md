# 0001. Interim hosting on the cPanel shared host

- Status: Accepted
- Date: 2026-11-24
- Deciders: Nitin (product owner)
- Relates to: architecture.md §5 (NFR-9), §13; build-brief.md §2

## Context

The architecture's launch stage (§13) is one server in an Indian region running FrankenPHP with Octane, PostgreSQL, Redis and Horizon under Docker Compose. NFR-9 asks for production data in an Indian cloud region.

Until the product is complete, the brief provides a different host:

- Shared cPanel hosting on CloudLinux with LiteSpeed, in US East.
- PostgreSQL **10.23**, reachable only from the server itself (`127.0.0.200:5432`). PostgreSQL 10 reached end of life in November 2022 and receives no security fixes.
- 2 GB RAM, 30 entry processes, and no long-running processes: no Octane, Horizon supervisor, Docker or WebSockets.
- No Node.js on the server.

## Decision

1. Use this host for **development and staging only**, until the product is complete.
2. Store **only test or anonymised data** on it. Real customer or personal data waits until production runs on a supported PostgreSQL in an Indian region (NFR-9, DPDP Act 2023).
3. Choose every runtime difference through `.env` alone, so moving to the target profile needs no code change (ADRs 0002 and 0003).
4. Write every migration and raw query to run on PostgreSQL 10.23 and stay portable to current versions. The list of unavailable features is in `CLAUDE.md`.
5. Build front-end assets in GitHub Actions and ship them in the release artifact.

## Consequences

- NFR-9 is not met during the interim period. This is accepted because no real customer data is held.
- Each query from India crosses the Atlantic, so query counts must stay low: eager loading, and query-count assertions in tests.
- PostgreSQL 10 limits the toolset. There's no practical partitioning, because partitioned tables can't have primary keys before version 11, and extensions are probably unavailable (checked in H4). The growth plan in architecture §7 applies only to the production database.
- NFR-2 and NFR-3 targets can't be proven on this host. They are measured on production-like infrastructure before launch.
- Before launch, a separate plan must cover the production host, PostgreSQL version upgrade, data migration and cut-over.
