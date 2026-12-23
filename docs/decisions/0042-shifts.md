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

This record covers S5-1. S5-2 will add an amendment.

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
- It is numbered in the company's `cash_difference_voucher` series (`CD/26-27/00001`), with source `counter_shift`, and dated the day the shift closed.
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
