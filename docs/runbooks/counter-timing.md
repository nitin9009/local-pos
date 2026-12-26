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

The last line it prints names the program: `target\release\deps\local_pos_counter-<16 hex digits>.exe`. Copy that file to the reference PC. It is a test build: never give it to a shop.

## 2. The query alone (each PC)

On the PC being measured, close other programs, then in PowerShell in the folder holding the program:

```powershell
.\local_pos_counter-<hex>.exe --ignored --nocapture --test-threads 1 lookup_timings
```

It prints a table: each lookup's text, how many it found, how (barcode, SKU or name), and p50, p95 and the slowest of 300 runs, in milliseconds, then how long loading 20,000 variants took and the database's size. Run it three times and keep the middle run. It deletes its scratch folder when it finishes.

## 3. The whole search, from the screen (each PC)

1. Install the counter app from a test build (a pull request's installer, or a "Test release"; never a shop's release).
2. Open it once, so it makes its database, then close it.
3. Put the 20,000 test variants in. This runs only with the variable set, and only into a database that has never pulled from a server:

   ```powershell
   $env:LOCAL_POS_SEED_TIMING = 'yes'
   .\local_pos_counter-<hex>.exe --ignored --nocapture --test-threads 1 seed_the_apps_database
   Remove-Item Env:LOCAL_POS_SEED_TIMING
   ```

4. Open the app. In **Find an item**, type each of these, one key at a time, as a cashier would: `sh`, `sham`, `herbal shampoo`, `asha basmati rice 5`, `चावल`, `बासमती चा`, `zzqx`, and the barcode `8900000000104`. After each, note **Search took … ms**.
5. Each search's parts are also in the app's log (`%LOCALAPPDATA%\com.adaptiveenterprisesolutions.localpos.counter\logs`), as `Item search timed` or, when a part is over its budget, `Item search over budget`, with `query_ms`, `ipc_ms` and `render_ms`. The log never holds what was typed.
6. Note the slowest total, and any part over budget.

The test variants stay until the counter's first real pull: the server can't read their placeholder cursor and answers "start again", and the full pull that follows drops every row it doesn't bring. To remove them before that, uninstall the app and delete its data folder (on a test PC only).

## 4. Record the figures

Add a row per PC to the table below, then put the reference PC's figures in the Phase 2 plan (A3's exit criteria) and ADR 0047 §8.

| PC | Date | Query p95, slowest lookup | Whole search, slowest | Over budget | Notes |
| --- | --- | --- | --- | --- | --- |
| Dev PC (not the reference PC) | 26 Dec 2026 | 4.98 ms (asha basmati rice 5); slowest run 10.85 ms | not yet measured | none | release build; ADR 0047 §8 has the table |
