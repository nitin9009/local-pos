# Counter app: build, release and update test

The counter app's installer and signed updates (ADR 0047 §10). Builds run on Windows only. Nothing here touches the database, and nothing uploads to the server except the steps you do by hand in §4.

**Status (26 Dec 2026):** Nitin's public key is in `tauri.conf.json`, and the release workflow signs and writes `latest.json`, from `main` only, after Nitin approves the run in the `counter-release` environment (§1a). The first release run on `main` (run #10, 26 Dec 2026) signed 0.1.0, and the update test passed the same day (§5). The draft "Local POS Counter 0.1.0" stays unpublished until the first real counter PC needs it. Publishing stays by hand (§4) until the approval workflow exists.

## 1. The update-signing key (once, by Nitin)

Claude never generates, sees or stores this key. In PowerShell on the dev PC, after `npm ci`:

```powershell
New-Item -ItemType Directory -Force "$env:USERPROFILE\.tauri"
cd D:\php\htdocs\project\local-pos\counter
npx tauri signer generate -w "$env:USERPROFILE\.tauri\local-pos-counter-updates.key"
```

- It asks for a password twice. Don't pass `-p`, so the password stays out of the shell history.
- It writes `local-pos-counter-updates.key` (the private key, encrypted with the password) and `local-pos-counter-updates.key.pub` (the public key).
- Back up the `.key` file and the password in your password manager, plus an offline copy.
- Send only the contents of the `.pub` file (`Get-Content "$env:USERPROFILE\.tauri\local-pos-counter-updates.key.pub"`). The public key only checks signatures; it can't make them. It goes into `plugins.updater.pubkey` in `counter/src-tauri/tauri.conf.json`.

### 1a. The `counter-release` environment (once, by Nitin)

The signing secrets live only in this GitHub environment. The environment is open to `main` only, and every run waits for Nitin's approval, so no other branch or pull request can sign an update. Create it **before** the first release run: a job naming an environment that doesn't exist creates it with no protection.

1. GitHub → `nitin9009/local-pos` → **Settings** → **Environments** → **New environment**. Name it `counter-release` and choose **Configure environment**.
2. **Deployment protection rules:**
   - tick **Required reviewers** and add `nitin9009`;
   - leave **Prevent self-review** unticked: you start the runs yourself, and it would stop you approving them;
   - choose **Save protection rules**.
3. **Deployment branches and tags:**
   - choose **Selected branches and tags**, then **Add deployment branch or tag rule**;
   - **Ref type** Branch, **Name pattern** `main`;
   - choose **Add rule**.
4. Leave **Environment secrets** and **Environment variables** empty here; the next step adds the secrets.

Then, in PowerShell, check that `gh auth status` shows nitin9009, and add the two secrets to the environment:

```powershell
Get-Content -Raw "$env:USERPROFILE\.tauri\local-pos-counter-updates.key" | gh secret set TAURI_SIGNING_PRIVATE_KEY --env counter-release --repo nitin9009/local-pos
gh secret set TAURI_SIGNING_PRIVATE_KEY_PASSWORD --env counter-release --repo nitin9009/local-pos
```

- The second command prompts for the password, so it stays out of the shell history.
- PowerShell adds a line break when it pipes the key into `gh`. The release job removes it: the key is base64 and has none of its own.

Check them (names only; values are never shown):

```powershell
gh secret list --env counter-release --repo nitin9009/local-pos
gh secret list --repo nitin9009/local-pos
```

- The first lists `TAURI_SIGNING_PRIVATE_KEY` and `TAURI_SIGNING_PRIVATE_KEY_PASSWORD`.
- The second (the repository's own secrets, which every branch's runs can read) must not list them. If it does, delete those copies:

  ```powershell
  gh secret delete TAURI_SIGNING_PRIVATE_KEY --repo nitin9009/local-pos
  gh secret delete TAURI_SIGNING_PRIVATE_KEY_PASSWORD --repo nitin9009/local-pos
  ```

**If the key is lost**, installed apps can't take another update: make a new key, release a version with the new public key, and reinstall that version by hand on every counter. **If it leaks**, do the same, and replace both secrets in the environment.

## 2. Build and install on the dev PC

Once per PC: the NSIS tools the build uses (6.9 MB, into `%LOCALAPPDATA%\tauri`, checked by SHA-256):

```powershell
cd D:\php\htdocs\project\local-pos
powershell -ExecutionPolicy Bypass -File counter\scripts\bundler-tools.ps1
```

Each build, in a new PowerShell window. The Rust settings last for that window only:

```powershell
cd D:\php\htdocs\project\local-pos
npm ci
$env:RUSTUP_HOME = 'D:\Software\rust\rustup'
$env:CARGO_HOME = 'D:\Software\rust\cargo'
$env:PATH = 'D:\Software\rust\cargo\bin;' + $env:PATH
cd counter
npx tauri build -- --offline
```

- **The build is unsigned.** That's enough to install and use it. An update also needs its installer signed, and the release workflow does that (§3). To sign one by hand for the update test, see §5 step 3.

- **The output** is `counter\src-tauri\target\release\bundle\nsis\Local POS Counter_<version>_x64-setup.exe`. On the host it's named `local-pos-counter_<version>_x64-setup.exe`, with no spaces.

**To install:** run the setup file. It asks for no admin rights. It installs into `%LOCALAPPDATA%\Local POS Counter`, adds "Local POS Counter" to the Start menu and opens the app.
- The window shows the version at the bottom, a "Receipt printer" panel and an "App updates" panel.
- **A4 and A5 copies** print through Windows' print dialog, on the paper chosen there, which starts at the printer's own default. The copy fills that paper inside its margin. For a true A5 copy, choose A5 under More settings → Paper size, or make A5 the office printer's default paper (Settings → Printers & scanners → the printer → Printing preferences). Printing through the app's own settings is #198.
- A PC without WebView2 fetches Microsoft's bootstrapper while installing, which needs the internet; Windows 11 already has WebView2.

**To uninstall:** Settings → Apps → Installed apps → Local POS Counter → Uninstall. The data folder `%LOCALAPPDATA%\com.adaptiveenterprisesolutions.localpos.counter` (logs, settings) stays; delete it by hand if wanted.

## Third-party notices

When a crate or an npm package in the app changes, CI's "Every shipped crate has its notice" fails until the notices file is regenerated. With the NSIS tools in place (§2):

```powershell
cd D:\php\htdocs\project\local-pos
$env:RUSTUP_HOME = 'D:\Software\rust\rustup'; $env:CARGO_HOME = 'D:\Software\rust\cargo'; $env:PATH = 'D:\Software\rust\cargo\bin;' + $env:PATH
node counter/scripts/notices.mjs
node counter/scripts/check-notices.mjs
```

Commit `counter/src-tauri/THIRD-PARTY-NOTICES.txt` with the change. A new licence must first be allowed in `deny.toml` and `about.toml`.

## 3. A release (by hand)

**The OpenSSL rule (Nitin, 26 Dec 2026; ADR 0047 §9).** No release goes to a real shop until the app's bundled OpenSSL is 4.1.2 or newer. OpenSSL is compiled into the app for SQLCipher (from A3-1), so only a new app release updates it. An OpenSSL or SQLCipher security fix means a new release.

- The workflow's first check, before anything is built (`counter/scripts/check-openssl.mjs`), fails a release whose `Cargo.lock` carries an older `openssl-src`. The OpenSSL version is the part after `+`: `400.1.0+4.1.0` carries 4.1.0.
- **Test release** (a box on **Run workflow**) lets an older OpenSSL through, for our own test PCs only. The draft is then a pre-release titled "Local POS Counter <version> (TEST, not for shops)". **Never publish a test release to the host (§4) while any real shop uses the counter app.** Its version is used up: the real release needs a higher one.
- A pull request's build may carry an older OpenSSL, with a warning: it is unsigned and never released.

**The escrow key rule (Nitin, 26 Dec 2026; ADR 0047 §7).** No release goes to a real shop until the escrow key is in place: `server/config/escrow.php` names a current key, and its `escrow-<id>.pub.pem` is in `server/resources/escrow`, so the app carries it compiled in. A3-1 went ahead before the key was generated (runbook `counter-key-escrow.md` §1).

- The workflow's second check (`counter/scripts/check-escrow.mjs`) fails a release without one, and always fails one whose key file is one of the server's test keys (`server/tests/Fixtures/escrow`); `build.rs` refuses to compile one in as well.
- **Test release** lets that through too, on the same terms as above: our own test PCs only, never published to the host while a real shop uses the app. A pull request's build passes with a warning.

**Building needs a native Windows Perl** for OpenSSL's configuration (A3-1). The workflows name Strawberry Perl on the runner (`OPENSSL_SRC_PERL`). On the dev PC, put XAMPP's Perl on the cargo process's PATH only, in that PowerShell window: `$env:PATH = 'D:\php\perl\bin;' + $env:PATH` (never the machine's PATH). The first build compiles OpenSSL and SQLCipher from source, which takes a while.
- Moving to a newer `openssl-src` is its own small pull request.

1. Raise `version` in `counter/src-tauri/tauri.conf.json` (and `package.version` in `counter/src-tauri/Cargo.toml` to match) in a pull request, and merge it.
2. GitHub → Actions → **Counter release** → **Run workflow** on `main`. There's no tag trigger: a tag can point at a commit that isn't on `main`.
3. The run:
   - builds the installer on Windows, unsigned;
   - waits for your approval: the release job shows **Review deployments**; tick `counter-release` and choose **Approve and deploy**;
   - signs it in the release job, the only place the signing secrets reach, with the version in the signature;
   - checks the signature as the app will, and writes `latest.json`;
   - attaches all four files to a **draft** release named "Local POS Counter <version>":
     - `local-pos-counter_<version>_x64-setup.exe`;
     - `local-pos-counter_<version>_x64-setup.exe.sig`;
     - `latest.json`;
     - `SHA256SUMS`.

   It uploads nothing to the server. A pull request runs the build only, unsigned.
4. Download the installer and `latest.json`. Check them in PowerShell: `Get-FileHash '<file>'` must equal each file's line in `SHA256SUMS`, ignoring case.

## 4. Publishing to the host (by hand, until the approval workflow exists)

The folder is `~/apps/local-pos/shared/counter-updates/`, served at `https://pos.adaptiveenterprisesolutions.com/counter-updates/`. Deploys create it and keep its files.

Before anything else: if the release's title says **"TEST, not for shops"**, stop. While any real shop uses the counter app, a test release is never published here (§3).

1. cPanel → **File Manager** → `apps/local-pos/shared/counter-updates/`.
2. **Upload the installer first:** `local-pos-counter_<version>_x64-setup.exe`. Wait until File Manager shows it complete, with the size from the release.
3. **Upload `latest.json` last**, replacing the old one.
   - A counter that checks in between still sees the old `latest.json`, which names an installer that's still there.
   - The `.sig` file isn't uploaded: its contents are inside `latest.json`.
4. **Keep the newest 3 installers.** Delete older `local-pos-counter_*_x64-setup.exe` files.
   - Never delete, edit or replace `.htaccess`. Deploys put it back from `deploy/counter-updates.htaccess`.
   - Nothing else belongs in the folder.
5. **Check it.** Open `https://pos.adaptiveenterprisesolutions.com/counter-updates/latest.json`.
   - It must show the new `version`, and a `url` ending in the installer's name.
   - In the browser's developer tools (Network), its response has `Cache-Control: no-store, no-cache, must-revalidate, max-age=0`.
   - Opening the `url` starts the installer's download.

**A bad release can't be withdrawn by putting an older one back:** the app installs only a newer, correctly signed version. Fix it by releasing a higher version. To pause updates, put the previous `latest.json` back: counters already up to date see nothing newer.

## 5. Update test on the dev PC

This proves, on staging's update folder:
- a broken signature is refused;
- a `latest.json` announcing a version other than the one signed is refused;
- the real update installs and reopens the app.

Use the §2 PowerShell window, with the Rust settings set. Keep the test files in `counter\src-tauri\target\update-test`: `target` is ignored by git.

1. **Install 0.1.0.**
   - Build 0.1.0 (§2, `npx tauri build -- --offline` in `counter`) and run `counter\src-tauri\target\release\bundle\nsis\Local POS Counter_0.1.0_x64-setup.exe`.
   - **See:** the app opens and shows "Version 0.1.0" at the bottom.
   - Close the app.
2. **Build 0.1.1, without committing it.**
   - In `counter\src-tauri\tauri.conf.json`, change `"version": "0.1.0"` to `"version": "0.1.1"`.
   - Build again, then copy the installer under its hosted name:

   ```powershell
   cd D:\php\htdocs\project\local-pos\counter
   npx tauri build -- --offline
   $dir = 'D:\php\htdocs\project\local-pos\counter\src-tauri\target\update-test'
   New-Item -ItemType Directory -Force $dir
   Copy-Item 'src-tauri\target\release\bundle\nsis\Local POS Counter_0.1.1_x64-setup.exe' "$dir\local-pos-counter_0.1.1_x64-setup.exe"
   ```

   - Don't run this installer yet.
3. **Sign 0.1.1 with your key.** The signer never asks for the password: without one it assumes an empty password and fails. So read it into this window only:

   ```powershell
   $secure = Read-Host 'Key password' -AsSecureString
   $env:TAURI_SIGNING_PRIVATE_KEY_PASSWORD = [Runtime.InteropServices.Marshal]::PtrToStringBSTR([Runtime.InteropServices.Marshal]::SecureStringToBSTR($secure))
   npx tauri signer sign -f "$env:USERPROFILE\.tauri\local-pos-counter-updates.key" --app-version 0.1.1 "$dir\local-pos-counter_0.1.1_x64-setup.exe"
   Remove-Item Env:TAURI_SIGNING_PRIVATE_KEY_PASSWORD
   ```

   - **See:** "Your file was signed successfully", and `local-pos-counter_0.1.1_x64-setup.exe.sig` beside the installer.
4. **Make the three test `latest.json` files.** Each goes in its own folder:

   ```powershell
   node scripts\update-manifest.mjs "$dir\local-pos-counter_0.1.1_x64-setup.exe" --broken-signature --out "$dir\1-broken\latest.json"
   node scripts\update-manifest.mjs "$dir\local-pos-counter_0.1.1_x64-setup.exe" --announce 0.1.2 --out "$dir\2-announces-0.1.2\latest.json"
   node scripts\update-manifest.mjs "$dir\local-pos-counter_0.1.1_x64-setup.exe" --out "$dir\3-real\latest.json"
   ```

   - **See:** each command says "The signature is ours and names 0.1.1." That proves your key matches the public key in the app.
   - The first two also warn "FOR THE UPDATE TEST ONLY…" before it.
5. **Upload the installer** (cPanel → File Manager → `apps/local-pos/shared/counter-updates/`): `local-pos-counter_0.1.1_x64-setup.exe` only.
6. **A broken signature is refused.**
   - Upload `1-broken\latest.json` as `latest.json`.
   - In the app, choose **Check for updates**. **See:** "Version 0.1.1 is available." and an **Install and restart** button.
   - Choose **Install and restart**. **See:** "Downloading and checking the update…", then "The update wasn’t installed: its download failed or its signature didn’t match. This version keeps running."
   - The app stays open, still showing "Version 0.1.0".
7. **A different version than the one signed is refused.**
   - Upload `2-announces-0.1.2\latest.json` as `latest.json`, replacing the last one.
   - **Check for updates**. **See:** "Version 0.1.2 is available."
   - **Install and restart**. **See:** the same refusal. The app stays at "Version 0.1.0", because the signature names 0.1.1.
8. **The real update installs.**
   - Upload `3-real\latest.json` as `latest.json`, replacing the last one.
   - **Check for updates**. **See:** "Version 0.1.1 is available."
   - **Install and restart**. **See:** the app closes, and the installer shows a progress bar and asks nothing. The app opens again by itself, showing "Version 0.1.1".
   - **Check for updates** again. **See:** "This is the latest version (0.1.1)."
9. **Read the log.** Open today's `counter-<date>.log` in `%LOCALAPPDATA%\com.adaptiveenterprisesolutions.localpos.counter\logs`; the date is in UTC. In order, it shows:
   - `"Counter app started"` with `"version":"0.1.0"`;
   - `"An update is available"` with `"available":"0.1.1"`, then `"Installing an update"`, then `"An update wasn't installed"` with `"detail":"The signature verification failed"`;
   - the same for `"available":"0.1.2"`, with a `detail` starting "The update was signed for version 0.1.1 but the update endpoint announced version 0.1.2.";
   - `"An update is available"` and `"Installing an update"` for 0.1.1;
   - `"Counter app started"` with `"version":"0.1.1"`.
10. **Clean up.**
    - In File Manager, delete `latest.json` and `local-pos-counter_0.1.1_x64-setup.exe` from `counter-updates/`. Leave `.htaccess`. Check that `https://pos.adaptiveenterprisesolutions.com/counter-updates/latest.json` shows the app's "Page not found" again.
    - Undo the version change: `git checkout -- counter/src-tauri/tauri.conf.json`. `git status` must show nothing changed.
    - Delete `counter\src-tauri\target\update-test`.
    - Optionally, uninstall the app (§2), and delete its data folder.

**Result, 26 Dec 2026 (dev PC, staging's update folder): passed.** 0.1.0 installed with the publisher "Adaptive Enterprise Solutions" and the notices beside the app. The 0.1.1 installer on the server matched the signed file byte for byte.

| Step | `latest.json` | The app | The log's `detail` |
| --- | --- | --- | --- |
| 6 | Broken signature (0.1.1) | Refused; stayed at 0.1.0 | "The signature verification failed" |
| 7 | Announces 0.1.2, with 0.1.1's installer | Refused; stayed at 0.1.0 | "The update was signed for version 0.1.1 but the update endpoint announced version 0.1.2…" |
| 8 | The real one (0.1.1) | Installed with no questions and reopened as "Version 0.1.1" (8 seconds from install to start); then "This is the latest version (0.1.1)." | none: "Installing an update", then "Counter app started" for 0.1.1 |

The server's test files were deleted afterwards (`latest.json` and the installer answer 404; the folder and `.htaccess` 403), and the test 0.1.1 was uninstalled.
