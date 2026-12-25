# 0046. The counter app's shell: Tauri 2, not Electron (TDR-6)

- Status: Proposed (draft from the C0 spike, for Nitin's decision)
- Date: 2026-12-25
- Deciders: Nitin (product owner)
- Relates to: architecture.md TDR-6, §8 (offline sync), §14 (Phase 2), the risk table (web views differ); ADRs 0022 (devices), 0023 (cashier PINs), 0035 (web counter, §2 and §12), 0037 to 0039 (counter devices, sync), 0044 (posting counter bills); `docs/plan/phase-2.md` C0; the spike's result, `spikes/c0-tauri/docs/result.md`

## Context

The architecture chose Tauri 2 for the counter app, with Electron as the fallback "if web-view differences cause problems (validated in Phase 0)" (TDR-6). C0 is that check. It was a throwaway Tauri 2 app on the dev PC, in `spikes/c0-tauri/` on its own branch, with no receipt printer or scanner attached. It ran:

- `packages/ui`'s real `BillingScreen` in WebView2. Lookups came from a local SQLCipher database, and the totals from the TypeScript port of `InvoiceMath`;
- ESC/POS receipts for 58 mm and 80 mm, sent RAW through the Windows spooler;
- keyboard-wedge scan detection, tested with simulated keystrokes;
- SQLCipher with FTS5 over 50,000 items;
- the database key wrapped by the TPM (CNG's Platform Crypto Provider), with DPAPI as the fallback, all unelevated.

The figures are in the result. They come from the dev PC, not the reference PC. The lowest supported PC is still to be fixed on real hardware.

## Options

**A. Tauri 2 (the architecture's choice).** A Rust core, with the UI in the operating system's web view (WebView2 on Windows, which is Chromium-based and kept up to date by Windows).

**B. Electron.** Node.js and a bundled Chromium. Not built in C0. Its figures below come from its documentation and common experience, not from this PC.

## Trade-offs

| | Tauri 2 (measured in C0 unless marked) | Electron (not measured) |
| --- | --- | --- |
| **Size** | Release exe 7.0 MB, including SQLCipher, OpenSSL and the UI. WebView2 is shared and already on Windows 10/11, so nothing else ships. The installer (NSIS or MSI) adds little; it was not built, because building it needs tools fetched from GitHub. | A bundled Chromium and Node: typically 80 to 120 MB installed, more for a native SQLCipher module per Electron version. |
| **Memory** | 178 MB private memory at idle and 206 MB after billing: the app (under 10 MB) plus WebView2's 6 processes, with 50,000 items in the database. Shared with nothing else, unless Edge is open. | Typically 150 to 300 MB for one window. Chromium's processes are private to the app, not shared with Edge. |
| **Updates** | The Tauri updater plugin refuses unsigned updates, and that can't be turned off (R13). That suits the architecture's signed, staged releases with a server-side minimum version. WebView2 updates itself with Windows, so the engine moves under us; see Consequences. | electron-updater (Squirrel or NSIS). Signing is optional, so we would have to enforce it ourselves. The engine is pinned per release, so it stays stable but must be updated by us for security. |
| **Signing** | Two separate keys. The updater's minisign-style key signs update bundles; keep it offline, with a CI secret only for release builds. An Authenticode certificate signs the exe and the installer, so SmartScreen and antivirus trust it. Both are needed before the first shop install. | Authenticode is needed the same way. Update signing is optional and must be enforced by us. |
| **Printing** | ESC/POS bytes are built in Rust and written RAW to the spooler with `WritePrinter`. C0 showed the spooler passes them unchanged (result §2). No print dialog, and no browser print engine. A4 and A5 copies can still print from the web view. | The same, through a native Node module (for example a winspool binding) rebuilt for each Electron version, or through a helper process. Chromium's `webContents.print` handles A4 and A5. |
| **Security model** | The web view has no Node and no file system. The UI can call only the Rust commands the app registers. Capabilities (ACL) grant plugin permissions per window, and a strict CSP is set in config. Secrets (the database key, the device's private key) stay in Rust and never reach JavaScript. The Rust side is memory-safe. | Safe only if configured: `contextIsolation`, `sandbox`, no `nodeIntegration`, and a narrow preload bridge. Most of the past Electron advisories were in exactly these settings. Node in the main process widens what a compromised renderer can reach. |
| **Local database** | rusqlite with bundled SQLCipher and vendored OpenSSL, built from source, so nothing depends on the PC. A raw 32-byte key, so no PBKDF2 at start. | `better-sqlite3` with a SQLCipher build, a native module rebuilt for each Electron version. |
| **Skills and build** | Rust for the core: new to the team, but small (commands, printing, database, keys, sync). The UI is the same React and TypeScript in `packages/ui`. A Windows build needs the MSVC Build Tools, and Perl for OpenSSL. | All JavaScript. Native modules still need the same MSVC tools. |
| **Web-view differences** | WebView2 is Chromium, the same engine family as the back office's browsers. In C0 the billing screen rendered and worked from the keyboard with no changes (result §1). | None between PCs: Chromium is bundled. |

## Decision (proposed)

**Keep Tauri 2 for the counter app.** Electron stays the fallback, used only if the reference-PC test finds a WebView2 defect that can't be worked around.

1. Pin Tauri and every crate exactly, and commit `Cargo.lock`. The approved list is `spikes/c0-tauri/docs/crates.md` (to move into `docs/` with this ADR). Anything new is asked for first, as with Composer and npm.
2. **The Rust side holds:** printing (ESC/POS over a RAW spooler job), the local database (SQLCipher, FTS5), keys (TPM first, then DPAPI), the device's signing key, and sync. **The UI holds:** `packages/ui` screens and the calculators. The UI never sees a key.
3. **Commands are the only bridge.** No shell or file-system plugins. Capabilities grant `core:default` only, until a plugin is approved. The CSP stays strict: `script-src 'self'` and no `unsafe-eval`.
4. **Updates go only through the Tauri updater,** with its signing key kept offline. Authenticode-sign the exe and the installer. A server-side minimum version stops outdated counters from syncing (architecture §15).
5. **The WebView2 Evergreen runtime**, with the installer checking for it. The fixed-version runtime is the fallback if an Evergreen update ever breaks the counter.

## Consequences

- WebView2 updates itself, so a Chromium change could reach the counters before we test it. Mitigations:
  - test every release on the reference PC and on the current WebView2;
  - keep printing out of the web view, so receipts don't depend on it;
  - the fixed-version runtime remains the escape hatch.
- Rust is now part of the stack. CI needs a Windows runner with the MSVC Build Tools (and Perl, for OpenSSL from source) to build the counter. The server CI is unchanged.
- Signing needs two keys before the first shop install: the updater key and an Authenticode certificate. Both are kept out of the repository; the release runbook is written in A1.
- Before A1 and A2: fix the lowest supported PC, and repeat C0's measurements there (FTS5 timings, memory, the TPM path). Then print on a real 58 mm and 80 mm printer and scan with a real scanner. The dev PC had neither.
- Revisit if the reference PC shows a WebView2 rendering or input defect, or if the TPM path fails on the shops' PCs in a way DPAPI can't cover.
