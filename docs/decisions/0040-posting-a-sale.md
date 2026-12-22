# 0040. Posting a sale

- Status: Accepted
- Date: 2026-12-22
- Deciders: Nitin (product owner)
- Relates to: architecture.md §8 (step 3: the server posts each bill through the Posting Service); ADRs 0031 (accounts and the Posting Service, amendments of 22 Dec 2026), 0032 (stock ledger), 0035 (web counter), 0036 (sales invoices), 0037 (device-issued numbers), 0039 (sync push); the Phase 2 plan, S3

## Context

S1 built the invoice (`InvoiceBuilder`, `InvoiceMath`, `InvoiceStore`) and S7a stores what counters print. Nothing posts a sale yet. W2 (the web counter's save) and S7b (posting counter bills) both need one rule that turns a saved invoice into its voucher and its stock moves.

The CA questions this depends on have provisional answers (ADR 0031 amendment of 22 Dec 2026): purchases go to Stock, each sale moves its cost to Cost of goods sold, and stock is valued at weighted average. Nitin approved this plan on 22 Dec 2026, with the additions recorded below.

Two gaps showed up while planning:

- **Payments aren't stored anywhere.** The invoice has its total, but not how it was paid.
- **A sale made without a known cost stays wrong.** Stock may go below zero, and a sale with no average and no saved cost goes out at ₹0. When the stock later comes in, the incoming cost goes into Stock instead of correcting the cost of the sale. The shop is left with stock worth more than it is, and a Cost of goods sold that is too low.

## Decision

### 1. One rule, called inside the transaction that saves the invoice

- `PostingService::postSale(SalesInvoice $invoice, ?User $user, ?Device $device): Voucher` posts a stored invoice. It is called inside the transaction that saves and numbers the invoice, never on its own. W2 calls it with the cashier, and S7b with the device.
- The caller has already decided who may bill: `WebCounters` (`sales.bill` covering the counter) or a device's signature. Billing is not `vouchers.post`. The service checks only that the user or device given is the one that issued the invoice (`created_by` or `device_id`), so it can't be used to post someone else's bill.
- Support never posts, as everywhere in the books.
- **The voucher is built only from what is stored:** the invoice, its lines and its payments. Nothing the caller says changes it.
- **Idempotency.** The source is the invoice (`sales_invoice`, its ID). Posting it again returns the first voucher. An invoice can't change, so there is nothing to compare.

### 2. The voucher

- **Kind `sale`.** Its number is the invoice's own (WEB1/2627/00001), not a second series, as Tally does. Company voucher series start with their own codes, and invoice, bill of supply and credit note series are kept apart by `SeriesCheck`, so the numbers don't collide.
- **Dates.** `document_date` is the invoice's date. A bill dated in a locked period is never refused: it posts on the first open day after the lock, `reported_late` (ADR 0031 amendment of 22 Dec 2026). The owner and the Accountants get a notice naming the bill's number, its date and its tax period (the month of the document date), and the day it was posted, for the Accountant's return.
- **No open year.** A bill dated before the books begin, or on a day no financial year covers, is refused with the reason. W2 shows it; S7b holds the bill for review (ADR 0039).
- **Who posted it.** `posted_by` is the cashier, or empty for a device's bill. The audit entry's actor is the user, or the device.

| | Debit | Credit |
| --- | --- | --- |
| Payment | One line per mode: Cash, UPI awaiting settlement, Cards awaiting settlement; Customers for credit, naming the party | |
| Sales | | One line per rate, per kind (taxable, exempt, nil-rated, non-GST), per B2B or B2C, per place of supply |
| Output tax | | Output CGST, SGST or IGST, and Output cess, one line per rate |
| Round-off | When the bill rounds down | When the bill rounds up |
| Cost | Cost of goods sold | Stock, with one move out per variant |

- **Sales lines carry what GSTR-1 needs:** `tax_rate`, `supply_type`, `supply_to` (B2B when the bill names a buyer's GSTIN) and `place_of_supply`. Exempt, nil-rated and non-GST lines carry no rate. Invoice-level detail stays on `sales_invoices`, which B2CL (inter-state B2C bills over ₹1 lakh) and the HSN summary read.
- **Output tax lines** carry the GST rate of the lines they come from. A rate's lines are summed once per tax; nothing is worked out again.
- **Two new built-in accounts:** `cost_of_goods_sold` (Cost of goods sold, under Direct Expenses) and `output_cess` (Output cess, under Duties & Taxes). `permissions:sync` adds them to every company on the next deploy.

### 3. Payments

- **`sales_invoice_payments`**, written by `InvoiceStore` with the invoice, never changed or deleted. One row per payment, so a split payment is several rows:
  - `mode`: cash, upi, card or credit;
  - `amount_paise`, above zero: what is applied to the bill;
  - `tendered_paise`, for cash only: what was handed over, at least the amount. The change is never posted;
  - `party_id`, required on a credit row, and it must be the bill's party.
- **The database checks the total.** A deferred constraint trigger refuses, at commit, an invoice whose payments don't add up to its total exactly, and a credit row whose party isn't the invoice's. A free bill (total ₹0) has no payment rows.
- **Credit limit.** Posting never refuses a printed bill for going over the customer's credit limit: the counter enforces the limit. When the party's balance on Customers after the bill is over its limit, the voucher is flagged `over_credit_limit`, with the amount over.

### 4. The cost of the sale

- **Each goods line moves stock out** of the branch's main godown, in the base unit (quantity × the pack's factor). Two lines of one variant make one move. Services move no stock.
- **Valued at weighted average** for the variant at the branch on the posting date (`AdjustmentValue`, ADR 0032), under the same advisory lock as stock adjustments. Where there is no stock on hand, the saved cost. ADR 0032's per-company method (FIFO as an option) comes later; until then every company is weighted average.
- **Sold without a cost.** With no stock on hand and no saved cost, the sale is never refused. The variant moves out at ₹0, with no Cost of goods sold for it, and the voucher is flagged `sold_without_cost` for that variant at that branch.

### 5. The cost is corrected when the stock comes in

This amends ADR 0032's rule that "stock found while the branch is below zero fills the hole at the hole's own average".

- **When a move in meets stock below zero,** the hole is filled at the incoming cost. For the quantity that fills the hole, the difference between the incoming cost and the cost already taken out for it goes to Cost of goods sold, in the same voucher:
  - **filled** = the smaller of the quantity coming in and the quantity below zero;
  - **true cost** = the incoming value × filled ÷ the quantity coming in, half up, once;
  - **already expensed** = the value below zero × filled ÷ the quantity below zero, half up (all of it when the hole is filled exactly; nil when the value below zero is nil or above);
  - **correction** = true cost − already expensed: Cost of goods sold debited when positive, credited when negative;
  - **the move's value** = the incoming value − the correction.
- **Moves in that do this now:** opening stock, and stock found. Purchases (Phase 3) will too.
- **Stock found's credit is the whole incoming value.** Stock Dr the move's value, Cost of goods sold Dr or Cr the correction, Stock found Cr the incoming value. Opening stock is the same with Difference in opening balances.
- **The incoming value** is the saved cost or a typed rate, for the whole quantity. Where neither is there and the move only fills the hole, the hole's own average values it, as before, and nothing is corrected. A rate may now be typed for that case, so the cost can be corrected.
- **Which stock it meets.** Stock found meets the stock on its posting date, like every adjustment. Opening stock meets every move posted so far: it is dated the day the books begin, so whatever was sold after that day was sold without it.
- **The stock ends right.** Filling a hole exactly leaves nil quantity and nil value, so `books:check` finds no stock with nothing on hand and a value left over. Moves already posted are never revalued.
- **The correction goes to Cost of goods sold whatever made the hole,** a sale or a write-off below zero. The moves below zero aren't tracked one by one.
- **Flags.** The voucher is flagged `cost_corrected` for each variant and branch it corrects, with the amount. S8's review list shows a sale "sold without a cost", and then "cost corrected on <date>" from the first later correction for that variant at that branch (`VoucherFlags`).

**Examples.**

| Before | Comes in | Correction | Stock after |
| --- | --- | --- | --- |
| −2 pcs, ₹0 (sold without a cost) | 5 pcs at ₹100 (₹500) | Cost of goods sold Dr ₹200 | 3 pcs, ₹300 |
| −3 pcs, −₹150 (sold at a stale ₹50 average) | 5 pcs at ₹80 (₹400) | Cost of goods sold Dr ₹90 | 2 pcs, ₹160 |

### 6. Flags for review

- **`voucher_flags`**, written with the voucher, never changed or deleted: the voucher, the flag (`sold_without_cost`, `cost_corrected`, `over_credit_limit`), and where it applies the variant, the branch and an amount in paise. No party data.
- **Reported late** stays on the voucher itself (`reported_late`), as for every voucher.
- S8 lists them. `App\Accounting\VoucherFlags` reads them, by voucher, with the date a sale's missing cost was corrected.

### 7. Who may see what

Nothing here adds a page or a route. The notice and the flags hold numbers, dates and amounts, never a party's name or contact details.

## Consequences

- **W2 and S7b** each save an invoice through `InvoiceStore` with its payments, and post it with `postSale` in the same transaction. S7b replaces `WaitingBillPoster`, holding a bill the posting refuses.
- **`InvoiceStore::insert` now takes the payments.** An invoice without payments that add up is refused, by the store with a reason and by the database at commit.
- **Stock adjustments and opening stock** can now carry a Cost of goods sold line. Their audit entries record each move's correction.
- **ADR 0032's hole rule changes** (§5). The values of moves already posted don't change.
- **Not included:** returns (S4: Dr Sales returns, Cr Cash or the customer, and the stock back at the sale's cost), FIFO and the per-company method, purchases (Phase 3), and the review list (S8).
- **Revisit** if corrections from write-offs below zero turn out to be large: they could go to Stock written off instead, if the moves below zero are tracked one by one.
