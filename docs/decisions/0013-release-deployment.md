# 0013. Release deployment to the cPanel host

- Status: Accepted
- Date: 2026-11-24
- Deciders: Nitin (product owner)
- Relates to: build-brief.md §9, §10; ADRs 0001, 0003, 0006, 0009

## Context

Brief §9 asks for zero-downtime release deploys from GitHub Actions:
- an upload to `releases/<sha>`;
- shared `.env` and `storage`;
- `migrate` then `optimize`;
- an atomic symlink switch;
- a health check with automatic rollback;
- keeping the last 5 releases;
- a manual rollback workflow.

The host is shared cPanel hosting. It has SSH and no Node.js. Whether rsync is installed isn't confirmed (H1), and LiteSpeed's OPcache may keep serving old code after a symlink switch (H5). Nitin asked on 24 Nov 2026 for the deploy to fail if the server's PHP is below 8.3.

## Decision

1. **Build on the runner, never on the server.** `composer install --no-dev --optimize-autoloader`, `npm ci` and `npm run build`, and a `REVISION` file holding the commit SHA. Only what runs is shipped: no tests, front-end sources, `storage` or `.env`.
2. **Upload one archive** by streaming it over SSH (`ssh … "cat > …" < archive`). This needs nothing on the server except SSH. The server checks the archive's SHA-256 before unpacking it.
3. **One server-side script, `deploy/remote.sh`**, streamed over SSH with `bash -s`. Nothing has to be installed on the server, and every release brings its own copy. It provides `prepare`, `activate`, `rollback`, `prune` and `status`. Concurrent runs are stopped by `flock` on the server and a GitHub `concurrency` group.
4. **PHP guard.** `prepare` stops if the CLI PHP is below **8.3** (Nitin's floor), if required extensions are missing, or if Composer's platform check rejects the PHP version. The platform check enforces the release's own minimum, which is 8.4.1 today (ADR 0010). The CLI binary comes from `shared/deploy.env` (`PHP_BIN`). It falls back to `/usr/local/bin/php`, which follows the account's selected version and so matches the website, then to the pinned 8.4 paths.
5. **Migrate before the switch**, as the owner user (`--database=pgsql_owner`, ADR 0006). The old release keeps serving while migrations run, so migrations are expand/contract. A rollback never reverses them.
6. **Atomic switch.** `current` and `previous` are relative symlinks, replaced with `ln -sfn` then `mv -T`. Touching `~/.lsphp_restart.txt` asks LiteSpeed to restart the account's PHP processes, which clears OPcache. `queue:restart` tells workers to pick up the new code.
7. **Health check, gated from the server** (amended 2026-12-01, see below). `/up` must report `status: ok`, **the new SHA** and `database: ok`. If it doesn't within about two minutes, the workflow rolls back to `previous`.
8. **Standing approval for pruning** (Nitin, plan approval on 24 Nov 2026):
   - keep the newest 5 releases;
   - never delete `current` or `previous`;
   - only ever consider directories named with a 40-character SHA.

   No other deletion of hosted resources is automated.
9. **Deploy from `main` only.** Deploys run automatically after CI passes on a push to `main`, or by hand from `main`. Migrations from unmerged branches therefore never reach the shared database.
10. **Secrets** live in the GitHub environment `staging` and are referenced by name only. The private key is written to the runner for the job and deleted afterwards.
11. **First deploy** uses a `first_deploy` input that skips the health check once, because the document root can only point at `current/public` after `current` exists.
12. **Tests.** `deploy/tests/remote-test.sh` exercises `remote.sh` on Linux in CI: deploy, second deploy, rollback both ways, bad checksum, old PHP, platform check, missing owner user, redeploy of the live SHA, and pruning. ShellCheck lints every shell script.

## Consequences

- Each deploy uploads the full archive. There's no rsync delta, which is acceptable at this size.
- A migration can't be undone by the pipeline. A bad migration is fixed forward in a new pull request.
- The OPcache refresh relies on LiteSpeed's `.lsphp_restart.txt`. The health check shows whether that works on this host (H5). If it doesn't, the runbook records the host's own method.
- Moving to the target profile (Docker, Octane, ADR 0002) replaces steps 2–6, but keeps the build, the `REVISION` check and the health check.

## Amendment, 24 Nov 2026: SSH host key, trusted on first use

**Context.** The deploy connects with `StrictHostKeyChecking yes`, so it needs the server's host keys in `DEPLOY_KNOWN_HOSTS`. The host's SSH port and key fingerprints couldn't be confirmed from the server: CageFS hides `/etc/ssh/sshd_config` and the `ssh_host_*_key.pub` files from cPanel Terminal, and connections from inside the account to the server's own SSH port get no answer. The host's support has been asked for the port and the SHA256 fingerprints.

**Decision (Nitin, 24 Nov 2026): trust on first use (TOFU) until the host confirms.**

1. On 24 Nov 2026, `ssh-keyscan -T 5` was run from the development PC against `s1376.use1.mysecurecloudhost.com`, on four candidate ports only: 22, 2222, 7822, 21098. Only **port 22** answered.
2. These keys were stored, unchanged, as `DEPLOY_KNOWN_HOSTS`, with `DEPLOY_PORT=22`:

   | Type | SHA256 fingerprint |
   | --- | --- |
   | ED25519 | `SHA256:+Ek/Li2WYP6JQ3hgurGLFSuaVQ0/Khu2Qj3/uzfgcTU` |
   | ECDSA | `SHA256:dPdIlk1tuc+4TgH7wMpD/qXXHXXmXlYnso5PFjMJplI` |
   | RSA (3072-bit) | `SHA256:Dae2p66gNkRxjmDdHdD6imKpXnl7Y1vgNpjk6uHiGQ0` |

3. **A mismatch fails closed.** The workflows connect with `StrictHostKeyChecking yes` and `BatchMode yes`. If the server ever presents a key that isn't in `DEPLOY_KNOWN_HOSTS`, SSH refuses to connect, and the deploy or rollback stops before uploading or changing anything. Nobody replaces `DEPLOY_KNOWN_HOSTS` to make a failing deploy pass. A changed key is confirmed with the host first (runbook, Troubleshooting).
4. **To be confirmed.** When the host's support replies, compare their fingerprints with the table above:
   - **if they match**, this amendment's status becomes "confirmed by the host on <date>";
   - **if they don't**, stop deploys, remove the `DEPLOY_KNOWN_HOSTS` secret, and treat the first scan as possibly intercepted. Rotate the deploy key (runbook §4) and check the server for changes made over SSH since 24 Nov 2026.

**Consequences.** The only exposure is the first scan itself. An attacker would have had to sit on the network path between the development PC and the server at that moment, and every later connection is checked against those keys. Until the host confirms, that small window remains.

**Status:** awaiting the host's fingerprints.

## Amendment (2026-12-01): the gating health check runs on the server

**Context.** Deploy #13 rolled back a healthy release. Every SSH step worked, but all 30 HTTPS requests to `/up` from the GitHub runner returned no usable answer. None of them appears in the site's SSL access log, while a browser's `/up` at the same time does. Something in front of LiteSpeed intercepted HTTPS from that runner's IP, most likely Imunify360 greylisting or a CAPTCHA for cloud IP ranges. Runner IPs change with every run, so the failure recurs at random. A re-run passed.

**Decision.**
1. **Gate.** `deploy/health-gate.sh` runs `remote.sh health <sha> <host> <fallback-ip>` over the existing SSH connection:
   - from the server, `curl --resolve <host>:443:127.0.0.1 https://<host>/up` must report `status: ok`, the release SHA and `database: ok`;
   - `--resolve` keeps TLS (SNI) and the virtual host exactly as for real visitors, while skipping the network path the firewall filters;
   - the host's public IP (`HEALTH_FALLBACK_IP`) is tried only when the loopback gives no HTTP answer at all;
   - 24 attempts, 5 seconds apart. Failure rolls the release back, as before.
2. **Public check, warning only.** `deploy/healthcheck.sh` still runs from the runner (6 attempts). If it fails, the deploy succeeds with a `::warning::`, and the job summary shows the HTTP code, content type and first 200 bytes of the body, so a firewall page is recognisable.
3. Both checks log the HTTP code and a body snippet for every failed attempt.
4. Neither needs `jq`: the compact JSON from `/up` is matched with bash patterns, because the host may not have it.
5. `deploy/tests/health-test.sh` (CI, with and without `/dev/fd`) covers:
   - loopback ok;
   - fallback when the loopback is refused;
   - an old release, and a database failure;
   - a blocked public check with a passing server check: success with a warning;
   - a failing server check: the gate fails.

**Consequences.** A deploy no longer goes red because of the runner's IP. What it no longer proves is that the site is reachable from the internet. The warning shows when that fails, so a real outage can be told apart from greylisting. The rollback workflow uses the same gate.

## Amendment (2026-12-01): security advisories and deploys

**Context.** CI #111 on `main` failed at `npm audit`: a critical advisory for `cross-spawn` (GHSA-ghv9-86vm-4v8m) was published after #17's pull request had passed. Deploy only runs after a green CI, so #19 deployed but #17 was skipped, with nothing to say why until someone looked. A new advisory can land on any day, unrelated to the change being merged.

**Decision.**
1. **Audits stay blocking**, on pull requests and on `main`: `composer audit` and `npm audit`. A release that fails a security audit doesn't go live.
2. **The fix PR goes first.** When an advisory blocks `main`, the next PR to merge is a small one that updates the affected package, lock file only where possible and never with `--force`, with all four CI jobs green. Nothing else merges before it. Its deploy then carries everything merged since the last green deploy.
3. **Daily warning.** `.github/workflows/security-audit.yml` runs `scripts/security-audit.sh` at 06:00 IST, and on demand, against `main`'s lock files:
   - **advisories found:** it opens one issue labelled `security-advisory` ("Security advisory blocks deploys") with both audits' output and the "fix PR first" rule. The run is marked red.
   - **an issue is already open:** it updates the issue only when the findings change, tracked by a fingerprint of the output, and adds a comment then. Repeated daily runs add nothing.
   - **clean:** it closes the open issue with a comment.
4. **Permissions.** That workflow is the only one with `issues: write`. CI and deploy keep `contents: read`.
5. `scripts/tests/security-audit-test.sh` runs in CI's deploy-scripts job, with stub `composer`, `npm` and `gh`. It covers clean with and without an open issue, opening a labelled issue, updating on changed findings, and staying quiet on unchanged ones.

**Consequences.** An advisory is noticed within a day, usually before a merge runs into it, and the open issue says what to do. Deploys still wait for the fix: we choose being late over shipping a failed audit.

## Amendment, 19 Dec 2026: CI is not run again on main

Point 9 changes with ADR 0034. Deploys still run only from `main`, automatically on a push or by hand. CI no longer runs a second time on `main` after a merge. Deploy first checks that `main` is exactly the tree CI passed on its pull request (a merge of an up-to-date branch). When it isn't, Deploy runs the whole of CI first, and deploys only if it passes.
