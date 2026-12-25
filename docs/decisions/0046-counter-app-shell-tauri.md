# 0046. The counter app's shell: Tauri 2, not Electron (TDR-6)

- Status: Accepted as a draft (Nitin, 25 Dec 2026). **Provisional** until the measurements on the reference PC
- Date: 2026-12-25
- Deciders: Nitin (product owner)
- Relates to: architecture.md TDR-6, §8 (offline sync), §14 (Phase 2), the risk table (web views differ); ADRs 0022 (devices), 0023 (cashier PINs), 0035 (web counter, §2 and §12), 0037 to 0039 (counter devices, sync), 0044 (posting counter bills); `docs/plan/phase-2.md` C0; the spike's result, `docs/c0/result.md`, and its crate list, `docs/c0/crates.md`

## Context

The architecture chose Tauri 2 for the counter app, with Electron as the fallback "if web-view differences cause problems (validated in Phase 0)" (TDR-6). C0 is that check. It was a throwaway Tauri 2 app on the dev PC, in `spikes/c0-tauri/` on its own branch, with no receipt printer or scanner attached. It ran:

- `packages/ui`'s real `BillingScreen` in WebView2. Lookups came from a local SQLCipher database, and the totals from the TypeScript port of `InvoiceMath`;
- ESC/POS receipts for 58 mm and 80 mm, sent RAW through the Windows spooler;
- keyboard-wedge scan detection, tested with simulated keystrokes;
- SQLCipher with FTS5 over 50,000 items;
- the database key wrapped by the TPM (CNG's Platform Crypto Provider), with DPAPI as the fallback, all unelevated.

The figures are in `docs/c0/result.md`. They come from the dev PC, not the reference PC. The lowest supported PC is still to be fixed on real hardware.

## Options

**A. Tauri 2 (the architecture's choice).** A Rust core, with the UI in the operating system's web view (WebView2 on Windows, which is Chromium-based and kept up to date by Windows).

**B. Electron.** Node.js and a bundled Chromium. Not built in C0. **Its figures below come from Electron's documentation and common reports, not from a measurement.**

## Trade-offs

| | Tauri 2 (measured in C0 unless marked) | Electron (from documentation, not measured) |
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

## Decision (provisional until the reference-PC measurements)

**Keep Tauri 2 for the counter app.** Electron stays the fallback, used only if the reference-PC test finds a WebView2 defect that can't be worked around.

1. Pin Tauri and every crate exactly, and commit `Cargo.lock`. The approved list is `docs/c0/crates.md`. Anything new is asked for first, as with Composer and npm.
2. **The Rust side holds:** printing (ESC/POS over a RAW spooler job), the local database (SQLCipher, FTS5), keys (TPM first, then DPAPI), the device's signing key, and sync. **The UI holds:** `packages/ui` screens and the calculators. The UI never sees a key.
3. **Commands are the only bridge.** No shell or file-system plugins. Capabilities grant `core:default` only, until a plugin is approved. The CSP stays strict: `script-src 'self'` and no `unsafe-eval`.
4. **Updates go only through the Tauri updater,** with its signing key kept offline. Authenticode-sign the exe and the installer. A server-side minimum version stops outdated counters from syncing (architecture §15).
5. **The WebView2 Evergreen runtime**, with the installer checking for it. The fixed-version runtime is the fallback if an Evergreen update ever breaks the counter.

### Decided with it (Nitin, 25 Dec 2026), for A1

6. **The shop's default printer stays as it was.** Before each print the app reads the Windows default printer, and afterwards it puts it back, even when the print fails partway. No admin is needed, and "Let Windows manage my default printer" is left alone. The counter's printer settings say, in one line, that the app keeps the shop's default printer unchanged. A1 tests it, including a print that fails partway. (In C0, every print made the test printer the default.)
7. **Reprints are deliberate, marked and audited.** In C0, a simulated Enter sent to a minimised window pressed "Print again".
   - After a bill is saved, the focus goes to the scan box or "New bill", never to "Print again".
   - No key press on a minimised or unfocused window can print.
   - A reprint needs a deliberate action, prints "DUPLICATE / REPRINT" on the receipt, and is written to the audit log: who, when, which bill and the count.
   - Whether that marking is right under the GST invoice rules is CA question 35.
8. **Losing a device's database key is covered twice.**
   - **Prompt pushing stays,** with a warning at the counter when bills have waited unpushed beyond a setting (default 24 hours).
   - **A server-held backup of each device's database key:** wrapped for the server, and released only after an owner or Admin signs in and approves, audited.
   - A1's design carries the threat model: what a stolen database file plus a server breach exposes, compared with what the server already holds.
   - Refined by ADR 0047 §7 (Nitin, 25 Dec 2026): the backup is an offline key escrow. The host holds only its public key; the private key stays with Nitin, encrypted, with a backup; a restore is a runbook step after an owner or Admin approves it in the app, and recovered bills go through the quarantine.
9. **The crates and npm package in `docs/c0/crates.md` are approved for A1, on two conditions.**
   - A1 adds a CI check for licences and advisories (cargo-deny or similar, asked for first), with a policy that refuses GPL and AGPL and flags MPL.
   - Each item listed there for A1 is asked for when it is reached: the licence-notice tool, `@tauri-apps/cli` (it downloads NSIS or WiX), the updater plugin, and Perl on CI for OpenSSL.
10. **Scanning:** the longest gap between a scan's keys is a counter setting, default 35 ms, from 20 to 80 ms.
11. **Receipts print "Rs." for the rupee sign** for now. Hindi printed as an image comes later.
12. **Name search gets a budget per part.** A1 measures where its 4 to 45 ms go (the query, IPC and rendering) and sets a budget for each, because the reference PC will be slower than NFR-2's 50 ms allows at C0's figures.

## Consequences

- WebView2 updates itself, so a Chromium change could reach the counters before we test it. Mitigations:
  - test every release on the reference PC and on the current WebView2;
  - keep printing out of the web view, so receipts don't depend on it;
  - the fixed-version runtime remains the escape hatch.
- Rust is now part of the stack. CI needs a Windows runner with the MSVC Build Tools (and Perl, for OpenSSL from source) to build the counter. The server CI is unchanged.
- Signing needs two keys before the first shop install: the updater key and an Authenticode certificate. Both are kept out of the repository; the release runbook is written in A1.
- Before A1 and A2: fix the lowest supported PC, and repeat C0's measurements there (FTS5 timings, memory, the TPM path). Then print on a real 58 mm and 80 mm printer and scan with a real scanner. The dev PC had neither.
- **Provisional:** the figures above are the dev PC's. Revisit when the reference PC's are in, if the reference PC shows a WebView2 rendering or input defect, or if the TPM path fails on the shops' PCs in a way DPAPI can't cover.
