# Runbook: Phase 0 host checks

These checks confirm the interim host can run the design before code depends on it. They are host checks H1–H7 from the milestone plan. Every command below is **read-only**.

**Sharing results:** paste the outputs into chat. None of them contains a password. Never paste `.env` files, passwords or private keys.

| Check | What it proves | When |
| --- | --- | --- |
| H1 | SSH and rsync are available for deploys | Now |
| H2 | The database tunnel works from your PC | Now |
| H3 | PHP 8.4 binary paths, extensions and disabled functions | Now |
| H4 | Database roles, privileges, encoding and extensions | Now, after creating the second user |
| H5 | Symlinked document root and OPcache refresh | PR-03, with the hello release |
| H6 | The server can make outbound HTTPS calls | Now |
| H7 | A 50-second cron job every minute isn't killed | PR-03, with the real cron entry |

Run H1, H3 and H6 in **cPanel → Terminal**, or over SSH.

## Before H4: create the second database user (ADR 0006)

1. cPanel → **PostgreSQL Databases** → **Create New User**. Username `posown` (cPanel adds the `adaptiv1_` prefix). Use the password generator. Keep the password in your password manager; it goes only into `.env` files.
2. On the same page, **Add User to Database**: user `adaptiv1_posown`, database `adaptiv1_pos`.
3. Leave `adaptiv1_posapp` as it is. It stays the runtime user.

## H1: SSH and rsync

```bash
echo "rsync: $(command -v rsync || echo MISSING)"; rsync --version 2>/dev/null | head -1
echo "ssh client: $(command -v ssh || echo MISSING)"
echo "home: $HOME"
ls -ld "$HOME/apps" 2>/dev/null || echo "apps directory not created yet (expected)"
```

Also tell me the **SSH port** (cPanel → SSH Access, or the hosting welcome email). Whether GitHub Actions runners are allowed through the host firewall is tested in PR-03.

## H2: database tunnel from your PC

Follow [local-dev.md](local-dev.md) sections 3 and 4, then run `scripts\tunnel-check.ps1`. Send me the output of the check and any error shown in the tunnel window.

## H3: PHP

```bash
# 1. Which PHP binaries exist (CloudLinux alt-php, or cPanel ea-php)
ls -d /opt/alt/php8*/usr/bin/php /opt/cpanel/ea-php8*/root/usr/bin/php 2>/dev/null
echo "default php: $(command -v php)"; php -v | head -1

# 2. Set PHP84 to the 8.4 binary from the list above, if different
PHP84=/opt/alt/php84/usr/bin/php
"$PHP84" -v | head -1

# 3. Required extensions
for e in bcmath ctype curl dom fileinfo filter gd hash intl mbstring openssl pcre pdo pdo_pgsql pgsql session sodium tokenizer xml zip; do
  "$PHP84" -m | grep -qix "$e" && echo "ok       $e" || echo "MISSING  $e"
done

# 4. Settings that matter for the scheduler and deploys
"$PHP84" -r 'foreach (["disable_functions","memory_limit","max_execution_time","opcache.enable_cli","realpath_cache_ttl"] as $k) { echo $k, " = ", var_export(ini_get($k), true), PHP_EOL; }'
"$PHP84" -r 'foreach (["proc_open","exec","symlink","readlink"] as $f) { echo $f, ": ", function_exists($f) ? "available" : "DISABLED", PHP_EOL; }'
```

Then in cPanel → **Select PHP Version**, choose **8.4** for the website. Check that the **Extensions** tab has the same extensions ticked as in step 3. The web side is confirmed again by the hello release in PR-03.

## H4: database diagnostic

Copy [`scripts/db/phase0-diagnostic.sql`](../../scripts/db/phase0-diagnostic.sql) to your home directory on the server, either with cPanel File Manager or by pasting it into `nano ~/phase0-diagnostic.sql`. Then run it once as each user:

```bash
psql -h 127.0.0.200 -p 5432 -d adaptiv1_pos -U adaptiv1_posapp -f ~/phase0-diagnostic.sql > ~/diag-posapp.txt 2>&1
psql -h 127.0.0.200 -p 5432 -d adaptiv1_pos -U adaptiv1_posown -f ~/phase0-diagnostic.sql > ~/diag-posown.txt 2>&1
cat ~/diag-posapp.txt ~/diag-posown.txt
```

psql asks for each password. The script switches the session to read-only before it runs anything. If `psql` isn't installed, tell me and I'll provide a version for phpPgAdmin.

**What I look for:**

| Section | Must show | If not |
| --- | --- | --- |
| 3 | `rolsuper` and `rolbypassrls` false for both users | Row security can be bypassed. Stop and re-decide ADR 0006 |
| 4 | Neither POS user is a member of a role that owns the database or schema | The two-user design doesn't hold. Stop and re-decide ADR 0006 |
| 5 | `encoding` = `UTF8` | Hindi text can't be stored. Raise with the host |
| 7 | `adaptiv1_posown` can create in `public` | Migrations can't run as the owner |
| 9 | Whether `pg_trgm` and `pgcrypto` are installed or available | Back-office search uses the fallback (CLAUDE.md) |

Delete `~/phase0-diagnostic.sql` and the `diag-*.txt` files afterwards.

## H6: outbound HTTPS

```bash
curl -sS -o /dev/null -w 'HIBP breached-password API: %{http_code}\n' https://api.pwnedpasswords.com/range/21BD1
curl -sS -o /dev/null -w 'GitHub API: %{http_code}\n' https://api.github.com
```

Expected: `200` for both.

## H5 and H7 (in PR-03)

These need a release on the server, so they're tested with the hello release:

- **H5:** the document root points at the symlinked `current/public`. After a switch, `/up` must report the new release SHA. If OPcache keeps serving the old one, we test whether `touch ~/.lsphp_restart.txt` refreshes it.
- **H7:** the real cron entry runs the scheduler every minute, and the 50-second queue worker finishes without being killed by the account's process limits.

## Results

| Check | Date | Result |
| --- | --- | --- |
| H1 | 24 Nov 2026 | **Done.** The first deploy (run 45405935735) reached port 22 from GitHub with the pinned host keys. rsync 3.1.3 (protocol 31) at `/bin/rsync`; ssh at `/bin/ssh`; home `/home/adaptiv1`. SSH port **22**, found by `ssh-keyscan` from the development PC; host keys trusted on first use until the host confirms them (ADR 0013, amendment). Deploys stream the archive over SSH, so rsync isn't required (ADR 0013) |
| H2 | — | Open. The SSH port is now known (22); needs your personal key authorised in cPanel (local-dev runbook §3–4), then `scripts/tunnel.ps1 -SshPort 22` and `scripts/tunnel-check.ps1`. Only needed for local development against the hosted database |
| H3 | 24 Nov 2026 | One PHP version for the whole account (the host has no per-domain isolation), set to **8.4** in Select PHP Version. `/usr/local/bin/php` follows that selection. `/opt/alt/php84/usr/bin/php` is 8.4.28. Extensions on: bcmath, curl, dom, fileinfo, gd, intl, mbstring, pdo_pgsql, pgsql, posix, pcntl, xml, zip. `disable_functions` empty; `proc_open`, `exec`, `symlink`, `readlink` available; `memory_limit` 512M; `max_execution_time` 0; `opcache.enable_cli` off; `realpath_cache_ttl` 120 s, so the deploy health check waits up to 150 s |
| H3: `sodium` | 24 Nov 2026 | Not installed, and **not needed**. No locked package requires it. `web-auth/cose-lib` and `spomky-labs/pki-framework` only suggest it; both come with `laravel/passkeys`, a hard dependency of `laravel/fortify` 1.43, and passkeys stay switched off (no routes registered). Symfony UID uses it only in an optional class the app doesn't use |
| H4 | 24 Nov 2026 | See ADR 0006: no superuser or BYPASSRLS; both users are members of the owning group role `adaptiv1_pos`; UTF8; no extensions; `REVOKE CONNECT, TEMPORARY … FROM PUBLIC` applied |
| H5 | 24 Nov 2026 | **Done.** Document root `/home/adaptiv1/apps/local-pos/current/public`, Force HTTPS on. Deploy #3 (`7747a1c`) and deploy #4 (`2dd70f7`) each passed the health check with the new SHA, so the symlink switch and OPcache refresh work on LiteSpeed |
| H6 | 24 Nov 2026 | HIBP API 200, GitHub API 200 |
| H7 | 24 Nov 2026 | **Done.** Cron runs `schedule:run` with `/usr/local/bin/php` (the scheduler resolves PHP_BINARY to `/opt/alt/php84/usr/bin/php`). Probe `01a20de2-a159-788b-85bc-d1e8e3fd49aa` was queued at 14:08:05 and processed at 14:09:04 (59 s), and `queue:failed` is empty. An earlier `tinker` closure probe failed because it couldn't be serialised (the probe's fault, not the host's); it was forgotten. Expected queue latency: about a minute, 60–70 s in the worst case (one-minute cron plus worker start, ADR 0003) |

The check files were moved out of the home directory (to `~/.trash`) after H4.
