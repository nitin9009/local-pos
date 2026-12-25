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

The written result, the TDR-6 ADR and the crate list for approval go under `docs/` in this PR.

## How to remove the C0 tools

Run these from an ordinary PowerShell unless marked. None of them touches the 2019 Build Tools.

- **Rust (stable 1.101.0, at `D:\Software\rust`).** It has no entry in Settings → Apps: installing it on D: and then uninstalling the first copy on C: removed the shared "Rustup" entry. Remove it with rustup itself, with its two folders named for that command only:

  ```powershell
  $env:RUSTUP_HOME = 'D:\Software\rust\rustup'
  $env:CARGO_HOME = 'D:\Software\rust\cargo'
  & 'D:\Software\rust\cargo\bin\rustup.exe' self uninstall -y
  ```

  This deletes `D:\Software\rust\rustup` and `D:\Software\rust\cargo`. No environment variable or PATH entry was ever set, so there is nothing else to undo. The two `$env:` lines last only for that PowerShell window.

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

- **The spike itself:** delete the branch `spike/c0-tauri` and the folder `spikes/c0-tauri`. Its build output (`target/`, `node_modules/`) is inside that folder and isn't committed.
