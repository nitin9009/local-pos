# HSN/SAC master, bundled

The GST portal's published HSN/SAC master, as the two CSVs `hsn:import` reads. Every deploy runs `hsn:import --if-changed` with these files as the owner role, after the migrations and before the release goes live. It skips the run, writing nothing, when the last import used the same files. See `docs/runbooks/hsn-import.md` and ADR 0026.

These files are the portal's master as published. No licence is stated with it; it is the classification the GST portal publishes for taxpayers.

## Current files

### 8 Dec 2026

- **Source:** https://tutorial.gst.gov.in/downloads/HSN_SAC.xlsx, the GST portal's HSN/SAC master. The server reports it was last changed on 8 Dec 2026. Downloaded on 22 Dec 2026.
- **Original workbook:** `HSN_SAC.xlsx`, 668,474 bytes, SHA-256 `051108e31063f1ef0d6dfb005a622bcc848878fa2d94fae51a73e67f8916871e`. Sheets `HSN_MSTR` and `SAC_MSTR`.
- **Converted with** `php scripts/hsn-xlsx-to-csv.php HSN_SAC.xlsx server/database/data/hsn`:
  - `HSN_MSTR.csv`, 1,368,628 bytes, SHA-256 `90327c93ff193cd5666b4d99ed129195f4e255e2f9cfd2101eb60f66fe2a1697`. 21,928 codes: 98 of 2 digits, 1,348 of 4, 5,773 of 6 and 14,709 of 8.
    - The sheet has 21,935 rows. Seven were dropped because each repeats a code that is also written properly, and only adds a chapter-level description:
      - "30559" (030559), "3074330" (03074330), "40210" (040210), "5119110" (05119110) and "90121" (090121), which lost their leading zero;
      - "2307 00" (230700) and "2514 00" (251400), which have a space.
    - Excel's `_x000D_` (a carriage return) in 12 descriptions became a space.
  - `SAC_MSTR.csv`, 48,036 bytes, SHA-256 `76f5ff146fcee884271bbaa3bc630cca4a753a77b1a8e6858e57af8993dbb951`. 681 codes: 1 of 2 digits, 31 of 4 and 649 of 6.

No suggested rates are bundled. A rates file needs a notification cited for each rate (runbook §1).

## Updating

Check the portal's file every quarter and after any GST rate change. If it has changed, download it, run the script, replace both CSVs, and add a new dated entry above with the source, the date the portal gives, and every SHA-256, count and dropped row the script prints. Commit it in its own PR. The next deploy imports it: codes that left the master are retired, never deleted.
