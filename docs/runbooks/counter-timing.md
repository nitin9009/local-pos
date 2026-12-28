# Counter lookup timings (A3-2, NFR-2)

NFR-2 asks for an item lookup under 50 ms on the lowest supported PC, with a realistic catalogue of 20,000 variants. ADR 0047 §8 splits a search into three parts, each with a budget: the **query** in Rust (20 ms), the **bridge** (IPC and JSON, 10 ms) and the **render** (the list painted, 15 ms). A3-2 doesn't close until the reference PC's figures are recorded here and in the Phase 2 plan.

Two measurements:

1. **The query alone**, by a test program run on the PC: it builds an encrypted database with 20,000 variants in a scratch folder, through the real pull applier, and times each kind of lookup 300 times.
2. **The whole search from the screen**, in the installed app: the same 20,000 variants are put into the app's own database, and each search's three parts are shown and logged.

Nothing here talks to the server, and the figures hold no shop data.

## 1. Build the test program (dev PC)

In PowerShell, in `counter\src-tauri`, with XAMPP's Perl on this window's PATH only (runbook `counter-release.md` §3):

```powershell
$env:PATH = 'D:\php\perl\bin;D:\Software\rust\cargo\bin;' + $env:PATH
$env:RUSTUP_HOME = 'D:\Software\rust\rustup'; $env:CARGO_HOME = 'D:\Software\rust\cargo'
$env:OPENSSL_SRC_PERL = 'D:\php\perl\bin\perl.exe'
cargo test --release --offline --locked --no-run
```

Near the end it names the program, on the line for `src\lib.rs`: `target\release\build\local-pos-counter\<16 hex digits>\out\local_pos_counter-<16 hex digits>.exe` (this Cargo no longer puts test programs under `target\release\deps`; the `src\main.rs` one holds no tests). Copy that file to the reference PC. It is a test build: never give it to a shop.

## 2. The query alone (each PC)

On the PC being measured, close other programs, then in PowerShell in the folder holding the program:

```powershell
.\local_pos_counter-<hex>.exe --ignored --nocapture --test-threads 1 lookup_timings
```

It prints a table: each lookup's text, how many it found, how (barcode, SKU or name), and p50, p95 and the slowest of 300 runs, in milliseconds, then how long loading 20,000 variants took and the database's size. Run it three times and keep the middle run. It deletes its scratch folder when it finishes.

## 3. The whole search, from the screen (each PC)

1. Install the counter app from a test build (a pull request's installer, or a "Test release"; never a shop's release).
2. Set the app's own data folder aside, so the test variants never mix with anything already there, then open the app once, so it makes a fresh database, and close it:

   ```powershell
   $data = "$env:LOCALAPPDATA\com.adaptiveenterprisesolutions.localpos.counter"
   if (Test-Path $data) { Rename-Item $data "$data.before-timing" }
   ```
3. Put the 20,000 test variants in. This runs only with the variable set, and only into a database that has never pulled from a server:

   ```powershell
   $env:LOCAL_POS_SEED_TIMING = 'yes'
   .\local_pos_counter-<hex>.exe --ignored --nocapture --test-threads 1 seed_the_apps_database
   Remove-Item Env:LOCAL_POS_SEED_TIMING
   ```

4. Open the app. In **Find an item**, type each of these, one key at a time, as a cashier would (paste the Hindi ones if the PC has no Hindi keyboard), wait a second, note **Search took … ms** under the box, then clear the box (Ctrl+A, Backspace):
   - barcodes `8900000000104` and `8900000199990`, and the SKU `SKU-007777`: one item each;
   - name beginnings `s`, `sh`, `sham`, then `herbal shampoo` and `asha basmati rice 5`;
   - Hindi names `चावल` and `देसी घी`;
   - `zzqx`, which finds nothing.
5. Each search's parts are also in the app's log (`%LOCALAPPDATA%\com.adaptiveenterprisesolutions.localpos.counter\logs`), as `Item search timed` or, when a part is over its budget, `Item search over budget`, with `query_ms`, `ipc_ms` and `render_ms`. The log never holds what was typed.
6. Note the slowest total, and any part over budget.

7. Close the app and clear the test data: the seeded folder, the TPM key that wrapped its database key (only the key's name is read from `db-key.json`), and the original folder put back:

   ```powershell
   $data = "$env:LOCALAPPDATA\com.adaptiveenterprisesolutions.localpos.counter"
   $name = (Get-Content -Raw "$data\db-key.json" | ConvertFrom-Json).tpm_key_name
   if ($name) { certutil -user -csp 'Microsoft Platform Crypto Provider' -delkey $name }
   Remove-Item -Recurse -Force $data
   if (Test-Path "$data.before-timing") { Rename-Item "$data.before-timing" $data }
   ```

Left in place, the test variants would last only until the counter's first real pull: the server can't read their placeholder cursor and answers "start again", and the full pull that follows drops every row it doesn't bring.

## 4. Record the figures

Add a row per PC to the table below, then put the reference PC's figures in the Phase 2 plan (A3's exit criteria) and ADR 0047 §8.

| PC | Date | Query p95, slowest lookup | Whole search, slowest | Over budget | Notes |
| --- | --- | --- | --- | --- | --- |
| Dev PC (not the reference PC) | 26 Dec 2026 | 4.98 ms (asha basmati rice 5); slowest run 10.85 ms | not yet measured | none | release build; ADR 0047 §8 has the table |
| Dev PC (not the reference PC), first screen try | 27 Dec 2026 | — | one-letter name searches 65–92 ms (query 52–62 ms); two letters or more 15–44 ms; barcode 37 ms | query on one letter; bridge often over 10 ms, render up to 22 ms | a build with the per-frame timing log (fixed in #171), so indicative only; typed by a script, Hindi lines not matched |
| Dev PC (not the reference PC), typed by hand | still to do | — | not measured | — | The 11 searches of §3 step 4 weren't typed before the seeded data was cleared on 28 Dec 2026: the copied log's searches are all the scripted run above. To do: seed again first (§3 steps 1–3), type the searches, then clear (step 7). |
