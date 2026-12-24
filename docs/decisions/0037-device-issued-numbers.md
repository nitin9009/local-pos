# 0037. Device-issued invoice numbers

- Status: Accepted, amended 2026-12-22 (received bills, ADR 0039)
- Date: 2026-12-22
- Deciders: Nitin (product owner)
- Relates to: architecture.md §8 (offline sync), NFR-6; CGST Rules 46 (1)(b) and 53, GSTR-1 Table 13; ADRs 0022 (devices, amended here), 0025 (settings and numbering, amended here), 0035 (web counter), 0036 (sales invoices); the Phase 2 plan, S2

## Context

A counter bills with or without internet (§8), so its device has to number its own GST invoices and credit notes: it can't wait for the server. Until now every number came from `DocumentNumbering::issue()`, inside the server transaction that saves the document. That rule can't hold offline.

The device prints the number, and the customer takes the bill away. So the server must record what was printed, not choose it. That raises questions the existing rules don't answer:

- bills that arrive out of order, or twice;
- numbers that collide;
- a PC that dies with bills it never sent.

The answers below were settled with Nitin on 22 Dec 2026.

## Decision

### 1. Two ways to number a series, never both

- `DocumentNumbering::issue()` stays for server documents and web counters (ADR 0035, W2).
- `DocumentNumbering::record()` is new, for a counter's device.
- `document_series.mode` is `server` or `device`, set when the series is first used, and `counter_id` names the counter that owns it. `issue()` refuses a device series, and `record()` refuses a server series.

### 2. Credit notes have their own series

- `credit_note` is a document type, formatted by the new setting `billing.credit_note_series_format`. Its default is `{CTR}/R{FY}/{SEQ:4}` ("R" for return), for example `GWL01/R2627/0001`. The printed title still says "Credit note".
- Counter codes may be 5 letters or digits (up from 4). With the invoice default `{CTR}/{FY}/{SEQ:5}`, both defaults reach exactly 16 characters.
- `SeriesCheck` checks both formats across the company's counters:
  - every format's longest possible number fits in 16 characters. Longest means the highest running number and the longest counter and branch codes in the company, not only the counter's own;
  - no two counters can issue the same invoice number, or the same credit note number;
  - no credit note prefix overlaps an invoice prefix.

### 3. What `record()` accepts

The device sends the number, its prefix and its running number, with the bill's UUID and date. The number must be the prefix followed by the running number, zero-padded. The prefix must be the one the counter's format gives for the bill's financial year, or one that counter already uses that year (a format changed mid-year).

`record()` refuses, because the device is wrong rather than the bill:

- a number whose financial year isn't the bill's date's;
- a number outside the counter's own series;
- a number that doesn't match its prefix and running number.

It never refuses what a printed bill carries:

| Arrives | What happens |
| --- | --- |
| The next number | Recorded. |
| A later number | Recorded; the numbers skipped are a gap. A jump of more than 1,000 is recorded too, flagged (`jumped_from_seq`), with a notice to the Admins and an audit entry. |
| An earlier missing number | Recorded as a late arrival; it fills its gap. |
| The same bill (UUID) again | The first record is returned. |
| A number already recorded for a different bill | Kept in the **quarantine** (`document_number_conflicts`, `number_taken`), with an Admin notice and an audit entry. The bill was printed and handed over. |
| From a replaced device, above its handover | Quarantined (`after_handover`), with a notice and an audit entry (§5). |

- Admins are told once when a counter series reaches 90% of its highest number (90,000 of 99,999).
- The database still enforces Rule 46 (unique per company, year and type; 16 characters; allowed characters).
- A new `document_series_fixed` trigger keeps a series moving forward. Its type, year, prefix, mode, owner and width never change, and its last number never goes down, whatever grants cPanel restores.

### 4. One approved device per counter

Two PCs offline on one counter would print the same numbers. So approving a device is refused while the counter has another approved device. The counter's row is locked, so two approvals can't both pass. Replacing the PC (§5) is the only way to swap.

### 5. Replacing a dead PC: the handover

1. Revoke the old device.
2. An Admin records, from the old PC's receipts, the last invoice number and the last credit note number it printed. For a type left blank, the Admin confirms that nothing is missing. This needs `devices.handover`, which only the Admin role may hold (`permissions.admin_only`). It is audited as `device.handed_over`.
3. Then the replacement can be approved.

For each document type, in the counter's series for the current financial year:

- **The cutoff** is the Admin's number, or the last number recorded when nothing is missing. A number below what the server already has is refused.
- **The new device** starts after the cutoff.
- **The skipped range** (from the last recorded number to the Admin's number) is stored in `document_number_gaps` with its reason, `lost_with_device`, and the device. The gap report shows it as "lost with device X", and GSTR-1 Table 13 will need it.
- **If the old device syncs later,** its bills up to the cutoff fill the gaps as late arrivals, and those above it go to the quarantine with an alert.

### 6. The gap report and the quarantine

- `App\Settings\NumberGaps::forCompany()` lists the missing numbers of a company's device series in a year: runs from 1 to each series' last number with no bill recorded, with their counter, cut where a stored reason starts and ends. A run with no reason is unexplained: not yet synced, or lost.
- `NumberGaps::quarantined()` lists the quarantine.
- Both use a fixed number of queries.
- Pages for them come with W2 and S7, when numbers start arriving.

### 7. Tables

All are tenant tables, insert-only for the runtime user (SELECT and INSERT; `guard_update` and `guard_delete`):

- `counter_handovers`: one row per replaced device and document type, with the number entered and the cutoff;
- `document_number_gaps`: a range of running numbers and why it is missing;
- `document_number_conflicts`: the quarantine. One row per bill and type, with the number, the reason and the number it collided with.

`document_numbers` gains its series, running number, bill, device and `jumped_from_seq`, all frozen by `document_numbers_immutable`.

## Consequences

- The standing rule "issue numbers only through `issue()`" now reads: issue them through `issue()`, or record a device's through `record()`, inside the transaction that saves the document (CLAUDE.md, ADR 0025 amendment).
- S7 (push) calls `record()` for every synced bill and shows the device its outcome. A refused number means the device is misconfigured, which S7 surfaces. S7 also decides how a revoked device pushes its last bills (ADR 0022 §7). This ADR fixes only what happens to their numbers.
- Resolving a quarantined number (credit the bill, re-issue it, or accept it as an exception) is a later decision. The table keeps what arrived, and resolutions will be rows of their own.
- A handover covers the counter's series for the current financial year. An old device's bills in another series (another year, or a prefix from before a format change) are recorded normally, and still quarantined if their number was taken.
- Revisit the 1,000 jump threshold and the 90% warning after the pilot.

## Amendment (2026-12-22): received bills, corrected numbers and cancelled numbers (ADR 0039)

- **`record()` is called when a bill arrives**, inside the transaction that stores the received bill (`device_bills`), before the bill is posted (ADR 0039 §1).
- **A refused or quarantined number holds the whole bill**, stored as received with its reason, acknowledged to the counter, with a notice to the Admins. A printed bill is never lost.
- **§5, "if the old device syncs later"**: a revoked device's bills now all go to the quarantine first (ADR 0039 §4). An Admin accepting one under its number fills its gap, as a late arrival would.
- **`recordCorrected()`** records an accepted bill under the number it printed or a corrected one: in the counter's device series for the bill's year, and free; at or below the cutoff for a device handed over; a missing number for a device still approved.
- **`cancel()`** marks a rejected bill's number cancelled: a `document_number_gaps` row with the reason `cancelled`, for GSTR-1 Table 13. `document_number_gaps.reason` now allows `cancelled`.

## Amendment (2026-12-24): a handover across a year end, and the format preview

From #144's staging test.

### Context

The handover recorded numbers only in this financial year's series. A counter that billed in March and was replaced in April couldn't record its last March number: "Enter a number from this counter's series, like DEV2/2627/00001". So the bills the old PC printed in March and never sent went unnoticed.

### Decision

1. **One last number per document type in each open year.** The handover form asks for this year's numbers. While the year before is open (its books began on or before it), it also asks for that year's (`earlier[<year>][…]`). Older years aren't asked: a PC doesn't hold bills unsent for over a year.
2. **A number typed under the other year's field counts for its own year,** recognised by its series. Two numbers for one type and year are refused: "Enter one number for each financial year: :year already has :number." A number from neither series names both years' examples.
3. **The cutoff is per year.** In each year with a number, the new device starts after the higher of that number and the server's last. The numbers in between are "lost with device X" in that year's gap report, and the old PC's later bills in that series go to the quarantine. When nothing is missing, the year before gets a cutoff only if the server already has that year's series for the counter.
4. `counter_handovers` is unique per device and series (it was per device and document type). This only relaxes a rule, so the previous release still works with it.
5. **The number format preview uses a counter of the level shown.** That is the counter itself, a counter at the branch, or a counter of one of the company's branches (one with a code first), together with its branch. It never uses another company's counter. A level with none shows "BR" and "C1".

### Consequences

- An April handover records both years' numbers, and the gap report shows what is missing in each.
- The audit entry `device.handed_over` keys each number by type and year (`sales_invoice 2025-26`).
