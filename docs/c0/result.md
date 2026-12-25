# C0 result: the Tauri spike on the dev PC

- Date: 25 Dec 2026
- Where: the throwaway code is in `spikes/c0-tauri/`, outside CI and the deploy. Nothing in `server/` or `packages/ui` was changed.
- Decided on this result (Nitin, 25 Dec 2026): ADR 0046, provisional until the reference-PC measurements. It covers the default printer (§2.4), reprints, lost keys (§5.4), the crates (`docs/c0/crates.md`), the scan gap setting (§3.3), "Rs." on receipts and a budget per part of name search (§4.3).
- **PC: the dev PC, not the reference PC.** An Intel Core Ultra laptop CPU (Family 6 Model 189, 8 logical processors) on Windows 11 Home 26300, with WebView2 159.0.4402.78. It is much faster than a low-end counter PC, so every timing below is a lower bound.
- No receipt printer and no scanner are attached. Printing went to the "C0 Generic Text (FILE)" test printer (Generic / Text Only, port FILE:). Scanning was simulated with injected keystrokes.
- Raw results are in `spikes/c0-tauri/results/`:
  - `escpos.json`, `db.json`, `keys.json`, `keys-no-tpm.json`;
  - `scan-log.jsonl` and `drive-log*.txt`;
  - `receipt-58mm.bin` and `receipt-80mm.bin` (the bytes), with hex dumps;
  - screenshots (`*.png`, kept on this PC, not committed).

## Summary

| Question | Answer on the dev PC |
| --- | --- |
| Does `packages/ui`'s billing screen run in WebView2? | **Yes, unchanged.** Scan, search, totals, F9 payment, save and the receipt preview all worked from the keyboard. |
| ESC/POS on 58 and 80 mm? | **Yes.** 58 mm: 1,098 bytes (32 columns). 80 mm: 1,383 bytes (48 columns). The app's own receipt: 1,120 bytes. |
| Does the spooler pass RAW bytes through? | **Yes: byte for byte identical**, every time (four jobs). About 250 to 330 ms from opening the printer to closing the job. |
| Default printer | **It moved to the test printer on every print** ("Let Windows manage my default printer" is on). I put it back to Microsoft Print to PDF each time, though once 14 minutes late, and didn't change the setting. See §2.4. |
| Scan or typing? | **By timing**: 6 or more keys, each gap at most 35 ms, ending with Enter, no auto-repeat or chords. A burst at scanner speed was always a scan, and typing at 60 and 150 ms a key never was. Caught at the window, so a scan works wherever the focus is. |
| SQLCipher build and licence | **SQLCipher 4.21.0 Community** (SQLite 3.54.1), with OpenSSL 4.1.0 as the crypto provider, all compiled from source by `rusqlite` 0.44.0. Licences: SQLCipher BSD-3-Clause style (Zetetic), SQLite public domain, OpenSSL Apache-2.0. |
| FTS5 lookup, 50,000 items (dev PC, not the reference PC) | Barcode or SKU `=`: under 0.1 ms at p95. Name search: 1 to 8 ms at p50 and 3 to 10 ms at p95. Round trip from the billing screen through Tauri's IPC: 4 to 45 ms. NFR-2 asks for under 50 ms on the lowest supported PC. |
| Key: TPM or DPAPI? | **The TPM works here, unelevated**, through CNG's Microsoft Platform Crypto Provider (an Intel firmware TPM 2.0). DPAPI also works. The app uses the TPM. With no TPM it falls back to DPAPI; that was simulated, because it can't be observed on this PC (§5.3). |
| Size and memory | Release exe 7.0 MB (7,350,272 bytes), everything included. 178 MB private memory at idle, 206 MB after billing, across the app and 6 WebView2 processes. |
| Start | 417 ms to the window on a warm start, including the TPM unwrap and opening the database. About 2 s on the first start, including making the TPM key and loading 50,000 items. |

## 1. The billing layout in WebView2

The window shows `BillingScreen` from `packages/ui` exactly as the web counter uses it, imported from source. React, Vite and Tailwind come from the repository's root `node_modules`, so the UI is built from the same versions as the back office. The spike supplies what the server supplies on the web:

- `lookup`: a Tauri command answered from the local SQLCipher database (§4);
- `preview` and `save`: worked out in the window with `calculateInvoice`, `packages/ui`'s port of `InvoiceMath`, offline, as A4 will. Prices include tax, intra-state;
- `print`: a Tauri command that builds ESC/POS in Rust and prints RAW (§2), so no browser print dialog appears;
- `upiQr`: a Tauri command that makes the UPI QR as SVG offline (the `qrcode` crate). It is wired up but **not exercised in the run**, because the run paid by cash;
- `findCustomers` answers "not in the spike".

What was seen:

- Rendering matched the web counter: tokens, layout, the keyboard help and the receipt preview. The design tokens and theme are the web app's; fonts fell back to Segoe UI and Nirmala UI, which cover Devanagari.
- The keyboard flow worked: F2, scan, F9, Enter saved "C0/26-27/00001" and printed it.
- The billing screen kept working while scans arrived during "Updating…".
- The CSP is strict: `script-src 'self'`, no `unsafe-eval`, and `connect-src` limited to Tauri's IPC. Nothing was refused.
- Nothing in `packages/ui` had to change. Two small things A4 will want are noted in §3.4.

## 2. Printing ESC/POS through the Windows spooler

### 2.1 The encoder

`spikes/c0-tauri/src-tauri/src/escpos.rs` builds the receipt. It uses:

- **Commands:**
  - ESC @ (initialise) and ESC t 0 (code page PC437);
  - ESC a (alignment), ESC E (bold), GS ! (double size);
  - GS ( k (QR model 2, error correction M, the printer draws it);
  - ESC d (feed), GS V 66 0 (feed and partial cut), ESC p 0 25 250 (drawer kick on pin 2).
- **Widths:** font A is 12 dots, so 58 mm (384 dots) takes 32 columns and 80 mm (576 dots) takes 48.
- **Wrapping:** words wrap to the width. A label and amount that don't fit go on two lines. Nothing is ever cut, so an invoice number always prints whole. My first 58 mm attempt cut "W1/26-27/00042"; it was fixed, and a test now checks it.
- **On 80 mm only:** HSN codes and a four-column tax summary by rate. On 58 mm the HSN is left off the item line.
- **Characters:** PC437 has no rupee sign, so "₹" prints as "Rs". Typographic marks are sent as ASCII, and anything else becomes "?". **Devanagari can't be printed in a code page.** Hindi on a receipt would need the line drawn as an image (GS v 0 raster). That is a later decision, not tried here.

### 2.2 The bytes

- `spikes/c0-tauri/results/receipt-58mm.bin` (1,098 bytes) and `receipt-80mm.bin` (1,383 bytes), with `.hex.txt` dumps. They are the same sample bill: three lines, 5% and 18%, ₹865.00 paid in cash with ₹1,000.00 tendered, and a UPI QR.
- The app's own saved bill printed as `spikes/c0-tauri/results/app-receipt-80mm.bin` (1,120 bytes): an invoice-cum-bill of supply with a nil-rated line.

### 2.3 RAW through the spooler

`spikes/c0-tauri/src-tauri/src/printer.rs`:

1. `OpenPrinterW("C0 Generic Text (FILE)")`
2. `StartDocPrinterW` with `DOC_INFO_1`: datatype `RAW`, and `pOutputFile` set so the FILE: port writes there without a dialog
3. `StartPagePrinter`, `WritePrinter`, `EndPagePrinter`, `EndDocPrinter`
4. Each spooled file was compared with the bytes sent.

| Job | Bytes sent | Bytes written | Spooled file | Time |
| --- | --- | --- | --- | --- |
| 58 mm sample | 1,098 | 1,098 | identical | 249 ms |
| 80 mm sample | 1,383 | 1,383 | identical | 277 ms |
| App bill C0/26-27/00001 (80 mm) | 1,120 | 1,120 | identical | (in the app) |
| The same bill again, by "Print again" (by accident, §2.4) | 1,120 | 1,120 | identical | (in the app) |

The spooler passed RAW data through untouched with the Generic / Text Only driver. The time includes the spooler's own work; a real USB printer adds its transfer time. NFR-2 wants a bill saved and sent to the printer in under 1 s. Here, saving was in memory and sending took about 0.3 s, so it should be re-measured on the reference PC with a real printer.

### 2.4 The default printer moved on every print

"Let Windows manage my default printer" is on (`LegacyDefaultPrinterMode` = 0), so Windows makes the most recently used printer the default. **Every spike print made the test printer the default.** I put Microsoft Print to PDF back after each one and checked it (`SetDefaultPrinter` returned 0 each time), as you asked, without changing the setting.

**One print I didn't notice at first.** At 12:10 the first `SendInput` attempt (§3) sent keys to the spike's window while it was minimized. The bill was saved and the focus was on the billing screen's "Print again" button, so a simulated Enter pressed it and the bill printed a second time. I found it at 12:24, when the final check showed the test printer as the default again, and the receipt file's time showed the reprint. From 12:10 to 12:24 the test printer was the default; I put Microsoft Print to PDF back at 12:24 and it held over the following minute. The window-driving script now restores a minimized window before sending, and it refuses to send unless the spike is in front.

This matters in a shop. The counter app prints every bill, so on a PC with this setting on, the receipt printer becomes the default for everything, and a Word or browser print would go to the thermal printer. Options for A1, for you to choose:

- (a) the app reads the default before each print and puts it back afterwards (the spike records both: `default_before` and `default_after`);
- (b) the installer or the setup guide turns the setting off;
- (c) accept it.

(a) is invisible to the shop and needs no admin.

## 3. Telling a scanner from typing

### 3.1 The method

`spikes/c0-tauri/src/scan.ts` (`ScanDetector`, pure, with 10 Vitest cases):

- A keyboard-mode scanner types the whole code in one burst and ends with Enter.
- **A scan is:** at least 6 printable keys, every gap between them and before the Enter at most 35 ms, no auto-repeat (`event.repeat`), and no Ctrl, Alt or Meta.
- A gap over 35 ms starts a new burst, so typing followed by a scan still finds the scan.
- The minimum length, the gap and the terminator (Enter, or Tab on some scanners) are settings.

The app listens on `window` in the capture phase, so it sees every key before any control does.

- **With the focus in the scan box,** it leaves the box alone. The billing screen already adds an exact barcode match on Enter.
- **With the focus elsewhere** (another field, a button, nothing):
  1. it stops the Enter, so it can't press a focused button;
  2. it puts back the value the field had when the burst began, removing the scanned digits from it;
  3. it moves the code into the scan box and submits it.

### 3.2 Results (dev PC)

The scans were injected with `SendInput`. A one-call burst is like a scanner's stream of HID reports, and a paced burst like a slower scanner at 10 ms a key. Typing was injected with `SendKeys` at fixed gaps.

| Case | Focus | Measured | Decision | Outcome |
| --- | --- | --- | --- | --- |
| 13 digits, one-call burst | scan box | 38.7 ms in all, longest gap 6.1 ms | scan | item added (lookup 8.2 ms) |
| 13 digits, paced 10 ms a key | scan box | 129.5 ms, longest gap 15.0 ms | scan | item added |
| 13 digits typed, 60 ms a key | scan box | gaps over 35 ms | typing | the billing screen still added it: an exact barcode on Enter is added whether scanned or typed (its own rule) |
| "sham" typed, 150 ms a key | scan box | gaps over 150 ms | typing | search, 20 matches (lookup 27 ms) |
| 13 digits, one-call burst | Notes field (empty) | 22.6 ms, longest gap 3.9 ms | scan | sent to the scan box and added; Notes left empty |
| "ab" typed in Notes, then a 10 ms burst | Notes field | 129.7 ms, longest gap 10.5 ms | scan | sent to the scan box and added; Notes kept "ab" |

### 3.3 A caveat from the first run

The first run injected the "scans" with PowerShell's `SendKeys`. That waits for each key to be processed, so the bursts came 25 to 39 ms a key: slower than a scanner, and right at the 35 ms limit. One of them (longest gap 39.2 ms) was therefore taken as typing, and its digits stayed in the Notes field. That was the simulator, not the method, but it shows where the limit sits.

- Real keyboard-mode scanners send a key every 1 to 10 ms by default, and some let you set a delay. A scanner set to a long delay, or a Bluetooth scanner with lag, could exceed 35 ms.
- **The gap should be a counter setting**, defaulting to 35 ms and checked against the shop's scanner during setup. The reference-PC test with a real scanner should record its actual gaps; the spike logs them in `scan-log.jsonl`.

### 3.4 For A4 (no change made to `packages/ui`)

- The billing screen has no way for the app to hand it a scanned code. The spike sets the scan box's value and submits its form. A4 should add a prop or a handle such as `scan(code)`.
- Typing an exact barcode and pressing Enter adds the item, by design. The detector doesn't change that. It only decides what happens when the focus isn't in the scan box.

## 4. SQLCipher and FTS5 (dev PC, not the reference PC)

### 4.1 The build

- `rusqlite` 0.44.0 with `bundled-sqlcipher-vendored-openssl`: SQLCipher and OpenSSL are compiled from source into the exe, so nothing is taken from the PC.
- `PRAGMA cipher_version` reports `4.21.0 community`, `cipher_provider` reports `openssl`, `cipher_provider_version` reports `OpenSSL 4.1.0 23 Oct 2026`, and `sqlite_version()` reports 3.54.1. `ENABLE_FTS5` is in the compile options.
- Licences: SQLCipher Community Edition is BSD-3-Clause style (Zetetic; the notice goes in our documentation or about box). SQLite is public domain, OpenSSL Apache-2.0, and `rusqlite` and `libsqlite3-sys` MIT.
- **Building it needed a native Windows Perl** for OpenSSL's configuration. XAMPP's Perl 5.32.1 (`D:\php\perl\bin`) was put on the cargo process's PATH only. There is no NASM, so OpenSSL is built without assembly. Nothing was installed.

### 4.2 The database

- **Key:** 32 random bytes from `BCryptGenRandom`, given as a raw key (`PRAGMA key = "x'…'"`), so SQLCipher skips PBKDF2. The key is wrapped by the TPM (§5).
- **Schema:**
  - `items`, with plain indexes on `barcode` and `sku`;
  - an external-content FTS5 table on `name` and `sku`: `unicode61 remove_diacritics 2`, with prefix indexes for 2 and 3 characters.
- **Matching:**
  - Words become quoted prefix terms, all required ("asha basmati 5 kg" becomes `"asha"* "basmati"* "5"* "kg"*`), ordered by FTS5's rank, 20 at most.
  - The query builder keeps Devanagari vowel signs and virama, which aren't "alphanumeric". Without that, "चावल" would split into pieces.
- **Data:** 50,000 synthetic items (20 brands × 24 products × sizes, including 4 Hindi product names) with valid EAN-13 barcodes.

### 4.3 Timings

300 runs each, release build, warm cache, timed in Rust around the whole lookup (query and reading the rows).

| Lookup | Query | Found | p50 ms | p95 ms | max ms |
| --- | --- | --- | --- | --- | --- |
| barcode = | 8901000000019 | 1 | 0.014 | 0.074 | 0.50 |
| barcode = | 8901000499998 | 1 | 0.008 | 0.037 | 1.05 |
| sku = | SKU-012345 | 1 | 0.015 | 0.053 | 0.79 |
| fts prefix, 2 letters | sh | 20 | 7.920 | 9.599 | 29.89 |
| fts prefix | sham | 20 | 3.455 | 5.044 | 11.94 |
| fts two words | herbal shampoo | 20 | 4.268 | 5.881 | 7.45 |
| fts four words | asha basmati 5 kg | 7 | 3.733 | 5.520 | 9.26 |
| fts three words | tulsi ghee jar | 7 | 1.267 | 2.682 | 8.60 |
| fts, nothing found | zzqx | 0 | 0.078 | 0.160 | 0.80 |
| fts Devanagari | चावल | 20 | 3.899 | 5.296 | 7.67 |
| fts Devanagari prefix | बासमती चा | 20 | 4.606 | 6.435 | 8.12 |

Other figures:

| Measure | Value |
| --- | --- |
| Loading 50,000 items and rebuilding FTS5 | 1.30 s |
| Database file | 13.5 MB (14,135,296 bytes), encrypted: the header isn't "SQLite format 3" |
| Reopening with the raw key | 2.7 ms; first lookup after opening 1.2 ms |
| Opening with a passphrase instead (PBKDF2, 256,000 iterations) | 317 ms, which is why the app uses a raw key |
| Wrong key | refused on opening ("file is not a database"; SQLCipher logs an HMAC failure for page 1) |
| From the billing screen (IPC and JSON included) | 4 to 15 ms for an exact barcode, 25 to 33 ms for "sham", once 45 ms just after the window was restored |

The slowest searches are short prefixes ("sh"), which match thousands of rows before ranking. If the reference PC is slow there, the billing screen could wait for 3 characters before searching, or rank cheaply. Barcodes, the common case at a counter, are far below any limit.

## 5. The database key: TPM first, DPAPI as the fallback

### 5.1 TPM through CNG's Microsoft Platform Crypto Provider (unelevated)

`spikes/c0-tauri/src-tauri/src/keys.rs`, run as the normal user. Nothing was elevated.

| Step | OK | ms | Detail |
| --- | --- | --- | --- |
| open Platform Crypto Provider | yes | 3.5 | |
| read `PCP_PLATFORM_TYPE` | yes | 50.3 | TPM-Version:2.0 -Level:0-Revision:1.59-VendorID:'INTC'-Firmware:45875220.1482 |
| create persisted RSA-2048 key in the TPM | yes | 1,354 | the first run took 2,072 ms |
| wrap the 32-byte key (RSA-OAEP, SHA-256) | yes | 2.9 | 256 bytes |
| reopen the key by name (as after a restart) | yes | 18.0 | |
| unwrap and compare | yes | 98.1 | matches |
| delete the test key | yes | 15.5 | |

**Found in C0:** the Platform Crypto Provider refuses `NCRYPT_SILENT_FLAG` on `NCryptDeleteKey` (0x80090009, "Invalid flags specified"). The first run therefore left its test key behind. The code now passes no flags; I deleted the leftover key and confirmed it is gone ("Keyset does not exist").

### 5.2 DPAPI (current user)

| Step | OK | ms | Detail |
| --- | --- | --- | --- |
| `CryptProtectData` | yes | 0.8 | 296 bytes |
| `CryptUnprotectData` and compare | yes | 0.3 | matches |

### 5.3 With no TPM

This PC has a TPM, so a missing one couldn't be observed, and I didn't try to disable it.

- `c0probe keys --no-tpm` skips the provider and shows the fallback working (`spikes/c0-tauri/results/keys-no-tpm.json`).
- The app treats any failure to open the provider, create the key or wrap with it as "no TPM", and wraps with DPAPI instead. It records which it used (`"method": "tpm-pcp"` or `"dpapi"`) beside the database.
- The exact error a TPM-less PC gives should be recorded on such a PC, or on the reference PC if it has none.

### 5.4 What this means for A1 and A2

- **TPM:** the key can be used only by this Windows user on this PC's TPM. It can't be copied off the disk.
  - It is lost if the TPM is cleared, the motherboard is replaced or Windows is reinstalled. The local database then can't be opened.
  - Most of the database can be pulled again from the server. **Bills not yet pushed can't.**
- **DPAPI:** protected by the user's Windows password, not hardware. Lost if an administrator resets that password, and readable by anything running as that user.
- Either way, the counter should push promptly (ADR 0039 already does). A1 should decide whether lost keys need a recovery path, for example a second wrap with a key the server holds. That is a question for you, not something the spike decides.
- The counter should run under one Windows user: the TPM key and DPAPI blob are per user.

## 6. Size, memory and start

| Measure | Value |
| --- | --- |
| `c0-spike.exe`, release | 7,350,272 bytes (7.0 MB), including the UI (323 KB JS and 22 KB CSS before compression), SQLCipher, OpenSSL and Tauri. No installer was built (§7). |
| `c0probe.exe` (measurements only) | 4.4 MB |
| Memory at idle after start | 178 MB private, 414 MB working set, 7 processes (the app plus WebView2's browser, GPU, network, utility and renderer processes). Working sets double-count shared pages, so private memory is the fairer figure. |
| Memory after billing and printing | 206 MB private, 464 MB working set. The app itself: 9.6 MB private. |
| Warm start to window | 417 ms, including the TPM unwrap (about 100 ms) |
| First start | about 2 s: the TPM key, then loading 50,000 items |

## 7. Not tested, and for the reference PC

- A real 58 mm and 80 mm printer: the cut, the drawer kick, the QR's size, and print speed (USB, or network on port 9100).
- A real scanner's gaps (and Bluetooth lag). The QR on screen.
- The TPM-less path on a PC without a TPM.
- The same timings and memory on the lowest supported PC. **The lowest supported PC is not yet fixed.**
- An installer (NSIS or MSI), its size, and signing. `@tauri-apps/cli` wasn't installed, because its bundler downloads NSIS or WiX from GitHub. That is for A1, to be asked for.
- Hindi on receipts (raster printing).

## 8. What C0 changed on this PC

Everything is in the spike folder, except the items below. The README's "How to remove the C0 tools" covers each.

- **The default printer** moved to the test printer four times: two probe prints, the app's bill, and its accidental reprint (§2.4). I put back Microsoft Print to PDF each time; after the reprint it was 14 minutes late. It is Microsoft Print to PDF now.
- **A TPM key** named `LocalPOS-C0-spike-db-key` belongs to the spike app and stays until removed (`c0probe cleanup` deletes it, with the app's database and wrapped key). The probe's own test keys were deleted.
- **A WebView2 data folder** for the spike app, at `%LOCALAPPDATA%\in.localpos.c0spike` (34 MB). Every WebView2 app makes one.
- **Downloaded crates** in the D: cargo home's cache (`D:\Software\rust\cargo\registry`). Build output in `spikes/c0-tauri/src-tauri/target` (ignored by git).
- No environment variables, PATH or install locations changed. Perl was on the cargo process's PATH only. Nothing was installed and nothing ran elevated.
