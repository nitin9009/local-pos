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

## Amendment, 24 Dec 2026: credit notes and exchanges (S7b-2)

On Nitin's decisions 7, 8 and 9 for S7b. Decisions 2, 3 and 4 hold for notes as for bills: they post as printed, beyond the tolerance they are flagged, and figures that don't add up are held.

### A1. The credit note format, version 1

A `credit_note` entry's `data` (`App\Sync\Push\DeviceNoteData`) has `v: 1`, and carries:

- `id`, `number`, `prefix`, `running_number` and `date`, numbered in the counter's credit note series (`record()`, as for bills);
- `invoice_id`: the UUID of the bill it returns. That can be a web bill, a counter's bill, or an exchange's new bill;
- `issued_at`, `cashier_membership_id` and `shift_id`;
- `gst_reduced`: whether the note printed GST as reduced (CGST Act s.34);
- `lines`: for each, the bill's `invoice_line_no`, the `quantity` back, and its printed shares of that line: gross, discounts, taxable, CGST, SGST, IGST, cess and total;
- `round_off_paise`, `total_paise`, `refunds` (cash, UPI, card, credit, and `exchange` only on an exchange) and `shop`;
- `exchange`: the new bill, in bill format v1 plus its `doc_type`, with its own UUID and the note's date. Its payments may include `exchange`, settled by this note.

`DeviceNoteFigureCheck` checks that the note adds up on its own:

- each line's total is its taxable value plus its tax;
- the lines and round-off make the total;
- the round-off is within ReturnMath's ₹1;
- the refunds make the total;
- a note printed as not reducing GST carries no tax;
- the tax is split the way the bill's place of supply splits it.

### A2. Posted as printed

A note posts through `CreditNoteStore` and `PostingService::postReturn`, with the device as actor and the printed cashier as `cashier_id`. It runs under the bill's advisory lock (7217) and the returns lock on its invoice, as at the web counter.

- **Stock** comes back at the sale's own cost (ADR 0041 §5). Below zero it fills the hole as any stock coming in does (ADR 0040 §5).
- **The server's working.** `SalesReturns::returnTax` works the note out from the bill's own tax and the earlier notes, only to compare. Beyond `sync.figures_tolerance_paise` the note still posts as printed, flagged `figures_differ`, with both sets of figures in `device_bill_figures` (now keyed by `credit_note_id` too).
- **Not applied to a printed note:** the role's return limit and the refund-mode caps. The counter checked them when it printed, and the server can't take them back.
- **A credit refund** needs the bill's party. Without one, the note is held as `figures_inconsistent`.

### A3. Waits and holds (decision 8)

A note is never refused. Where it can't post, it waits or is held:

| Its bill | The note |
| --- | --- |
| Posted, web or counter | Posts |
| Received but not posted, or not received yet | **Waits**. It posts on its own when its bill posts (`DeviceBillPoster` posts a bill's waiting notes in the bill's savepoint), or by `sync:post-waiting` |
| Held | Held as `bill_held`. Accept is refused until the bill is decided; after the bill is accepted, the note is accepted on its own decision |
| Rejected | Held as `bill_rejected`. It can only be rejected |
| Less is left of a line than the note returns | Held as `return_exceeds_sale`, naming the line and what is left |

A note against an exchange's new bill follows the exchange's entry in the same way.

### A4. GST after the cutoff (decision 9)

Whether a note reduces GST comes only from `CreditNoteCutoff`, on the server, as at the web counter. A note printed as reducing GST after the s.34(2) cutoff still posts:

- its tax goes into its value, its total unchanged;
- it is stored with `gst_reduced` false and `after_cutoff` true;
- its voucher carries `gst_not_reduced` and `figures_differ`;
- its figures row records what printed, line by line, and `gst_reduced`: printed yes, server no.

### A5. An exchange is one entry (decision 7)

The note's entry carries the new bill, and `device_bills` holds one row, the note's, with `exchange_bill_id`. Both numbers are recorded together in one savepoint:

- If the new bill's number is taken, or comes after a handover, neither number is recorded. The entry goes to the quarantine as `number_refused`, with a message naming the new bill.
- In the quarantine, accept records the new bill's printed number too (`recordCorrected`). Reject cancels both numbers.
- Once stored, the entry posts as one: the note, then the new bill, then any notes waiting for the new bill. A hold or decision on the entry covers both documents, and rejecting it cancels both numbers by that decision. The new bill's number links to the entry through `document_numbers.document_id = exchange_bill_id`.

### A6. Status and counts

A note's status is derived like a bill's: posted when a credit note has its ID. The Devices page and `PendingCounterBills` count posted invoices and notes, and an exchange once. Notes list and filter by `figures_differ`, and a note's page shows the counter's figures beside the server's.

### A7. Also in S7b-2

- On the Devices page, a held entry's "Sent by" reads "<device> at <counter>", or "<device> (counter CODE)" when the two share a name.
- The held notice names a credit note as one.
- `SalesReturns` now exposes `earlier()`, `gstOf()` and `returnTax()`, which the web counter and the poster share.
- The migration `2027_01_16_100000_add_device_credit_note_posting` is expand-only:
  - `device_bills.invoice_id` and `exchange_bill_id`;
  - `device_bill_figures.credit_note_id`, with exactly one of the invoice or the note set;
  - three hold reasons;
  - any round-off on a device's credit note.

### Consequences of the amendment

- Counter returns and exchanges reach the books as printed. A refusal never reaches the counter.
- **Known limit.** A counter note that refunded more than its share by running total can leave the web counter unable to work out the last return of that bill. The web counter then says so in a translated message, and an Admin looks at the bill's notes.
- A note whose bill never arrives waits for ever, and the books notice counts it as waiting.
- S7b-3 posts shift closes and cash moves (decisions 10 and 11).

## Amendment, 24 Dec 2026: shifts from the counter app (S7b-3a)

On Nitin's answers of 24 Dec 2026 to the S7b-3 plan (decisions 10 and 11). S7b-3 is two PRs: S7b-3a (this amendment) receives a device's shifts and settles their closes; S7b-3b posts the counter app's pay-outs and pay-ins, decides a held petty expense, and adds the shift report by cashier.

### B1. The shift entries, format v1

A counter app sends its shift as pushed entries, each `v: 1`, under the same signature and sequence as its bills (ADR 0039). `App\Sync\Push\DeviceShiftEntries` receives them in a savepoint under the counter's shift lock (class 7216), audits each with the device as actor and the device's time, and stores them in the shift tables of ADR 0042 as the device recorded them:

| Kind | Data | Stored as |
| --- | --- | --- |
| `shift_open` | `shift_id`, `cashier_membership_id`, `opened_at`, `business_date`, `float_paise` | `counter_shifts`, `source = device`, with the device |
| `shift_handover` | `shift_id`, `from_membership_id`, `to_membership_id`, `handed_at`; `counted_cash_paise` and `expected_cash_paise` together or neither | `shift_handovers` |
| `cash_move` | `shift_id`, `move_id`, `reason` (`safe_drop`, `safe_change`, or `correction` with `corrects_id`), `amount_paise`, `note`, `membership_id`, `moved_at` | `shift_cash_moves`; a correction takes the opposite direction and the corrected amount |
| `bill_cleared` | `shift_id`, `clear_id`, `line_count`, `total_paise`, `membership_id`, `cleared_at` | `cleared_bills`, even after the close |
| `shift_close` | `shift_id`, `count_id`, `membership_id`, `closed_at`, `closed_on`, `blind`, `cash_paise`, `denominations`, `upi_paise`, `card_paise`, the device's `expected_cash_paise`, `expected_upi_paise`, `expected_card_paise`, and `credit_paise` | `shift_counts` and `shift_closes` |

A bill or note of the shift carries its `shift_id` (`device_bills.shift_id`, and the posted document's `shift_id` when the shift is the counter's).

Nothing the cashier did is refused. An entry is held in the quarantine as `invalid_entry`, for an Admin to reject, only when:

- it can't be read;
- it names a cashier or shift the server doesn't know;
- it contradicts what the device sent before (a second open while one is open, a correction of another shift's move).

A pay-out or pay-in (`owner_drawings`, `owner_capital`, `petty_expense`) is held the same way until S7b-3b receives it.

### B2. The close is recorded at once and settles later (decision 10)

The close is recorded when it arrives. Its difference is the device's own: what was counted, less what the device expected. It needs approval when that is beyond `shifts.close_tolerance_paise` at the counter, as at the web counter.

The close **settles** once every bill and note of the shift has posted or been decided. `App\Shifts\DeviceShiftSettling` settles it:

- after every push;
- after an Admin decides a held bill or a quarantined entry;
- from `sync:post-waiting`.

Settling writes one insert-only row in `device_shift_settlements`. The row holds the server's own expected cash, UPI and card (`ShiftTotals`, from posted documents and cash moves). It is flagged `expected_differs` when any of them differs from the device's. Within the tolerance, a difference posts at settling by the device (`postShiftDifference`, dated the close day). Beyond it, the close waits for `shifts.approve` on the Shifts page. Approval is refused until the close has settled.

A difference whose close day is locked by then posts on the first open day, reported late, with the notice to the owner and Accountants, as a late credit note does.

A held bill keeps its shift waiting until an Admin decides it. There is no timeout. The Shifts page shows such a close as "Waiting for N bills"; the device's card on the Devices page shows "Shift close" with the same count. The X and Z reports are available at once. They are marked provisional until the difference has posted (or the close was approved), and show the server's expected figures when they differ.

### B3. Other rules

- **One open shift per counter and device.** `counter_shifts_one_open` now compares the device as well. A replaced PC's shift left open no longer blocks its replacement. **Known gap:** nothing closes such a stale shift yet. It stays open on the Shifts page until a later PR offers to close it.
- **No back-office moves on a device's shift.** The Shifts page offers no pay-outs on a device's shift, and `CounterShifts::pay()` and `undo()` refuse one: the device's expected figures would not include them.
- **Rights.** A device's safe moves are recorded whoever made them. Flagging a move the cashier had no right to comes with the posted moves in S7b-3b (decision 11).
- **Test device.** `sync:test-device` sends shift entries (`shift_open`, `shift_handover`, `cash_move`, `bill_cleared`, `shift_close`). It keeps the open shift in its state, tags bills and notes with it, and works out the device's expected figures as the counter app would. New scenarios: `shift` and `shift-waiting`.

### B4. Decided for S7b-3b (provisional until the CA confirms)

- **A held petty expense** (its account no longer allowed) is never simply rejected. An Admin chooses one of three, each with a required reason in the audit log:
  - (a) post to the account as recorded, flagged;
  - (b) post to another allowed account the Admin picks;
  - (c) post to Cash short or over, to recover from the cashier.
- **Drawings and capital follow the company's constitution.** For a proprietor they are owner's drawings and capital; for a company (Pvt Ltd) they are a director's loan. They are mapped by the business profile's constitution if it records one. Otherwise S7b-3b adds the setting or records the gap.
- **s.269SS.** A cash pay-in of ₹20,000 or more recorded as a loan is warned about, never refused, like s.40A(3). A proprietor's own capital is not a loan.

### Consequences of the amendment

- A device's shifts reach the Shifts page and the books without blocking the counter. A close never waits for a person unless its difference needs approval.
- A close can wait indefinitely on a held bill. That is deliberate: the Admin's decision is the only way to settle it.
- The migration `2027_01_19_100000_add_device_shifts` is expand-only: `device_bills.shift_id`, the `device_shift_settlements` table (insert-only, in the privilege matrix and both table guards), and the per-device one-open rule.

## Amendment, 24 Dec 2026: pay-outs and pay-ins from the counter app (S7b-3b)

This carries out B4 and decision 11. It replaces B1's last paragraph: a pay-out or pay-in from the counter app is now received, not held in the quarantine. Everything marked provisional in B4 stays provisional until the CA confirms it.

### C1. The pay-out entry

A `cash_move` may now carry the reasons `owner_drawings`, `owner_capital` and `petty_expense`. A petty expense also names its account, `account_id`. `DeviceShiftEntries` posts each one at once, under the shift lock, with the device as actor:

- through `PostingService::postShiftCashMove`, keyed by the move's UUID;
- as `cash_payment` or `cash_receipt` in the company's `CP` and `CR` series, as at the web counter (ADR 0042, S5-2);
- dated the day the device recorded it (`moved_at` in India). If that day is locked by then, it posts on the first open day, reported late.

Nothing is refused. An entry that can't be read, or that names no account for a petty expense, is held as `invalid_entry`, as in B1.

### C2. Flags (decision 11)

The voucher carries a flag in `voucher_flags`:

- **`without_right`** when the cashier didn't hold the right at the counter: `shifts.pay_expenses` for a petty expense, `shifts.owner_cash` for the owner's cash. Cashiers normally hold neither, so a counter app's pay-outs usually carry it.
- **`cash_loan_limit`** on a director's cash in of ₹20,000 or more (s.269SS, C4).
- **`cash_repayment_limit`** on a director's cash out of ₹20,000 or more (s.269T, C4).
- **`director_loan_debit`** on a director's cash out that leaves the Directors' loan account in debit, with the debit as its amount (C4).
- **`account_not_chosen`** on a held petty expense an Admin posts as recorded to an account that isn't one of the company's petty expense accounts (C3).

### C3. Held pay-outs and the three decisions (B4)

A pay-out the server can't post is still stored in `shift_cash_moves`: the cash left the drawer, and the shift's expected cash counts it. It is held with one row in `shift_cash_move_holds`, for one of these reasons:

- `account_not_chosen`: a petty expense to an account that isn't one of the company's petty expense accounts;
- `unknown_account`: an account that isn't in the company's chart. The move keeps no account; the hold keeps the ID as recorded;
- `account_archived`: the account is archived (for the owner's cash, its own built-in account);
- `no_open_year`: no financial year is open to post it in.

The Admins get the notice `shifts.pay_held`. The Devices page lists held pay-outs under "Pay-outs held before posting".

An Admin (`devices.handover` at the counter's branch) decides each one once, through `App\Shifts\HeldPayOuts` (`POST /devices/pay-outs/{hold}/decide`). Every choice needs a reason, kept in the audit log (`shift.pay_decided`):

- **(a) as recorded:** to the account the counter named, flagged `account_not_chosen` when it isn't a petty expense account. This isn't offered when the account isn't in the chart. It is the only choice for the owner's cash, once its account can post.
- **(b) another account:** one of the company's petty expense accounts.
- **(c) Cash short or over:** to be recovered from the cashier, as the narration says.

The decision posts by the Admin, dated the day the counter recorded the move. It carries `without_right` as the push would have. It is one insert-only row in `shift_cash_move_decisions`, with the account and the voucher. `shift_cash_moves` stays insert-only, so the voucher of a decided move is found through its decision.

A shift's close does not wait for a held pay-out. Its cash already counts in the expected figures, so only its posting is outstanding.

### C4. The owner's cash follows the constitution (B4)

The setting `business.constitution` records the constitution, per company. It is one of: not recorded, sole proprietorship, partnership, LLP, HUF, private, one person or public limited company, or other.

`App\Shifts\OwnerCash` maps the owner's cash by it:

- **A company** (private, one person, public): the owner's cash out and in is a director's loan. It posts both ways to a new built-in account, **Directors' loan account** (`directors_loan`, under Unsecured Loans). The labels read "Director's loan: cash out" and "Director's loan: cash in". The stored reasons don't change.
- **Anyone else, or not recorded:** owner's drawings and Owner's capital, as before.

**Warnings on a director's cash.** `OwnerCash::checks()` decides three warnings, on Nitin's answers of 24 Dec 2026:

- **s.269SS:** a director's cash in of ₹20,000 or more is a loan taken in cash. Flag: `cash_loan_limit`.
- **s.269T:** a director's cash out of ₹20,000 or more is a loan or deposit repaid in cash. The penalty under s.271E equals the amount. Flag: `cash_repayment_limit`.
- **Account in debit:** a director's cash out that would leave the Directors' loan account in debit means the company is lending to its directors. Companies Act s.185 restricts such loans, and income tax s.2(22)(e) can treat them as a deemed dividend. Flag: `director_loan_debit`, with the debit as its amount.
  - The balance is the company's, as on the move's day (`Ledgers::accountTotals`), before the move.
  - Every director shares the one account, so the warning says it is the account as a whole that would go into debit.

Each warning is handled the same way:

- **At the web counter and on the Shifts page**, it needs the second tick (`acknowledge`), like s.40A(3). One tick covers every warning shown, and the voucher still carries the flags. The page gets today's balance (`loan_balance_paise`) only for users who may record the owner's cash, so it can warn before saving. The server checks again.
- **From a counter app**, the voucher is flagged, and so is an Admin's decision on a held one.
- It is never refused.

A proprietor's or partner's own capital and drawings are not loans, so they never get these warnings.

### C5. Corrections

A counter app's correction of a pay-out undoes it:

- **A posted move:** its voucher (its own, or its decision's) is reversed by the device, and the correction carries the reversal.
- **A move still held:** the correction settles it with a `corrected` decision, and nothing posts. An Admin's later decision is refused.

### C6. The shift by cashier (decision 6)

The X and Z reports add "By cashier". For each person who billed or moved cash in the shift (`cashier_id`, else whoever saved the document), they show:

- posted bills and credit notes, with their totals;
- the cash taken, less the cash refunded;
- the cash they moved in and out.

It is one fixed query over the shift's documents. A move's line on the report shows whether it is held and what its voucher is flagged.

### C7. After the close, and who posted (#148's staging test)

- **"Posted after the close"** on a counter app's shift lists the vouchers written after the server settled it, not after the device's close time. The close's time is the device's clock, and its bills, notes and pay-outs reach the server after it, in the same push. The settlement waits for every bill and note, so what it lists is a held pay-out an Admin decided later, or a correction. Until the shift is settled the list is empty. A web shift still counts from its close. Each line shows its document's own amount (a bill's total, a note's total, a move's amount), not the voucher's total, which counts the cost of goods too.
- **The voucher page names a counter app's posting** "*device* (counter *counter*), cashier *cashier*". It reads them from the voucher's source: a bill's or note's `device_id` and `cashier_id`, a pay-out's shift device and who recorded it (a reversal's: who recorded the correction), a difference's shift device and its closer. No column is added, so vouchers posted before this read the same way. "The system" is left for postings with no user and no device.

### Consequences of the amendment

- Every pay-out a counter prints reaches the books. A cashier without the right, or an account no longer allowed, is visible to the Admin, never a refusal.
- The migration `2027_01_20_100000_add_device_pay_outs` is expand-only:
  - it widens the checks on `shift_cash_moves` (a held move has no voucher) and on `voucher_flags`;
  - it adds `shift_cash_move_holds` and `shift_cash_move_decisions`, both insert-only, in the privilege matrix and both table guards.
- `permissions:sync` installs the Directors' loan account in every company, by `system_key`.
- The test device sends pay-outs; a petty expense names its account by name (`"account"`). New scenarios: `shift-pay` and `shift-directors`.

## Amendment, 24 Dec 2026: the Act's section by date, and a loan account per director (S7b-3c)

Status: **accepted** by Nitin on 24 Dec 2026, with D6; provisional until the CA confirms (CA pack questions 12, 23, 24 and 27). D2 to D5 replace C4's "one account both ways" and its balance "for the company as a whole".

### D1. The section cited follows the date

The Income-tax Act, 2025 took effect on 1 April 2026. Income from that day (tax year 2026-27) falls under it; earlier years stay under the 1961 Act (s.536, repeal and savings).

- **One table:** `App\Tax\IncomeTaxSections`, mirrored in `packages/ui/src/calc`. Both read the shared fixture `income-tax-sections.json`, listed in `SharedFixturesTest`. No section number is written anywhere else in code or in a translation; a sentence takes it as `:act`.
- **By the transaction's day in India:** a bill's or note's document date, or the day a cash move was recorded (not the day it posted, if that was later because the books were locked). Before 1 April 2026 the 1961 Act, from it the 2025 Act.

| What | 1961 Act | 2025 Act |
| --- | --- | --- |
| A loan or deposit taken in cash, ₹20,000 or more | s.269SS | s.185 |
| Cash of ₹2,00,000 or more received from one person | s.269ST | s.186 |
| A loan or deposit repaid in cash, ₹20,000 or more | s.269T | s.188 |
| Penalty for taking it in cash | s.271D | s.450 |
| Penalty for receiving it in cash | s.271DA | s.451 |
| Penalty for repaying it in cash | s.271E | s.453 |
| A business expense paid in cash above ₹10,000 | s.40A(3) | number to confirm |
| A loan to a director as a deemed dividend | s.2(22)(e) | number to confirm |

- **"Number to confirm":** the department's mapping utility refused automated reading, and secondary sources disagree. Until the CA confirms, a sentence about a 2026-27 transaction names the Act without a number ("under the Income-tax Act, 2025"). The candidate numbers (s.36(4) or s.34(3) for s.40A(3); s.2(40)(e) for s.2(22)(e)) are in the CA pack's question 12, never in the app. The table gains the number in one line, with its fixture case.
- **Which Act a sentence names:** each sentence names its Act, because the 2025 Act's s.185 is not the Companies Act's. The debit warning always says "Companies Act, 2013 s.185".
- **Where it shows:** the warnings from `OwnerCash::checks()` and the Shifts page, the X and Z reports' flag labels (by the move's day), and the comments on `VoucherFlag`, `CashReceiptLimit`, `CounterShifts` and `cash-limits.ts`. The stored flags don't change: they name what happened, not a section.

### D2. A loan account per director

- **Directors** are recorded per company in `company_directors`, a tenant table with name, an optional DIN and the director's own account. They are changed only through `App\Business\CompanyDirectors`, with `companies.manage` (as the constitution is). Adding a director creates their account through `AccountService`, in the same transaction, audited. A director is archived, never deleted, and their account is archived with them only when its balance is nil.
- **Their accounts sit together:** a new built-in group, **Directors' loan accounts** (`directors_loans`, under Unsecured Loans), installed by `permissions:sync`. Each director's account is named after them, inside it. A group is used because the chart has no accounts under accounts, and party lines are only for customers and suppliers.
- **The shared account stays.** `directors_loan` keeps its key, group and postings. Nothing new posts to it once a company has a director. Its balance is split by a journal when the CA has answered question 27 (D5).

### D3. A director's cash names the director

- **On the web** (the web counter's pay-out panel and the Shifts page), the owner's cash of a company has a **Director** field, listing the company's directors who aren't archived. It's required. A company with no director yet is told to add one on the Companies page first. That's a refusal at the web only.
- **From a counter app**, a `cash_move` with an owner's reason carries `director_id` (entry format v1, a new optional field). Directors are synced to counters (`SyncTables`: ID, name and archived only; never the DIN). A move that can't name one is still stored and held (C3), with one of two new reasons:
  - `director_not_named`: no director given;
  - `unknown_director`: one not in the company, or archived.
  An Admin decides it once, through `HeldPayOuts`, by choosing the director, with a reason. It's never refused.
- **Not for a proprietor's or partner's cash**, which still goes to capital and drawings (C4).

### D4. The warnings test that director's balance

The balance is what the company owes that director on their own account, as on the move's day, before the move (`Ledgers::accountBalances`; in credit is above nil). Interest counts only once it is posted to their account: the software doesn't work it out.

- **Taking it in cash** (s.269SS / s.185): the amount, plus what is already owed (if any), is ₹20,000 or more. A ₹5,000 cash in from a director already owed ₹18,000 warns. Flag: `cash_loan_limit`.
- **Repaying it in cash** (s.269T / s.188): what is owed before the repayment is ₹20,000 or more, whatever the amount repaid. A ₹5,000 cash out against a ₹50,000 loan warns. Flag: `cash_repayment_limit`.
- **Left in debit** (Companies Act, 2013 s.185; a deemed dividend under income tax, by D1's table): the amount is more than what is owed to that director. Flag: `director_loan_debit`, with the debit. The warning names the director, not "the account as a whole".

The web sends each director's balance as of today (`loan_balances_paise`, by director ID) only to users who may record the owner's cash, and the server checks again. The second tick, the flags and "never refused" stay as in C4.

### D5. What isn't changed

- **Moves already posted** to the shared account are left as they are, and are never re-flagged.
- **The CA pack** gains question 27: how to split a shared balance between directors, by journal to each director's account. It also gets the 2025 Act's numbers in questions 12, 23 and 24, and the two numbers to confirm.

### D6. Added on approval (24 Dec 2026)

- **The repayment rule** (D4) stands: a cash out to a director owed nothing warns "left in debit", not s.269T / s.188.
- **The shared account's leftover balance.** Until a journal splits it, no director's check can see it. While `directors_loan` isn't at nil (as on the move's day), every director's-loan warning adds one line: "The shared Directors' loan account still holds ₹*X* not yet split by director, so this check may be too low." That covers the web counter, the Shifts page and the Admin's decide form. The Companies and branches card shows a notice with a link to post the splitting journal. Question 27 stays in the CA pack.
- **No director yet** (D3): the web refusal says where to add one and, for a user with `companies.manage`, links straight there. Anyone else is told to ask an Admin. The counter app's move is held instead.
- **Deciding a held move** without a valid director: when the Admin picks the director, the checks in D4 run against that director's balance as on the move's day, before the move. The decide form shows the warnings, and the voucher stores the flags. It's never refused.
- **The debit warning** keeps "restricts loans to directors" and "can treat them as a deemed dividend". The CA pack adds two points: s.2(22)(e) applies only where the director is a shareholder with a substantial holding, and only to the extent of accumulated profits; and private companies may be exempt from parts of Companies Act s.185.

### Two pull requests

1. **The sections by date (D1).** This needs no migration. Tests: a 2025-26 move cites s.269SS / s.269T / s.271E and a 2026-27 move s.185 / s.188 / s.453, on the server, in Vitest and in the report's labels. The fixture's boundary cases are 31 March and 1 April 2026. The CA pack's questions 12, 23 and 24 get the 2025 Act's numbers.
2. **A loan account per director (D2 to D5).** This adds an expand-only migration (`company_directors` with sync stamps, two hold reasons), the Companies page section, the web and device director field, the test device's `shift-directors` scenario naming a director, the leftover balance's line and notice (D6), and the CA pack's question 27 and D6 points.

### Consequences of the amendment

- **Directors and their accounts.** `company_directors` is archive-only (`TableGuards::NEVER_DELETE`; SELECT, INSERT and UPDATE for the runtime user), with a unique name per company among directors in use and a DIN of 8 digits when given. Its sync payload is ID, company, name and archived only. `App\Business\CompanyDirectors` adds, archives and restores them on the Companies page (`companies.directors.store`, `.archive`, `.restore`, behind `can:companies.manage`), checked at the company. Each change is audited as `director.added`, `director.archived` or `director.restored`, which record whether a DIN was given but never the DIN itself.
- **The chart keeps a director's account in line.** `AccountService` opens, archives and reopens a director's account only for `CompanyDirectors` (`openDirectorAccount`, `closeDirectorAccount`, `reopenDirectorAccount`). It refuses to move one out of Directors' loan accounts, to archive or restore one on the chart page, or to add an account to that group by hand.
- **Moves and holds record the director.**
  - `shift_cash_moves.director_id` is set only on a company's owner's cash.
  - A hold keeps the ID the counter sent in `recorded_director_id`, even when no such director exists.
  - `shift_cash_move_decisions.director_id` names the director the Admin chose.
  - The holds' reason check gains `director_not_named` and `unknown_director`.
- **One rule, three places.** `OwnerCash::checksOn()` works out the warnings from a balance already known. The web counter and the Shifts page (through `ShiftState`), a device's push (`DeviceShiftEntries`) and an Admin's decision (`HeldPayOuts`, with the decide form's warnings per director in `DevicesController`) all use it. The balances are read by `Ledgers::accountBalances()` in one query. `OwnerCash::sharedNote()` adds D6's line. The X and Z reports' debit label becomes "Director's loan account left in debit".
- **The test device** names a director by name (`"director"`) or ID (`"director_id"`). `shift-directors` takes `--var director=<name>` and ends with a move naming no director, which is held as `director_not_named`.
- **Staging data.** QA Cutoff Co's shared account still holds what S7b-3b posted (₹1,600 Dr). It shows D6's notice until a journal splits it.

## Amendment, 25 Dec 2026: undoing a director's cash in (#155's staging test)

Provisional until the CA confirms (CA pack question 28).

**Context.** An undo reverses a pay-out or pay-in at its shift. Undoing a director's cash in takes back what the company owes them. While a cash out stands, that can leave the director's account in debit, which is the same position D4 warns about for a cash out. Before this amendment the undo gave no warning and set no flag.

**Decision.**

- **The check.** `OwnerCash::undoChecks()` applies to a pay-in whose credit is a director's own loan account. It runs D4's debit check on that director's balance as on the reversal's day (`PostingService::shiftUndoDay()`), counting the pay-in's amount as going out. It applies only that check: an undo is neither a loan taken nor one repaid in cash. Undoing a cash out only adds to what is owed, so it never warns.
- **On the web** (the counter and the Shifts page), the undo confirmation shows the warning, with D6's note while the shared account isn't nil. The undo needs the second tick ("I understand: undo it anyway"). The reversal is flagged `director_loan_debit`, with the debit, and the correction's audit entry records `owner_cash_warnings` and `owner_cash_acknowledged`.
- **From a counter app**, a correction is never refused; its reversal is flagged the same way.
- Proprietors' and partners' own cash gets no such check (C4).

**Consequences.**

- `PostingService::reverseShiftCashMove()` takes flags and writes them with a new reversal only, as `postShiftCashMove()` does.
- `POST /shifts/{shift}/moves/{move}/undo` accepts `acknowledge`.
- The X and Z reports list each correction directly under the move it undoes.
