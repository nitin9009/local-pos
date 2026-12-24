# 0042. Shifts at the counter

- Status: Accepted
- Date: 2026-12-23
- Deciders: Nitin (product owner)
- Relates to: ADRs 0021 (table guards), 0025 (settings and document numbering), 0031 (accounts and the Posting Service), 0035 (web counter), 0040 (posting a sale), 0041 (returns and credit notes); the Phase 2 plan, S5

## Context

A shift is one cashier's time at one counter: it opens with a float, and it closes with a count compared with what the bills say should be in the drawer. The Phase 2 plan's S5 asks for open, close with a count by payment mode, a manager's approval, and a shift report. Expected totals must match the posted bills, the difference must be recorded, and nothing posted may change.

Nitin approved the plan on 23 Dec 2026 and answered eight decisions. S5 is split in two:

- **S5-1:** the model, the billing rule, open, handover, safe moves, the blind count, close, approval and posting.
- **S5-2:** the X and Z reports (80 and 58 mm, and A4), the back-office Shifts page, and pay-outs and pay-ins that post.

This record covers S5-1. S5-2 is the amendment at the end (sections 13 to 17).

## Decision

### 1. Seven insert-only tables

Each is a tenant table made with `TenantSchema::create`. The runtime user has SELECT and INSERT only. Each is in `TableGuards::NEVER_DELETE` and `NEVER_UPDATE`, so `guard_update` and `guard_delete` refuse a change even if grants drift.

| Table | What it holds |
| --- | --- |
| `counter_shifts` | One per shift: the counter, the business date (the day it opened in India), who opened it and when, the float, and its source (`web` now, `device` for the counter app in A8) |
| `shift_handovers` | Each take-over: from whom, to whom, when, and the cash counted if typed |
| `shift_cash_moves` | Cash to or from the safe: direction, reason, amount and note. A correction is an opposite move naming the one it undoes, once |
| `shift_counts` | Each count: cash (one amount, or notes and coins), UPI and card if typed, whether it was blind, and the expected figures as they stood when it was saved. `difference_paise = cash_paise − expected_cash_paise` is a database check |
| `shift_closes` | The close: its count, who closed it and when, the day it closed, the tolerance then, whether it needs approval, and the voucher if it posted |
| `shift_approvals` | The approval: the count it approved (the close's, or a recount), who approved and when, `self_approved`, and the voucher |
| `cleared_bills` | Each bill with lines cleared unsaved (§10) |

- A shift is open while it has no row in `shift_closes`.
- A deferred constraint trigger, `counter_shifts_one_open`, refuses a second open shift at a counter. It runs with the invoker's rights and fails closed when no business is set. It is in `PrivilegeGuard::TRIGGERS`.
- Composite foreign keys tie the rows together. A close's or approval's count belongs to its shift, and an approval names its close. A document's shift is at the document's own counter: `(tenant_id, shift_id, counter_id)` references `counter_shifts (tenant_id, id, counter_id)`.
- `sales_invoices` and `sales_credit_notes` gain a nullable `shift_id`, indexed with `tenant_id`.
- Changes to a counter's shift hold an advisory lock, class 7216 on `hashtext(counter_id)`. A bill, return or exchange holds the same lock shared until it commits, so a close never misses a document being saved. Rows are never locked: the tables are insert-only.

### 2. The billing rule

- `shifts.required` is a setting, on by default, scoped down to the counter.
- **On:** a bill, a return or an exchange at the web counter is saved only in an open shift that the user holds. `CounterShifts::shiftFor()` runs inside the saving transaction, before numbering. Otherwise it refuses with "Open a shift first." or "This shift is held by :name. Take it over first.". The billing and return screens show only to the shift's holder.
- **Off:** a document joins the counter's open shift, if there is one, whoever holds it.
- Opening, taking over, moving cash and closing need `shifts.own` covering the counter, as well as the right to bill there.

### 3. Expected totals

Expected totals come only from posted documents (`ShiftTotals`, from `ShiftFigures`). A document counts only if a voucher exists for it, so a received bill waiting to post (ADR 0039) is not counted.

- **Cash expected** = float + cash received on sales − cash refunded on returns + cash in from the safe − cash out to the safe.
- **UPI and card expected** = received − refunded.
- **Credit** (pay later) is shown and never counted.
- Change given is never posted (ADR 0040), so cash received means the bill's cash payment, not the note tendered.

### 4. Posting: one Cash account (option A)

- The float, cash to the safe and change from the safe are notes on the shift. They are not posted: the drawer and the safe are both the company's Cash account.
- Only the difference at the close posts. It uses voucher kind `shift_difference`, built by `PostingService::postShiftDifference()`:
  - when short: Dr Cash short or over / Cr Cash;
  - when over: the reverse.
- It is numbered in the company's `cash_diff_voucher` series (`CD/26-27/00001`), with source `counter_shift`, and dated the day the shift closed.
- If that day is locked, it posts on the first open day, reported late, with a notice to the owner and Accountants (as for a sale, ADR 0040).
- An even count posts nothing.
- **Cash short or over** (`cash_short_over`, under Indirect expenses) is a new required account. `permissions:sync` installs it in every company's books.
- Journals may use it, so a shortage recovered from a cashier can be journalled. They still never touch Stock or Exchange adjustments.
- Posted pay-outs and pay-ins (owner's drawings, owner's capital, petty expenses) come in S5-2. S5-1 has only safe moves.

### 5. The close and the blind count

- Only the holder closes. The counter's tab must have no open bill, return or exchange ("Finish or clear the open bill first.").
- The count is cash as one amount, or by notes (₹500, 200, 100, 50, 20, 10) with coins as one total. UPI and card can be typed from the app's and the machine's totals.
- `shifts.blind_count` is on by default. While it is on, nothing expected is shown before the count is saved.
- With it off, the holder sees the cash expected in the drawer while the shift is open.
- After the count is saved, the closer sees the difference and the count against expected by mode.
- `shifts.close_tolerance_paise` defaults to ₹0. Within the tolerance, the close is final and the difference posts at once. Beyond it, the close waits for approval and nothing posts until then. Holders of `shifts.approve` at the branch get a notice (`shifts.awaiting_approval`).

### 6. Approval

- Approval needs `shifts.approve` covering the counter. The approver may count the cash again; the recount is stored as a new count and the approval names it.
- The difference that posts is the approved count's, dated the day the shift closed.
- The person who closed the shift may approve it only when no other active member holds `shifts.approve` covering the branch (`PermissionHolders::at`, at business, company and branch scope). Then the approval is stored with `self_approved` and audited with it. S5-2's Z report will show it as "Approved by the person who closed it".
- Otherwise someone else must approve.
- In S5-1, approval happens at `/counter`, which lists the counter's closes waiting for approval to those who may approve them. The notice says "Approve the close at that counter". S5-2's Shifts page will add a back-office place to approve.

### 7. A close is final

A `shift_difference` voucher is never reversed. `PostingService::reverse()` refuses it, and the vouchers page offers no reversal. A mistake found later is corrected by a journal through Cash short or over.

### 8. Handover and signing out

- Signing out never closes a shift.
- The next user at that counter who holds `shifts.own` is asked to take the shift over, with an optional count that is recorded and never posted. From then on, the shift is theirs.
- A user without `shifts.own` can't bill there while someone else holds the shift.

### 9. Cash to and from the safe

- The holder records cash to the safe (out of the drawer) and change from the safe (into it), with an amount and an optional note.
- Undo records the opposite move, naming the original. A move is undone once, and a correction is never undone.

### 10. Cleared bills

"Clear the bill" on a bill with at least one line records a row in `cleared_bills`, with the counter, the shift, who cleared it, when, the line count and the total. It never records the lines or the customer. It is insert-only and audited (`bill.cleared`). S5-2's Z report shows the count and the value.

### 11. A shift open too long

`shifts:notify-long-open` runs hourly from the scheduler. A shift open more than 24 hours raises one notice per shift (`shifts.open_long`) to holders of `shifts.approve` at the branch.

### 12. Audit

Every change is audited in its own transaction, with names and amounts, never a customer:

- `shift.opened`
- `shift.handed_over`
- `shift.cash_moved`
- `shift.closed`
- `shift.approved`
- `bill.cleared`

## Consequences

- Billing at a web counter now needs an open shift by default. A business that doesn't want shifts turns `shifts.required` off, at any scope.
- What a shift expects comes only from the books, so it agrees with the ledgers by construction. A bill waiting to post (counter app, ADR 0039) is not counted until S7b posts it.
- Safe moves aren't in the books. If a business wants the drawer and the safe as separate accounts, that is a new decision (option B), not a setting.
- The counter app (A8) will use these tables, with `source = device`, through the push API.
- S5-2 adds the X and Z reports. The X report needs `shifts.approve` while blind counting is on; with it off, `shifts.own` may print it too. S5-2 also adds the Shifts page and posted pay-outs and pay-ins. Those pay-outs and pay-ins need a new permission or `shifts.approve`, to be proposed in S5-2.

## Amendment (2026-12-23): S5-2, the reports, the Shifts page and pay-outs that post

Nitin approved the S5-2 plan on 23 Dec 2026, with the proposals for its four decisions and three additions (5 to 7 below).

### 13. Pay-outs and pay-ins that post

| Reason | Drawer | Posts | Permission |
| --- | --- | --- | --- |
| `owner_drawings` | out | Dr Owner's drawings, Cr Cash | `shifts.owner_cash` (admin only) |
| `owner_capital` | in | Dr Cash, Cr Owner's capital | `shifts.owner_cash` (admin only) |
| `petty_expense` | out | Dr the chosen expense account, Cr Cash | `shifts.pay_expenses` (Manager and Admin by default) |

- **Rights.** Rights are checked at the shift's counter. `permissions:sync` gives the new keys to existing Admin roles only. A business's existing Manager role gets `shifts.pay_expenses` only when an Admin adds it; new businesses have it by default.
- **What each needs.** An amount and a note of up to 200 characters, saying what it was for.
- **Storage and posting.** Each is a row of `shift_cash_moves`, which gains `account_id` and `voucher_id`. A check constraint fixes which reasons carry which. The move posts in the same transaction through `PostingService::postShiftCashMove`. The move's UUID is the idempotency key (source `shift_cash_move`). It counts in expected cash like any other move.
- **Vouchers.**
  - New kinds `cash_payment` and `cash_receipt`, numbered in the company series `CP/26-27/…` and `CR/26-27/…` (document types `cash_pay_voucher` and `cash_rcpt_voucher`).
  - Dated the day recorded. On a locked day it posts on the first open day, reported late, with the notice `shifts.pay_reported_late` to the owner and Accountants.
- **Accounts.**
  - Owner's drawings and Owner's capital are found by system key. If either is archived, the move is refused with the reason.
  - Petty expenses go only to the accounts in `shifts.petty_expense_accounts`, a company-level setting, empty by default. It takes up to 10 accounts, each active and under Direct or Indirect expenses, and never one the software posts to itself (`ChartOfAccounts::REQUIRED`: Cost of goods sold, Round-off, Cash short or over, Stock written off and the others). `PettyExpenseAccounts` checks it, in the settings save and in the pay-out. The settings page has a picker.
- **Tax.** A petty expense posts at the amount paid. No input tax credit is claimed: a supplier's tax invoice is a purchase, a later stage.
- **Undo.**
  - While the shift is open, Undo reverses the voucher (`PostingService::reverseShiftCashMove`, dated today or the original's day if later) and records the opposite move, carrying the reversal's voucher.
  - The same right as recording it is needed. The vouchers page never reverses `cash_payment` or `cash_receipt`. After the close, a mistake is put right with a journal.
- **Where they are recorded.**
  - At /counter: by the holder, from the shift bar.
  - On the Shifts page: by anyone with the right at the counter, whoever holds the shift.
  - A move recorded by someone else shows in the counter's shift bar with who recorded it, so the cashier sees why the drawer changed. The counter fetches its shift every 30 seconds while one is open (`GET /counter/shift-state`).

### 14. Cash limits from the Income-tax Act

This record cites the Income-tax Act, 1961. The Income-tax Act, 2025 replaces it from 1 April 2026. Since ADR 0044's amendment D1, the software cites the section of the Act in force on the transaction's day, from one table (`App\Tax\IncomeTaxSections`). Under the 2025 Act, s.269ST is s.186 and s.271DA is s.451. s.40A(3)'s number is still to be confirmed (`docs/ca/sample-receipts.md` question 12), so until then the warning names the 2025 Act without a number.

- **Cash payments above ₹10,000: a warning (s.40A(3)).** A business expense paid in cash above ₹10,000 to one person in a day is disallowed.
  - A petty expense above ₹10,000 shows that warning and needs a second tick: "Cash payments above ₹10,000 to one person in a day aren't allowed as a business expense under *the Act*."
  - It is never refused. The tick is recorded in the audit entry (`cash_expense_acknowledged`).
  - The software doesn't know the payee, so payments to one person in a day aren't added up.
- **Cash receipts of ₹2,00,000 or more: a refusal (s.269ST; the penalty under s.271DA equals the amount).** The web counter refuses cash of ₹2,00,000 or more on one bill, including a split's cash rows, and on an exchange balance the customer pays: "Cash of ₹2,00,000 or more can't be taken from one person. Take the rest by UPI or card."
  - The payment panel refuses it as soon as it's entered (the bill preview carries no payments), and the save refuses it again (`App\Sales\CashReceiptLimit`).
  - **Limit:** it is per bill only. One customer's bills on one day aren't added up yet: at a counter the customer is often unknown.
  - A device counter's printed bill is never refused (ADR 0039), so pushed bills aren't checked.

### 15. The X and Z reports

- **Who builds them.** `App\Shifts\ShiftReport` builds both, from the books and the shift's own rows, in a fixed number of queries.
- **What they show:**
  - the header (company, branch, counter, date, who opened and closed it and when, the float);
  - handovers;
  - bills (count, value, discounts), credit notes, exchanges (count, what customers paid and what was refunded) and cleared bills;
  - totals by mode (taken, refunded, net);
  - every cash move with its note, account, voucher and who recorded it, and the standing moves by reason;
  - expected, counted and the difference by mode;
  - the approval ("Approved by the person who closed it" when self-approved) and the difference's voucher;
  - "Posted after the close": vouchers of the shift's documents and moves written after it closed, other than the difference, each at its document's own amount (a bill's total, a move's amount). A counter app's shift counts from its settlement, not the device's close time (ADR 0044, amendment of 24 Dec 2026, C7).
  - Never a customer or a bill's lines.
- **The X report** is the same without counted, difference or approval, marked "Shift still open". It needs `shifts.approve` at the counter while blind counting is on. With blind counting off, the holder with `shifts.own` may print it too.
- **The Z report** is for whoever opened, took over or closed the shift, and for approvers.
- **Printing.** At the counter's `printing.paper` width (58 or 80 mm), or on A4 on request. A4 or A5 paper prints A4.
- **Where.** The X report is printed from the shift bar and the Shifts page. The Z report is printed from the closed screen and reprinted on the Shifts page. The components (`ShiftReportView`, `PayForm`, `Approvals`) live in `packages/ui`.

### 16. The Shifts page

- **Access.** `/shifts`, behind `can:viewShifts` (`shifts.approve` or `shifts.own` held somewhere). It lists the branches where the user holds either right, at the branch or at one of its web counters.
- **What each user sees.** Approvers at the branch see every shift. Anyone else sees the shifts they opened, took over or closed.
- **Layout.** Open shifts, closes waiting for approval, and closed shifts in pages of 50 (keyset on the close time and ID).
- **Actions.** Approve as counted or with the approver's own recount (no send-back), under the same self-approval rule. Print the X report, reprint the Z report, pay out or in, and undo.
- **Approval stays at /counter too.** The approval notice now links to this page.

### 17. Tidy-ups

- When nothing on a bill or credit note is taxable, the receipt and the A4 and A5 copies leave out the zero CGST, SGST and IGST lines and the table of zero tax.
- The shift bar shows the date once ("Shift of 23 Dec 2026, opened 4:29 pm") while the shift is the day's. It shows both date-times once the shift runs past midnight. Dates keep the year, as everywhere else (`@/lib/dates`).

### 18. Fixes from S5-2's staging test (2026-12-23)

- **Cash at ₹2,00,000 or more.** When the bill, or the exchange balance the customer pays, is ₹2,00,000 or more, the payment panel opens with no mode chosen, not Cash. Saving without a mode asks "Choose how the customer pays." Choosing Cash, or typing a cash amount in a split that reaches the limit, shows the refusal at once and announces it (`role="alert"`). The save still refuses it (`CashReceiptLimit`).
- **"Total by reason".** The X and Z reports total a reason only when more than one listed move has it, under the heading "Total by reason". One pay-out with its own total had looked listed twice. Since 24 Dec 2026 the heading says so: "Total by reason, only where a reason has more than one move" (#148's staging test).
- **Accounts never paid in cash.** The petty expense picker and its save refuse Depreciation and Discount given (`PettyExpenseAccounts::NEVER_CASH`), as well as every account the software posts to itself (`ChartOfAccounts::REQUIRED`), through `PettyExpenseAccounts::notPaidInCash()`. A test derives the offered accounts from the chart, so a new built-in expense account is either offered or listed there deliberately. Accounts already chosen that are now refused simply stop being offered at the counter, like an archived one.
### Consequences of the amendment

- **Drawer moves can post.** A drawer's cash leaving or entering for the owner or an expense is in the books the moment it is recorded. Safe moves still post nothing.
- **Existing Managers.** An existing business's Managers can't pay petty expenses until an Admin adds `shifts.pay_expenses` to their role.
- **Approval in two places.** Closes may be approved at /counter or on the Shifts page.
- **Cash checks in two places.** The ₹2,00,000 refusal applies to the web counter's bills and exchanges. The counter app will need its own check before it prints (A8).
