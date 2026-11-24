# 0009. PHP 8.4 everywhere; tests in CI only for now

- Status: Accepted
- Date: 2026-11-24
- Deciders: Nitin (product owner)
- Relates to: build-brief.md §2, §8, §9; ADR 0001

## Context

- Laravel 13 needs PHP 8.3 or later.
- The server's PHP CLI defaults to 8.5.13, and the web version is picked in cPanel. If cron and deploy use a different PHP from the web, behaviour can differ between them.
- The development PC has PHP 8.2.12 from XAMPP, which Apache and about 40 other projects use, and it has no Docker.
- The brief runs Pest against `postgres:10` in Docker locally and in CI.

## Decision

1. **PHP 8.4** for the website (cPanel "Select PHP Version"), for the CLI used by cron and the deploy (called by full binary path, confirmed in H3), for CI, and for Composer's `config.platform.php`. PHP 8.4 receives security fixes until the end of 2028, and Laravel 13 and its ecosystem support it.
2. **Local PHP 8.4 sits beside XAMPP** at `D:\php84`. XAMPP's `D:\php\php` and the machine PATH are untouched. `.vscode/settings.json` puts `D:\php84` first on PATH only in this workspace's terminals.
3. **Tests run only in GitHub Actions for now**, on `postgres:10.23`, as the non-superuser runtime role. This departs from brief §8, which also runs them locally in Docker.
4. Local development uses the SSH tunnel to the hosted database, following the safety rules in `CLAUDE.md`.

## Consequences

- Test feedback needs a push and a CI run, which is slower than running locally. CI is the gate for every pull request.
- If the SSH tunnel is blocked, the brief's fallback (local Docker PostgreSQL) isn't available. Work stops and the next step is agreed with Nitin.
- Revisit this decision when Docker Desktop is installed. Local tests would then use the same `postgres:10.23` image as CI.
