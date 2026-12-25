# 0043. Bills and credit notes in the back office

- Status: Accepted (the Rule 48 marking is provisional until the CA answers question 13)
- Date: 2026-12-23
- Deciders: Nitin (product owner)
- Relates to: ADRs 0019 (interface), 0024 (support access), 0035 (web counter, printing), 0036 (sales invoices), 0039 (counter push), 0040 (posting a sale), 0041 (returns and credit notes), 0042 (shifts); the Phase 2 plan, S8

## Context

Bills and credit notes have been saved and posted since S3 and S4, but the back office can't find one, look at it or print it again. The Phase 2 plan's S8 asks for:

- lists of invoices and credit notes;
- a bill view;
- an A4 or A5 reprint in the W2a layouts;
- a filter for bills flagged for review;
- axe checks, fixed query counts and rights by branch.

A reprint must never pass for the original. CGST Rule 48(1) makes a tax invoice for goods in triplicate:

- the original is marked "Original for recipient";
- the duplicate is marked "Duplicate for transporter";
- the triplicate is marked "Triplicate for supplier".

A bill of supply and a credit note have no such marking.

Nitin approved the plan on 23 Dec 2026 and answered six decisions. This record covers them.

## Decision

### 1. Rights: `sales.view` and `sales.reprint`

- **Two new catalogue keys:**
  - `sales.view` ("See bills and credit notes") opens the lists and views;
  - `sales.reprint` ("Print copies of bills and credit notes") prints a copy.
- **Who holds them by default:** Admin (every key), Manager (branch) and Accountant (company) in a new business. Cashiers hold neither.
  - `permissions:sync` adds keys to the catalogue but never changes an existing role. An Admin adds the two keys to an existing Manager or Accountant role.
- **Where they are checked:** both are checked at the document's branch or counter (`App\Sales\BillAccess`).
  - A role at one counter sees that counter's documents only.
  - The routes sit behind `can:sales.view`, which means "held somewhere". Every branch, counter, shift and document is checked again in the controller: 404 for a filter the user can't use, 403 for a document.
  - The two copy endpoints also sit behind `can:sales.reprint`.
- **Support access:**
  - Support views bills, because `sales.view` is a `*.view` read.
  - Support never reprints. `sales.reprint` is in `support.excluded_permissions`, so no elevation can grant it.

### 2. The lists

- **Two lists per branch**, both filtered:
  - Bills (`/bills`);
  - Credit notes (`/bills/credit-notes`).
- **Filters:**
  - days (today by default);
  - counter and shift. A shift alone means the days from its business date to its close, or to today if it is still open;
  - document kind and payment or refund mode;
  - a customer;
  - flagged for review.
- **Each row shows:**
  - the number, date, time, counter, customer, modes and total;
  - the review badges;
  - for a bill, "Exchange" (an exchange's new bill) and "Partly returned" or "Returned";
  - for a credit note, the bill it was against and an exchange's new bill.
- **The document kind isn't stored.** It is worked out from the lines' tax kinds in SQL (`EXISTS` on `sales_invoice_lines`), by the rules in `tests/Fixtures/document-kind.json`, and a test holds the two together.
- **Review flags:**
  - reported late (the voucher's `reported_late`);
  - over the credit limit;
  - sold at ₹0 cost, shown only where `see_cost_and_margin` allows, and saying when the cost was corrected;
  - on a credit note, waiting for the buyer's ITC reversal (`awaits_recipient_reversal`).
  - "Figures that differ" waits for S7b, which brings the counter app's bills.
- **Paging and queries:**
  - Keyset paging, 50 a page, on `(document_date, id)` descending. The cursor is "date|id" and ties are included.
  - Every page shows the count and total of everything the filters find.
  - A page runs a fixed number of queries whatever its rows.
  - Under row-level security every filter is `=`, `IN`, a date range or `EXISTS` on an indexed key.
- **Counter bills waiting:** the lists show `CounterBillsNotice` when a counter's bills wait to post or are held.

### 3. Finding a customer to filter by

- The lookup is a POST (`/bills/customers`), with the number in the body, so it stays out of URLs, browser history and access logs.
- It matches `=` on a phone number (E.164) or a GSTIN, never a name. Archived customers are included, since their bills are still listed.
- The phone is masked unless the user holds `parties.manage`.
- The list's URL then carries only `customer=<party id>`.

### 4. The views

- **The bill view shows:**
  - the bill as it printed (the saved invoice, `ReceiptBill::saved`), with the shop's details as issued (§7);
  - the counter and branch, and who saved it (user or device);
  - the shift, linked to its bills;
  - the voucher, linked only for those with `accounts.view` at the company;
  - the review flags;
  - the credit notes against it, and the notes that paid part of an exchange's new bill;
  - the copies printed so far.
- **The credit note view** also links the bill it was against and an exchange's new bill.
- **Never shown:** a cost, or a customer's phone, email or address beyond what the document printed.

### 5. Marking copies (Rule 48, provisional)

- **At `/counter`:** a tax invoice or an invoice-cum-bill of supply prints "Original for recipient" under its title when saved, on both the receipt and the A4 or A5 copy. This is provisional until the CA answers question 13. A bill of supply and a credit note carry no marking.
- **Reprinting a tax invoice or an invoice-cum-bill of supply:** the user chooses "Duplicate for transporter", "Triplicate for supplier" or "Copy" (the default).
  - The duplicate travels with the goods, so it prints on A4 or A5 only.
- **Reprinting a bill of supply or a credit note:** "Copy" only.
- **Every reprint** carries the band "Reprint · printed <time>", with the time the server recorded the copy. A reprint is never marked as the original; the server refuses `original`. (Amended by ADR 0047 §5, A1b-1, 25 Dec 2026: the band reads "DUPLICATE / REPRINT · printed <time>", in Bills and at the counter.)
- **Paper:** reprints print on A4, A5, 80 mm or 58 mm, using W2a's and W2b's components through the browser, as ADR 0035 §12 does. There is no PDF library: the browser saves a PDF.

### 6. Counting copies

- **Order of events:**
  1. The user chooses the copy and paper and presses Print, in the page.
  2. The server records the copy.
  3. The page then opens the browser's print dialog with the marked copy.
- **What is recorded:** an audit entry (`sales_invoice.copy_printed` or `sales_credit_note.copy_printed`) with the number, copy and paper, the actor and the request, in its own transaction. Never the buyer.
- **The count** is the number of those entries, read by the audit log's subject index.
- **Limitation:** a page can't tell whether the browser's dialog was cancelled. A copy counts once the dialog has been opened, whether or not it printed.

### 7. The shop's details on each document

- **Four new columns** on `sales_invoices` and `sales_credit_notes`: `shop_name`, `shop_legal_name`, `shop_address` and `signatory_name`.
  - The migration only adds nullable columns, so it works with the previous release.
  - `InvoiceStore` and `CreditNoteStore` fill them from `App\Sales\ShopDetails`: the display name, legal name, the branch's address and the signatory, as they are when the document is saved.
  - The GSTIN and state were already stored on each document.
- **Documents saved before S8:**
  - The view and reprints show today's details for these documents, marked "Shop details as they are today".
  - The insert-only tables are never backfilled.

### 8. Links into bills

- On the Shifts page, each closed shift links to its bills.
- A sale's or return's voucher page links to its bill or credit note, when the user may see it there.
- Notices of a bill over the credit limit, and of a bill or credit note reported late, now carry the document's ID. The Notices page links them for those who hold `sales.view`. Older notices carry only the number.

## Consequences

- **Easier:**
  - finding a bill by day, counter, shift, kind, mode, customer or review flag;
  - giving a transporter or a customer a copy that can't pass for the original;
  - knowing how many copies of a document went out, and when.
- **Harder:** existing Manager and Accountant roles don't get the new keys on deploy. An Admin adds them (staging step 0).
- **Now required:**
  - Every new kind of review flag joins `BillList`'s lists and the filter's choices.
  - Every new document a counter saves fills the shop columns.
  - Anything that prints a reprint passes a `CopyMark`.
- **Revisit:**
  - when the CA answers question 13 (the marking on the receipt and the A4 printed at the same sale, and whether a copy serves the buyer's ITC);
  - with S7b, for "figures that differ" on the counter app's bills;
  - in Phase 3, when invoice templates become editable.

## Amendment (S8 follow-ups, 23 Dec 2026)

From S8's staging test:

- **A refused filter shows under its field.** A list is a GET, so a refused filter can't redirect back to a form that was never posted. Before, it redirected silently. Now the list leaves the value out, lists without it, and sends the refusal as `list.refused`, which the filters form shows by its field as any form error. A branch the user may not see is still 404. A bad page cursor starts again from the first page.
- **"As it printed" shows the original's marking.** It shows "Original for recipient" on a tax invoice or invoice-cum-bill of supply saved at a web counter since the marking shipped (§5). Those are the bills that kept the shop's details (§7), which shipped in the same release, so `BillView::printedOriginal()` goes by `shop_name`. Older bills and bills of supply show none. A device's bills show none until S7b settles what the counter app prints.
- **"No GST to reduce."** A credit note against an invoice with nothing taxable on it (exempt, nil-rated or non-GST goods back, such as dal from an invoice-cum-bill of supply) is labelled "No GST to reduce", not "Reduces GST". This applies in the list, its kind filter (`no_gst`) and the view. `BillList::noteKind()` decides it from `gst_reduced`, `after_cutoff` and `taxable_paise = 0`, and the filter does the same in SQL. What was stored and posted doesn't change.
