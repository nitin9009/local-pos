# 0047. The counter app's shell, its logs, printing design and the offline key escrow (A1)

- Status: Accepted (Nitin, 25 Dec 2026). The budgets in §8 are provisional until the reference PC (A3, A9)
- Date: 2026-12-25
- Deciders: Nitin (product owner)
- Relates to: ADR 0046 (Tauri 2, and its decisions §6 to §12, which this ADR carries out); ADRs 0019 (interface text), 0022 (devices), 0023 (cashier PINs), 0025 (settings), 0035 (web counter), 0037 (one device per counter, handovers), 0038 and 0039 (sync), 0043 (reprints in the back office); `docs/plan/phase-2.md` A1 to A9; `docs/c0/crates.md`

## Context

C0 chose Tauri 2 (ADR 0046) and left A1 a list of decisions to carry out: the shop's default printer kept, deliberate and audited reprints, lost database keys covered twice, licence checks in CI, the scan gap setting and a budget per part of name search. A1 is split into three pull requests:

- **A1a**: the app's skeleton, this ADR and CI;
- **A1b**: the print service, and the reprint rules on the web counter too, in two parts: **A1b-1**, the reprint rules on `/counter` (server, shared screens, staging plan), and **A1b-2**, the app's print service in Rust with its tests;
- **A1c**: the per-user installer, the signed updater and the licence notices.

A1 closes when the app installs and opens on the dev PC. The figures that depend on hardware (A3's lookups, A5's save and print) are measured on the reference PC, which must be in hand before A3 starts (phase plan, checklist).

## Decision

### 1. Name and identity

- Display name: **Local POS Counter** (the window title, the product name and, from A1c, the installer and Start menu entry).
- App ID: **`com.adaptiveenterprisesolutions.localpos.counter`**.
- The same reverse-domain prefix names the data folder (§3) and every key the app creates: browser storage keys (`com.adaptiveenterprisesolutions.localpos.counter.locale`), and from A3 the TPM and DPAPI key names (`….db-key.v1`, `….device-signing.v1`).
- No other name changes: the repository, the server, the back office and the Composer and npm package names stay as they are.

### 2. Process model and commands

- **One app per Windows user.** `tauri-plugin-single-instance` (2.5.5, approved 25 Dec 2026) is registered first: a second launch hands over to the open app, which restores and focuses its window, and exits. Its arguments are never logged.
- One window (`main`). The Rust process holds everything with a secret or a side effect: from A1b printing, from A3 the database and keys, from A6 sync. The screens are `counter/src`, built from `packages/ui`.
- **Commands are the only bridge, and each is named twice:** in `build.rs` (the app manifest) and in `capabilities/default.json`. A command left out of either can't be called.
  - The capability grants `core:default` and the app's own commands only: no file system, shell, HTTP or opener plugin.
  - A1a has two commands: `app_info` (the version, nothing about the PC) and `client_log` (§4).
  - A command never returns a key, token or PIN to the screens, and checks what it is sent. No generic command ("run this SQL", "read this file") is ever added.
- **CSP:** `default-src 'self'; script-src 'self'`, with no `unsafe-eval` or `unsafe-inline` for scripts; `connect-src` only Tauri's IPC; `object-src`, `base-uri` and `form-action` `'none'`. Styles allow `'unsafe-inline'`, as in C0; A4 checks whether the billing screen works without it. `freezePrototype` is on.
- `unsafe_code` is denied for the crate. A1b's spooler calls and A3's CNG calls allow it in their own module only, where it is reviewed.

### 3. Data folder

- `%LOCALAPPDATA%\com.adaptiveenterprisesolutions.localpos.counter\`, Tauri's app-local data folder: per Windows user, never shared, with the user profile's permissions (that user, SYSTEM and Administrators).
- In it: `logs\` (§4); WebView2's profile (`EBWebView\`, Tauri's default); from A3 the database. Nothing is written beside the exe or in Program Files: the installer is per user (A1c).
- A counter is one Windows user's app. Another Windows user on the same PC gets their own folder and keys, and would be a different device needing its own sign-up (ADR 0022, ADR 0037).

### 4. Logs

- JSON lines in `logs\counter-YYYY-MM-DD.log` (UTC days, UTC times). The newest 14 files are kept; a day's file stops at 5 MB after one line saying so. No new crate: `counter/src-tauri/src/log.rs`.
- **Redacted before writing, two ways:**
  - **By name:** a field named for a secret or a person's details is written as `[redacted]` whatever it holds: PIN, key, token, secret, password, phone, mobile, GSTIN, nonce, signature, OTP, code, email, address and similar, in any spelling (`cashierPin`, `device_key`, `refreshToken`).
  - **By shape, in all other text** (messages, field values, panic messages): GSTINs in either case; 10 or more digits in any spacing (phone numbers, "+91 98765 43210"); long key-like strings (hex, base64, a JWT's parts); and the value after a word such as "PIN", "token", "Bearer" or "OTP" when it holds a digit or follows `:` or `=`.
  - UUIDs are kept: they identify bills and devices and aren't secrets. A short number with nothing to say what it is (a bare PIN) can't be told from a quantity, so a PIN is only ever passed in a field named for it, and fields named for it are always redacted.
- The screens never write logs themselves. `counter/src/log.ts` sends each line to `client_log`, which redacts it like any other; ESLint refuses `console.*` in `counter/src`. Uncaught errors and rejections are sent as messages only.
- A panic hook logs through the same redaction.
- **The test:** `no_pin_key_token_phone_or_gstin_reaches_a_log_line` fails if a PIN, key, token, phone number or customer's GSTIN reaches a line, by field name, nested, in free text or in a message, through the screens' path and the panic hook (CI's counter job).
- Logs are for finding faults, never records. They hold no bill lines, no customer and no amounts beyond what a fault needs.

### 5. Printing (built in A1b)

- **Rust builds the ESC/POS bytes** (C0's encoder, hardened: "Rs." for the rupee sign, long names wrapped, never cut) and writes them RAW to the spooler with `OpenPrinterW`, `StartDocPrinterW`, `WritePrinter` and `EndDocPrinter`. A4 and A5 copies still print from the web view through the Windows dialog.
- **The shop's default printer is kept** (ADR 0046 §6):
  - before each job, read the default (`GetDefaultPrinterW`); afterwards, put it back (`SetDefaultPrinterW`) if it moved, and check again about 2 seconds later, because Windows' "Let Windows manage my default printer" moves it after the job completes;
  - the restore runs on every path out of the print function, including errors. Release builds abort on a panic, so a guard that waits for unwinding isn't enough: a marker file holds the saved default while a job runs, and the next start puts the default back if the marker is still there;
  - no admin rights, and "Let Windows manage my default printer" is never changed. One line in the counter's printer settings says the app keeps the shop's default printer unchanged.
- **No print without the window and a deliberate action** (ADR 0046 §7):
  - Rust refuses a print unless the main window is visible, not minimised, focused and the foreground window;
  - a reprint is two steps: a confirmation that shows how many times the bill has printed ("Printed 2 times. Print a duplicate?"), then its confirm button. Rust issues a one-use token when the confirmation opens and accepts it only after a short delay with the window still focused, so held or injected keys can't open and confirm it in one burst;
  - after a save, the focus goes to the scan box or "New bill", never to "Print again".
- **A reprint is marked and audited:** "DUPLICATE / REPRINT" with the time it printed, on the receipt; recorded on the counter with who, when, which bill and the count (A5), and pushed to the server as a `bill_reprinted` entry (A6). CA question 35 asks whether the marking is right.
- **The web counter follows the same rules** (Nitin, 25 Dec 2026): focus after a save, the confirmation with the print count, and "DUPLICATE / REPRINT" with the time on `/counter`'s reprint. A1b carries a staging plan for it.
  - **As built in A1b-1:** the shared screens (`packages/ui`) put the focus on "New bill" or "New return" after a save, never on a print button (the A4 copy for a registered buyer is a click away, as before). A saved document prints by itself only while the window is in front and has the keyboard (`mayPrintNow`: the page is visible and `document.hasFocus()`); otherwise "Print the bill" (or "Print the credit note", "Print both") prints the original once.
  - "Print again" opens `ReprintConfirm`, an inline alert dialog with each document's print count and the marking. Focus starts on Cancel, and Escape cancels. "Yes, print again" records the copy first (`POST /counter/copies`, through `BillCopies::record()` as a `copy` on the till's paper, audited with the server's time); only then does the receipt print, marked "Copy" with "DUPLICATE / REPRINT · printed <time>". If it can't be recorded, nothing prints. An exchange records each document it reprints.
  - Only the user who saved the document, at that counter, records a reprint there (others get 404); older documents and other people's are reprinted from Bills with `sales.reprint` (ADR 0043).
  - The band reads "DUPLICATE / REPRINT · printed <time>" in Bills too (ADR 0043 amended).
  - The browser can't be stopped from printing a page a user prints by hand (Ctrl+P), nor a minimised window from being sent keys; the web counter's guard is the confirmation and the record. The app's Rust gate (above) is A1b-2.
  - A4 and A5 copies at `/counter` keep the original's marking, as ADR 0035 §11 has it, for the registered buyer to sign. Whether a second A4 or A5 should be a copy is an open question for Nitin and the CA.
- **Tests:** a fake printer that fails partway (the default is still restored), a real job aborted on the C0 test printer, and a key press sent to a minimised window (nothing prints).
- **As built in A1b-2:** the module `counter/src-tauri/src/print/`, with five commands (`printers`, `save_printer`, `begin_print`, `print_test`, `print_receipt`), each named in `build.rs` and allowed in the capability.
  - `escpos`: the encoder. "ORIGINAL FOR RECIPIENT" only where Rule 48 applies (never on a bill of supply). A reprint prints "COPY", then "DUPLICATE / REPRINT" in bold between two rules, with "Printed <time>" (the PC's local time, "25 Dec 2026, 8:25 pm") and "Print number N". The drawer opens only on an original.
  - `keeper`: the default printer. `begin()` saves it and writes `print-default.json` in the data folder; the guard it returns puts the default back on every way out (success, error, early return), and again 2 seconds later, then clears the marker if no later job has started. At start the app puts back a default left in the marker. Each move is logged with what it was and what it moved to.
  - `gate`: the window and the tokens. A token is 16 random bytes (`BCryptGenRandom`), bound to the purpose (print or reprint) and the document, used once, and good for 60 seconds. A reprint's token is refused for 600 ms after it was issued ("too soon" keeps the token, so the confirmation can be pressed again). Issuing and taking both need the window visible, not minimised, focused and Windows' foreground window. Tokens are never logged.
  - `spool`: the job. RAW bytes in 512-byte writes; a failed or zero-byte write aborts the job (`AbortPrinter`) and the default is still restored.
  - `win`: the only module that allows `unsafe`, with a SAFETY note on each block (the spooler, `GetDefaultPrinterW` / `SetDefaultPrinterW`, `EnumPrintersW`, the foreground window, random bytes and the local time).
  - The printer and paper are chosen on the counter's "Receipt printer" panel and kept in `printer.json` in the data folder. A test receipt prints from there, and "Print again" on it goes through `ReprintConfirm` with its count, so the reprint path is in use before bills are (A5).
  - Print counts are kept in memory until A5's database records reprints. Until A4's PIN sign-in, the confirmation's "recorded under your name" names nobody.
  - The `windows` crate is 0.62.2, the version Tauri 2.13.1 already compiles, rather than C0's 0.61.3: pinning 0.61.3 added nine packages, and 0.62.2 adds none (`docs/c0/crates.md` §8).
  - Tests: the fake printer that fails after N bytes (default kept, no count), a real `WM_KEYDOWN` posted to a minimised Win32 window (refused, no job), runs in CI; the aborted job on "C0 Generic Text (FILE)" is `#[ignore]`d in CI (no such printer there) and was run on the dev PC: the default was "Microsoft Print to PDF" before, straight after and 2.8 seconds after, with no job left in the queue.

### 6. Bills waiting to be pushed (built in A6)

- **A setting replaces the fixed 24-hour warning:** `sync.unpushed_warning_hours`, per counter (scopes tenant, branch and counter), default 24, range 2 to 72. Beyond it the counter warns, plainly and until the bills go. Declared in A6-0 (`config/settings.php`, "Warn at the counter app when bills haven't reached the server for"), pulled with the counter's settings and read by `store::settings::CounterSettings::unpushed_warning_hours`, which keeps it within 2 to 72.
- **The 1-hour notice stays, as a fixed, quiet status indicator, not a warning:** once a bill has waited an hour, the status bar shows how many wait and since when. It needs no action.
- New bills stop only when the lease runs out (ADR 0022), as before.

### 7. Lost database keys: the offline key escrow

A counter's database key (32 random bytes) is wrapped by the PC's TPM, or by DPAPI where there is no TPM (A3). If the PC dies before its bills are pushed, the database file can be copied off its disk, but the key can't. ADR 0046 §8 covers this twice: prompt pushing (§6), and a backup of each device's database key. Nitin decided its form on 25 Dec 2026:

- **The escrow's private key is never on the host.** Nitin generates it offline and keeps it encrypted, with a backup.
- **The host holds only the escrow public key.**
- **A restore is a runbook step** (below), after an owner or Admin of the business approves it in the app.
- **Recovered bills go through the quarantine**, accepted or rejected by an Admin, never posted on their own.

How it works:

1. **On the device (A3).** When the database is created, and again whenever the escrow key changes, the app encrypts its database key to the escrow public key: RSA-4096 with OAEP and SHA-256, through Windows CNG (no new crate). The OAEP label is `com.adaptiveenterprisesolutions.localpos.counter.db-key.v1:<device ID>`, so a blob can't be moved onto another device's record. It sends the blob, the key's ID and the label through the device API.
2. **On the server (its own PR, before A3).** The blob is stored insert-only against the device, with the escrow key's ID. The server can't open it. A new escrow key's ID in a pull tells devices to wrap again.
3. **When a counter's PC dies with bills unpushed:**
   1. The shop asks in the back office. An owner or Admin of the business approves a recovery for that device, audited.
   2. Nitin runs the restore runbook below. The export command refuses a device without an approved recovery, and writes the platform audit log.
   3. The recovered bills are uploaded into the quarantine (`sync_held_entries`), where an Admin accepts or rejects each one, as ADR 0039 already provides. Numbers already recorded by a handover go to the number quarantine (ADR 0037).
   4. The recovered key and the copied database are deleted once the bills are in.

**Runbook (the full text goes into `docs/runbooks/counter-key-escrow.md` with the server's escrow PR).** It uses OpenSSL 3 (Git for Windows' `openssl` is enough) on a PC that is offline while the private key is in use.

- **Generate (once, and at each rotation):**

  ```sh
  openssl genpkey -algorithm RSA -pkeyopt rsa_keygen_bits:4096 \
    -aes-256-cbc -out escrow-v1.key.pem          # asks for a passphrase
  openssl pkey -in escrow-v1.key.pem -pubout -out escrow-v1.pub.pem
  openssl pkey -pubin -in escrow-v1.pub.pem -outform DER | openssl dgst -sha256
  ```

  The last line is the key's fingerprint. Record it with the date; the server shows it beside the public key.
- **Store:** the encrypted private key on two encrypted USB drives kept in different places (as built: plain drives, with the key under a scrypt passphrase; see below). The passphrase lives in a password manager, with a sealed paper copy kept apart from the drives. The private key never goes on the host, into GitHub (not even as a secret), into chat, email or a cloud drive. Only `escrow-v1.pub.pem` goes to the server.
- **Back up and check:** twice a year, and after each rotation, decrypt a test blob from each drive (encrypt 32 random bytes to the public key with the same command the device uses, then decrypt), and record the date.
- **Rotate:** when a drive or the passphrase may be exposed, when someone who knew it leaves, and otherwise every two years:
  1. Generate `escrow-v2` as above and publish its public key.
  2. Devices wrap again on their next pull.
  3. When the server reports no device still on v1 (or only revoked ones), destroy every copy of v1.
  If v1 may be compromised, also revoke and hand over any device that can't re-wrap.
- **Restore** (only after the approval above):
  1. On the host, export the device's blob as a file: a Super Admin artisan command that checks the approval, writes `device-<id>.blob` and its label, and audits it. The blob is ciphertext.
  2. On the offline PC:

     ```sh
     openssl pkeyutl -decrypt -inkey escrow-v1.key.pem -in device-<id>.blob \
       -pkeyopt rsa_padding_mode:oaep -pkeyopt rsa_oaep_md:sha256 \
       -pkeyopt rsa_mgf1_md:sha256 -pkeyopt rsa_oaep_label:<label in hex> \
       -out db-key.bin
     ```

  3. Open the copied database with the counter's recovery mode (A9's install and recovery runbook) and the key. It exports the bills that weren't pushed, with their printed numbers, as a file.
  4. An Admin uploads that file in the back office; the bills wait in the quarantine for their decision.
  5. Delete `db-key.bin`, the blob and the copied database. Record the restore in the runbook's log.
- **WebView2 and the installer:** see §10.

**As built (the server's escrow PR, 26 Dec 2026).** Nitin approved this on 26 Dec 2026. The order of work became: this PR, then A3-1 and A3-2, then A2. Recovery approval, the export command and the restore runbook come in one PR before A9.

- **The public key ships in the repository**, as `server/resources/escrow/escrow-<id>.pub.pem`, and is compiled into the app.
  - `config/escrow.php` lists each key's fingerprint (the SHA-256 of its DER SubjectPublicKeyInfo) and names the current key. It names none until Nitin's v1 is in place.
  - The pull names only the current key's ID, never a key, so a server can't hand a counter its own key. Changing the current key is a pull request, released with an app that carries the key.
  - `EscrowKeysTest` fails on a file holding a private key, a key other than RSA-4096, a wrong fingerprint, or a current key that isn't listed.
- **`POST /api/v1/device/key-escrow`** (the `device` ability, through `App\Devices\KeyEscrows`) takes `escrow_key_id`, `db_key_id` (the device's own UUID for its database key), `label` and `blob` (base64 of 512 bytes).
  - It refuses with field errors (422) a key that isn't current, a label other than `…db-key.v1:<this device's ID>`, or anything but 512 bytes. While no key is current, it answers 409 `no_escrow_key`.
  - It is rate-limited to 10 a minute per address and 10 an hour per proven device.
- **`device_key_escrows` is insert-only: one row per device, escrow key and database key** (unique). Resending the same three is answered `already_held` (200), and the first blob is kept: OAEP is randomised, so a second wrap of the same key differs. A new database key or a new escrow key adds a row; nothing is replaced, and the newest row for a device wins.
  - The runtime user has SELECT and INSERT only, behind the UPDATE, DELETE and TRUNCATE guards (`NEVER_UPDATE`, `NEVER_DELETE`).
  - CHECKs tie the label to the row's `device_id`, and keep the key ID, the blob's length and alphabet, and its hash in shape.
  - The blob is stored as base64 text, not `bytea`, since PDO binds parameters as text.
- **Never a blob in a log, an answer or the audit log.**
  - Each stored blob is audited as `device.key_escrowed`, by the device, with the device, the key IDs and the blob's SHA-256.
  - The answer carries the same. The model hides the blob.
- **A pull's first page carries `escrow: {key_id, stored_db_key_ids}`**: the current key, and which of this device's database keys the server holds on it. A device whose key isn't listed sends its blob (A2: "the escrow blob reaches the server" is on A2's exit list).
- **`php artisan escrow:status`** checks the keys, then lists each business's active devices with whether a blob is held on the current key. Rotation (above) uses it.
- **`sync:test-device escrow <device ID> [--db-key=N]`** sends a test blob from the staging test device. Its blob is 512 random bytes, not a real wrap, so restore is tested with the restore PR.
- **The runbook** is `docs/runbooks/counter-key-escrow.md`. Nitin generates the key with Git for Windows' OpenSSL, in PowerShell, on an offline PC, straight onto the first USB drive. The commands were tried on a throwaway key, which was then deleted.
- **Plain drives, protected by the key's own passphrase** (Nitin, 26 Dec 2026). This replaces "two encrypted USB drives" under Store, above. Nitin's PC runs Windows 11 Home, which has no BitLocker To Go, and VeraCrypt isn't installed.
  - The private key is PKCS#8, encrypted with AES-256-CBC under a key that scrypt works out from the passphrase (N = 16384, r = 8, p = 32: 16 MiB, about 2 seconds a try).
  - The key is encrypted in the same command that makes it (`genpkey | pkcs8 -topk8`). It never exists on disk unencrypted, or under `genpkey`'s own weaker default PBKDF2.
  - Why scrypt and not PBKDF2: both work in Git for Windows' OpenSSL 3.5.4 (PBKDF2-HMAC-SHA512 at 2,000,000 iterations took about 1.7 seconds). Each scrypt guess needs 16 MiB of memory, which costs a graphics card far more than PBKDF2 does. The OpenSSL command line caps scrypt at 32 MiB when writing and when reading, so N stays at 16384 and p carries the work: about six times OWASP's minimum (N = 2^14, r = 8, p = 5).
  - The passphrase comes from a password manager: at least 6 random words or 24 random characters. It is kept there, plus a sealed paper copy apart from the drives.
  - The drives are two plain USB drives from a known brand, kept in different places. The key is written straight to the first with the PC offline, never to `C:`, and copied to the second.
  - The twice-yearly check reads the passphrase into the PowerShell window only, and OpenSSL takes it from there (`-passin env:`), never from a command line.
- **An OpenSSL or SQLCipher security fix means a new app release** (Nitin, 26 Dec 2026). Both are compiled into the counter app (A3-1, vendored through rusqlite's `bundled-sqlcipher-vendored-openssl`), so nothing on the PC updates them. A fix that affects how the app uses them is released as a new app version, through the signed updater (§10).

**As built (A3-1, the encrypted database and its key, 26 Dec 2026).**

- **A3-1 went ahead before the escrow key existed** (Nitin, 26 Dec 2026). No real shop can get a counter release before OpenSSL 4.1.2 anyway (§9), and until a shop uses the app there are no unpushed bills to lose.
  - The app compiles in every `escrow-v<N>.pub.pem` in `server/resources/escrow` (`build.rs`) and works with none. A file there holding a private key stops the build, and so does one of the server's test keys (`server/tests/Fixtures/escrow`, compared by PEM body), in every profile: no build carries a test key as an escrow key. The test keys are public keys only; no private key, test or real, is in the repository.
  - With no key for the ID a pull names, the app makes no blob and the database key stays unescrowed; every start logs which escrow key IDs the build carries, or a warning that it carries none. A release that carries the key makes the blob. That is the rotation path already (a new escrow key adds a row).
  - **The Counter release workflow refuses a release for a real shop while no escrow key is in place** (`counter/scripts/check-escrow.mjs`: `config/escrow.php` names a current key whose file is in `server/resources/escrow`, and no key file there is a test key). A test key is refused even with `--allow-missing`. A pull request's build and a "Test release" pass with a warning, as for OpenSSL.
  - A2's exit item "the escrow blob reaches the server" waits for the key. The key pair is due before the first release to a real shop, no longer before A3-1.
- **The key.** 32 bytes from `BCryptGenRandom`, given to SQLCipher as a raw key (`PRAGMA key = "x'…'"`), so no passphrase step runs. `db-key.json` beside the database holds its ID (a v4 UUID, the `db_key_id` the blob names), the method, the TPM key's name, the wrapped bytes and when it was made; never the key.
  - **TPM first:** a persisted, non-exportable RSA-2048 key in the Platform Crypto Provider, for this user, wrapping with OAEP and SHA-256. Its name is `com.adaptiveenterprisesolutions.localpos.counter.db-key.v1:<db_key_id>`: §1 named the prefix, and the key's ID keeps a new key from ever replacing one whose database was moved aside. It is made without the overwrite flag.
  - **DPAPI** (current user, with fixed entropy naming this use) only when, as the key is first made, the TPM can't make a key and unwrap with it. Either way the wrapped key is unwrapped once before anything depends on it.
  - **Unwrapping uses only the method recorded.** A TPM that fails is asked once more after 200 ms; it never falls back to DPAPI.
  - All CNG, DPAPI and crypt32 calls are in one module, `store/win.rs`, the only `unsafe` code in the store. Key bytes are wiped after use, as far as Rust can; SQLCipher holds the key in memory while the database is open.
- **When the key can't be had, nothing is deleted.** A missing or unreadable `db-key.json`, an unwrap that fails, or a key SQLCipher refuses moves `counter.db`, `counter.db-wal`, `counter.db-shm` and `db-key.json` aside together, renamed with one suffix (`.unopened-20261226-101500`, UTC; `-2`, `-3` if taken). The key file goes too, so the set stays whole for A9's recovery and can be put back by renaming if the cause was passing. The screens say plainly that the data couldn't be unlocked, that nothing was deleted and where the files are, and nothing else opens. The next start makes a new database.
  - Other failures (a database from a newer app, a migration, a disk error) move nothing; the screens say the data couldn't be opened.
- **The database.** `counter.db` in the data folder (§3), SQLCipher 4.21.0 Community with OpenSSL 4.1.0 (`rusqlite` 0.44.0, `bundled-sqlcipher-vendored-openssl`). It is opened on its own thread at start, since a first TPM key can take seconds. The app checks that SQLCipher is really linked (`cipher_version`), since plain SQLite would ignore the key.
  - `journal_mode = WAL`, `synchronous = FULL` (a printed bill survives a power cut), `temp_store = MEMORY` (no temporary table reaches a file unencrypted), a 5-second busy timeout.
  - Migrations are SQL written by hand, each in its own transaction, counted by `PRAGMA user_version`. A file from a newer app is left alone. Migration 1 makes `meta` and `escrow_blobs`.
- **The escrow blob** is made by `Store::escrow_blob` through CNG: the compiled-in key (refused unless RSA-4096), OAEP with SHA-256 and the label `…db-key.v1:<device ID>`. It is kept in `escrow_blobs` with its SHA-256, so the same blob is resent rather than a new one (OAEP is randomised, and the server keeps the first). A2 asks for it with the device's ID and the escrow key the pull names, sends it, and marks it sent.
  - The app and the server agree on fingerprints: a Rust test checks the server's fixture keys against `EscrowKeysTest`'s values. A test wraps to a throwaway RSA-4096 key, opens the blob with the right label and refuses it with another.
- **The build** needs a native Windows Perl for OpenSSL's configuration: `OPENSSL_SRC_PERL` names Strawberry Perl on the runners (CI and the release build), and XAMPP's Perl on the dev PC for the cargo process only. There is no NASM, so OpenSSL is built without assembly. `cargo-deny` allows SQLite's "blessing" and libtomcrypt's WTFPL (carried by `sqlcipher-src` but never compiled) for `sqlcipher-src` only.
- **Notices:** section 4 of `THIRD-PARTY-NOTICES.txt` now carries SQLCipher's licence, SQLite's blessing and OpenSSL's licence, read from the build crates' own sources, and `check-notices.mjs` fails if it doesn't name the exact `sqlcipher-src` and `openssl-src` the Windows build uses.
- **Tests:** the file has no SQLite header and no plain text, and is refused without its key or with another; the TPM path and its fallback, an unwrap failure moving the set aside byte for byte, and a refused key, with a fake TPM; real DPAPI in CI; the real TPM `#[ignore]`d in CI and run on the dev PC; `temp_store`, WAL and full syncs read back; and no key, wrapped key or blob in any log line.

**Threat model.**

| Threat | What it exposes | Why it is bounded |
| --- | --- | --- |
| A counter's database file is copied (a backup, a stolen disk) | Nothing: it is encrypted, and its key is wrapped by that PC's TPM or that Windows user's DPAPI | The key can't be exported from the TPM. DPAPI needs that user's Windows sign-in. |
| The whole counter PC is stolen while signed in to Windows | That counter's database: bills, the customers it billed, cashier PIN hashes (never PINs) | The same as any POS PC. Revoking the device wipes it on its next start (ADR 0022); a Windows password and BitLocker are advised. Nearly all of it is already on the server. |
| The host is breached (database and files) | The escrow blobs and the public key, plus everything the server already holds | The blobs can't be opened without the offline private key. A breach plus stolen database files still opens nothing: the only data on a counter that the server lacks is its unpushed bills, minutes to hours of them. |
| The escrow private key is stolen (a drive and its passphrase) | Any counter database whose file the thief also gets, through its blob | It needs the key, its passphrase, the host's blobs and the database files together. Rotation (above) closes it, and what it would open is mostly what the server already holds. |
| A restore nobody asked for | One counter's database | The export command needs an owner's or Admin's approval and writes the platform audit log; the recovered bills post only when an Admin accepts them. The operator who holds the key and host access is trusted, as host access already gives them the synced data. |
| A blob is put on another device's record | Would decrypt to a key that opens nothing there | The OAEP label binds each blob to its device ID and key version. |
| Both copies of the private key are lost | No restore is possible until a new key is in place | The counters keep working, and only unpushed bills on a dead PC are at risk, as without the escrow. Generate a new key; devices wrap again. |
| A key, PIN or token reaches a log | Whatever leaked | §4's redaction and its test, on every line. |

### 8. Name search budgets (provisional)

ADR 0046 §12 asked where name search's 4 to 45 ms (C0, dev PC) go. The search is split into three parts, each with a budget:

- **query**: the SQLCipher FTS5 lookup, timed in Rust and returned with the answer. 20 ms.
- **IPC and JSON**: the rest of the round trip. 10 ms.
- **render**: from the answer to the list painted. 15 ms.

Together that is 45 ms, inside NFR-2's 50 ms. `counter/src/perf.ts` holds the budgets and a timer that puts marks on the Performance timeline and names the parts over budget. A3 wires it into the search and measures on the reference PC; the budgets are set there, and A9 confirms them.

**As built (A3-2, the local data, 26 Dec 2026).** As approved with A3's plan (Nitin, 26 Dec 2026). No new crate.

- **The tables.** Migration 2 makes a local table for each payload in `SyncTables::PAYLOAD`, named for it, with its columns (`store/synced.rs`; decimals and JSON kept as text, booleans as 0 or 1), plus `cashiers` and `settings`. **No foreign keys** (ADR 0038 §7). `customers` leaves out `is_customer`.
- **Applying a page** (`store/pull.rs`), all or nothing in one transaction with the cursor it ends at:
  - rows upserted by ID; a variant whose item hasn't arrived is kept and not found until the item comes;
  - archived rows kept with `archived_at`; `is_customer: false` deletes the customer;
  - a pull's first page replaces the cashiers and settings in full, and keeps the escrow key's ID and the database key IDs the server holds (for A2);
  - `accepted_through` kept for A6;
  - **a full pull is the whole truth.** A first page with no cursor stored starts a new generation; every row a page brings is stamped with it, and when the full pull ends, rows of older generations are deleted. That keeps a counter right after a server restore (`sync:reset`), where the server has lost rows the counter still holds, while the counter keeps working during the pull. `full_resync` only forgets the cursor;
  - a page that isn't what ADR 0038 §7 says (a missing column, a value of another type, an ID or decimal or date in another form) is refused whole, and the error names the table, row and column, never a value;
  - a table or column this app doesn't know is skipped, and the table's name logged. A later migration that adds one must forget the cursor, so the next pull brings its rows;
  - tombstones: none yet (ADR 0038 §3); their section comes with the first tombstoned table.
- **Finding items** (`store/search.rs`, the `search_items` command):
  - a code (printable ASCII, no spaces, up to 32 characters) by `=` on an index: the barcode in its stored form (`Barcodes::lookupForm`), then the SKU upper-cased (`ItemList::bySku`); a pack's barcode returns its pack;
  - otherwise names through FTS5: each word a quoted prefix term (quotes doubled, so nothing typed is FTS5 syntax), all required, by rank, 20 at most, 8 words and 100 characters at most;
  - **the tokenizer is `unicode61 remove_diacritics 2 categories 'L* N* Co M*'`**: Devanagari vowel signs, virama and candrabindu are marks (M*), kept inside words. A test shows FTS5's default finding "किताब" for "का"; with M* only "काजू" is found;
  - the index is contentless (`contentless_delete`, rowid = the variant's rowid) and holds only variants that can be sold: the variant and its item there and unarchived. An entry is the item's name, its brand's and the option values, and the SKU. A page refreshes the entries of the items, variants and brands it touches; a full pull that drops rows rebuilds the index.
- **Settings by type** (`store/settings.rs`): an accessor per counter setting, with the catalogue's default when a value is missing or of another type, and the scan gap kept within 20 to 80. `server/tests/Fixtures/counter-settings.json` holds the types, defaults and options; the server's `CounterSettingsFixtureTest` keeps it equal to `config/settings.php`, and the Rust tests keep the accessors equal to it.
- **Recorded pull answers** (`server/tests/Fixtures/sync/pull-answers.json`): five answers in order, covering every synced table and column (a full pull over two pages with a child before its parent, an incremental pull with archives and a rename, `full_resync`, and a full pull after a restore). Server tests run in CI only, so the answers are written to the pull's contract rather than captured; the server's `PullFixtureTest` holds each one to what `SyncPull` sends today (the same keys on each kind of page, every table, each row's columns and types, the settings, cashier and escrow fields), so a change to the pull fails there until the answers, and the counter, follow it.
- **Timing.** The search box (`counter/src/lookup.tsx`) times each search with `SearchTimer`: Rust's query time comes with the answer, and the render is measured on the next animation frame. Each search's parts are logged (numbers, how it was found and how many; never what was typed), as a warning when a part is over budget; the total is shown. Two ignored tests do the measuring (runbook `counter-timing.md`): `lookup_timings_with_20000_variants` (the query part, through the real applier into an encrypted database) and `seed_the_apps_database_for_timing` (puts the same variants into the app's own database for timing from the screen, only with `LOCAL_POS_SEED_TIMING=yes` and only into a database that has never pulled; the first real pull drops them).
- **Dev PC figures** (not the reference PC; release build, 300 runs each, warm, 20,000 variants):

| Lookup | Text | Found | p50 ms | p95 ms | max ms |
| --- | --- | --- | --- | --- | --- |
| barcode = | 8900000000104 | 1 | 0.057 | 0.060 | 0.15 |
| barcode = | 8900000199907 | 1 | 0.056 | 0.058 | 0.08 |
| SKU = | sku-012345 | 1 | 0.093 | 0.099 | 0.42 |
| name, 2 letters | sh | 20 | 1.955 | 3.013 | 8.21 |
| name, prefix | sham | 20 | 1.261 | 1.849 | 3.12 |
| name, two words | herbal shampoo | 20 | 0.977 | 1.376 | 10.85 |
| name, four words | asha basmati rice 5 | 10 | 3.387 | 4.977 | 6.46 |
| name, nothing found | zzqx | 0 | 0.164 | 0.201 | 0.25 |
| name, Devanagari | चावल | 20 | 0.623 | 0.898 | 4.65 |
| name, Devanagari prefix | बासमती चा | 20 | 0.769 | 1.152 | 8.36 |
| name, Devanagari brand | आशा | 20 | 0.671 | 0.780 | 1.22 |

  Loading the 20,000 variants through the applier (100 pages of 500 rows, search index included) took 1.89 s; the encrypted file is 13,713,408 bytes. Every lookup's p95 is under 5 ms, a quarter of the query budget; the slowest single run was 10.85 ms. The whole search from the screen (query, bridge and render) is measured by the runbook's §3, on this PC and on the reference PC; **A3-2 closes with the reference PC's figures under 50 ms.**

### 9. Scanning, Rust, CI and tools

- **The scan gap is a counter setting:** `counter.scan_max_gap_ms` (ADR 0025), "Longest gap between a barcode scanner's keys (milliseconds, 20 to 80)", default 35, with tenant, branch and counter scopes, sent to counters in every pull. The detector lives in `packages/ui` (`ScanDetector`, `scanGapMs`) for the app and the web counter, and keeps any value it is sent within 20 to 80. `ScanGapSettingTest` keeps the setting and `SCAN_GAP_MS` equal.
- **Rust 1.101.0 is pinned** in `counter/src-tauri/rust-toolchain.toml`, with rustfmt and clippy.
- **CI** (only when `counter/`, `packages/ui`, `server/lang/hi.json`, the npm lock or the CI workflow changes):
  - a Windows job: the screens built, `cargo fmt --check`, Clippy with warnings as errors, and `cargo test`;
  - a Linux job: `cargo deny check` (cargo-deny 0.22.3, installed with `cargo install --locked` and cached). It refuses GPL, AGPL and LGPL, a known vulnerability, a yanked crate or an unknown source, and lists MPL-2.0 crates as a warning (`deny.toml`).
  - The screens' types, ESLint and Vitest run in the existing frontend job, and they build there with no network.
  - A later PR may add a daily advisory run beside `security-audit.yml`.
- **Translations:** the counter's screens use the server's `lang/hi.json`, bundled at build time; TranslationsTest checks `counter/src` too.
- **A1c's tools are approved** (`docs/c0/crates.md` §9): `@tauri-apps/cli` 2.13.1 (25 Dec 2026), `tauri-plugin-updater` 2.14.1 and `cargo-about` 0.9.3 (26 Dec 2026).
- **Perl for A3:** the Windows runner has Git's MSYS Perl first on bash's PATH (5.44.0, "cygwin"), which OpenSSL's build refuses for MSVC, and Strawberry Perl at `C:\Strawberry\perl\bin\perl.exe`. A3's build calls Strawberry's explicitly (Nitin, 26 Dec 2026). On windows-2025 (26 Dec 2026) it is Perl 5.42.0 on MSWin32; the release workflow prints it on every run.
- **The bundled OpenSSL: no real shop below 4.1.2** (Nitin, 26 Dec 2026).
  - **The decision.** A3-1 pins `openssl-src` 400.1.0+4.1.0, the newest published. As a hard rule, no release goes to a real shop until `openssl-src` carries OpenSSL 4.1.2 or newer. Moving to it is its own small PR. An OpenSSL or SQLCipher security fix means a new app release (§7, as built).
  - **The check.** The release workflow's first step, `counter/scripts/check-openssl.mjs`, refuses a release whose `Cargo.lock` carries an older `openssl-src`.
    - "Test release" lets one through as a pre-release titled "TEST, not for shops", which is never published to the host while a real shop uses the app (runbook `counter-release.md` §3 and §4).
    - Pull-request builds pass with a warning: they are unsigned and never released.
  - **Why 4.1.2.** OpenSSL published 19 advisories affecting 4.1.0 between 10 Nov and 22 Dec 2026 (`secadv/20261110`, `20261117`, `20261124`, `20261201`, `20261222`).
    - All are fixed in 4.1.1, except the last three (22 Dec), which are fixed in 4.1.2. OpenSSL scheduled 4.1.2 for 26 Jan 2027.
    - Read in full against what SQLCipher 4.21.0 calls, none is reachable from the app. SQLCipher calls AES-256-CBC through `EVP_CipherInit_ex`, `EVP_CipherUpdate` and `EVP_CipherFinal_ex`; HMAC through `EVP_MAC`; `PKCS5_PBKDF2_HMAC`; `RAND_bytes` and `RAND_add`; and the error and version calls. On Windows nothing else links OpenSSL: the updater's HTTPS is Windows' own (schannel).
    - The advisories are in QUIC (5), TLS, DTLS, ECH and DANE (5), X.509, PEM, CRL, ASN.1 and CMS (5), the AES-GCM-SIV and AES-SIV modes (3), and `EVP_EncodeBlock` (1).
    - The rule stands anyway: reachability is judged against today's code, and a release for shops shouldn't carry known-vulnerable code.

### 10. The installer and WebView2 (built in A1c)

- An NSIS installer, per user (no admin), with the signed updater reading static files on the host.
- **WebView2: the installer fetches Microsoft's online bootstrapper while installing** (Tauri's `downloadBootstrapper`), only on a PC without the Evergreen runtime; the bootstrapper then installs it. That needs the internet once. The build downloads nothing from Microsoft. (Amended 26 Dec 2026, Nitin: this replaced `embedBootstrapper`, which would bundle the 2 MB bootstrapper but download it at build time.)
- **A build with the offline installer** (`offlineInstaller`, about 130 MB larger) **can be made on request**, for a shop that installs with no internet.
- The release workflow runs by hand on `main`, to spare Windows minutes (no tag trigger, amended 26 Dec 2026: a tag can point at a commit that isn't on `main`).
- **As built in A1c (so far):**
  - `tauri.conf.json` bundles one target, NSIS, with `installMode: currentUser`: the installer asks for no admin rights and installs into `%LOCALAPPDATA%\Local POS Counter`. English only for now.
  - WebView2: `downloadBootstrapper`, silent, as above (Windows 11 already has WebView2).
  - The publisher, shown in Settings → Apps, is "Adaptive Enterprise Solutions" (Nitin, 26 Dec 2026).
  - `counter/scripts/bundler-tools.ps1` puts NSIS 3.13 and Tauri's NSIS plugin where the bundler looks, checked by SHA-256 (`docs/c0/crates.md` §9).
  - `.github/workflows/counter-release.yml` (by hand on `main`) builds on Windows and attaches the installer, its `.sig`, `latest.json` and `SHA256SUMS` to a **draft** GitHub Release. It never uploads to the host (Nitin, 25 Dec 2026). Publishing to `/counter-updates/` is a separate manual workflow behind a GitHub environment that needs Nitin's approval; until it exists, Nitin uploads by hand. A pull request that changes how the installer is built runs the build only.
  - **Signed updates** (`counter/src-tauri/src/update.rs`): `tauri-plugin-updater` 2.14.1, default features off, `native-tls` (Windows' own HTTPS) and `system-proxy` only. The screens reach it only through two commands of ours, `check_update` and `install_update`; the capability grants none of the plugin's own (a test checks).
    - One endpoint, HTTPS only: `https://pos.adaptiveenterprisesolutions.com/counter-updates/latest.json`. The dangerous options stay off, and downgrades aren't allowed (tests check `tauri.conf.json`).
    - `requireSignedVersion` is on from the first release: the signature must name the version announced, so a crafted `latest.json` can't pair a higher version with an older signed installer.
    - The public key is in `tauri.conf.json` (Nitin's, generated by him on 26 Dec 2026); the private key and its password are only Nitin's, offline and in the secrets `TAURI_SIGNING_PRIVATE_KEY` and `TAURI_SIGNING_PRIVATE_KEY_PASSWORD` of the GitHub environment `counter-release`: open to `main` only, with Nitin as required reviewer of every run (Nitin, 26 Dec 2026). Never as repository secrets, which every branch's runs can read. A test fails without the public key.
    - Signing happens only in the release workflow's release job, which runs only by hand on `main`, in that environment, after Nitin approves it: the installer is built unsigned on Windows, then signed on Linux with `tauri signer sign --app-version`, in the one step the secrets reach. `counter/scripts/update-manifest.mjs` then checks the signature as the plugin does and writes `latest.json`; a signature the app would refuse stops the release. The hosted installer is named `local-pos-counter_<version>_x64-setup.exe`.
    - Installing needs the window in front (§5's rule, since it closes the app), downloads, verifies and runs the installer passively (a progress bar, no questions, no admin); the new version opens by itself. A failed download or signature leaves the running version as it was.
    - The "App updates" panel checks only when asked. A5 must add a warning before installing while bills wait to be pushed.
  - **Third-party notices** (Nitin, 26 Dec 2026): `counter/src-tauri/THIRD-PARTY-NOTICES.txt`, installed beside the app (a bundle resource, not an "I agree" page). `counter/scripts/notices.mjs` writes it, with no date in it: the crates the Windows app ships (cargo-about 0.9.3, `about.toml` and `about.hbs`), the npm packages built into the screens (read from `node_modules`, no new package), NSIS's and `nsis_tauri_utils`' own licences, and a section where SQLCipher's, SQLite's and OpenSSL's join in A3.
    - CI's counter job runs `counter/scripts/check-notices.mjs`: it fails if a crate the app ships, as `cargo tree` resolves it (normal dependencies, no procedural macros, the Windows target), isn't named in the file. It needs no cargo-about.
    - The release workflow regenerates the file from its commit and fails if it differs from the committed one, so what ships is what was reviewed.
  - **The update files on the host** (design approved by Nitin, 25 Dec 2026): `~/apps/local-pos/shared/counter-updates/`, linked into each release as `public/counter-updates` by `deploy/remote.sh`, with an `.htaccess` that keeps `latest.json` from being cached and turns listings off; served directly by LiteSpeed at `https://pos.adaptiveenterprisesolutions.com/counter-updates/latest.json`. The last 3 versions are kept.

### 11. Later items

- **Reproducible builds, before A9.** Two builds of the same commit differ (this PC's 0.1.0 installer was 1,318,002 bytes, CI's 1,316,925). That's accepted for now (Nitin, 26 Dec 2026); before the final release check, builds should be made reproducible, or the difference explained, so an installer can be traced to its commit.

### 12. Hold and recall (A4-2; amended 28 Dec 2026)

Decided by Nitin on 28 Dec 2026. The counter app only: the web counter is unchanged and keeps Shift+F2 and Shift+F9 reserved (ADR 0035).

- **Hold (Shift+F2) and recall (Shift+F9).** A held bill keeps its lines (variant, pack, quantity, discounts), the bill's discount and the customer's ID, in the encrypted database (`held_bills`), never on the server. Up to 10 are held at a counter; the open bill doesn't count. No invoice number is taken until the bill is saved (A5).
- **Who.** Any cashier signed in at the counter may hold, recall or discard. Who held a bill and when, and who recalled it and when, are recorded with it and shown on the screen; A5 writes them onto the saved bill.
- **Re-priced on recall.** A recalled bill is worked out again by `buildBill` for today, with today's prices, tax rates and the recalling cashier's discount limit. When a line's price or tax rate, or the bill's total, differs from what was held, the screen lists what changed before the cashier carries on.
- **Discard.** From the recall list, at any time, confirmed in the page. It is recorded locally (`discarded_bills`) with who, when, the line count and the total, never the lines or the customer; A6 sends those records, and A8's shift close lists the held bills still waiting.
- **The open bill.** It is kept in the encrypted database as it changes (`open_bill`, one row), so a restart or crash brings it back, but only to the cashier who had it open. When another cashier signs in, or recalls a bill, it is held under its owner's name first, even past the limit, so no bill is lost; the recall list then warns that more than 10 are held, and no bill can be held until fewer than 10 are. Signing out with lines on the bill asks whether to hold it or clear it; an idle sign-out keeps it for its owner.
- **Never logged; wiped on revoke.** Held and open bills are never written to a log, only counts. A 403 `revoked` or `rejected` wipes them with the pulled data (`store::pull::wipe`); the discard records stay, like the PIN events kept since A2-2, because a revoked device still sends its last batches: ADR 0039 §4 hears a device approved once and revoked within the last 90 days, by its batch signature alone, into the quarantine, and ADR 0022's amendment of 22 Dec 2026 (§7) and its A2-1 amendment keep the device's key and database for that (A6).
- **As built.** Rust: `store::held` (migration 4) behind the billing commands `bill_open`, `bill_keep`, `bill_clear`, `bill_hold`, `held_bills`, `bill_recall` and `bill_discard`, which need a signed-in cashier who doesn't have to change their PIN, and `bill_open_lines`, `bill_hold_open` and `bill_clear_open` for signing out, which any session may use. A bill is checked before it is stored: its ID a UUID, at most 1,000 lines and 1 MiB. The screens send every open-bill call through one queue, so a hold, recall or sign-out never overtakes a change still being kept. The recall list and the changes panel are in `packages/ui` (`RecallPanel`, `ChangesPanel`).
- **Left for later.** A cleared open bill (Clear the bill, or cleared at sign-out) records nothing yet; A8 records it like the web counter's cleared bills, with its line count and total only.

### 13. Saving a bill (A5-1; amended 29 Dec 2026)

Planned with Nitin on 28 Dec 2026 and approved on 29 Dec 2026 ("Go ahead with A5-1 as one PR. No new package."), with his additions on the clock, the no-series message and the UUID. The counter app only: the web counter is unchanged.

- **What is saved.** F9 takes the payment in the shared panel (cash with change, UPI and card, split; the UPI tick; cash of ₹2,00,000 or more refused, as at the web counter). The app works the bill out again with `buildBill`, which now also gives each line's printed terms and figures (`EntryTerms`, held to what the screen shows by Vitest on every `bill-builder.json` case), and hands them to Rust's `bill_save`. In one IMMEDIATE transaction, `store::bills` checks the bill's shape, that the lines and round-off make the total and that the payments add up to it exactly, numbers it, stores the bill (`bills`) with its entry exactly as ADR 0044's format v1 has it, adds the same entry to the outbox (`outbox`, in the device's order, for A6), and moves the counter's own series on (`series`). Migration 6 adds the three tables; they stay through a revoke (ADR 0039 §4), and none of them is logged.
- **The number.** By document type (a taxable line makes a tax invoice or an invoice-cum-bill of supply, both in the invoice series; none makes a bill of supply) and the financial year of the PC's day in India, from the series the pull sent (A5-0): one above the higher of the PC's own last number and the server's, so a pull that hasn't caught up never takes a number back, and a handover's cutoff is respected. The width comes from the pull; a number past the width's highest is refused. A failed save uses no number: the whole transaction rolls back.
- **No series, said by name.** With no series from the pull for the type and year, nothing is saved, and the screen names the document and where to fix it, quoting the back office's own labels: "This counter can't number tax invoices yet. In the back office, open Business → Settings, choose "Counter: :counter" under "Settings for", and check "Invoice number format" …", and the same for bills of supply with "Bill of supply number format". These are the Settings page (`GET /business-settings`, route `business-settings.index`, page title "Settings", in the Business menu), its level chooser "Settings for" with the option "Counter: :name", and the settings `billing.series_format` ("Invoice number format") and `billing.bill_of_supply_series_format` ("Bill of supply number format"), which are set per company, branch or counter, not for the whole business, so the business level doesn't show them.
- **The clock.** The save refuses, saying why, when the PC's day is before the last saved bill's (`date_behind`, naming that date), when the lease has seen the clock go back (`clock_behind`, `device::lease`), and when the lease has run out or never began (`lease_expired`). A retry of a bill already saved gives it back whatever the clock says.
- **The UUID.** The bill's UUID is made when the bill starts and kept with the open bill from its first line (A4-2's `open_bill`). The same UUID saved again gives back the first bill, never a second number. `bill_save` leaves the open bill in place; the screen clears it once it has shown the saved bill. So a crash between the save and the screen finds the bill on restart: `bill_saved` finds it by the open bill's UUID, the screen says "Bill :number was saved before the app closed. Start the next bill.", and the open bill goes. Another cashier signing in gets nothing to hold for it.
- **Who held and recalled it** (A4-2) are copied from the open bill onto the PC's bill row only; the entry stays format v1, and A6 decides whether they travel.
- **The buyer.** A customer is named by their pulled ID. A customer with a GSTIN gets their GSTIN, and the address on file (address, city and PIN code), or, with none on file, the address typed on the bill, which the panel then asks for ("This customer has a GSTIN but no address in Customers …") and the save refuses without (`address_needed`); the customer isn't changed. The picker learns only whether an address is on file (`has_address`), never the address. A consumer's address never comes from the pull; Rule 46(f)'s typed details go on the bill as at the web counter.
- **Not yet.** Nothing prints: the panel's button says "Save", and the saved bill shows on screen with "Saved on this PC. Printing comes with the next update of the counter app." (A5-2 prints it, with reprints recorded in the database). Credit isn't offered (A8), and a credit payment is refused. Shifts aren't recorded (`shift_id` null, A8), and the first print's marking is left for A5-2 (`copy` null).
- **Logged.** One line a save, "Bill saved", with the document type, financial year and running number only: never an amount, a line, a customer or the number's text.

### 14. Printing bills (A5-2; amended 29 Dec 2026)

Planned with Nitin on 29 Dec 2026 and approved the same day ("Go ahead with A5-2 as one PR. No new package."), with his four decisions: stuck jobs are deleted, the drawer opens only for cash, the last bill reprints on the PC, and receipts print in text mode for now. The counter app only: the web counter is unchanged.

- **Save first, then print.** The Save click asks Rust for the print's token (`begin_print`, bound to the bill's UUID), the bill is saved (§13), and only then is it printed. A save never waits on the printer, and a print never decides whether a bill was saved. The screen says "Printing…" while it prints.
- **Off the screen's thread, one job at a time.** `bill_print` and `print_test` are async commands that run the job on a blocking thread (`spawn_blocking`), so a printer that is off or out of paper never freezes the app. One job runs at a time; a second is refused at once as `busy` (its token is kept), never queued behind a printer that may be off.
- **Checked before, watched after.** Before sending, Rust reads the printer's state (`GetPrinterW` level 2): offline (or "use printer offline"), out of paper, jammed, cover open, needing attention, or in error, and sends nothing then. After sending, it watches the job (`GetJobW` level 1) every 250 ms: a job that leaves the queue, or says printed, has printed; one that reports a problem is deleted (`SetJobW`, `JOB_CONTROL_DELETE`) and the problem named; one still waiting after 8 seconds, or still printing after 20, is deleted as stuck. The screen says why, by key (`printer_offline`, `paper_out`, `paper_jam`, `door_open`, `printer_attention`, `printer_error`, `printer_stuck`, `printer_failed`), and for a cash bill adds "The drawer didn't open either."
- **What "printed" means.** On many USB receipt-printer drivers a job leaves the queue as soon as the driver has the bytes, whether or not paper came out, and the printer's state stays "ready" with no paper. So "left the queue" doesn't prove a receipt came out. The reprint question therefore lets the cashier say so: "Nothing came out: print again" prints the reprint and records `nothing_came_out` with it.
- **Counted only when printed, in the database.** Migration 7 adds `bills.receipt` and `bill_prints`. A print is recorded only once the job has left the queue (a receipt) or as the page's print dialog opens (an A4 or A5 copy, which the app can't watch), as one row of `bill_prints` with the bill's `print_count` moved on from the count it printed from, in one transaction: format, print number, whether it was a reprint and whether the cashier said nothing came out, the printer, who and when. `bill_prints` is insert-only (its triggers refuse a change or a removal), stays through a revoke for A6 to push as `bill_reprinted` entries (§5), and is never logged.
- **The original once, then reprints.** The first print of a bill is its original ("ORIGINAL FOR RECIPIENT" where Rule 48 applies); once one has printed, every later print is a reprint, marked "COPY" and "DUPLICATE / REPRINT" with the time and its print number, the receipt or a page alike. A print that failed counted nothing, so "Print the bill" prints the original again. A reprint after "nothing came out" is still marked as one, keeping §5's rule that a reprint is never the original (an open question for Nitin).
- **What prints is what was saved.** The screen sends the receipt it showed with the bill (`bills.receipt`): the document kind, place of supply, every line and the totals; Rust checks that it is this bill's (kind, line count, total) and puts the shop's own details from the pull in its header (name, legal name, GSTIN, address, state code, the signatory and the counter's code). A reprint prints what was saved, never today's names or prices. The entry gets `copy = "original"` at the save for a tax invoice or an invoice-cum-bill of supply (null for a bill of supply), as format v1 allows; the outbox entry never changes after.
- **Rule 46 on the roll.** The receipt prints the counter's code, the place of supply with its state code and "Reverse charge No" (taxed documents only), the buyer (name, GSTIN, the address on file or typed, the delivery address and state, from the entry), each line's HSN, quantity with its UQC, price, discount, taxable value and rate (with cess), the tax by rate (IGST when inter-state, cess by rate), the exempt, nil-rated and non-GST values apart, and "For <legal name>", the signatory and "Authorised signatory". Text mode only (PC437; "Rs." for the rupee sign): an item name in Devanagari prints as "?" until issue #195, which blocks the first shop.
- **The drawer.** It opens in the same job, after the cut, only on the original, and only when the bill took cash, alone or in a split. Never on a reprint or a page copy.
- **Reprints on the PC.** The last bill saved on this PC can be printed again after a restart, or once "New bill" has closed it ("Last bill on this PC", from `last_bill`). Older bills are reprinted from the back office once A6 has pushed them. A bill saved before A5-2 has no receipt and is refused (`no_receipt`) with a pointer to the back office.
- **A4 and A5 copies** print from the page through Windows' dialog with `InvoicePage`. The first print, if it is a page, is the original; after that a page copy is a reprint, asked first like "Print again", and marked as a copy. Only the copy prints: the counter app hides the rest of its window on paper (its title, the cashier's card, the shop, the "Last bill" strip, the printer and update panels, the language switch and the version), as the web counter hides its header; and its copies have no page margin (`EDGE_PAGE_STYLES`), so the web view prints none of Chromium's own headers and footers, which it adds wherever a margin leaves room, whatever the page sets in its margin boxes. The margin is the copy's padding instead, repeated on every page (`box-decoration-break: clone`). The web counter keeps its 12 mm and 8 mm page margins. Found in A5-2's staging on DEV1, where an A4 copy printed three sheets with the app around it (#197). The counter app's copies set no paper size either (#199): its web view ignores the page's size and starts the dialog on the printer's default paper (Letter for "Microsoft Print to PDF" on the dev PC), so an A5 page sat mid-sheet and Chromium printed its header and footer in the strips left over. The copy fills whatever paper it prints on, inside its padding; a true A5 copy needs A5 chosen in the dialog or set as the printer's default (runbook `counter-release.md` §2). Printing copies through WebView2's own print settings (paper, no header or footer, optionally no dialog) is #198.
- **Updates.** Before "Install and restart", the update panel says how many bills saved on the PC haven't reached the server yet; they stay saved through the update.
- **Logged.** "A bill's receipt was printed" (or reprinted, or didn't print, with the problem) with the bill's ID, document type, financial year and running number, the print number, the printer, whether the drawer opened, and the milliseconds from the save to the printer for an original: never the number's text, an amount, a line or a customer. Windows' queue names the job "receipt", never the bill's number.
- **As built.** Rust: `print::spool::send` (the check, the watch and the delete, with a `Watch` of 250 ms, 8 s and 20 s), `print::win` (`GetPrinterW`, `GetJobW`, `SetJobW`, read by the pure `printer_problem` and `job_view`), `print::PrintService::print_bill` behind `bill_print` (a signed-in cashier who needn't change their PIN), `store::prints` (`printable`, `record`, `last`, `waiting`, `took_cash`, `receipt_of`) and the commands `last_bill` and `bills_waiting`; `print_receipt` is gone. No new package or `windows` feature. The screens: `BillingScreen`'s optional `receiptPrinter`, and `ReprintConfirm`'s optional "Nothing came out" button, in `packages/ui`; the app's `bill-printing.tsx`. The web counter passes neither, and its tests prove it unchanged.

### 15. Pushing the outbox (A6-1; amendment of 29 Dec 2026)

A6 is three PRs (Nitin, 29 Dec 2026): the server's new entry kinds and the warning setting (A6-0, #201; ADR 0039 §13, §6 above), the push (A6-1, this section) and the screen with the offline test (A6-2). Nothing new is shown on screen in A6-1; the log says what went.

- **Whose entry, and its number.** An entry belongs to the device signed up when it was written (`outbox.device_id`). The server counts each device's entries from 1 with no gaps (`accepted_through`, ADR 0039 §11), so after a revoke and a new sign-up the new device must start at 1: each entry gets its device's own number (`outbox.device_seq`) the first time it is claimed for a push, in the order written, and keeps it. Migration 8 adds the columns. It gives an entry already written to the device signed up then only if it was written at or after that device signed up (`signed_up_at`); an older one belongs to no device.
- **What goes.** A bill's entry is written with the bill (A5-1). PIN events (`pin_events`), discarded held bills (`discarded_bills`) and reprints (`bill_prints` with `reprint = 1`) are kept in their own tables and adopted into the outbox once each, by the row they came from (`outbox.source`, `source_id`), before each push and before a sign-up retires the device.
- **Only the device that wrote it.** Each of those rows records the device signed up when it was written (`device_id`, migration 8), and only that device adopts it: a sign-up on the same database never sends, or relabels, the old device's rows (Nitin's review of #203, 29 Dec 2026). The server only adds what it is sent, so a row sent as the wrong device could never be taken back. Because a sign-up retires the old device after adopting its rows, they go as the old device, by its signature (ADR 0039 §4). A row from before migration 8 records no device: the device signed up now adopts it only if it was written at or after that device signed up. Older rows stay on the PC, unsent: nothing records which device wrote them, and guessing by time would put a permanent audit entry on a guess. On the PC that raised this, the PIN events of the device revoked on 28 Dec 2026 stay there. They are kept, never deleted, so a later decision could still send them through that device's last-batch path within its 90 days, with a rule for attributing them and Nitin's approval. A PIN event keeps its UUID and is named as the server names it (`pin_failed_offline` → `failed`, and so on); a discard and a reprint get a new version 7 UUID. Who held and recalled a bill stays on the PC: the entry is format v1 (Nitin, 29 Dec 2026).
- **When.** Each round of the device's loop, before the pull, and at once after a bill is saved (`bill_save` wakes the loop). Batches of up to 200 entries and under 1 MiB, oldest first, from the lowest entry not accepted and without a gap, at most 25 batches a round, signed with the device's key over `local-pos/sync-batch/v1\n` and the body (ADR 0039 §2). Every push and pull reports the device's outbox: how many bills wait and when the oldest was saved.
- **Answers.** Stored or held: accepted (`outbox.accepted_at`). Every `accepted_through`, from a push or a pull, settles the outbox: what is at or below it is accepted, and what was accepted above it goes again, so a restored server gets back what it lost. A 413 halves the batch. A 409 `sequence_conflict` stops that device's push and records it as needing attention (`meta` `outbox.attention.<device>`). No answer, 401, 403, 429 or a 5xx goes to the loop's own handling: a new token, the wipe on revoke, or the back-off. A killed app sends the same entries again; the server answers the same and stores nothing twice.
- **A revoked or retired device.** Its entries go by its signature alone (ADR 0039 §4), with the key kept for it (A2-1), into the server's quarantine. A batch refused as unproven (past its 90 days, or the business closed) stops its push (`not_heard`); the entries stay. A sign-up's wait for the old device's entries comes in A6-2.
- **Kept.** Sent entries are never deleted in A6, which keeps them at least the 30 days ADR 0039 §11 asks.
- **Logged.** "A batch reached the server" with the device, the first and last sequence numbers, how many were accepted and held, and `accepted_through`; what goes again; refusals with their code and status word. Never a body, an entry's data, a signature or a token.
- **As built.** `store::outbox` (`adopt` with `belongs`, `claim`, `next_batch`, `mark_accepted`, `settle`, `report`, `attention`), `device::push` (`push_current`, `push_leftovers`, `settle_from_pull`) and `device::server::Server::push`, with the pull's `outbox_count` and `outbox_oldest_at`. No new package.

### 16. What waits, on screen (A6-2; amendment of 29 Dec 2026)

A6-2 shows the outbox to the cashier and finishes A6 (Nitin approved the plan, 29 Dec 2026). No new package; the entry format stays v1.

- **Bills waiting.** The device panel shows nothing while every bill is under an hour old. Once the oldest unsent bill has waited an hour, a plain line says how many bills wait and since when. Beyond the counter's `sync.unpushed_warning_hours` (ADR 0039 §6), the panel takes the warning border and says to connect the PC today. Billing always goes on. The level is worked out in Rust on the device's clock (`OutboxStatus.level`), so the screen and the tests agree.
- **Needs attention.** After a 409 (§15), the panel keeps a warning that the server already has other entries under this PC's numbers: keep billing, and an Admin revokes the PC and records its last numbers (ADR 0037).
- **A revoked PC.** The revoked screen says how many entries still go, by the PC's signature (ADR 0039 §4). A new sign-up waits until they have gone (`old_entries_waiting`), so the handover sees every bill the old device printed (Nitin, 29 Dec 2026). It stops waiting once 90 days have passed since the PC saw the revoke (`finished_at`, the server's limit for hearing it), or once the server stops hearing it or its push has stopped (`not_heard`, `sequence_conflict`). The screen then says the rest stay on the PC and the recorded last numbers must cover them. A rejected PC never billed, so it doesn't wait.
- **Retries.** While entries wait and could still go, the loop's back-off stops at 60 seconds instead of 5 minutes (`RETRY_WHILE_WAITING`), so a bill goes within a minute of the network coming back. The cost is one small request a minute while offline.
- **After a restart.** The panel's "Items updated" comes from the last finished pull kept in the database (`sync.finished_at`), so a PC restarted offline no longer says "Getting items from the server…".
- **The log.** An offline PIN sign-in refused before the PIN is checked (no check on this PC, the lease, the pause, a lock) is logged by its reason word with the cashier's membership ID, never the PIN. A wrong PIN is logged where it counts, as before.
- **The test.** NFR-1's hands-on run is `docs/runbooks/counter-offline-test.md`: bill offline, cut the power, reconnect and kill the app mid-send, then check the back office by count and totals. Its result table is filled on the reference PC before A9.

### 17. One screen, easy for anyone (amendment of 29 Dec 2026)

The counter app stacked every panel in one centred column, and the web counter let a long bill grow the page, so both scrolled and the total moved off screen. Nitin approved a one-screen layout for both, before A7, with a mockup of five screens (29 Dec 2026), and asked that any user can use it easily. No new package; colours stay the tokens in `tokens.css`, and the counter keeps Windows' own fonts.

- **One screen.** The window never scrolls: a top bar, the bill below it, and the key strip at the foot. Only the lines list (and a panel that is taller than its column) scrolls, so the total and its payment button stay in view. On paper, nothing holds the page to the window's height.
- **Every key has its button.** Quantity, unit or pack, line discount, removing the line, the bill discount, payment, hold, recall, clearing the bill and taking a return are labelled buttons, each showing its key (`KeyButton`, the key named by `aria-keyshortcuts`), and each runs the same code as its key. A cashier who knows no keys can bill with the mouse or a touch screen and learns the keys by seeing them. Buttons are at least 44 px tall.
- **The next step is shown.** An empty bill says to scan the first item or type its name. "Take payment" is the screen's only filled button; on an empty bill it is off and says "Add an item first." beside it. A line's button with no line chosen acts on the last line, as Tab into the list does. While paying, the bill's own buttons step aside.
- **The top bar (the counter app).** Where this is (counter and branch, and the PC's name), one line about the link in words and an icon (all bills sent, how many wait, offline, when items last came), the language, the cashier and Setup. A strip under it, in the warning colour, appears only for what needs doing: the lease run out, the clock behind, bills waiting past the setting (§16) or a stopped push. A note under the setting waits in Setup.
- **The cashier's menu (#205).** The cashier's name with how they signed in, "Signed in online" or "Signed in offline: checked on this PC", so it no longer reads as the connection's state. It holds Change my PIN, Sign out, and the hold-or-clear question at sign-out. Esc or a click elsewhere closes it.
- **Setup** is a side panel: this PC's details, the shop's details on the bill, the receipt printer, app updates, the item search check (A3-2) and the version. Esc or Close shuts it and focus goes back to Setup; while it is open the screen behind is inert and the sale screen takes no keys. It is always in the page, so each part keeps its state.
- **The web counter** keeps its header and its links (Change counter, Back to back office, Log out) in view, which is easier to find than a menu, and gets the same sale screen; shift pages and reports scroll inside the page.
- **The last bill** on the PC sits at the foot of the bill's column, with Print the bill or Print again.
- **Shift+Delete from the scan box (amendment of 30 Dec 2026).** Right after a scan the keyboard is in the scan box, where Shift+Delete did nothing: it cleared the bill only in the list of lines, because Windows keeps it for cut in a text box. #207's staging found a cashier would press it there and see nothing. Nitin approved (30 Dec 2026): in an empty scan box Shift+Delete asks "Clear this bill?" too; with text in the box it stays cut.

**Sizes, and checks in a browser (amendment of 29 Dec 2026, after #206 on staging).** Staging found the web counter 4 px wider than its box, "Save and print" below the visible part of the column at 1150 × 762, and controls on top of each other on a phone. Nitin approved (29 Dec 2026):

- **Sizes.** The web counter is fully supported from 768 px wide, and usable on a phone with nothing overlapping. The counter app from its smallest window (1024 × 600).
  - From 768 px the page holds still, in two columns: the bill, and beside it a 20rem column (24rem from 1024 px) with the customer and total. One column up to 1024 px let the bill run over the customer under a shift's bar (#207 on staging), so the checks now cover 800 and 1000 px wide, with a shift open on the web counter.
  - The side column's parts keep their height, and the column scrolls as a whole on a short screen (#208 at 1000 × 700 squashed "Take a return" and cut off "Clear the bill").
  - The lines list is as tall as its lines, so the line's buttons sit right under them, and it scrolls once the column is full.
  - Below 768 px the page scrolls as one column (search, lines, the line's buttons, customer, total and bill discount), with "Take payment" pinned to the foot of the screen, and the key strip hidden: every key's button shows its key anyway.
  - The key strip lists only the keys with no button on the screen (scan, close, Tab).
  - While paying, the payment panel shows the total, so the totals card and Take a return step aside; the panel's buttons stay at the foot of the column while it scrolls.
  - The counter app's top bar stays one row: its line about the link wraps in its own space.
  - The web counter's header links show only their icons below 640 px, with their names for screen readers and as a tooltip.
- **Checks in a browser.** `playwright-core` (1.66.1, pinned, dev-only, in `counter/`) drives a browser already on the machine and downloads none: Microsoft Edge on Windows, the runner's Google Chrome in CI.
  - `counter/layout/layout.test.ts` (`npm run test:layout` in `counter/`) opens the real counter app against a stand-in for Rust (`fake-tauri.ts`) and the real web counter page against stand-in answers (`server/resources/js/test/layout/web.tsx`).
  - It checks an empty bill, eight lines and the payment open, in English and Hindi. The web counter at 360 × 740, 390 × 844, 440 × 956, 768 × 1024, 800 × 800, 1000 × 700, 1024 × 768, 1150 × 762, 1280 × 650, 1366 × 768 and 1920 × 1080; the app at 1024 × 600, 1280 × 800, 1366 × 768 and 1920 × 1080.
  - At each: no two visible controls overlap and no text spills out of its button; no part of the screen runs out of its area; no button is squashed below 36 px; nothing is cut off where nothing scrolls; nothing is wider than the window or its scrolling box; Take payment or Save and print is in view and not covered; from 768 px the page doesn't scroll; below it, nothing is left under the pinned bar.
  - It also checks that closing Setup with Esc gives the focus back to its button, which jsdom can't (it has no `inert`), and that "Printed again." shows after a reprint raises the last bill's count.

### 18. Returns at the counter app (A7; amendment of 30 Dec 2026)

Nitin approved the A7 plan on 30 Dec 2026: three PRs, A7-0 (the server, this amendment's first part), A7-1 (returns in the app) and A7-2 (exchanges, with #200). Its acceptance: a credit note printed, synced once and posted, with limits held offline. The five decisions, all as recommended:

1. **Which bills.** Offline, a return only against a bill this PC saved itself, which it holds. Another counter's bill, or one from before this PC kept it, only online, found on the server.
2. **Limits offline.** The pull sends each cashier's counter rights and return limit, and the app applies the fresher of those and its last online sign-in (ADR 0038 amendment of 30 Dec 2026).
3. **Refunds** in cash, UPI or card, with the cashier's tick for UPI and card, as at the web counter. Refund to the customer's account waits for A8.
4. **More back than is left.** The PC goes by what it last knew of earlier returns. The server never refuses a note that printed: it holds one that returns more than is left (`return_exceeds_sale`, ADR 0044 amendment S7b-2) for an Admin.
5. **Shifts.** Returns carry no shift until A8, like the app's bills.

**A7-0, the server.**

- **Finding a bill online:** `GET /api/v1/counter/return-bill?number=` (`device:pin-login`, `counter.session`, 60 a minute), for a signed-in cashier whose session holds `sales.return` at this counter; otherwise 403 `not_allowed`, naming the permission by its description. A temporary PIN can't use it.
- It finds the bill as the web counter does (`ReturnBills::invoice`: `=` on the number as typed and with this counter's prefix, within the counter's company, posted), and refuses with the same reasons, as 422 `errors.number`.
- `App\Counter\DeviceReturnBills` gives it in the shape the app works the note out from with `calculateReturn` and pushes as format v1 (`DeviceNoteData`): each line by its `line_no`, as it was taxed (gross, discounts, taxable value, each tax and its total), with what was sold, what came back and what is left; what earlier notes credited and refunded; what each payment mode may still refund; the bill's rounding, place of supply and kind; and its financial year's end and annual return, for the cutoff.
- The buyer by name; their GSTIN, address and state only when the bill names a GSTIN (Rule 53 prints them on the note). Never a phone, never a cost. Fixed queries whatever the bill's lines. A bill's number is no personal data; the app's own log names a found bill only by its ID.

**A7-1, in three PRs (Nitin, 30 Dec 2026).** A7-1a finds the bill and saves the note; A7-1b adds the screen, the refund panel with its tick, and the printed credit note through the print dialog; A7-1c prints the note on the receipt printer, records its prints, opens the drawer for a cash refund and reprints it.

**A7-1a, finding a bill and saving its note (as built).**

- **One set of checks, both sides.** `SalesReturns`' checks a return makes become pure helpers that answer by key (`quantityProblem`, `overLimit`, `gstFor`, `refundProblem`); the web counter maps the keys to its sentences as before. `buildReturn` and `refundProblem` in `packages/ui/src/calc` port them with `calculateReturn`, and both run `tests/Fixtures/return-builder.json` (Pest without a database, and Vitest).
- **This PC's bills** are found in its own database (`store::returns::find_local`), online or not: by `=` on the number as typed, in capitals and small letters, as it is, after this counter's prefix (up to its code and the "/" or "-" after it) and after each of its invoice and bill of supply prefixes, a number of digits alone padded to the series' width; the newest first. A found bill takes the server's shape, with the names, HSN and units from its saved receipt and the pulled items, and with what this PC's notes took back. Returns of it made elsewhere aren't known here (decision 4).
- **Another counter's bill** only online, through the cashier's session (`Cashiers::return_bill`), and only when the session is online; offline the screen is told `needs_server`. The answer has this PC's notes against that bill that the server hasn't acknowledged taken off, and is kept in memory for the run (at most 50), by UUID, for the save to check against.
- **Rights offline.** Migration 9 keeps each pulled cashier's permissions and limits with when the pull brought them; an offline sign-in takes the pull's when they are newer than its own check's (`cashiers::offline_rights`), so a right taken away is gone offline from the next pull.
- **Saving** goes only through `store::returns::save` (`return_save`), in one transaction: `sales.return` in the session; the PC's day not before the last bill's or note's, nor before the bill's; a clock behind or a lease run out refuses; the shop. Each line a line of the bill, once, no more than is left; amounts that add up with a round-off of at most ₹1; within the cashier's `max_return_paise`; refunds in cash, UPI or card (credit in A8) adding up to the note exactly, each mode within what the bill took in it less earlier refunds unless the session holds `sales.approve`; whether it reduces GST is the cutoff's answer for its day (by the shop's annual returns), else `work_out_again`, and a note that reduces none carries no tax. It is numbered in the counter's credit note series as a bill is, stored with its entry (format v1, `DeviceNoteData`) and the bill as found (for its receipt in A7-1b), and queued as a `credit_note`. The same UUID gives back the first note.
- **Kept.** `credit_notes` is kept through a revoke and never removed (its trigger refuses). Nothing typed, found or saved is logged but a saved note's year and running number.

**A7-1b, the return screen (as built).**

- **The same screen as the web counter.** "Take a return" (Shift+F12, and its button) opens packages/ui's `ReturnScreen`, offered only when the session holds `sales.return`; the billing context carries the cashier's return limit and whether `sales.approve` lets a mode's refund go beyond what the bill took in it (`billing::return_rights`). The billing screen stays mounted, hidden, so the open bill is there afterwards.
- **Worked out on the PC** (`counter/src/returns.tsx`): the bill comes through `return_find`, with each line's unit key and decimals; the note is worked out with `buildReturn` on the shop's day and shown as `CreditNoteDocument` prints it (supplier from the pulled shop, the buyer's GSTIN, address and state only with a GSTIN, the original bill, each line's gross and discount, tax by rate, and why no GST is reduced). Its refusals are the web counter's sentences under the web counter's fields; `return_save`'s are mapped to the refund panel, a line or the return as a whole, and the back office's labels for a missing or full credit note series.
- **The save** works the note out again on the day it saves and sends format v1's lines and figures; the saved note shows with its number, date and refunds.
- **Refunds** in cash, UPI or card, with the tick for UPI and card. The bill's customer isn't offered, so nothing goes to an account (A8). A line is known by its number on the bill, so the app keeps no open return across a restart.
- **Printing** in A7-1b is WebView2's print dialog of the shared `CreditNoteReceipt`, the original only (no "Print again"); A7-1c moves it to the receipt printer. No migration in A7-1b; A7-1c saves the note's receipt instead of rebuilding it (below).
- **The refund panel, both counters** (Chrome's review of #212): changing a mode, the split or an amount clears what was said about the refunds as a whole, and about that amount, and the save's refusal; a mode the bill wasn't paid in says so rather than "up to ₹0"; the return screen holds still from 768 px, the lines and the right-hand panel scrolling within it, with "Save and print" in view when the refund is split; "Find the bill" stays on one line; and the lines' columns keep their widths when a reason shows under a quantity; on a phone the "Returned" column is left out. The layout checks add a return of an eight-line bill with its refund split, in both counters.

**A7-1c, printing credit notes (as built).**

- **The note keeps its receipt** (migration 10, `credit_notes.receipt`), as a bill does (§14): the note as the return screen showed it (`creditNoteOf`), saved by `return_save` in the note's transaction, which refuses one that isn't this note's (its bill's number, line count, total and whether it reduces GST) and writes in the shop's name, legal name, GSTIN, address, state, signatory and counter code from the store. This replaces A7-1b's plan to rebuild the receipt from the bill as found: the state's name and its levy (SGST or UTGST) live only in the screen's tables, and a reprint must print the shop as it was. A note saved before migration 10 has no receipt and isn't printed here (`no_receipt`); the back office reprints it.
- **Printed as a bill is** (§14): only through `PrintService::print_bill` with `Document::CreditNote` (`note_print`, a signed-in cashier), started with the Save click, off the screen's thread, one job at a time, the printer checked before and the job watched after. `escpos::credit_note` prints every Rule 53(1A) particular `CreditNoteReceipt` shows, in English: the notes on GST and the refund lines from the note's own flags and modes, never the screen's translated text. "DUPLICATE / REPRINT" on every later print; no Rule 48 marking.
- **Its prints** are rows of `credit_note_prints` (insert-only, its triggers refuse a change or a removal) with `credit_notes.print_count` in one transaction, counted once the job left the queue (an A4 or A5 copy as its dialog opens), with whether the cashier said nothing came out. Kept through a revoke, never logged; the log names a note by its ID, type, year and running number.
- **The drawer** opens only on the original of a note that refunded cash, alone or in a split.
- **The screen** (`ReturnScreen` with `receiptPrinter`) says "Printing…", or why it didn't print and that the drawer didn't open, with "Print the credit note" to try again; once printed, "Print again" and the A4 and A5 copies ask first and offer "Nothing came out". A note's reprint is from that screen while it shows; after "New return", from the back office once the note reaches the server.
- **Reprints reach the server** as `credit_note_reprinted` entries (ADR 0039 §13), adopted from `credit_note_prints` by the device that wrote them, like a bill's.

**A7-2, exchanges, in two PRs (Nitin, 30 Dec 2026).** A7-2a saves an exchange (the data, no screen); A7-2b adds the exchange screen and prints both documents on the receipt printer, with #200. The rules are the web counter's (ADR 0041 §7), within A7's five decisions: offline only against this PC's own bills, no credit and no shift until A8. Three decisions, all as recommended:

1. **The customer.** The new bill bills the returned bill's customer, or nobody for a walk-in. The server's return-bill answer names the customer by ID only (`party_id`, nothing personal), so an exchange of another counter's bill bills the same customer.
2. **The drawer** opens on the first print whenever cash moves either way: a cash refund of the difference, or cash taken for it (A7-2b).
3. **Two PRs:** A7-2a, then A7-2b.

**A7-2a, saving an exchange (as built).**

- **One save, two documents, one entry.** Only through `store::exchanges::save` (`exchange_save`), keyed by the note's UUID, in one transaction: the credit note, numbered in the credit note series, and the new bill, numbered in its document's series (invoice, or bill of supply when no line is taxable), both or neither; one outbox entry, the note's (format v1, `DeviceNoteData`), carrying the new bill as `exchange` with its `doc_type`, its own UUID and the note's date (ADR 0044 amendment, S7b-2). Migration 11 links the two rows (`credit_notes.exchange_bill_id`, `bills.exchange_note_id`, each unique); the bill travels in the note's entry (`bills.outbox_seq`), never one of its own.
- **Checked as each document is.** The note through `store::returns`' checks (the bill found here, or online only; the cashier's `sales.return` and return limit; what is left of each line; the s.34(2) cutoff; each mode's cap on what is refunded); the bill through `store::bills`' (its figures and payments, the cash limit on what is paid, a registered buyer's address). An exchange needs `sales.bill` as well, as at the web counter. Both carry their receipts, the shop written in from the store.
- **The money.** The smaller total is set against the other, as the note's first refund and the bill's first payment, of mode `exchange` (uncapped, as `SalesReturns::refundProblem`). The rest is refunded (the note is the larger) or paid (the bill is), never both; an even exchange has neither. Cash of ₹2,00,000 or more on what is paid is refused.
- **Refusals** say which document they are about (`return` or `bill`, as the web counter's `return.` prefix), and an exchange's own: no `sales.bill`, part of it saved already (a note saved alone under its UUID, or a bill under the new bill's), another customer, a payment where the return covers the bill, a refund where the bill is the larger.
- **The same entry, both sides.** The PC's own sample exchange entry (`server/tests/Fixtures/sync/exchange-entry.json`) is written by its tests, which fail when the app saves anything else, and read by the server's `ExchangeEntryFixtureTest` with `DeviceBillData`, `DeviceNoteData` and their figure checks.
- **Logged** only by each document's type, year and running number ("Exchange saved").

**A7-2b, the exchange screen and its printing (as built).**

- **The screen** is the web counter's (`ReturnScreen` with `exchange`), offered only when the session holds `sales.bill` and `sales.return` (`billing::may_exchange`, `context.exchanges`). The new bill is worked out with `buildBill` and the note with `buildReturn`, both on the PC, and saved through `exchange_save`; the app sends only the cash, UPI or card parts, and Rust puts the exchange part first on each document. The customer card sits inside the exchange card, so "Settle the exchange" stays in view at 1024 × 600 (the layout check walks an exchange to the payment panel).
- **The customer** is read from the pulled data by the returned bill's `party_id` only (`exchange_customer`, which needs `sales.bill` and `sales.return`), with no phone. One that isn't pulled yet says so, and the new bill doesn't open; a walk-in's bill has none.
- **One job, both documents.** Only through `PrintService::print_exchange` (`exchange_print`, the note's ID and a token begun for it): the note, a cut, then the bill, in one spooler job checked and watched as a bill's. The drawer opens after the bill, on the originals only, when cash moves either way (decision 2). Both prints are recorded in one transaction (`prints::record_all`), or neither. An A4 or A5 copy prints both pages through the dialog and records both. If it doesn't print, the screen says why, and that the drawer didn't open when it should have, with "Print both" to try again.
- **Each names the other.** The note's refund line reads "Set against bill <number>" and the bill's payment line "CREDIT NOTE <number>", from the linked rows (migration 11) when the receipt is printed.
- **Reprints** go one document at a time, as a bill's or a note's (`bill_print`, `note_print`), each with its own count and its own "DUPLICATE / REPRINT"; the A4 and A5 copies print both again. No drawer on a reprint.
- **On every saved screen** (bill, note, exchange), "Printed again." shows once a receipt reprint printed, and "Nothing came out" is offered only for a receipt print, never for an A4 or A5 copy.
- **#200:** the A5 copy's "No." column is wider (6 %, discount 8 %) and its header never wraps.
- **After staging (31 Dec 2026):** the saved note and the saved exchange scroll within the screen (§17), not the window, and the layout check covers both with "Print again?" open; the back office says "Paid in full by" when an exchange's credit notes pay the whole bill.

### 19. Shifts, customers and credit at the counter app (A8; amendment of 31 Dec 2026)

Nitin approved the A8 plan on 31 Dec 2026, all as recommended. It follows the plan's A8 row: shifts open and close, a customer captured at billing, credit within the limit, and from A4-2 the held bills listed at close and a cleared open bill recorded with its line count and total only. Acceptance: shift totals match the server's; personal data stays encrypted; credit is limited by the last-synced balance less unsynced credit. The rules are those already built for the web counter and the server: ADR 0042 (shifts), ADR 0044's shift and pay-out amendments (the server receives `shift_open`, `shift_handover`, `cash_move`, `bill_cleared` and `shift_close`), ADR 0039 (counter customers through `CounterCustomers`), ADR 0029 (parties), ADR 0041 (refund to the account). No new packages.

**Five PRs, in order:**

1. **A8-0 (server):** credit balances, cashiers' pay-out rights and the petty expense accounts on every pull's first page (ADR 0038 amendment of 31 Dec 2026).
2. **A8-1 (customers):** a new customer at billing by phone and name, or by GSTIN; kept in the encrypted database; sent as a `customer` entry keyed by the PC's UUID and named on the bill by `counter_id`; found by `=` on phone or GSTIN, this PC's own included; the phone masked.
3. **A8-2 (credit):** credit as a payment mode, and refund to the account on returns and exchanges (the bill's customer only).
4. **A8-3a (shifts):** open with a float, take over, close with a count (blind per the setting); documents carry the open shift; `shifts.required`; the close lists held bills still waiting; a cleared open bill sent as `bill_cleared`.
5. **A8-3b (cash and reports):** safe moves, pay-outs within the rights, corrections; the X report on screen, the Z report printed at close; `ShiftTotals` ported to `packages/ui/src/calc` with a shared case file.

**Decisions** (all as recommended):

1. **The credit balance** comes on every pull's first page for customers with a credit limit (ADR 0038 amendment). A balance table kept by the Posting Service waits until a business has too many credit customers for that.
2. **A customer added on the PC** gets no credit until the back office sets their limit (`parties.manage` for the whole business) and it is pulled.
3. **Unsynced credit** is this PC's credit bills the server hasn't acknowledged. Unacknowledged refunds to the account aren't counted back: the cautious side.
4. **Shift reports:** the X report on screen only, the Z report printed at close, both worked out on the PC; the server's own Z report stays the record.
5. **The order** above: customers before credit, since credit needs a named customer; shifts last, and from A8-3a documents carry their shift.

**A8-0 (as built).** `App\Sync\CounterCredit` (the balances, through `Ledgers::partyBalances`), `CounterAccess::PAY_OUT_PERMISSIONS` and `payOutRightsAt` (on `TenantAccess::membershipAllows`), and `expense_accounts` from `PettyExpenseAccounts::chosen`; the recorded pull answers carry them. The app reads none of it yet.

**A8-1 (as built).** A search by phone or GSTIN that finds no one offers "Add a new customer" (`BillingScreen`'s `addCustomer`, the counter app only; the web counter still says customers are added in the back office): the phone or GSTIN searched for and a name. `store::customers::add` (`customer_add`) checks it as `PartyService` would (a name of 1 to 120 characters, the E.164 phone, the GSTIN's format and check character; a GSTIN on file here is found, never added), and saves it in `counter_customers` (migration 12) with its `customer` outbox entry under the screen's UUID, in one transaction, so the entry always goes before a bill naming them. A phone customer is a consumer in the shop's state; a GSTIN customer is regular, in the GSTIN's state, with the address typed on the bill (A5-1). Billing reads `customers_all`, the pulled customers and this PC's own until the pull brings one back under the same UUID; one whose GSTIN the server linked to a customer it had is found under that customer, and kept for the bills naming it. A bill names this PC's customer as `customer.counter_id` (the server's `CounterCustomerLink`), a pulled one as `party_id`; a returned bill's customer comes back either way for an exchange. A revoke wipes only the customers the server has acknowledged. No change once added, and no credit until a limit is pulled (decision 2). The sample entries (`server/tests/Fixtures/sync/customer-entry.json`) are written by the app's tests and read by `CustomerEntryFixtureTest`.

**After A8-1's staging (31 Dec 2026).** The customer card shows the phone as the search does (masked where the role can't manage customers), on both counters. A customer added in the app wakes the push, as a saved bill does. While the server can't be used, the top bar says entries other than bills are waiting to send, not sending.

**A8-2 (as built).** Nitin approved its plan on 31 Dec 2026, as recommended, with two further decisions: a pulled customer with no credit limit gets credit with no check, as at the web counter; and a credit bill the server acknowledged after the balance's page was asked for still counts against the balance, which may not hold it yet.

- **The balances.** `store::pull` keeps the first page's `credit` in `credit_balances` (migration 13), replaced in full on every first page, with when it was read (`credit.as_of`) and when this PC asked for the page (`credit.asked_at`, on the PC's clock). A first page without it forgets them. A revoke wipes them with the other pulled data.
- **Credit left.** `store::credit::standing` (`credit_standing`) works it out: the limit, less the balance, less this PC's credit bills (an exchange's new bill too) whose entry the server hasn't acknowledged, or acknowledged at or after `asked_at`; never below nil. It answers `open` (a pulled customer with no limit), `needs_limit` (added on this PC and not pulled back), `unknown` (a limit with no balance yet) or `limited`. Refunds to the account count only once a pull brings them. Offline, the last balance stands whatever its age.
- **The bill.** "Credit (pay later)" is offered where the counter's payment modes include it, for a chosen customer whose standing allows it. The payment panel shows "Credit left: ₹99 of ₹1,000 (as of …)" and refuses more, in `WebCounterSales`' own sentences; a split works. `store::bills::check` checks it again in the save's transaction (`credit_no_customer`, `credit_needs_limit`, `credit_unknown`, `credit_over` with the limit and what is left), so an exchange's new bill is held to it too. The receipt prints the payment as "CREDIT (PAY LATER)". The server posts what printed and flags a bill that turns out over the limit (`over_credit_limit`); it never refuses one.
- **Returns and exchanges.** A refund to the customer's account (`credit`) goes only to the bill's own customer (`credit_no_customer` otherwise), capped by what the bill took on credit unless the cashier holds `sales.approve`. The bill found carries the customer's name as this PC has them (`customer_name`), since the server's names them by ID only.
- The web counter is unchanged: without `creditOf` the screen offers credit for a chosen customer and the server's save decides.

**A8-3a (as built).** Nitin approved its plan on 31 Dec 2026, as recommended, with six decisions:

1. **`ShiftTotals` is ported to Rust now** (`store::shifts::Totals`), not to packages/ui in A8-3b as item 5 above said: the expected figures are worked out where the documents are, in the store, and the screen only shows them. Its cases are shared in `server/tests/Fixtures/shift-totals.json`, read by Pest (`ShiftTotalsFixtureTest`) and cargo.
2. **"Bill only in an open shift"** (`shifts.required`) works as on the web: a bill, return or exchange saves only in an open shift held by the signed-in cashier, offline too (`no_shift`, `shift_not_yours`, before it is numbered); with it off, a document carries the open shift if there is one. Opening and taking over are refused on a clock behind a time already seen or a lease run out; a close is always allowed.
3. **Take over** as on the web: an optional count, recorded with the expected cash (hidden by blind counting), with `shifts.own`. The previous cashier's open bill becomes a held bill when the next one signs in (§12).
4. **The close** waits while the open bill has lines ("Finish or clear the open bill first."), and lists the bills still held without waiting for them. Clearing a bill with lines in a shift records `bill_cleared` (its line count and total, never the lines); a held bill's discard stays `bill_discarded`.
5. **After the close** the screen shows the count, what was expected and the device's difference (after the save when counting blind). Beyond `shifts.close_tolerance_paise` it says the close waits for approval in the back office, under Shifts, once the server has every bill of the shift; within it, that the server posts any difference. Nothing is approved or posted on the PC (ADR 0044's shift amendment); the Z report prints in A8-3b.
6. **The payment panel's refusal** (the save's) clears once the mode, a split or an amount changes, on both counters.

- **The store.** Migration 14 adds `shifts`, `shift_handovers`, `shift_closes` and `cleared_bills`, insert-only by triggers, and `shift_id` on `bills` and `credit_notes`. A shift belongs to the device signed up when it opened, so one left open by a revoked device is left as it was (#222 tracks the server's side). `store::shifts` opens, takes over, closes and records a cleared bill, each in one transaction with its outbox entry (`shift_open`, `shift_handover`, `shift_close`, `bill_cleared`, format v1, keyed by the screen's UUID, so a repeat gives back the first), and works out the expected figures from the shift's own saved bills and notes. Sample entries (`server/tests/Fixtures/sync/shift-entries.json`) are written by the app's tests and pushed by `ShiftEntryFixtureTest`, which settles them.
- **The commands.** `shift_state`, `shift_open`, `shift_take_over`, `shift_close` and `bill_cleared` (`src-tauri/src/shifts.rs`), for a signed-in cashier; opening, taking over and closing need `shifts.own` in the session. Signing out with an open bill records it as cleared. The log says only that a shift was opened, taken over or closed.
- **The screen.** packages/ui's `ShiftGate` with its tools on the store (`counter/src/shifts.ts`). The app's 1024 × 600 window has no height to spare for the shift bar, so "Close the shift" sits beside "Take a return" (`actionsBeside`, `useShiftActions`); the web counter keeps its bar. No cash to or from the safe, pay-outs or reports until A8-3b (`cash_moves` false). The layout check covers opening, the shift open, closing with two bills held, the close beyond the tolerance and another cashier's shift to take over.

## Consequences

- A1b, A1c, A3 and A6 carry out §5, §10, §7 (device side) and §6. The server's escrow PR (blobs, the pull field and the runbook file) comes before A3; recovery approval, the export command and the restore runbook come in one PR before A9 (Nitin, 26 Dec 2026).
- Rust is in CI now, on a Windows runner that costs double, so it runs only when the counter or what it embeds changes.
- The log errs towards redacting too much: a long ID-like number or a 10-digit figure is hidden too. A fault that needs one must put it in a field with a neutral name and a value that isn't key-shaped, or be found another way.
- A3-1 runs ahead of the escrow key. Until Nitin generates it, a counter makes no blob, and the release workflow keeps the app from real shops (§7, as built, A3-1).
- The escrow adds one more key to guard, which Nitin holds offline. Losing it costs nothing a shop has today; leaking it costs little beyond what the server already holds (§7).
- Held and open bills live only on the PC (§12): a PC that dies loses them, as a paper bill on the counter would be lost; only saved bills reach the server.
- The reference PC must be in hand before A3: its timings set §8's budgets and A5's save-and-print figure.
- A saved bill is numbered and kept on the PC before the server hears of it (§13): until A6 pushes the outbox, the back office doesn't see the counter's bills, and a PC that dies with unsent bills loses them unless its handover records their last numbers (ADR 0037).
- A receipt counts as printed once Windows' queue lets go of it (§14). On drivers that let go without paper, a receipt can count when nothing came out; the cashier's "Nothing came out" answer is the only record of that, and the reprint is still marked as one.
