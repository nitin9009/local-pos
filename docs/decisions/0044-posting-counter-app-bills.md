# 0044. Posting the counter app's bills

- Status: Accepted (question 14 to the CA is open)
- Date: 2026-12-23
- Deciders: Nitin (product owner)
- Relates to: ADRs 0022 (devices), 0025 (settings and document numbering), 0035 (web counter), 0036 (sales invoices), 0037 (device-issued numbers), 0039 (counter push; amends §1), 0040 (posting a sale), 0041 (returns), 0042 (shifts), 0043 (bills in the back office); the Phase 2 plan, S7b

## Context

S7a (ADR 0039) stores and numbers every bill a counter pushes, then hands it to a `BillPoster` that answered "waiting". S3 and S4 now post sales and returns, so S7b can post what counters print.

A counter's bill differs from a web counter's in one way that decides everything else: **it has already printed**. The customer holds the receipt and the money is in the drawer. The server can't refuse it, rebuild it or reprice it. It can only record it, post it, and point out what looks wrong.

S7b ships in three PRs (Nitin, 23 Dec 2026):

- **S7b-1 (this one):** bills;
- **S7b-2:** credit notes and exchanges;
- **S7b-3:** shift closes and cash moves from the counter.

## Decision

### 1. The entry format, version 1

A `bill` entry's `data` is the bill as printed (`App\Sync\Push\DeviceBillData`), with `v: 1`. On top of S7a's fields (`doc_type`, `number`, `document_date`, `company_id`), it carries:

- **Who and when:** `issued_at` (the device's time), `cashier_membership_id` and `shift_id`.
- **The buyer:**
  - `customer`: either `{counter_id}`, for a customer the counter made, or `{party_id}`, for one it pulled;
  - `buyer_gstin` as printed;
  - `buyer` (name, address, delivery address, state) for Rule 46(f).
- **The terms:** `place_of_supply`, `inter_state`, `prices_include_tax`, `rounding` (`none`, `0.50` or `1.00`), `price_list_id` and `bill_discount_basis_points`.
- **Every line with its printed figures:**
  - variant, pack and factor;
  - quantity and unit price;
  - price source;
  - tax kind, rate and cess rate;
  - discount;
  - gross, line and bill discount;
  - taxable value;
  - CGST, SGST, IGST and cess;
  - the line's total.
- **The bill's total and payments:** `round_off_paise`, `total_paise`, and the payments (mode, amount, cash tendered).
- **The print:** `copy` (`original` when the first print was marked "Original for recipient") and `shop`, the shop's details as printed.

`from()` checks only shape: types, UUIDs, signs and sizes. Whether the figures add up is `DeviceBillFigureCheck`'s question, and whether the items exist is the poster's.

A bill with neither `v` nor `lines` (S7a's bare format) is held as `old_format` (§3). It has nothing to post, so it can only be rejected. Staging has no devices (the Devices page shows none approved), so no real bill is affected. The hold stays as a safety net.

### 2. Posted as printed (amends ADR 0039 §1)

`DeviceBillPoster` replaces `WaitingBillPoster`. For each bill, under `pg_advisory_xact_lock(7217, hashtext(bill id))`, it:

1. answers **posted** if an invoice with the bill's ID exists, and **held** if a hold exists. A credit note answers **waiting** until S7b-2;
2. reads the stored entry (the push's, or a quarantine entry an Admin accepted);
3. checks the printed figures, the financial year, the states, the customer and the items, and holds the bill on the first that fails (§3);
4. builds the invoice from the **printed** figures: each line's taxable value, tax and total, the round-off and the total. The server works the bill out again with `InvoiceMath` only to compare (§4);
5. stores it through `InvoiceStore` with the device's cashier (`cashier_id`, §6) and the shop's details as printed, then posts it with `PostingService::postSale` with the device as actor, in a savepoint.

Whatever the posting refuses becomes a hold, never a refusal of the batch:

- a refusal on the document date: `no_open_year`;
- any other refusal: `figures_inconsistent`;
- a database error: `figures_inconsistent`, logged with the bill's ID and the SQLSTATE only.

S3's rules hold as for the web counter:

- a locked day posts on the first open day, reported late and noticed;
- a missing cost moves out at ₹0, flagged `sold_without_cost`;
- a credit limit is flagged, never refused.

`sync:post-waiting` posts the bills that wait, and is idempotent.

Status is derived, never stored:

- **posted:** an invoice with the bill's ID exists;
- **held:** a hold exists with no decision;
- **rejected:** a hold exists with a rejected decision;
- **waiting:** none of these.

### 3. Holds and decisions

Three new insert-only tables (expand-only migration, `NEVER_UPDATE` and `NEVER_DELETE` guards):

- **`device_bill_holds`:** one per bill, with its reason and a detail.
- **`device_bill_hold_decisions`:** one per hold, either `accepted` or `rejected`, with who decided, when, and why.
- **`device_bill_figures`:** one per bill whose figures differ (§4).

The hold reasons:

| Reason | When |
| --- | --- |
| `figures_inconsistent` | The printed figures don't add up, as a line or as the bill (`DeviceBillFigureCheck::blocking()`). Also when a non-taxable line carries a rate, or the posting refuses |
| `unknown_item` | A line's variant or pack isn't on the server |
| `no_open_year` | No financial year covers the bill's date |
| `customer_refused` | A B2B or credit bill whose customer isn't on the server, or whose printed GSTIN isn't the customer's. A cash bill to an unknown buyer posts, with the name as printed |
| `old_format` | §1 |

Each hold sends an Admin notice (`sync.bill_held`): the counter, the device, the number and the reason. Holds show on the Devices page.

**Only an Admin decides** (`devices.handover`, as for the quarantine), through `App\Sync\Push\DeviceBillHolds`. The decision's unique key settles races: the second decision is told "This bill was already decided."

**Accept** posts the bill as printed:

- The checks run again, except whether the figures add up. The payments must still equal the total.
- The gap between the printed total and the lines goes to Round-off. The round-off check on `sales_invoices` allows any amount for device bills only.
- The bill is flagged `figures_differ`.
- A gap over ₹1 needs the Admin to type a reason.
- An `old_format` bill can't be accepted.
- Audited as `sync.bill_accepted`.

**Reject** needs a reason and is audited as `sync.bill_rejected`. The bill's number was recorded on receipt and stays in `document_numbers`, which never deletes. `DocumentNumbering::cancel()` refuses a number that is taken. So **the rejected decision is what marks the number cancelled**: the GSTR-1 Table 13 report, when it comes, counts a number as cancelled when its bill is rejected, as well as `cancelled` gaps. Nothing is posted.

Until the bills post, `PendingCounterBills` counts them:

- **waiting:** device bills with no invoice and no hold;
- **held:** undecided holds plus quarantined bills.

The trial balance's notice reads these.

### 4. Figures that differ

The server works the printed lines out again with its own rate for the document date (`TaxRates`) and `InvoiceMath`, then compares:

- each line's taxable value, CGST, SGST, IGST and cess;
- the line's rate and tax kind;
- the bill's total.

The tolerance is the company setting **`sync.figures_tolerance_paise`**: default ₹0, at most ₹100. It applies to each line's tax and to the total.

Beyond the tolerance, the bill **still posts as printed**, with:

- a `device_bill_figures` row with reason `recomputed`, holding both totals, the difference, and the lines that differ, each with both figures;
- the voucher flag `figures_differ`.

The difference is the larger of:

- the total's difference;
- the sum of each line's.

A bill accepted from `figures_inconsistent` gets a row with reason `accepted`, its gap as the difference.

**A stale tax rate** (a device that billed at last month's rate) is the common case. It posts as printed and is flagged. How the shop corrects undercharged tax is question 14 to the CA: a debit note to the buyer, or paying it itself.

The bill's page in the back office shows both sets of figures, under "Figures differ from the server's". S8's "flagged for review" filter and badge include it.

### 5. Cash at ₹2,00,000 or more

A device's printed bill is never refused. A bill whose cash payments total ₹2,00,000 or more posts, flagged `cash_receipt_limit` (old Income-tax Act s.269ST) for review. The counter app still checks before it prints (A8, ADR 0042).

### 6. Who billed: `cashier_id`

`sales_invoices` and `sales_credit_notes` get a nullable `cashier_id` (expand-only):

- for device bills, the user behind the printed cashier membership;
- for web documents, the signed-in user, from now on.

The S8 lists show it under the counter, and a device bill's page reads "Issued by :cashier on :device".

The shift report's summary by cashier waits for S7b-3, when device shifts arrive.

### 7. What else the migration fixes

- **`device_bills.doc_type`:** its check left out `bill_of_supply`, so a counter's bill of supply was refused by the database at receipt. That was a latent S7a bug; no device has pushed one.
- **`voucher_flags`:** gains `figures_differ` and `cash_receipt_limit`.
- **An invoice line's slab:** written only when the line is taxable. Its prices-include-tax flag now follows the bill's.

### 8. "As it printed" and Rule 48

A device bill's page marks "Original for recipient" only when its payload says it printed so (`copy: original`). A bill of supply never does. Reprints are S8's, unchanged.

### 9. The test device (staging only)

There is no counter app yet (A1 onwards), so S7b is tested on staging with a test device run from the server:

**The command:** `php artisan sync:test-device enrol <sign-up code>`, `push <device> <scenario>` and `forget <device>`.

- **enrol:** enrols a device with a device counter's sign-up code, through the real API, in process. An Admin then approves it on the Devices page as usual.
- **push:** gets a token by signing a challenge, then pushes the entries a scenario file builds. `--cashier=<email>` names the cashier the bills carry. Their numbers come next in the counter's series, and their prices are the counter's own. `--replay` resends the last batch. `--var name=value` fills a scenario's blanks, such as a customer's GSTIN.
- **forget:** deletes the key and state. The device is revoked on the Devices page as usual.

**The scenarios** are JSON in `server/resources/sync-scenarios/`:

| Scenario | What it pushes |
| --- | --- |
| `plain-bills` | Bills by every payment mode, a credit bill and a counter customer |
| `figures-differ` | A stale rate, and figures that don't add up |
| `locked-day` | A bill on a locked day |
| `jump` | Holds an entry back to make a gap |
| `fill` | Sends what `jump` held back |

**Gated** to non-production with `SYNC_TEST_DEVICE=true` in `.env`. Anything else is refused before it touches a key.

**Keys:**

- P-256, kept in `storage/app/sync-test/<device>/` with mode 0600. `storage/` is shared between releases and never packaged.
- `deploy/package.sh` also excludes `storage/app/sync-test` explicitly. `deploy/tests/package-test.sh`, run in CI, fails if a package ever carries it.
- The host's backups (JetBackup) must exclude `shared/storage/app/sync-test`. That is set in cPanel, and the runbook `sync-test-device.md` covers it.
- The key is a device key on a test business only (ADR 0001). Forget it, and revoke the device, when the test is done.

## Consequences

**What changes:**

- Counter bills reach the books as printed. What can't post waits for an Admin on the Devices page, never blocks the counter, and never changes a printed figure without a flag.
- Tax collected at a stale rate is visible, bill by bill, until the CA answers question 14. Until then, nothing corrects it automatically.
- Bills from before format version 1 can only be rejected. None exist outside tests.
- A rejected bill's number is cancelled by its decision. Reports of cancelled numbers must read decisions as well as `document_number_conflicts`.

**What comes next:**

- S7b-2 posts credit notes and exchanges:
  - a note waits while its bill waits;
  - a note is held if its bill is held or rejected, or if it returns more than was sold;
  - a note printed as reducing GST after the cutoff posts without it, flagged.
- S7b-3 posts shift closes and cash moves, and adds the shift report's summary by cashier.
- The test device and its scenarios go once the counter app (A6) can be tested against staging.
