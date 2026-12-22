# Runbook: loading the HSN/SAC master

`hsn:import` loads the official HSN/SAC master into the platform table `hsn_codes` (ADR 0026 §5 and its amendments). It runs as the owner role, because the runtime user may only read the table. Every run is one transaction, recorded as `hsn.imported` in the platform audit chain with each file's SHA-256.

## 0. The normal path: the bundled master, imported by every deploy

The master is committed under `server/database/data/hsn/` (`HSN_MSTR.csv`, `SAC_MSTR.csv`), with a README giving its source, date, hashes and counts. Every deploy runs, as the owner, after the migrations and before the release goes live:

```sh
php artisan hsn:import database/data/hsn/HSN_MSTR.csv database/data/hsn/SAC_MSTR.csv --if-changed
```

- When the last import used the same files (names and SHA-256s), it prints "Skipped: …" and writes nothing, not even an audit entry.
- Otherwise it imports them, and the run is recorded as `hsn.imported`.
- A failure stops the deploy before the release goes live, like a failed migration. The live release keeps serving. Fix the files in a PR and deploy again.

Nobody runs it by hand for the master. The manual steps below are for a suggested-rates file, or if the deploy can't be used.

## 1. Get the files (manual runs)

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

There is no undo command, because codes are never deleted. Run the import again with the previous files: codes that came in only with the bad run are retired, and the earlier ones come back. Keep the previous files until the new ones have been checked. For the bundled master, revert the PR that changed the CSVs and deploy. The hashes differ from the last run, so `--if-changed` imports the previous files.

## 6. Keeping the master current

Check the portal's file **every quarter** and **after any GST rate change**:

1. Download https://tutorial.gst.gov.in/downloads/HSN_SAC.xlsx (Services → User Services → Search HSN/SAC on the GST portal links to it). Compare its SHA-256 with the README's latest entry. If it matches, nothing has changed.
2. If it differs, convert it from the repository root:

   ```sh
   php scripts/hsn-xlsx-to-csv.php ~/Downloads/HSN_SAC.xlsx server/database/data/hsn
   ```

   It replaces both CSVs and prints each file's SHA-256, the codes by length, and any malformed repeated rows it dropped. It stops on any other repeat or malformed code. Look at the row it names in the workbook before going on.
3. Add a new dated entry at the top of `server/database/data/hsn/README.md`. Include the source URL, the "last changed" date the portal gives, the download date, and every SHA-256 and count the script printed. Keep the older entries.
4. Commit it in its own PR, with a CHANGELOG line. `HsnImportTest` checks the bundled files import cleanly. Change its expected code count to the new total.
5. The next deploy imports it. Codes that left the master are retired, never deleted, and items keep their codes.
