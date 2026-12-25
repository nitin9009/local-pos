# C0: Tauri spike (throwaway)

Phase 2's C0 (docs/plan/phase-2.md): a throwaway Tauri 2 app to decide Tauri or Electron (TDR-6) before any counter code. Nothing here ships, and nothing here is imported by `server/` or `packages/ui`.

Run on the dev PC (Windows 11, no receipt printer or scanner attached). Figures measured here are labelled "dev PC, not the reference PC"; the reference figures come from the low-end PC later.

Toolchain (not on PATH; set per command):

- Rust 1.101.0 stable, x86_64-pc-windows-msvc: `RUSTUP_HOME=D:\Software\rust\rustup`, `CARGO_HOME=D:\Software\rust\cargo`, cargo at `D:\Software\rust\cargo\bin\cargo.exe`.
- Visual Studio 2026 Build Tools, C++ only: `D:\Software\VSBuildTools`.
- WebView2 Runtime (Evergreen), already installed.

What it tries, and where the result goes:

- the billing layout from `packages/ui` in WebView2;
- ESC/POS printing at 58 and 80 mm, to a file and through the Windows spooler (a "Generic / Text Only" printer on FILE:);
- telling a keyboard-mode scan from typing;
- SQLCipher with FTS5 lookup timings;
- a key in the TPM (CNG, Platform Crypto Provider), with DPAPI as the fallback.

The written result is `docs/c0/result.md`, the decision ADR 0046 (provisional) and the approved crate list `docs/c0/crates.md`. This folder stays outside CI and the deploy: it isn't an npm workspace, Prettier skips it (`.prettierignore`), and `deploy/package.sh` packages `server/` only. Keep the test printer until A1's printing is done.

## Layout

- `src/`: the window. `app.tsx` shows `packages/ui`'s `BillingScreen` and the spike's panel; `scan.ts` is the scan detector (tests in `scan.test.ts`); `preview.ts` works a bill out with `calculateInvoice`.
- `src-tauri/src/`: `escpos.rs` (the encoder, with tests), `printer.rs` (RAW through the spooler), `store.rs` (SQLCipher, FTS5), `keys.rs` (TPM, DPAPI), `lib.rs` (the Tauri commands), `bin/c0probe.rs` (the headless measurements).
- `fixtures/receipt.json`: the sample bill the probe prints.
- `results/`: what the runs produced. The database, the wrapped key, spooled copies and screenshots stay on this PC (`.gitignore`).

## How to build and run

From this folder. The UI uses the repository root's `node_modules`; `npm install` here adds only `@tauri-apps/api`.

```powershell
npm install
npm run build        # the UI into dist/
npm test             # the scan detector
npm run types

$env:RUSTUP_HOME = 'D:\Software\rust\rustup'
$env:CARGO_HOME = 'D:\Software\rust\cargo'
$env:PATH = 'D:\php\perl\bin;' + $env:PATH   # OpenSSL's build needs a native Perl; this window only
cd src-tauri
& 'D:\Software\rust\cargo\bin\cargo.exe' build --release --bins
& 'D:\Software\rust\cargo\bin\cargo.exe' test --lib

.\target\release\c0probe.exe escpos      # prints both receipts RAW to the test printer
.\target\release\c0probe.exe db 50000    # SQLCipher and FTS5 timings
.\target\release\c0probe.exe keys        # TPM, then DPAPI (add --no-tpm to simulate none)
.\target\release\c0-spike.exe            # the billing window
```

Printing to the test printer makes it Windows' default while "Let Windows manage my default printer" is on. Put the default back afterwards (Settings → Bluetooth & devices → Printers & scanners).

## How to remove the C0 tools

Run these from an ordinary PowerShell unless marked. None of them touches the 2019 Build Tools.

- **Rust (stable 1.101.0, at `D:\Software\rust`).** It has no entry in Settings → Apps: installing it on D: and then uninstalling the first copy on C: removed the shared "Rustup" entry. Remove it with rustup itself, with its two folders named for that command only:

  ```powershell
  $env:RUSTUP_HOME = 'D:\Software\rust\rustup'
  $env:CARGO_HOME = 'D:\Software\rust\cargo'
  & 'D:\Software\rust\cargo\bin\rustup.exe' self uninstall -y
  ```

  This deletes `D:\Software\rust\rustup` and `D:\Software\rust\cargo`. No environment variable or PATH entry was ever set, so there is nothing else to undo. The two `$env:` lines last only for that PowerShell window.

  Two things A1a added there go with it. To remove them on their own instead, with the same two `$env:` lines first:
  - the toolchain `1.101.0` (about 630 MB), which rustup installed for `counter/src-tauri/rust-toolchain.toml`: `& 'D:\Software\rust\cargo\bin\rustup.exe' toolchain uninstall 1.101.0`;
  - cargo-deny 0.22.3: `& 'D:\Software\rust\cargo\bin\cargo.exe' uninstall cargo-deny`.

- **Visual Studio Build Tools 2026 (18.13.2, at `D:\Software\VSBuildTools`) and the Windows 11 SDK 10.0.28000 it installed.** Open the Visual Studio Installer, and on "Visual Studio Build Tools 2026" choose More → Uninstall. Or, elevated (UAC):

  ```powershell
  & "${env:ProgramFiles(x86)}\Microsoft Visual Studio\Installer\setup.exe" uninstall --installPath "D:\Software\VSBuildTools" --passive --norestart
  ```

  If the Windows 11 SDK 10.0.28000 is still listed in Settings → Apps afterwards, uninstall it there. Leave the Visual Studio Installer itself while the 2019 Build Tools are installed.

- **The test printer "C0 Generic Text (FILE)".** Elevated (UAC):

  ```powershell
  Remove-Printer -Name 'C0 Generic Text (FILE)'
  ```

  The "Generic / Text Only" driver stays installed; it is Windows' own inbox driver, harmless to leave. To remove it too, elevated: `Remove-PrinterDriver -Name 'Generic / Text Only'`. Afterwards check that the default printer is the one you want (Settings → Bluetooth & devices → Printers & scanners).

- **The spike's TPM key, database and wrapped key.** Before deleting the folder, run `spikes\c0-tauri\src-tauri\target\release\c0probe.exe cleanup`. It deletes the TPM key `LocalPOS-C0-spike-db-key` (kept in your user profile's key store) and the files in `results/`. No elevation needed.

- **The spike app's WebView2 data:** delete `%LOCALAPPDATA%\in.localpos.c0spike` (about 34 MB), which WebView2 made when the app ran.

- **The counter app's data folder** (A1a's first launch, 25 Dec 2026): `%LOCALAPPDATA%\com.adaptiveenterprisesolutions.localpos.counter` (about 11 MB: WebView2's data and the `logs` folder). Keep it while A1 is built; delete it when the counter app is no longer run on this PC. No elevation needed.

- **The spike itself:** delete the branch `spike/c0-tauri` and the folder `spikes/c0-tauri`. Its build output (`src-tauri/target/`, about 2.8 GB, and `node_modules/`) is inside that folder and isn't committed.

- **Downloaded crates:** removing Rust as above deletes the cargo home, including the crate cache (`D:\Software\rust\cargo\registry`, about 0.7 GB).
