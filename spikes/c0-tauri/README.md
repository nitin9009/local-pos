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
