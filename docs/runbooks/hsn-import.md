# Runbook: loading the HSN/SAC master

`hsn:import` loads the official HSN/SAC master into the platform table `hsn_codes` (ADR 0026 §5 and its PR-11b amendment). It runs as the owner role, because the runtime user may only read the table. Every run is one transaction, recorded as `hsn.imported` in the platform audit chain with each file's SHA-256.

## 1. Get the files

1. Download the current HSN/SAC master spreadsheet from the GST portal (Services → User Services → Search HSN/SAC, "Download HSN/SAC master" or the equivalent link).
2. Open it in a spreadsheet program and save each sheet as CSV (UTF-8):
   - the HSN sheet (`HSN_MSTR`) as `HSN_MSTR.csv`;
   - the SAC sheet (`SAC_MSTR`) as `SAC_MSTR.csv`.

   Keep the header row. The code column must be headed `HSN_CD`, `SAC_CD`, `HSN Code`, `SAC Code`, `HSN`, `SAC` or `Code`, and the description column must have "desc" in its header. Leading zeros the spreadsheet dropped are restored.
3. Optional: a rates file of suggested rates, `rates.csv`, with the header `code,rate,source,effective_from`:

   ```csv
   code,rate,source,effective_from
   6109,5,Notification 9/2025-Central Tax (Rate),2025-09-22
   ```

   - `rate` is a percentage from 0 to 100, with up to 4 decimals;
   - `source` names the notification (up to 200 characters);
   - `effective_from` is on or after 2025-09-22, when the current slabs began;
   - every code must be in the master.

   **A rates file replaces every suggestion:** codes it doesn't list lose theirs. Leave `--rates` out to keep the suggestions as they are.

Only the files themselves go on the server. They hold public data, so there's no personal data to worry about.

## 2. Run it

Upload the files to a scratch directory outside the releases, for example `~/hsn/2026-12/`, then on the server. `/usr/local/bin/php` is the same PHP as cron and deploys (deploy runbook).

```sh
cd ~/apps/local-pos/current   # the live release

# See what would change; nothing is written.
/usr/local/bin/php artisan hsn:import ~/hsn/2026-12/HSN_MSTR.csv ~/hsn/2026-12/SAC_MSTR.csv --rates=$HOME/hsn/2026-12/rates.csv --dry-run

# Then for real.
/usr/local/bin/php artisan hsn:import ~/hsn/2026-12/HSN_MSTR.csv ~/hsn/2026-12/SAC_MSTR.csv --rates=$HOME/hsn/2026-12/rates.csv
```

The command needs `DB_OWNER_USERNAME` and `DB_OWNER_PASSWORD` in the shared `.env` (they are there for migrations), and refuses to run without them.

It prints `N added, N changed, N retired, N unchanged; N codes in use have a suggested rate.`

## 3. What to expect

- **The first run** adds every code. A later run with the same files changes nothing, though it is still recorded.
- **A code that has left the master** is retired, never deleted, only for the kinds in the run. Importing only `HSN_MSTR.csv` leaves SAC codes alone. A retired code that reappears is brought back.
- **A bad row fails the whole run.** The message names the file and up to 10 lines, and nothing is written. Fix the CSV and run again.
- **Refused files:** files over 50 MB, a missing header column, a rates date before 2025-09-22, and a rates file naming a code that isn't in the master.

## 4. Check it

```sh
/usr/local/bin/php artisan audit:verify   # the platform chain, including the hsn.imported entry
```

The `hsn.imported` entry's context lists each file's name and SHA-256. Keep the files with that date so the run can be reproduced.

## 5. Undoing a run

There is no undo command, because codes are never deleted. Run the import again with the previous files: codes that came in only with the bad run are retired, and the earlier ones come back. Keep the previous files until the new ones have been checked.
