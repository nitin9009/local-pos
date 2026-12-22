# HSN/SAC master, bundled

The GST portal's published HSN/SAC master, as the two CSVs `hsn:import` reads. Every deploy runs `hsn:import --if-changed` with these files as the owner role, after the migrations and before the release goes live. It skips the run, writing nothing, when the last import used the same files. See `docs/runbooks/hsn-import.md` and ADR 0026.

These files are the portal's master as published. No licence is stated with it; it is the classification the GST portal publishes for taxpayers.

## Current files

### 8 Dec 2026

- **Source:** https://tutorial.gst.gov.in/downloads/HSN_SAC.xlsx, the GST portal's HSN/SAC master. The server reports it was last changed on 8 Dec 2026. Downloaded on 22 Dec 2026.
- **Original workbook:** `HSN_SAC.xlsx`, 668,474 bytes, SHA-256 `051108e31063f1ef0d6dfb005a622bcc848878fa2d94fae51a73e67f8916871e`. Sheets `HSN_MSTR` and `SAC_MSTR`.
- **Converted with** `php scripts/hsn-xlsx-to-csv.php HSN_SAC.xlsx server/database/data/hsn`:
  - `HSN_MSTR.csv`, 1,370,302 bytes, SHA-256 `f9dc87b1817decde0b3a219eceb4671ef4baa13c79825aa91e2563c86f86d35d`. 21,935 codes: 98 of 2 digits, 1,348 of 4, 5,776 of 6 and 14,713 of 8. Seven of these, 3 of 6 digits and 4 of 8, lost their leading zero in the spreadsheet, and `hsn:import` restores it.
  - `SAC_MSTR.csv`, 48,036 bytes, SHA-256 `76f5ff146fcee884271bbaa3bc630cca4a753a77b1a8e6858e57af8993dbb951`. 681 codes: 1 of 2 digits, 31 of 4 and 649 of 6.

No suggested rates are bundled. A rates file needs a notification cited for each rate (runbook §1).

## Updating

Check the portal's file every quarter and after any GST rate change. If it has changed, download it, run the script, replace both CSVs, and add a new dated entry above with the source, the date the portal gives, and every SHA-256 and count the script prints. Commit it in its own PR. The next deploy imports it: codes that left the master are retired, never deleted.
