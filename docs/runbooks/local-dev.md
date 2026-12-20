# Runbook: local development

How to set up this Windows PC to work on Local POS against the hosted PostgreSQL. Decisions behind it: ADR 0001 (interim host), ADR 0006 (two database users), ADR 0009 (PHP 8.4, tests in CI only).

## 1. Prerequisites

| Tool | Version | Status on this PC (24 Nov 2026) |
| --- | --- | --- |
| Git | 2.4x or later | 2.52 installed |
| GitHub CLI (`gh`) | Any recent | Installed and logged in |
| Node.js | **24** (`.nvmrc`, CI, and `engines` in `package.json`) | 20.19.0 installed (19 Dec 2026): upgrade to 24 before running the front-end tests |
| Composer | 2.8 or later | 2.8.8 installed |
| PHP | **8.4**, beside XAMPP | 8.4.22 at `D:\php84`, with `pdo_pgsql`, `pgsql` and a CA bundle enabled (24 Nov 2026; `php.ini` backed up as `php.ini.bak-20261124-141203`) |
| OpenSSH client | Windows built-in | Installed |
| Docker Desktop | Not needed yet | Tests run in CI only (ADR 0009) |

### Node.js 24

The front-end tests need Node 24, the version CI uses: Vitest 5 and jsdom 31 don't start on Node 20. Install it either way:

- **nvm-windows** (to keep more than one Node version): install it from <https://github.com/coreybutler/nvm-windows/releases> (`nvm-setup.exe`), after uninstalling the existing Node.js from Windows Settings → Apps, as nvm-windows asks. Then, in a new terminal:
  ```powershell
  nvm install 24
  nvm use 24
  ```
- **The nodejs.org installer** (one version): download the **24.x LTS Windows Installer (.msi)** from <https://nodejs.org/en/download>, compare its SHA-256 with `SHASUMS256.txt` on the same site (`Get-FileHash .\node-v24.*-x64.msi -Algorithm SHA256`), and run it. It replaces Node 20.

Then check `node -v` (v24.x) in a new VS Code terminal, and run `npm ci` and `npm test` from the repository root.

## 2. Install PHP 8.4 beside XAMPP

XAMPP's PHP 8.2 in `D:\php\php` serves Apache and every other project under `htdocs`, and it is on the machine PATH. **Leave both untouched.** PHP 8.4 goes into its own folder and is used only inside this workspace.

1. Open <https://windows.php.net/download/> and download the latest **PHP 8.4.x, VS17 x64 Non Thread Safe** zip. Compare its SHA-256 with the value on that page:
   ```powershell
   Get-FileHash .\php-8.4.*-nts-Win32-vs17-x64.zip -Algorithm SHA256
   ```
2. Unzip it to `D:\php84`, so that `D:\php84\php.exe` exists. **Don't add `D:\php84` to the system PATH.**
3. Copy `D:\php84\php.ini-development` to `D:\php84\php.ini`, then edit `php.ini`:
   - set `extension_dir = "ext"`;
   - remove the leading `;` from these lines: `extension=bcmath`, `curl`, `fileinfo`, `gd`, `intl`, `mbstring`, `openssl`, `pdo_pgsql`, `pgsql`, `sodium`, `zip`;
   - set `memory_limit = 512M`.
4. PHP on Windows has no certificate bundle, so HTTPS calls (Composer, the breached-password check) need one:
   - download `cacert.pem` from <https://curl.se/docs/caextract.html> to `D:\php84\extras\ssl\cacert.pem`;
   - in `php.ini`, set `curl.cainfo = "D:\php84\extras\ssl\cacert.pem"` and `openssl.cafile = "D:\php84\extras\ssl\cacert.pem"`.
5. Reload VS Code (**Developer: Reload Window**). This workspace's `.vscode/settings.json` puts `D:\php84` first on PATH, **only in terminals opened inside this workspace**.
6. Check it:

   | Where | Command | Expected |
   | --- | --- | --- |
   | New VS Code terminal in this workspace | `php -v` | PHP 8.4.x |
   | Same terminal | `composer -V` | "PHP version 8.4.x (D:\php84\php.exe)" |
   | Same terminal | `php -m` | Lists `pdo_pgsql`, `pgsql`, `intl`, `bcmath` |
   | Any terminal outside this workspace | `php -v` | PHP 8.2.12 (XAMPP, unchanged) |

To use PHP 8.4 in a PowerShell window outside VS Code, for that window only: `$env:Path = "D:\php84;$env:Path"`.

To remove it later, delete `D:\php84`. Nothing else was changed.

## 3. SSH access to the server

Use a personal key for your own access. The deploy key for GitHub Actions is separate and is set up in PR-03.

1. Create a key:
   ```powershell
   ssh-keygen -t ed25519 -f $HOME\.ssh\localpos_ed25519 -C "local-pos dev"
   ```
2. In cPanel, open **SSH Access → Manage SSH Keys → Import Key**. Paste the contents of `localpos_ed25519.pub`, then click **Manage → Authorize**.
3. Connect once, to accept the server's host key:
   ```powershell
   ssh -p <SSH_PORT> -i $HOME\.ssh\localpos_ed25519 adaptiv1@s1376.use1.mysecurecloudhost.com
   ```
4. Optional: set user environment variables so you don't have to type the port and key each time. Neither is secret, but the port isn't stored in the repository.
   ```powershell
   [Environment]::SetEnvironmentVariable('LOCALPOS_SSH_PORT', '<SSH_PORT>', 'User')
   [Environment]::SetEnvironmentVariable('LOCALPOS_SSH_KEY', "$HOME\.ssh\localpos_ed25519", 'User')
   ```

## 4. Open the database tunnel

PostgreSQL listens only on `127.0.0.200:5432` on the server. The tunnel forwards `127.0.0.1:5433` on this PC to it.

```powershell
powershell -ExecutionPolicy Bypass -File scripts\tunnel.ps1 -SshPort <SSH_PORT>
```

This is the same as the brief's command, `ssh -N -L 5433:127.0.0.200:5432 -p <SSH_PORT> adaptiv1@s1376.use1.mysecurecloudhost.com`. The script adds a check that the port is free, binds the local end to `127.0.0.1` only, and keeps the connection alive. Keep the window open. In Git Bash, use `scripts/tunnel.sh <SSH_PORT>` instead.

Check the tunnel from a second window. This needs no database client and no password:

```powershell
powershell -ExecutionPolicy Bypass -File scripts\tunnel-check.ps1
```

`OK: PostgreSQL answered through the tunnel` means everything works.

## 5. Local `.env`

Copy `server/.env.example` to `server/.env`, then run `php artisan key:generate`. The file is never committed. Fill in the passwords yourself, wrap them in single quotes, and don't paste them into chat.

| Variable | Value |
| --- | --- |
| `DB_CONNECTION` | `pgsql` |
| `DB_HOST` | `127.0.0.1` |
| `DB_PORT` | `5433` |
| `DB_DATABASE` | `adaptiv1_pos` |
| `DB_USERNAME` | `adaptiv1_posapp` (runtime user) |
| `DB_PASSWORD` | yours |
| `DB_OWNER_USERNAME` | `adaptiv1_posown` (migrations only, ADR 0006) |
| `DB_OWNER_PASSWORD` | yours |

Migrations always run as the owner: `php artisan migrate --database=pgsql_owner`. Everything else uses the runtime user.

## 6. Everyday commands

Run these in a VS Code terminal in this workspace, so that `php` is 8.4.

| Task | Where | Command |
| --- | --- | --- |
| Install PHP packages | `server/` | `composer install` |
| Install Node packages (all workspaces) | repository root | `npm ci` |
| Generate route helpers for TypeScript | `server/` | `php artisan wayfinder:generate --with-form` |
| Code style | `server/` | `vendor/bin/pint` |
| Static analysis | `server/` | `vendor/bin/phpstan analyse` |
| Type check, lint, build | repository root | `npm run types:check`, `npm run lint`, `npm run build` |
| Front-end dev server | repository root | `npm run dev` |
| Front-end tests (Vitest, Node 24) | repository root | `npm test` |
| Back-end tests | GitHub Actions | Push the branch. Pest needs PostgreSQL 10, which runs only in CI for now (ADR 0009) |

## 7. Safety rules for the hosted database

The hosted database is **shared with the staging site**. Anything you run locally changes staging.

- **Never run** `migrate:fresh`, `migrate:reset`, `migrate:refresh`, `migrate:rollback`, `db:wipe`, or a seeder that truncates. The application blocks them (`DB::prohibitDestructiveCommands()`), but don't rely on that alone.
- **Migrations go forward only, and only after they're merged to `main`.** A migration run from an unmerged branch changes the staging schema before its code is deployed. New migrations are proven in CI on PostgreSQL 10 first.
- **Only test or anonymised data**, never real customer data (ADR 0001).
- **Keep query counts low.** The server is in US East, so each query from India costs latency. Use eager loading and no N+1 queries.

## 8. Troubleshooting

| Symptom | Cause | What to do |
| --- | --- | --- |
| `channel …: open failed: administratively prohibited` in the tunnel window | The host blocks SSH port forwarding | **Stop and report it.** The brief's fallback, a local Docker PostgreSQL, isn't installed (ADR 0009) |
| `Local port 5433 is already in use` | A tunnel is already open, or another program uses 5433 | Close it, or pass `-LocalPort 5434` and change `DB_PORT` |
| `REMOTE HOST IDENTIFICATION HAS CHANGED` | The server's host key changed | **Don't connect.** Confirm with the hosting provider first |
| `Permission denied (publickey)` | The key isn't authorised in cPanel | Repeat step 3.2, or pass `-IdentityFile` |
| `php -v` shows 8.2 in a VS Code terminal | The terminal was opened before the workspace setting took effect | Reload the window and open a new terminal |
