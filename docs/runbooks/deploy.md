# Runbook: deploy to the cPanel host

How releases reach `https://pos.adaptiveenterprisesolutions.com`, and what to do when something goes wrong. The design is ADR 0013.

## How a deploy works

```
push to main → Deploy workflow (GitHub Actions)
  0. Tested? main must be the tree CI passed on its pull request (ADR 0034);
       otherwise the whole of CI runs first, and nothing deploys unless it passes
  1. build on the runner: composer --no-dev, npm build, REVISION = commit SHA
  2. upload one archive over SSH          → ~/apps/local-pos/uploads/<sha>.tar.gz
  3. prepare on the server (deploy/remote.sh):
       checksum · PHP ≥ 8.3 and the release's own minimum · extensions
       unpack → releases/<sha> · verify-release (lang/hi, built assets, …) ─ missing → not activated
       link shared .env and storage
       migrate as the owner user
       hsn:import --if-changed (the bundled HSN/SAC master, as the owner, ADR 0026) ─ fails → not activated
       db:privileges:enforce (revoke cPanel's group-role grants, ADR 0016)
       db:privileges:check (the runtime user's effective rights) ─ fails → not activated
       permissions:sync (catalogue and system roles, ADR 0018) ─ fails → not activated
       artisan optimize
  4. activate: current → releases/<sha> (atomic), previous → old release, OPcache refresh,
       queue:restart, db:privileges:check --repair from the new release (warning only, ADR 0021)
  5. health check from the server over SSH (gate): /up must report status ok, this SHA, database ok
       └─ then the same check from GitHub's runner: warning only (firewalls greylist runner IPs)
       └─ fails → automatic rollback to previous
  6. prune: keep the newest 5 releases (never current or previous)
```

**Layout on the server**

| Path | Contents |
| --- | --- |
| `~/apps/local-pos/releases/<sha>/` | One directory per release |
| `~/apps/local-pos/current` | Symlink to the live release. Document root: `current/public` |
| `~/apps/local-pos/previous` | Symlink to the release before it |
| `~/apps/local-pos/shared/.env` | The only `.env`. Never in git |
| `~/apps/local-pos/shared/deploy.env` | `PHP_BIN=` path of the PHP 8.4 CLI |
| `~/apps/local-pos/shared/storage/` | Logs and framework files, kept across releases |
| `~/apps/local-pos/shared/counter-updates/` | The counter app's update files (ADR 0047 §10), served at `/counter-updates/`. Made once (755) by the first deploy that needs it, and linked into each release as `public/counter-updates`. Uploaded by hand; deploys never empty, move or delete files in it, and only replace its `.htaccess` from `deploy/counter-updates.htaccess` |
| `~/apps/local-pos/uploads/` | Archives waiting to be unpacked |

**Migrations are never rolled back.** A rollback only switches the symlink. Every migration must work with the release before it (expand/contract, `CLAUDE.md`).

## 1. First-time setup

Do these once, in order. Steps 1.1 to 1.4 can be done before PR-03 is merged.

### 1.1 Deploy key (on your PC)

This key is used only by GitHub Actions. It's separate from your personal key in [local-dev.md](local-dev.md).

```powershell
ssh-keygen -t ed25519 -f $HOME\.ssh\localpos_deploy -N '""' -C "github-actions deploy local-pos"
```

In cPanel, open **SSH Access → Manage SSH Keys → Import Key**. Name it `github-deploy`, paste the contents of `localpos_deploy.pub`, then click **Manage → Authorize**.

### 1.2 Server host key

```powershell
ssh-keyscan -p <SSH_PORT> s1376.use1.mysecurecloudhost.com
```

Before trusting the output, compare its fingerprint with the one you accepted when you first connected. `ssh-keygen -lf $HOME\.ssh\known_hosts` lists the fingerprints you've stored.

### 1.3 GitHub environment and secrets

1. Repository → **Settings → Environments → New environment** → `staging`. Under **Deployment branches**, choose "Selected branches" and allow only `main`. Optionally add yourself as a required reviewer, so every deploy waits for your click.
2. In the `staging` environment, add these **secrets**:

   | Secret | Value |
   | --- | --- |
   | `DEPLOY_HOST` | `s1376.use1.mysecurecloudhost.com` |
   | `DEPLOY_PORT` | the SSH port |
   | `DEPLOY_USER` | `adaptiv1` |
   | `DEPLOY_SSH_KEY` | the whole contents of `localpos_deploy` (the private key) |
   | `DEPLOY_KNOWN_HOSTS` | the `ssh-keyscan` output from 1.2 |

3. Store the private key in your password manager, then delete `localpos_deploy` from your PC.

Never paste these values into chat. The workflows reference them only by name.

### 1.4 Server folders and files (cPanel Terminal)

```bash
mkdir -p ~/apps/local-pos/releases ~/apps/local-pos/shared/storage/logs ~/apps/local-pos/uploads
chmod 700 ~/apps/local-pos/shared/storage/logs
```

**`shared/deploy.env`:** the PHP CLI used by deploys. `/usr/local/bin/php` follows the account's **Select PHP Version** (8.4 since 24 Nov 2026), so cron, deploys and the website always run the same version. `/opt/alt/php84/usr/bin/php` (8.4.28) also works, but stays on 8.4 if the account changes.

```bash
echo 'PHP_BIN=/usr/local/bin/php' > ~/apps/local-pos/shared/deploy.env
```

**`shared/.env`:** create it with `nano ~/apps/local-pos/shared/.env`, starting from `server/.env.example` and changing these values:

| Variable | Value |
| --- | --- |
| `APP_NAME` | `"Local POS"` |
| `APP_ENV` | `staging` |
| `APP_DEBUG` | `false` |
| `APP_URL` | `https://pos.adaptiveenterprisesolutions.com` |
| `APP_KEY` | Generate on your PC with `php artisan key:generate --show` in `server/`, and paste the output |
| `LOG_LEVEL` | `info` |
| `DB_HOST` / `DB_PORT` | `127.0.0.200` / `5432` |
| `DB_DATABASE` | `adaptiv1_pos` |
| `DB_USERNAME` / `DB_PASSWORD` | `adaptiv1_posapp` / its password, in single quotes |
| `DB_OWNER_USERNAME` / `DB_OWNER_PASSWORD` | `adaptiv1_posown` / its password, in single quotes |
| `SESSION_SECURE_COOKIE` | `true` |
| `SESSION_COOKIE` | `__Host-local_pos_session`: the browser then only accepts it over HTTPS, for this host, on path `/` (ADR 0017) |
| `SESSION_LIFETIME` / `SESSION_ABSOLUTE_LIFETIME` | `30` / `720` (minutes idle, and minutes from sign-in) |
| `MAIL_*` | the cPanel mailbox (SMTP host, port 465, `MAIL_SCHEME=smtps`, username, password). **Needed for invitations** (ADR 0020): with `MAIL_MAILER=log` they are only written to the log. Set `MAIL_FROM_ADDRESS` to that mailbox |
| `INVITATION_TTL_HOURS` | optional; how long invitation links work, in hours: 1 to 168, 72 by default. A platform security limit, not a business setting (ADR 0020). Outside that range the app refuses to boot |

**Staging only:** `SESSION_LIFETIME=720` (12 hours idle, for testing since 26 Dec 2026); the absolute limit stays `720` and counter PIN sessions stay at 5 minutes. Production must keep `SESSION_LIFETIME=30` (ADR 0017, ASVS 3.3.2).

**Check it:** `cd ~/apps/local-pos/current && /usr/local/bin/php artisan config:show session` must show `lifetime` 720 on staging and 30 on production (`absolute_lifetime` 720 on both). It shows the cached configuration, which is what is in effect: every deploy caches `.env` (`artisan optimize`), so after changing `.env` run `/usr/local/bin/php artisan config:cache` there, or the old value stays until the next deploy.

Then:

```bash
chmod 600 ~/apps/local-pos/shared/.env ~/apps/local-pos/shared/deploy.env
```

### 1.5 PHP version

The host sets one PHP version for the whole account, in cPanel → **Select PHP Version**. It is **8.4** (ADR 0009). Under **Extensions**:

- **Required:** `bcmath`, `curl`, `dom`, `fileinfo`, `intl`, `mbstring`, `pdo_pgsql`, `pgsql`, `xml`, `zip`.
- **Recommended:** `opcache`. It speeds up every request. The deploy refreshes it after each switch, and the health check confirms the new release is served.
- **Not needed:** `sodium`. Nothing requires it; its only users are passkey libraries that Fortify installs, and passkeys stay switched off (ADR 0010). Enabling it is harmless.

The deploy stops if the CLI PHP is below 8.3, below the release's own minimum (8.4.1 for the current lock file), or missing a required extension.

### 1.6 First deploy

This needs PR-03 merged to `main`.

1. GitHub → **Actions → Deploy → Run workflow**, on `main`, with **first_deploy** ticked. This skips the health check, because the document root doesn't point at the release yet.
2. cPanel → **Domains** → `pos.adaptiveenterprisesolutions.com` → **Manage**. Set the document root to `apps/local-pos/current/public`, and switch **Force HTTPS Redirect** on.
3. Run **Deploy** again with **first_deploy** unticked. The health check must pass: `/up` reports `"status":"ok"` and the commit SHA. This completes host check H5. If it reports an old SHA, see Troubleshooting.

### 1.6a First Super Admin

Nobody can sign up (ADR 0012), so the first account is created on the server, once:

```bash
cd ~/apps/local-pos/current
/usr/local/bin/php artisan platform:create-super-admin you@example.com "Your Name"
```

- The command asks for the password twice, hidden. It must be 12 to 128 characters and not in a known breach.
- At the first sign-in, the account must set up two-factor sign-in with an authenticator app before it can do anything else (ADR 0017).
- Keep the recovery codes in your password manager.

### 1.7 Scheduler (cron)

In cPanel → **Cron Jobs**, add an entry that runs every minute, using the same PHP binary as `deploy.env`:

```
* * * * * cd /home/adaptiv1/apps/local-pos/current && /usr/local/bin/php artisan schedule:run >> /dev/null 2>&1
```

After five minutes, check it (host check H7):

```bash
cd ~/apps/local-pos/current && /usr/local/bin/php artisan schedule:list
tail -n 20 ~/apps/local-pos/shared/storage/logs/laravel.log
```

The queue worker line should show a recent run, with no "killed" or memory errors in the log.

**Queue probe:** proves that a queued job is actually processed within a minute. `ops:queue-probe` queues one `App\Jobs\QueueProbe` job and prints its ID.

```bash
cd ~/apps/local-pos/current
/usr/local/bin/php artisan ops:queue-probe
# wait about 70 seconds, then use the ID the command printed:
grep '<probe-id>' ~/apps/local-pos/shared/storage/logs/laravel.log
/usr/local/bin/php artisan queue:failed
```

Within about a minute, the `grep` should find one `H7 queue probe processed` line, and its `waited_seconds` should be 60 or less. `queue:failed` should report no failed jobs. The probe writes at `info` level, so `LOG_LEVEL` must be `info` or lower.

Don't build a probe with `tinker --execute`. A closure written there can't be serialised, so the job always fails with "Call to a member function bindTo() on null".

**The privilege repair uses the owner's credentials.** Every 5 minutes, `db:privileges:check --repair` reads `DB_OWNER_USERNAME` and `DB_OWNER_PASSWORD` from the shared `.env` (ADR 0021). It connects as the owner only when it finds drift. It then runs only three kinds of statement:

- `REVOKE ALL … FROM` the cPanel group role;
- `CREATE TRIGGER guard_truncate` / `guard_delete`, using the existing guard functions;
- `DROP TRIGGER` for triggers outside the allowlist. It skips this while the database has migrations the live release lacks.

It never grants, alters a role or creates a function. `TableGuardsTest` pins this: it records every statement the repair sends as the owner and fails on any other kind. So:

- keep the shared `.env` at mode `600`;
- if you rotate the owner's password, update `.env` the same minute, or the next repair logs `Database privilege repair failed`.

## 2. Everyday deploys

Merge a pull request into `main`. CI runs, and Deploy starts automatically when it passes. The run summary shows the release SHA and the health-check result.

To redeploy the current `main` by hand, use **Actions → Deploy → Run workflow**. It only runs from `main`, so migrations from unmerged branches never reach the shared database.

## 3. Rollback

**Actions → Rollback → Run workflow.** Leave **release** empty to go back to the previous release, or paste a full 40-character SHA of a release that's still on the server (the newest 5 are kept). The workflow switches the symlink, refreshes OPcache, and checks that `/up` serves that SHA.

Running Rollback twice goes forward again, because the release you left becomes `previous`.

**To roll forward after a test,** run Rollback again with the newer release's full SHA. It is still on the server, so no redeploy is needed.

Migrations are not reversed. If a migration itself is the problem, fix it forward with a new migration in a new pull request.

### 3.1 Rollback runs on staging

| Date | Run | Release | Result |
| --- | --- | --- | --- |
| 22 Dec 2026 | Rollback #2, release `4dd232be77fcd8cceea04c9d2be87a4e286ffe21` | Forward to #105 | Succeeded in 16 s. `/up` ok. The trial balance was unchanged at ₹38,616.50 each side. |
| 22 Dec 2026 | Rollback #1, release left empty | Back to #104 (`991f3fbdb3ccfac3db05ce37e1a59d503ba3bea6`) | Succeeded in 34 s. `/up` reported that SHA, with the database and PIN peppers ok. The old release ran on #105's schema (`stock_move_count` NOT NULL, `roles.requires_two_factor` dropped): `/stock` and `/roles` loaded correctly. |

This closes Phase 1's "a deploy succeeds and rolls back cleanly" criterion: automatic rollback had already run for real on Deploy #13.

## 4. Rotate the deploy key

Every 12 months, or straight away if the key may be exposed.

1. **If exposed:** first, cPanel → SSH Access → Manage SSH Keys → **Deauthorize** `github-deploy`. Deploys stop until step 4.
2. Create a new key (1.1) with a new name, for example `github-deploy-2027`, and authorize it in cPanel.
3. Replace the `DEPLOY_SSH_KEY` secret in the `staging` environment.
4. Run **Rollback** with **release** set to the current SHA. It switches nothing, but proves the new key works.
5. Delete the old key in cPanel.

## 5. Restore from backup

JetBackup in cPanel keeps backups of the home directory (including `~/apps/local-pos/shared`) and of the PostgreSQL database. The database is **shared with local development**, so a restore affects both.

**Code.** Releases are rebuilt from git and never need restoring. Use Rollback, or revert the commit on `main` and let it deploy.

**Database:**

1. Maintenance mode: `cd ~/apps/local-pos/current && /usr/local/bin/php artisan down`
2. cPanel → **JetBackup → Database Backups** → choose `adaptiv1_pos` and the restore point → **Restore**.
3. Bring the schema up to the live release, if the backup is older: `php artisan migrate --database=pgsql_owner --force`
4. Make every counter pull again from zero (ADR 0038 §4): `php artisan sync:reset --all --reason="Database restored to <restore point>"`. The restored sync sequence and snapshots no longer match what the counters hold, so without this they could miss changes.
   - **Pushed bills (ADR 0039).** Whatever counters pushed after the restore point is gone from the server, but the counters marked it as sent. Each counter's next push shows as a sequence jump (an audit entry and a notice per counter). Until the counter app can send its entries again from a given number, list those jumps and treat the skipped numbers as unexplained gaps to check against the counters' receipts.
5. `php artisan up`, then check `/up`.
6. If the restore recreated the database, check its permissions again: host check H4, plus the `REVOKE CONNECT, TEMPORARY ON DATABASE adaptiv1_pos FROM PUBLIC` step (ADR 0006).

**Shared files** (`.env`, storage): JetBackup → **File Backups** → restore `apps/local-pos/shared`.

**Restore test (NFR-7, monthly):** download a database backup from JetBackup, restore it into a scratch database such as `adaptiv1_posrestore` created in cPanel, check the table counts, then drop the scratch database. Record the date and the result in this runbook's log.

## 5a. Cashier PIN peppers (ADR 0023)

Every cashier PIN is hashed with a pepper that lives only in `shared/.env`: `PIN_PEPPER_V1`, later `V2`, and so on. `PIN_PEPPER_VERSION` (default `1`) names the current one. Each deploy runs `php artisan pins:pepper-check` before activation:
- a missing or short current pepper stops the release;
- so does a pepper that no longer matches the check value recorded the first time it was seen.

**First setup.** Generate the pepper on the server, so it never leaves it:

```sh
printf 'PIN_PEPPER_V1=%s\n' "$(php -r 'echo base64_encode(random_bytes(32));')" >> ~/apps/local-pos/shared/.env
grep -c '^PIN_PEPPER_V1=' ~/apps/local-pos/shared/.env   # prints 1
```

Keep a copy of the value in your password manager. Without it, a lost `.env` means every cashier needs a new PIN.

**Rotate** (only when needed):
1. Add `PIN_PEPPER_V2` the same way, and keep `PIN_PEPPER_V1`.
2. Set `PIN_PEPPER_VERSION=2`, then run Deploy. Its pepper check records version 2.
3. Cashiers move to version 2 as they sign in. `php artisan pins:pepper-status` (in `current`) shows how many PINs are still on each version.
4. When version 1 has no PINs left, or after a cut-off you choose, an Admin of each business uses **Reset all PINs** on the People page. Only then remove `PIN_PEPPER_V1`. The check will warn that version 1 is retired; that is expected.

**Lost pepper.** If `PIN_PEPPER_V1` is gone and there is no copy:
1. Deploys stop at the pepper check. Restore the value if you can.
2. If you can't, add a new version (`V2`), set `PIN_PEPPER_VERSION=2`, and remove `V1`. The check then only warns.
3. Ask each business's Admin to use **Reset all PINs**. It needs a password confirmation and a reason, gives every cashier a temporary PIN shown once as a printable list, and signs everyone out of the counters.

## 5b. Counter bills waiting to post (ADR 0039)

Counters' bills are stored and numbered when they arrive, then handed to the bill poster, which posts them as printed (ADR 0044). Credit notes wait until S7b-2. The Devices page counts what is posted, waiting and held.

- To post what waits (after a deploy that adds posting, such as S7b-2's credit notes): `php artisan sync:post-waiting` (every business) or `php artisan sync:post-waiting <tenant-id>`. It works 100 bills at a time, each in its own transaction, and prints how many were posted, waited or were held. Run it again at any time: the Posting Service's idempotency key (the bill) never posts a bill twice.
- A bill the posting refuses is held for review on the Devices page, with an Admin notice, never dropped. An Admin accepts it (posting it as printed, flagged) or rejects it there.
- To test this on staging without a counter app, see the [test device runbook](sync-test-device.md).

## 5c. Printing at the web counter (ADR 0035 §12–14)

A saved bill's receipt prints through the browser and the printer's Windows driver. No print agent is installed.

1. **Paper.** In Settings, set "Receipt paper" for the branch or counter to 80 mm or 58 mm. In the printer driver's preferences, choose the roll of the same width, with the length left to the driver (often "Receipt" or "Roll paper"). The page has no margin; the receipt is as wide as the roll.
2. **Silent printing.** Without it, Chrome shows its print dialog for every bill. To print straight to the default printer, start Chrome for the counter with `--kiosk-printing`, from a shortcut whose target ends: `chrome.exe --kiosk-printing https://<host>/counter`. Make the receipt printer Windows' default printer on that PC. Use the flag only on counter PCs: it prints every page without asking.
3. **Cash drawer.** A drawer on the printer's RJ11 port opens by the driver's own option ("Open cash drawer" before or after printing). Turn it on in the driver.
4. **Credit.** A customer can buy on credit at a counter only if "Credit (pay later)" is ticked under Settings → "Payment modes accepted" (for the business, company, branch or counter). Otherwise, with a customer chosen, the payment panel says "Credit isn't turned on for this counter." The save refuses credit beyond the customer's credit limit, set on the customer.
5. **UPI QR.** Set "UPI ID for the payment QR code" for the company, branch or counter. Without one, UPI is taken without a QR. Either way the cashier ticks "UPI payment received", after checking the money arrived in the shop's UPI app, never from a screenshot.
6. **A4 and A5 copies.** After saving, "Print an A4 copy" or "Print an A5 copy" prints the bill as a page through the print dialog: choose the office printer and the paper there, or "Save as PDF". With `--kiosk-printing` there is no dialog, and the copy goes to the default (receipt) printer. A counter that prints copies needs a second Chrome shortcut without the flag and with its own profile (`--user-data-dir=<folder>`, signed in separately), because a Chrome already running keeps the flags it started with. Otherwise the copy is printed from the back office once S8 brings reprints.
7. **Check.** Save a ₹1 test bill with cash and see that it prints once, whole, with its number. Reprints come with S8. Until then, "Print again" works while the bill is still on screen.

## 6. Troubleshooting

| Symptom | Cause | What to do |
| --- | --- | --- |
| Deploy fails at **Check deploy secrets** | A secret is missing | Section 1.3 |
| `Permission denied (publickey)` | The deploy key isn't authorized | Section 1.1, **Authorize** |
| `Host key verification failed` | `DEPLOY_KNOWN_HOSTS` is wrong, or the server key changed | **Don't just replace it.** Confirm the new fingerprint with the host first |
| `PHP 8.x … is below 8.3` or `needs a newer PHP` | `PHP_BIN` points at an old PHP | Fix `shared/deploy.env` (H3) |
| `missing extensions: …` | The 8.4 CLI lacks extensions | Enable them in cPanel → Select PHP Version → Extensions |
| `DB_OWNER_USERNAME is not set` | `shared/.env` is incomplete | Section 1.4 |
| Migration error during **Prepare** | The migration failed | Nothing went live: `current` still serves the old release. Fix it in a new pull request |
| `hsn:import failed` | A bundled HSN/SAC CSV is malformed (the message names the file and lines), or the owner credentials are missing | Nothing went live. Fix the CSVs in a new pull request (`docs/runbooks/hsn-import.md` §6) and deploy again |
| Health check keeps reporting the **old SHA** | OPcache is still serving the old release | Run `touch ~/.lsphp_restart.txt`, wait a minute, and run Deploy again. If that doesn't help, ask the host how to reset OPcache for the account, and record the answer here (H5) |
| Health check reports `"database":"fail"` | The database is unreachable or `.env` is wrong | Check `shared/storage/logs/laravel.log` |
| Deploy succeeded with a warning "the host's bot protection answered the runner's public check instead of the app" | The host's bot protection (Imunify360 or LiteSpeed) sent the runner an HTML challenge page with a script, with HTTP 200, instead of `/up`'s JSON. The server-side check passed, so the release is live and healthy | Nothing to do for this deploy. Section 7 says what to ask the host |
| Deploy succeeded with a warning "public check from this runner failed" | The host's firewall (Imunify360) blocked the runner's IP before LiteSpeed; the server-side check passed, so the release is live and healthy | Nothing to do if the site works in a browser. The summary shows the HTTP code and body. If it repeats for every run, see section 7 (ADR 0013, amendment of 1 Dec 2026) |
| **Upload the release** times out (Deploy #65) | The host's firewall slowed or dropped the runner's SSH connection | Run Deploy again by hand (Actions → Deploy → Run workflow, from `main`); nothing went live. If it repeats, see section 7 |
| `another deploy or rollback is running` | A previous run is still active, or was killed | Wait. If no run is active in GitHub, remove `~/apps/local-pos/.deploy.lock` |
| `the runtime user's database privileges don't match the matrix` | The runtime user has rights outside the matrix in `PrivilegeGuard`, usually a direct grant, because `enforce` has already revoked the cPanel group role's | Nothing went live. Run `php artisan db:privileges:check` in the release folder to see each difference, fix the grant as the owner, and deploy again (ADR 0016) |
| `the PIN pepper check failed` | `PIN_PEPPER_V{n}` is missing, shorter than 32 bytes, or no longer the value recorded for that version | Nothing went live. Restore the original value in `shared/.env` (section 5a). Never replace a pepper with a new value under the same version number |
| Health check reports `"pins":"fail"` | The current PIN pepper is missing or too short | Section 5a |
| `permissions:sync failed` | `config/permissions.php` is malformed (the command prints each problem), or a tenant's system roles couldn't be installed | Nothing went live. Run `php artisan permissions:sync` in the release folder to see the error, fix the catalogue in code, and deploy again (ADR 0018) |
| `the release is missing: …` | `deploy/package.sh` left something out of the archive (once, `lang/`, so Hindi fell back to English) | Nothing went live. Add the path to `deploy/package.sh`. CI's "Release package" job checks the same list (`remote.sh verify-release`), so the pull request should have failed first; if it didn't, add the path to `REQUIRED_RELEASE_PATHS` too |
| CI on `main` fails at `composer audit` or `npm audit`, and Deploy is skipped | A new advisory was published for a package we use (an issue labelled `security-advisory` says which; the daily Security audit opens it) | **Fix PR first**: a small PR that updates the package, lock file only, no `--force`, all four CI jobs green. Merge it before anything else; its deploy carries everything merged since. The issue closes itself on the next clean daily run (or run **Security audit** by hand) (ADR 0013, amendment of 1 Dec 2026) |
| A WARNING `Database privilege drift repaired (known recurrence)` in `laravel.log` | cPanel's scheduled grant synchronisation re-granted ALL to its group role, as it does about twice a day | Nothing to do. Section 8 |
| A CRITICAL `Database privilege drift …` line in `laravel.log` | A new kind of right came back, something other than a right (a trigger, an owner, a missing guard), or the repair couldn't fix it | Section 8. Don't click **Synchronize Grants** in cPanel → PostgreSQL Databases. If it says `remains after repair`, run `php artisan db:privileges:check` and fix it by hand |
| Drift at 06:20 and 18:20 UTC, sometimes 00:00 to 00:30, 441 grants each time (earlier 01:00, 07:00 or 19:00 UTC, 154 grants) | cPanel's scheduled grant synchronisation (ADR 0021) | Expected until the host stops it; section 8. A `trigger … is not in the allowlist` line means a trigger appeared that we didn't make: the repair drops it; find out who created it |
| `drift remains after repair` with `table … has no guard_delete trigger` (or `guard_truncate`, `guard_update`, `guard_insert`) | A guard was dropped. On 8 Dec 2026 the previous release's 5-minute repair ran between Deploy #45's `prepare` and `activate`, and dropped `guard_delete` on the new table `einvoice_coverage_withdrawals` as "not in the allowlist" | Since the ADR 0021 amendment of 8 Dec 2026, repair reinstalls missing guards as the owner, and the CRITICAL line's `fix` says how. By hand: `php artisan db:privileges:check --repair` in `current` (needs `DB_OWNER_USERNAME` and `DB_OWNER_PASSWORD` in the shared `.env`), or `php artisan migrate --database=pgsql_owner --force` with a release that has `2026_12_14_100000_reinstall_missing_guards` |

## 7. The host's bot protection and GitHub's runners

GitHub's runners come from shared cloud address ranges, which the host's protection (Imunify360, LiteSpeed's bot checks, cPHulk) treats as suspect. It has shown up three ways:

- **A challenge page instead of `/up`** (Deploy #70): HTTP 200, `text/html`, a page with a `<script nonce=…>`. The summary says "the host's bot protection answered instead of the app".
- **A block page** (HTTP 403 or similar) before LiteSpeed.
- **An SSH upload that times out** (Deploy #65).

None of these can deploy a broken release:

- the gate is the check run from the server over SSH;
- the public check only warns;
- a failed upload stops before anything goes live.

They do cost a re-run, and they hide a real outage from the public check.

**What to ask the host** (send it as written):

1. "Please exempt the path `/up` on pos.adaptiveenterprisesolutions.com from the Imunify360 / LiteSpeed bot challenge (captcha or JavaScript check). It's a health check that returns JSON to our deploy pipeline, and it carries no personal data."
2. "Our deploys connect over SSH with a key, from GitHub Actions runners. Please make sure SSH from GitHub's Actions IP ranges isn't rate-limited, greylisted or blocked by cPHulk or Imunify360 for our account. The current list is the `actions` key of https://api.github.com/meta. If allowing those ranges is too broad, please tell us what you can allow instead (for example key-only SSH for our user)."
3. "Is anything else on the server challenging or limiting requests from those ranges, so we can expect it?"

Record the host's answer and the date here.

## 8. Privilege drift (cPanel's grant synchronisation)

**What it is.** cPanel keeps a group role per database (`adaptiv1_pos`), and the runtime user (`posapp`) is a member of it. A scheduled cPanel job re-grants ALL on every table to that group, so for a while the runtime user inherits rights the matrix in `PrivilegeGuard` withholds: DELETE, TRUNCATE, REFERENCES and TRIGGER on every table, and INSERT and UPDATE where they're withheld. It has run at 06:20 and 18:20 UTC, sometimes between 00:00 and 00:30, adding 441 grants each time (ADR 0016, ADR 0021).

**It's expected on this host, and it's handled.**

- The scheduler runs `db:privileges:check --repair` every minute. It revokes the group's grants and records the repair, so a window lasts under a minute.
- Within the window, triggers owned by the table owner refuse what the grants would allow:
  - `guard_truncate` on every table;
  - `guard_delete`, `guard_update` and `guard_insert` where the matrix withholds them;
  - the books', document numbers' and audit logs' own triggers.

  cPanel's grants can't remove a trigger, and neither can the TRIGGER right (ADR 0021, amendment of 19 Dec 2026).

**Reading the log** (`shared/storage/logs/laravel.log`):

| Line | Level | Meaning |
| --- | --- | --- |
| `Database privilege drift repaired (known recurrence)` | WARNING | The usual re-grant, repaired. `clean_at` is the last clean check (the job ran after it), `detected_at` when it was found, and `repaired_at` when it was fixed, all UTC. `rights` gives each kind of right that came back, with its number of tables. Nothing to do |
| `Database privilege drift repaired: a new kind of right` | CRITICAL | Repaired, but a right no earlier repair saw (`new_rights`). Find out what changed on the host. Later windows with the same kinds are WARNINGs |
| `Database privilege drift repaired, with problems other than extra rights` | CRITICAL | Repaired, but something besides rights was wrong (`problems`): an unknown trigger (dropped), a missing guard (installed), an owner. Find out who did it |
| `Database privilege drift remains after repair` or `Database privilege repair failed` | CRITICAL | Not fixed. Follow `fix` in the same line, or the troubleshooting rows above |
| `Database privilege drift: the runtime user has rights it must not have` | CRITICAL | From the deploy's check (no repair): the deploy stops. See the troubleshooting row for `the runtime user's database privileges don't match the matrix` |

The first drift after the deploy that brought this logging is CRITICAL once, because no earlier repair recorded its kinds.

**Times for the host.** `php artisan db:privileges:history` (in `current`) lists the recorded windows from the platform audit chain, newest first, in UTC. The chain outlives the rotating log. Add `--limit=100` for more.

**What to ask the host** (send it as written, with a few lines from `db:privileges:history`):

1. "On our account's PostgreSQL database `adaptiv1_pos`, something re-grants ALL privileges on every table to the group role `adaptiv1_pos`, at about 06:20 and 18:20 UTC every day, and sometimes between 00:00 and 00:30 UTC. The exact times are below. Which job does this: cPanel's grant synchronisation, a backup or restore, or something else?"
2. "Can that job skip our application's runtime user `adaptiv1_posapp`, or not make it a member of the group role, or not re-grant at all for this database? We manage this database's privileges ourselves; the owner user `adaptiv1_posown` owns every object."
3. "Is there anything we should know before we stop it: for example, would cPanel's backups or the database list in cPanel stop working without those grants?"

Record the host's answer and the date here.

## Restore test log

| Date | Backup tested | Result | By |
| --- | --- | --- | --- |
| | | | |
