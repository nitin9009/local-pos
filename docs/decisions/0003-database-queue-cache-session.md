# 0003. Database driver for queue, cache and sessions; cron-driven workers

- Status: Accepted
- Date: 2026-11-24
- Deciders: Nitin (product owner)
- Relates to: architecture.md TDR-10, §13; build-brief.md §2; ADR 0001

## Context

TDR-10 uses Redis with Laravel Horizon for queues and caching. On the interim host, the `redis` PHP extension isn't loaded, the per-account Redis feature is unverified, and no supervisor process can run.

## Decision

1. Queue, cache and sessions use the `database` driver on the interim host.
2. One cPanel cron entry runs `php artisan schedule:run` every minute, using the full path of the PHP 8.4 CLI binary (confirmed in host check H3).
3. The scheduler starts `queue:work --stop-when-empty --max-time=50` every minute with `withoutOverlapping()` and `runInBackground()`, so the worker doesn't delay other scheduled tasks. The overlap lock uses the database cache store's `cache_locks` table.
4. Switching to Redis and Horizon in the target profile is a `.env` change plus running Horizon. Job code must not depend on the queue driver.

## Consequences

- A queued job can wait up to about a minute before it starts. This is acceptable because nothing on the billing path waits for a job (architecture §2 and §11).
- `runInBackground()` needs `proc_open` and `exec` to be allowed for the CLI PHP. This is checked in H3. If they're disabled, the worker gets its own cron entry instead.
- There's no Horizon dashboard. Failed jobs are watched through the `failed_jobs` table and a scheduled check that alerts on new failures.
- Cache and session reads add database queries on the shared PostgreSQL. The load is watched until the move to Redis.
