# 0034. Fewer GitHub Actions minutes, the same checks

- Status: Accepted
- Date: 2026-12-19
- Deciders: Nitin (product owner)
- Relates to: ADRs 0009 (tests in CI only), 0010 (CI on PostgreSQL 10.23), 0013 (release and deployment), 0024 (support write access)

## Context

The account is on GitHub Free with a $0 Actions budget. Its included compute ($12 a month, 2,000 standard Linux minutes) was 1,841 minutes used by 19 December, so CI and Deploy would stop until 1 January.

A merged pull request cost about 30 billed minutes. GitHub rounds each job up to a whole minute. Measured over the last 10 CI and 10 Deploy runs:

| Workflow | Job | Median wall time | Billed minutes (average) |
| --- | --- | --- | --- |
| CI | Backend (PHP 8.4, PostgreSQL 10.23) | 3m 26s | 3.9 |
| CI | Frontend (Node 24) | 1m 21s | 1.9 |
| CI | Release package | 0m 35s | 1.0 |
| CI | Deploy scripts | 0m 23s | 1.0 |
| CI | Support write access needs a reason (pull requests only) | 0m 06s | 1.0 |
| Deploy | Build and deploy | 1m 00s | 1.4 |
| Security audit (daily) | Audit main's lock files | 0m 18s | 1.0 |

- **CI ran on `push` and on `pull_request`,** so every push to a pull request's branch ran it twice: 7–8 minutes, then 8–10.
- **CI ran a third time on main after the merge,** before Deploy: about 8 minutes, then Deploy took 1–2.
- **#91, with one push:** 8 + 10 + 8 + 2 = 28 minutes. Every round of fixes on a pull request added about 17.
- **Five jobs for under six minutes of work.** Four of them were under 40 seconds, each billed a whole minute.

## Decision

1. **CI runs once per push to a pull request,** on `pull_request` only (the branch merged into main), plus by hand and when Deploy calls it.
2. **Not again on main.** GitHub Free can't require branches to be up to date for a private repository (branch protection and rulesets need Pro), so Deploy checks it instead.
   - "Tested?" (ubuntu-slim) passes only when main is a merge commit whose first parent is an ancestor of its second, so the branch was up to date and main is the branch's own tree, and CI passed on that branch's pull request.
   - Anything else runs the whole of CI first, as a reusable workflow, and deploys only if it passes: a branch that was behind main, a squash or rebase merge, a direct push, a run by hand, or any error in the check.
   - Merge pull requests with a merge commit, after "Update branch" if GitHub says the branch is out of date; then the second run is skipped.
   - Deploy builds the release with the same action CI uses, so main still gets the build and the manifest check.
3. **Two jobs do the work.**
   - The backend: Pint, Larastan, `composer audit`, the privilege checks and Pest on PostgreSQL 10.23.
   - Everything without a database: the release is built as Deploy builds it, then tsc, Prettier, ESLint, Vitest, `npm audit`, the manifest self-test, the unpacked release's smoke test, ShellCheck and the deploy script tests all run on that install. The front end no longer installs and builds twice.
4. **Tiny jobs run on `ubuntu-slim`** (1 CPU, a container, a third of the price): "Changes" (what changed, and ADR 0024's reason for `config/support.php`), "CI passed" and "Tested?". The PostgreSQL tests and the `unshare` test need the standard runner.
5. **Only docs/ and Markdown changed: the tests are skipped.** "CI passed" succeeds when every job passed or was skipped, and fails otherwise. It is the one check to look at before merging. Deploy ignores such pushes, as there is nothing to release.
6. **Caches.**
   - Composer's downloads: in the backend job and in the build action used by CI and Deploy.
   - npm: through `setup-node`.
   - Pint's and Larastan's result caches. A pull request's caches are its own, so these help from its second run.
7. **Scheduled work.**
   - The security audit stays daily, about 30 minutes a month: with no CI on main, it is what finds a new advisory against main.
   - The RLS benchmark has no schedule; it runs when its files change or by hand.
   - Dependabot's version updates are weekly. Each of its pull requests runs CI once now, not twice.

**Expected per merged pull request, one push:**

| | Before | After |
| --- | --- | --- |
| CI on the push to the branch | 7–8 | 0 |
| CI on the pull request | 8–10 | about 6 standard, plus 2 slim |
| CI on main | 7–8 | 0, or about 6 when untested |
| Deploy | 1–2 | 1–2, plus 1 slim |
| Total, in standard minutes | about 28 | about 8–9 (slim at a third) |

Each further push to the pull request costs about 7 instead of about 17.

## Consequences

- **The same checks run** on every pull request, and nothing untested is deployed. What changed is when CI runs, and how the checks are grouped into jobs.
- **A branch that was behind main** costs a full CI run at deploy time, as before.
- **Parallel Pest** could take the backend from 4 billed minutes to about 3. It is left out for now, because the tests share one database with the runtime role, and flaky runs would cost more than they save.
- **Revisit** if the account moves to GitHub Pro: then require "CI passed" and up-to-date branches in branch protection, and keep the deploy check as a second line.

## Amendment, 19 Dec 2026: after Deploy #70

Deploy #70 was the first run under this ADR. "Tested?" passed in 8s, CI was skipped, and the build and deploy took 1m 33s. Nitin decided:

- **"Tested?" also compares trees.** An up-to-date branch wasn't enough: a merge commit made by hand, with changes of its own, would have passed. Main's tree must now equal the branch's tree (`HEAD^{tree}` = `HEAD^2^{tree}`); otherwise CI runs first. The four merges before this amendment all pass both checks.
- **Dependabot's version updates are monthly and grouped.** Each ecosystem (npm, Composer, GitHub Actions) gets one pull request for minor and patch updates, and majors come in a pull request of their own, reviewed before merging. The two npm majors held back by ADR 0008 stay ignored. Security updates are unchanged: they aren't grouped or scheduled, and still open when an advisory is published.

## Amendment, 28 Dec 2026: the counter's Rust cache is warmed on main

A counter pull request's first CI run took about 10 minutes: Clippy alone took 7, compiling OpenSSL and SQLCipher from source. A second run on the same branch took about 4.5. GitHub scopes caches by branch: a pull request can restore what main saved, but CI never runs on main, so there was never anything there to restore. Nitin decided (28 Dec 2026):

- **A workflow of its own, `counter-cache.yml`, warms the cache on main.** It builds what CI's counter job builds (`cargo clippy --all-targets --locked -- -D warnings`, then `cargo test --locked --no-run`) and saves under CI's own key (`counter-rust-<OS>-<hash of Cargo.lock and rust-toolchain.toml>`), so a pull request with the same lockfile restores it whole.
- **When:** on pushes to main that change `Cargo.lock` or `rust-toolchain.toml` (a new key), weekly on Mondays (GitHub drops a cache nobody has used for 7 days; restoring it counts as using it), and by hand. An exact hit builds nothing.
- **Only on main.** It has no `pull_request` trigger; its job runs only when the ref is `refs/heads/main` in this repository, so a run started by hand from another branch, or in a fork, does nothing. Its token can only read the repository (`contents: read`). No pull request can write a cache that main or another pull request restores: GitHub keeps a pull request's caches to that pull request.
- **Cost:** one Windows run of about 10 minutes after each lockfile or toolchain change, and about a minute a week otherwise. In exchange, each counter pull request's first run saves about 5 minutes.
- **The checks don't change.** CI's counter job runs the same steps; only where its first build comes from changes.

## Amendment, 28 Dec 2026: Pest in two shards

Pest was the longest part of the backend job: 1,526 tests (1,520 passed, 6 skipped) in about 230 seconds of a job of about 4.5 minutes, with the database roles, migration and privilege checks taking under 40 seconds. Nitin decided (28 Dec 2026):

- **Two shards** (`php artisan test --shard=1/2` and `--shard=2/2`): the backend job becomes a matrix, "Backend (PHP 8.4, PostgreSQL 10.23, shard N of 2)". `fail-fast` is off, so both shards always report.
- **Each shard has its own PostgreSQL 10.23**, made by its own job's service container, with the roles created and the migration run as the owner role, as before. Both revoke the group role's grants as every deploy does and sync the permission catalogue, so the two databases match.
- **Shard 1 only:** Pint, Larastan and `composer audit`, and the privilege and repair checks (the check catching cPanel's grants and then passing, the previous release's repair, a missing guard reinstalled).
- **Pest splits by test file**, chunking the files in `--list-tests` order (Pest 4's sharding without `tests/.pest/shards.json`). It selects a shard's files with an unanchored `--filter`, so a file whose class name began with another's would run in both shards; the count check below catches that.
- **The count check.** Each shard records the ID of every test it ran (`class::name`, with the data set in the name) from its JUnit log, skipped tests included, and the number of tests the whole suite lists unsharded (`pest --list-tests`), which is one run's count today. "CI passed" fails unless both shards list the same number, their runs add up to it with neither shard empty, no ID appears twice across the shards, and the distinct IDs number exactly what the suite lists. The IDs catch a test run twice while another never ran, which totals alone would miss. They travel as one-day artifacts; there is no extra job. The first run listed 1,526 and ran 797 + 729, no file in both shards.
- **Cost, as measured on the first run** (#179, run 52240940954): shard 1 took 2 min 30 s and shard 2 3 min 30 s, against 4 min 29 s for the one job before. That is 7 billed minutes instead of 5 (each job rounds up to a whole minute), for results about 1 minute sooner. The shards are uneven: Pest took 92 seconds in shard 1 and 183 in shard 2, because the split is by file count. No extra money while the repository is public. A `tests/.pest/shards.json` made by a CI run with `--update-shards` would balance them by time; that is a later change of its own.
- "CI passed" is still the only required check; no job name is required by branch protection or read by Deploy.
