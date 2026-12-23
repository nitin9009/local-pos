# 0041. Returns and credit notes

- Status: Accepted (provisional in parts, pending the CA: §4 and §5)
- Date: 2026-12-23
- Deciders: Nitin (product owner)
- Relates to: ADRs 0025 (document numbering), 0031 (accounts and the Posting Service, amendment of 22 Dec 2026 on credit notes after the cutoff), 0032 (stock ledger), 0035 (web counter), 0036 (sales invoices), 0040 (posting a sale); CGST Act s.34, CGST Rule 53(1A); the Phase 2 plan, S4

## Context

A sale is never edited or reversed: it is credited (ADR 0040). S4 builds the credit note on the server, so W2b (returns at the web counter) and A7 (returns at the counter app) both use one rule. Nitin approved the plan on 23 Dec 2026, with the decisions and additions recorded below.

The facts that shape it:

- **CGST s.34(1)** allows a credit note when goods supplied are returned. It must say which invoice it is against.
- **s.34(2), the cutoff.** A credit note reduces output tax only if it is declared by 30 November after the end of the financial year of the supply, or by the date the annual return is filed, if earlier. After that, it is a financial credit note.
- **The s.34(2) proviso** (Finance Act 2025, in force 1 Oct 2025 by Notification 16/2025-Central Tax). The supplier may reduce output tax on a credit note to a registered recipient only if the recipient has reversed the matching input tax credit. The GST portal shows this through the Invoice Management System (IMS).
- **Rule 53(1A)** lists a credit note's particulars: the supplier's name, address and GSTIN; its own number (consecutive, up to 16 characters, unique in the financial year) and date; the recipient's name, address and GSTIN if registered; the original invoice's number and date; the taxable value, rate and tax; and the signature.
- **Bills of supply** carry no tax, so a return against one has no GST to reduce. The rules don't name a document for it.

## Decision

### 1. Three insert-only tables

- **`sales_credit_notes`.** The note's company, branch, counter, financial year, number and date, and the invoice it is against.
  - It copies from the invoice: the buyer, the supplier's GSTIN and state, the place of supply and the rounding rule.
  - Its own totals, in the same columns as an invoice: gross, discount, taxable, exempt, nil-rated, non-GST, each tax, round-off, total and cost.
  - Three flags: `gst_reduced`, `after_cutoff` and `awaits_recipient_reversal`.
- **`sales_credit_note_lines`.** One per invoice line that comes back. Each keeps the item, HSN, unit, tax kind and rate from the invoice line, the quantity and base quantity returned, its share of each amount, and the cost it came back at.
- **`sales_credit_note_refunds`.** One row per refund: cash, UPI, card, credit (naming the bill's party), or exchange. A return can be refunded in at most 20 parts.
- **The database checks:**
  - the refunds add up to the note's total exactly (a deferred trigger);
  - every line belongs to the note's invoice, and all the notes against an invoice line never return more than was sold (a deferred trigger);
  - a note reduces GST or is after the cutoff, never both. A note that doesn't reduce GST carries no tax. `awaits_recipient_reversal` is set exactly when GST is reduced and the buyer has a GSTIN.
- **The runtime user** has SELECT and INSERT only. The tables are in `NEVER_DELETE` and have `_immutable` triggers.
- **Numbering:** `DocumentNumbering::issue()` in the returning counter's credit note series, inside the transaction that saves and posts the note. `SeriesCheck` already keeps that series apart from invoices and bills of supply.

### 2. What a return refunds

`App\Sales\ReturnMath`, pure, with its cases in `tests/Fixtures/credit-note-tax.json`.

- **Each amount of an invoice line is shared by running total.** Returning q units after d were returned before, out of s sold, gives an amount A: `halfUp(A × (d + q) / s) − halfUp(A × d / s)`. This applies to the gross, the line discount, the bill discount's share, the taxable value and each tax. The last unit back takes the remainder, so every return of a line adds up to the line exactly.
- **The tax is the sale's own.** The rate, the kind (taxable, exempt, nil-rated, non-GST) and the split into CGST and SGST or IGST come from the invoice line. Nothing is worked out again from today's rates or prices.
- **The place of supply is the invoice's.** It is never worked out again, even when the return is at another branch.
- **Rounding:** the note rounds with the invoice's own rule (`sales_invoices.rounding`, stored on every invoice since S1), not today's `billing.rounding`. Each note's total is the rounding of everything credited on the invoice so far, less what earlier notes refunded. So the rounding never drifts, whatever order the returns come in.
- **A return that completes the invoice** refunds exactly what is left of the invoice's total, round-off included. A full return in any number of notes nets the sale to nil.
- **Never more than was sold.** A line can't come back beyond what is left of it. The service refuses with what is left ("Only 1 pc of this line is left to return."), and the database refuses again at commit.

### 3. The cutoff (s.34(2))

- `App\Sales\CreditNoteCutoff`: the last day a note reduces GST is the earlier of 30 November after the invoice's financial year ends, and the day that year's annual return was filed.
- **The annual return date** is recorded per company and year (`financial_years.annual_return_filed_on`, an amendment to ADR 0031). It is changed under `financial_years.manage` on the Financial years page, and audited.
- **After the cutoff,** the note is financial: no tax, `after_cutoff`, and the document says "GST can't be reduced: this credit note is after the time allowed by section 34(2) of the CGST Act." It posts Dr Sales returns with the whole refund, so output tax is untouched (ADR 0031 amendment of 22 Dec 2026). The voucher is flagged `gst_not_reduced`.
- **Tests:** a note dated 30 November 2027 and 1 December 2027 against a 2026-27 bill, and with the annual return filed on 15 September 2027, notes dated 15 and 16 September.

### 4. Returns against a bill of supply (provisional, pending the CA)

- **The same credit note series.** The title is "Credit note", with the line "No GST: against bill of supply <number>.".
- Such a note has `gst_reduced` and `after_cutoff` both false, and its voucher is flagged `gst_not_reduced`, like a financial note's. GSTR-1's credit note data leaves it out by the same rule as financial notes: only notes with `gst_reduced` go in.
- An invoice-cum-bill of supply's return reduces GST on its taxable lines only. Its exempt lines carry no tax, like the sale's.

### 5. A registered buyer's ITC reversal (s.34(2) proviso; provisional, pending the CA)

- **A GST note to a buyer with a GSTIN still posts the tax reduction.**
- It stores `awaits_recipient_reversal` = true, and its voucher is flagged `itc_reversal_pending`, for the GSTR-1 and GSTR-3B data. Later IMS work matches it with the recipient's action.
- No IMS integration now.

### 6. Refunds and limits

- **By mode, split allowed.** The refunds must equal the note's total exactly ("The refunds come to ₹…, but the credit note is ₹…. They must match exactly.").
- **Credit** goes back only to the bill's own customer, on the Customers account naming the party. A walk-in bill can't be refunded to an account.
- **Per-mode caps.** No mode refunds more than the bill took in it, less earlier refunds in that mode ("This bill can be refunded ₹… at most by Cash. Refund the rest another way, or ask someone who approves returns."). A role with `sales.approve` covering the counter may refund beyond a mode's cap, for example cash back on a card sale.
- **The return limit** is the most generous `max_return_paise` of the user's roles covering the counter. A note above it is refused: "This return is above your limit of ₹…. Ask someone with a higher return limit." `sales.approve` doesn't lift it.
- **Who may take a return:** `sales.return` covering the counter (`WebCounterReturns`). Support access never holds a `sales.` permission.

### 7. Posting a return

`PostingService::postReturn(SalesCreditNote, ?User, ?Device)`, in the transaction that saves the note, by the user or device that issued it.

- **The voucher**, kind `sale_return`, is numbered with the note's own number and built only from the stored note, lines and refunds. Its source is the note, so posting it again returns the first voucher.

| | Debit | Credit |
| --- | --- | --- |
| Sales returns | One line per rate, per kind, per B2B or B2C, per place of supply, like the sale's Sales lines | |
| Output tax | Output CGST, SGST or IGST, and Output cess, per rate (only when GST is reduced) | |
| Round-off | When the note rounds up | When the note rounds down |
| Stock | What comes back, at the sale's own cost | |
| Refunds | | One line per mode: Cash, UPI awaiting settlement, Cards awaiting settlement, Customers (naming the party), Exchange adjustments |
| Cost | | Cost of goods sold |

- **The date.** A note dated in a locked period posts on the first open day after the lock, reported late. The owner and the Accountants get the notice `sales.return_reported_late`, with the note's number, its date, its tax period and the day it was posted.
- **The company is the invoice's.** A return at another branch of the same company is allowed: the note takes the returning counter's series and posts in the invoice's company. A return against another company's (GSTIN's) invoice is refused.
- **Refused:** a note dated before its invoice; a return of an invoice that isn't posted yet (a device bill waiting for S7b); and an archived counter, branch or company.
- **One return at a time per invoice.** Each return takes `pg_advisory_xact_lock(7216, hashtext(invoice_id))` (`SalesReturns::RETURNS_LOCK_CLASS`). The two-key form, with its own class, can't collide with the audit chain's, e-invoicing's or stock's locks (7213–7215). Row locks can't be used: the sales tables are insert-only.
- **Idempotency.** The note's UUID, made when the return starts, returns the first note to the same user at the same counter, and refuses anyone else.

### 8. Stock comes back at the sale's own cost

- **Each line comes back** into the returning branch's main godown, at its share of what the sale moved out. The share is taken by running total of the base quantity, as in §2, from the sale voucher's own stock moves. A full return brings back exactly what the sale took out.
- **The weighted average moves as it does for any stock coming in** (ADR 0032). A return into stock below zero fills the hole and corrects Cost of goods sold, flagged `cost_corrected` (ADR 0040 §5).
- **Every return line restocks in S4.** Damaged goods that don't go back to stock are out of scope. A later PR may add a "not back to stock" choice per line, posting to Stock written off.

### 9. Exchanges

- **An exchange is a credit note plus a new invoice**, saved and posted in one transaction at one counter, by someone who may both take returns and bill there (`WebCounterReturns::exchange`).
- **The settled part:** the smaller of the two totals. The note refunds it in mode `exchange`, and the new bill takes it as a payment in mode `exchange` naming the note (`sales_invoice_payments.credit_note_id`).
- **The balance is paid or refunded once.** If the return is more, the rest is refunded by mode. If the new bill is more, the rest is taken as payment. Neither may be the wrong way round.
- **Posting:** the note credits, and the new bill debits, a new built-in account, **Exchange adjustments** (`exchange_clearing`, under Current Liabilities). `permissions:sync` installs it for existing companies. A deferred trigger checks that each exchange's refund and payment are equal and land on exactly one bill.
- **Journals can't touch Exchange adjustments.**
- **`books:check`** reports any exchange whose Exchange adjustments don't net to nil, and any company with a balance there that no exchange explains (`App\Sales\Exchanges`).

### 10. The credit note document

`App\Sales\CreditNoteDocument::of()` gives every Rule 53(1A) particular:

- the supplier's name, legal name, address, GSTIN and state;
- the number and date;
- the recipient's name, address, GSTIN and state, when the bill named a buyer;
- the original invoice's number and date;
- the place of supply;
- the lines, with HSN, quantity, taxable value, rate and tax;
- the tax by rate, the totals and the refunds;
- the signatory.

W2b prints it in the receipt, A4 and A5 layouts. S4 adds no route or page for returns.

## Consequences

- **W2b** builds the returns screen on `WebCounterReturns::return()` and `exchange()`. Its routes go behind `can:sales.return`, and it prints `CreditNoteDocument`.
- **A7 and S7b** post a counter's credit notes through the same `postReturn`, with numbers recorded by the device (ADR 0037).
- **Reports.** GSTR-1 and GSTR-3B (Phase 5) read `gst_reduced` and `awaits_recipient_reversal` from the note. A financial note or a bill of supply's note is left out of the credit note tables. S8 lists credit notes and their flags.
- **The vouchers page** shows Sales returns lines split like Sales, and marks a financial note's lines "GST can't be reduced". Sales and sales returns can't be reversed there.
- **Revisit** when the CA answers §4 and §5, when IMS integration comes (Phase 5), and when damaged returns are needed.

## Amendment of 23 Dec 2026: returns at the web counter (W2b-1)

Nitin approved W2b-1 on 23 Dec 2026, with the additions below. Exchanges at the counter are W2b-2.

- **The way in** is the button "Take a return (Shift+F12)" beside the bill, and the key Shift+F12 (ADR 0035's key map). Many laptops need Fn for F12, so the button comes first, and it names its key. Both appear only to a user who holds `sales.return` covering the counter. The open bill stays as it was underneath, and comes back with its customer afterwards.
- **Finding the bill** (`App\Counter\ReturnBills`, `GET /counter/returns/bill`):
  - by number, with `=` / `IN` only (leakproof under row-level security), as typed, in capitals and in small letters;
  - each also with this counter's prefix in front, from its invoice and bill of supply formats up to `{CTR}` and the separator after it, so "2627/00005" and "b2627/0001" are found at WEB1;
  - only within the counter's company: another company's bill answers "No bill … was found for this company.", the same as one that doesn't exist;
  - a bill not yet in the books (a device's bill waiting for S7b) answers S4's reason instead of its lines;
  - the answer names the customer only by name, never their phone or GSTIN.
- **The preview writes nothing** (`SalesReturns::preview()`, `POST /counter/returns/preview`). Rolling back a transaction isn't enough: a rollback still uses up sequence numbers (`sync_seq`) and takes the returns advisory lock. So the preview takes no lock, inserts and updates nothing, and calls no `nextval`. It renders `CreditNoteDocument::ofDraft()` from an unsaved note, built by the same row mapping as the save. `WebCounterReturnsTest` checks that it sends no write statement.
- **The save** (`POST /counter/returns`) goes through `WebCounterReturns::return()`, keyed by the UUID the screen made when the return started. That UUID, the bill's number and the quantities are kept in the tab's session storage, never the customer. The save refuses whatever the preview refuses, and the refund panel's checks again: each mode's cap, the return limit, and refunds adding up to the note.
- **UPI and card refunds need the cashier's tick:** "I have sent ₹… back by UPI." and "Refunded on the card machine.". Without it, saving is refused under the field, as for the UPI receipt on a sale.
- **The refund panel shows the return limit and each mode's cap** before saving ("UPI: up to ₹…"). Credit goes only to the bill's customer, saying how much comes off their balance.
- **Printing:** nothing prints until the save answers with the note. Then its receipt prints at the counter's paper width (80 or 58 mm), with A4 and A5 copies on request, all from `CreditNoteDocument` with every particular of §10. A credit note to a registered buyer suggests the A4 copy.

## Amendment of 23 Dec 2026: exchanges at the web counter (W2b-2)

Nitin approved W2b-2 on 23 Dec 2026, with decisions 1–4 below and his additions. It follows §9: the note's whole value is set against the new bill through Exchange adjustments, and only the balance is refunded or paid.

- **The way in** is "Exchange for other items" on the return screen, beside "Refund (F9)", once the note is worked out. The return's lines move into a new sale on the billing screen, with the same keys, discounts and payment modes. "Back to the return" keeps the new bill's lines.
- **Rights:** an exchange makes a sale, so its routes (`GET /counter/returns/customer`, `POST /counter/returns/exchange`) sit behind both `can:sales.bill` and `can:sales.return`, and the controller checks both at the counter named (`WebCounters::mayBill`, `WebCounterReturns::mayReturn`), else 403.
- **The customer (decisions 1 and 2):** the new bill's customer is the returned bill's, and can't be changed on the screen. The exchange fetches that customer with ID, name, GSTIN and state, never the phone. This is an exception to W2b-1's "name only", which still holds for the bill lookup. The server takes the customer from the returned bill whatever is sent, and `WebCounterReturns::exchange()` refuses any other. A walk-in original stays walk-in, and the screen says: "To bill a GST-registered buyer, take a return, then a new sale."
- **One key (decision 3):** the note's UUID. The new bill's UUID is made with it and kept with it in the tab, with the return's quantities and the new bill's lines, never the customer. A resend with the note's UUID returns the same note and the bill set against it (found through `sales_invoice_payments.credit_note_id`), only to the same user at the same counter. A new bill's UUID already used is refused.
- **Refusals in one shape:** the return's under `return.` (the screen takes the cashier back to the return and shows them there); the new bill's by its own keys, where a sale's show; the refunds and the payment as a whole. The form's own rules answer the same way (`WebCounterReturnsController::exchangeErrors`).
- **One balance panel (F9):** "Return ₹…, new bill ₹…", then "Customer pays ₹…", "We refund ₹…" or "Nothing to pay or refund". A payment is taken as on a sale (cash received and change, the UPI QR and its tick, card, credit within the limit). A refund goes by mode as on a return (`useRefundModes`: each mode's cap, the UPI and card ticks). The return limit shows here.
- **An even exchange** (a size swap) saves with no payment or refund rows of its own: the note refunds its whole value in mode `exchange`, the new bill takes the same as its `exchange` payment, and Exchange adjustments nets to nil.
- **The new bill follows every rule of a sale** (`InvoiceBuilder`): the B2B HSN length, the mixed-bill refusal for a registered buyer, Rule 46(f) at ₹50,000 or more, and the place of supply. All of it is checked before a number is issued.
- **Printing (decision 4):** one print job: the credit note, a page break (`break-after: page`), then the new bill. Either one prints again on its own ("Print the credit note", "Print the new bill"), so if the break doesn't cut or feed cleanly on an 80 mm printer, the bill prints after the note. A4 and A5 copies print both. The note's exchange line reads "Set against bill <number>", and the bill's payment "Credit note <number>".

The W2b-1 fixes in the same PR:

- **"No limit":** a role limit at its catalogue maximum (`config/permissions.php`) shows as "No limit" on the roles list, at the counter's discount and in the refund panel, never as ₹90,00,00,00,000 or 100%. In the role editor, where the figure is what is typed, the help says so: "Up to ₹90,00,00,00,000. ₹90,00,00,00,000 means no limit." Amounts there and on the list have Indian grouping. The values are in `packages/ui/src/limits.ts` (`NoLimitTest` keeps them equal to the catalogue).
- **A credit note line shows its gross and its discount share** ("1 pc × ₹799 · Discount ₹39.95"), on the receipt and the A4 and A5 copies, so the line adds up.
- **A credit refund reads "Credited to the account of QA Traders"**, which works with any name, and the refund panel says "₹799 comes off the balance of QA Traders.".
- **The return limit shows once**, in the refund panel.

## Amendment of 23 Dec 2026: the ITC reversal flag needs tax on the note (after S8's staging test)

- **The rule:** `awaits_recipient_reversal` (and the voucher's `itc_reversal_pending`) is set only when the note reduces GST, the buyer has a GSTIN, **and** the note carries tax (CGST, SGST, IGST or cess above nil). A note with no tax on it has no input tax credit for the buyer to reverse (s.34(2) proviso). This replaces §1's "set exactly when GST is reduced and the buyer has a GSTIN".
- **The cases today:**
  - a registered buyer's tax invoice at 0% (taxable, no tax): the note reduces GST and isn't flagged;
  - a registered buyer's exempt-only bill is a bill of supply, whose note never reduces GST, so it was never flagged.
  - Device bills (S7b) may bring a registered buyer's invoice-cum-bill of supply, whose exempt-only note isn't flagged either.
- **The database:** migration `2027_01_14_100000_relax_credit_note_itc_check` replaces the exact check with two implications:
  - the flag means GST reduced and a GSTIN;
  - GST reduced, a GSTIN and tax mean the flag.

  The previous release and every stored row still pass.
