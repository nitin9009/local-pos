# Counter app: build, release and update test

The counter app's installer and signed updates (ADR 0047 §10). Builds run on Windows only. Nothing here touches the database, and nothing uploads to the server except the steps you do by hand in §4.

**Status (26 Dec 2026):** the release workflow builds and attaches the installer and `SHA256SUMS`. Signing (the `.sig`) and `latest.json` join it once Nitin's public key is in `tauri.conf.json`; until then §3 step 3 and §5 wait for it.

## 1. The update-signing key (once, by Nitin)

Claude never generates, sees or stores this key. In PowerShell on the dev PC, after `npm ci`:

```powershell
New-Item -ItemType Directory -Force "$env:USERPROFILE\.tauri"
cd D:\php\htdocs\project\local-pos\counter
npx tauri signer generate -w "$env:USERPROFILE\.tauri\local-pos-counter-updates.key"
```

- It asks for a password twice. Don't pass `-p`, so the password stays out of the shell history.
- It writes `local-pos-counter-updates.key` (the private key, encrypted with the password) and `local-pos-counter-updates.key.pub` (the public key).
- Check that `gh auth status` shows nitin9009, then add the two secrets:

  ```powershell
  Get-Content -Raw "$env:USERPROFILE\.tauri\local-pos-counter-updates.key" | gh secret set TAURI_SIGNING_PRIVATE_KEY --repo nitin9009/local-pos
  gh secret set TAURI_SIGNING_PRIVATE_KEY_PASSWORD --repo nitin9009/local-pos
  ```

  The second command prompts for the value.

- Back up the `.key` file and the password offline, apart from each other.
- Send only the contents of the `.pub` file. It goes into `plugins.updater.pubkey` in `counter/src-tauri/tauri.conf.json`.

**If the key is lost**, installed apps can't take another update: make a new key, release a version with the new public key, and reinstall that version by hand on every counter. **If it leaks**, do the same, and replace both secrets.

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

- **A signed build** (needed for updates) also needs the key in that window, typed rather than kept in history:

  ```powershell
  $env:TAURI_SIGNING_PRIVATE_KEY = Get-Content -Raw "$env:USERPROFILE\.tauri\local-pos-counter-updates.key"
  $secure = Read-Host 'Key password' -AsSecureString
  $env:TAURI_SIGNING_PRIVATE_KEY_PASSWORD = [Runtime.InteropServices.Marshal]::PtrToStringBSTR([Runtime.InteropServices.Marshal]::SecureStringToBSTR($secure))
  ```

  Close the window afterwards.

- **The output** is in `counter\src-tauri\target\release\bundle\nsis\`: `Local POS Counter_<version>_x64-setup.exe`, plus a `.sig` beside it when signed.

**To install:** run the setup file. It asks for no admin rights. It installs into `%LOCALAPPDATA%\Local POS Counter`, adds "Local POS Counter" to the Start menu and opens the app.
- The window shows the version at the bottom, a "Receipt printer" panel and an "App updates" panel.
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

1. Raise `version` in `counter/src-tauri/tauri.conf.json` (and `package.version` in `counter/src-tauri/Cargo.toml` to match) in a pull request, and merge it.
2. GitHub → Actions → **Counter release** → Run workflow on `main`. Alternatively, push a tag `counter-v<version>`; it must match the version, or the run stops.
3. The run builds on Windows, signs, and attaches the installer, its `.sig`, `latest.json` and `SHA256SUMS` to a **draft** release named "Local POS Counter <version>". It uploads nothing to the server.
4. Download the files. Check the installer: `Get-FileHash '<file>'` must equal its line in `SHA256SUMS`.

## 4. Publishing to the host (by hand, until the approval workflow exists)

The folder is `~/apps/local-pos/shared/counter-updates/`, served at `https://pos.adaptiveenterprisesolutions.com/counter-updates/`. Deploys create it and keep its files.

1. cPanel → File Manager → `apps/local-pos/shared/counter-updates/`.
2. Upload the installer **first**, then `latest.json` **last**, replacing the old one. A counter that checks in between then never sees a `latest.json` pointing at a missing file.
3. Delete installers older than the newest 3. Never delete or edit `.htaccess`: deploys put it back from `deploy/counter-updates.htaccess`.
4. Open `https://pos.adaptiveenterprisesolutions.com/counter-updates/latest.json`. It must show the new version, with `Cache-Control: no-store` in the response headers.

**A bad release can't be withdrawn by putting an older one back**: the app installs only a newer, correctly signed version. Fix it by releasing a higher version.

## 5. Update test on the dev PC

Needs signing wired (the public key in `tauri.conf.json`) and the folder on staging (§4).

1. **Build and install the old version.** Build 0.1.0 signed (§2) and install it. "Check for updates" says "The update server couldn’t be reached…" while there is no `latest.json` on the host.
2. **Build the new version.** In your working copy only, set `version` to 0.1.1 in `tauri.conf.json`, build signed, and make its `latest.json`; the release workflow writes the same format. Don't commit the version change.
3. **A bad signature is refused.** Upload the 0.1.1 installer, then a `latest.json` whose `signature` has one character changed.
   - In the app: "Check for updates" says "Version 0.1.1 is available.", but "Install and restart" says "The update wasn’t installed: … signature didn’t match. This version keeps running."
   - The version at the bottom still reads 0.1.0.
4. **A downgrade is refused.** Upload a `latest.json` that announces 0.1.2 but names the 0.1.1 installer and its true signature. The install is refused the same way, because the signature names 0.1.1.
5. **The real update works.** Upload the correct `latest.json` for 0.1.1. "Check for updates" says "Version 0.1.1 is available."; "Install and restart" closes the app, shows the installer's progress bar with no questions, and opens the app again.
   - The bottom now reads "Version 0.1.1".
   - The log (`%LOCALAPPDATA%\com.adaptiveenterprisesolutions.localpos.counter\logs`) has "An update is available", "Installing an update" and then "Counter app started" with version 0.1.1.
6. **Clean up.** Delete the test files from `shared/counter-updates/` (never `.htaccess`), and undo the version change (`git checkout counter/src-tauri/tauri.conf.json`). Uninstall the app if you want.
