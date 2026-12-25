# Sample receipts and questions for the CA

## Summary for one meeting

The software is built on the answers below. Until a practising CA confirms them, no real shop bills on it. Each question further down gives the rule as built, where it lives in the code or decision records, and a question you can answer yes or no. "Open" means we have no working answer yet.

| # | Topic | Status |
| --- | --- | --- |
| **GST documents** | | |
| 1 | The particulars on the three sample documents (Rules 46, 46A, 49) | Open |
| 2 | Choosing tax invoice, bill of supply or invoice-cum-bill of supply by the items | Open |
| 3 | Bills of supply in their own series per counter | Confirm |
| 4 | A registered buyer's bill that mixes taxable and exempt items is refused | Confirm |
| 5 | What a B2B bill prints; no e-way bills at the counter | Confirm |
| 6 | A printed signatory name; an A4 copy to sign for B2B | Confirm |
| 7 | Rule 46(f) tested on the total including tax | Confirm |
| 8 | Place of supply for a buyer who isn't registered (IGST Act s.10(1)(ca)) | Confirm |
| 9 | A registered buyer from another state who carries the goods away | Open |
| 13 | Marking the original and copies (Rule 48) | Open |
| 35 | A reprint from the counter app marked "DUPLICATE / REPRINT" | Open |
| 14 | Tax undercharged by a counter that billed offline at an old rate | Open |
| 15 | What a credit note prints, and its two marks (Rule 53) | Confirm |
| 18 | Apparel's price slab: the band between the rates, and the version before 22 Sep 2025 | Confirm |
| **Credit notes and GST returns** | | |
| 10 | A return against a bill of supply is a credit note | Confirm |
| 11 | A registered buyer's ITC reversal (Finance Act 2025 proviso to s.34(2)) | Confirm |
| 16 | The s.34(2) cutoff: 30 November, or the annual return's date if earlier | Confirm |
| 17 | Posting a credit note after the cutoff | Confirm |
| **Income tax: cash** | | |
| 12 | s.269ST (cash received) and s.40A(3) (cash expenses), and the 2025 Act's numbers by date | Open in part |
| 24 | A director's cash, on their own balance: s.269SS / s.185, s.269T / s.188, and their account in debit (Companies Act s.185, s.2(22)(e)) | Confirm |
| 25 | No such warnings on a proprietor's or partner's own cash | Confirm |
| 28 | Undoing a director's cash in that leaves their account in debit: the same warning and flag | Confirm |
| **Accounts and stock** | | |
| 19 | Separate books per GSTIN; transfers removed in the combined report | Confirm |
| 20 | Purchases to Stock; each sale's cost to Cost of goods sold | Confirm |
| 21 | Weighted average by default, FIFO as an option, never LIFO | Confirm |
| 22 | How long books, audit logs and contact details are kept | Confirm |
| 23 | The owner's cash by the business's constitution: a loan account per director | Confirm |
| 26 | A petty expense the counter paid to an account it may not use: three ways to post it | Confirm |
| 27 | Splitting what the shared Directors' loan account still holds between directors | Open |
| 29 | Net realisable value: the cost of selling taken off the price | Confirm |
| 30 | Net realisable value: GST taken out of the selling price | Confirm |
| 31 | Writing back: up to the original write-down, never above cost, reducing the expense; what is left under weighted average | Confirm |
| 32 | No ITC reversal (s.17(5)(h)) for a write-down in value | Confirm |
| 33 | A backdated write-down: the share of units sold since, back through Cost of goods sold | Confirm |
| 34 | The write-down and write-back for income tax (ICDS II) | Open |

What we need from the meeting:

- a yes or a correction on each "Confirm";
- an answer to each "Open";
- a check of the three sample documents below.

A correction becomes its own change to the software before the first real bill.

## Sample receipts

These are the three documents our billing counter prints on 80 mm thermal paper. They come from the counter's receipt preview, with the test business on our staging system and a test GSTIN (23ZZZCQ9999Z1Z0, Madhya Pradesh). The software works out the figures exactly as shown.

The counter chooses the document from the items on the bill:

- every item taxable: **Tax invoice** (CGST Rule 46);
- every item exempt, nil-rated or non-GST: **Bill of supply** (Rule 49);
- both kinds, for a buyer who isn't registered: **Invoice-cum-bill of supply** (Rule 46A).

The prices include GST. Tax is worked out per line, and each tax is rounded to the paisa. The bill total is rounded to the rupee, with any difference shown as "Round off". The shirt's rate is 5% because it costs up to ₹2,500 a piece; above that, the rate would be 18%.

Each counter numbers its documents consecutively within the financial year, in the format counter code / year / sequence. For example, the first invoice at the counter coded WEB1 in 2026-27 is WEB1/2627/00001 (15 characters; Rule 46(b) allows 16). Bills of supply have their own series per counter, for example WEB1/B2627/0001 (15 characters). Invoice-cum-bills of supply use the tax invoice series. Credit notes have their own series, for example WEB1/R2627/0001. Numbers are given when a bill is saved. The samples show the numbers the three bills would get if they were the counter's first bills of the year.


### 1. Tax invoice: one shirt at ₹799, GST 5%

```
               Tax invoice
               Gwalior POS
         GSTIN: 23ZZZCQ9999Z1Z0
        QA test address, Gwalior,
          Madhya Pradesh 474001
       State: Madhya Pradesh (23)
------------------------------------------
Invoice no.      WEB1/2627/00001
Date             22 Dec 2026
Counter          Web counter 1
Place of supply  Madhya Pradesh (23)
Reverse charge   No
------------------------------------------
QA Import Cotton shirt (L)
HSN 6205 · 1 pc (PCS) × ₹799
Value                                 ₹799
Taxable value, GST 5%              ₹760.96
------------------------------------------
Value                                 ₹799
Taxable value                      ₹760.96
CGST                                ₹19.02
SGST                                ₹19.02
Total                                 ₹799
------------------------------------------
Tax by rate
GST       Taxable      CGST      SGST
5%         760.96     19.02     19.02
------------------------------------------
Paid by                               Cash
             For Gwalior POS
          Authorised signatory
```

HSN 6205 is for woven shirts. A knitted shirt would be 6105.

### 2. Bill of supply: 1 kg of toor dal at ₹140, exempt

```
              Bill of supply
               Gwalior POS
         GSTIN: 23ZZZCQ9999Z1Z0
        QA test address, Gwalior,
          Madhya Pradesh 474001
       State: Madhya Pradesh (23)
------------------------------------------
Bill no.         WEB1/B2627/0001
Date             22 Dec 2026
Counter          Web counter 1
------------------------------------------
QA Import Toor dal
HSN 0713 · 1 kg (KGS) × ₹140
Value                                 ₹140
Value, Exempt                         ₹140
------------------------------------------
Value                                 ₹140
Exempt                                ₹140
Total                                 ₹140
------------------------------------------
Paid by                               Cash
             For Gwalior POS
          Authorised signatory
```

A bill of supply leaves out the taxable value, the taxes, the tax table, the place of supply and reverse charge.

### 3. Invoice-cum-bill of supply: the shirt and the dal on one bill

```
        Invoice-cum-bill of supply
               Gwalior POS
         GSTIN: 23ZZZCQ9999Z1Z0
        QA test address, Gwalior,
          Madhya Pradesh 474001
       State: Madhya Pradesh (23)
------------------------------------------
Invoice no.      WEB1/2627/00002
Date             22 Dec 2026
Counter          Web counter 1
Place of supply  Madhya Pradesh (23)
Reverse charge   No
------------------------------------------
QA Import Cotton shirt (L)
HSN 6205 · 1 pc (PCS) × ₹799
Value                                 ₹799
Taxable value, GST 5%              ₹760.96
QA Import Toor dal
HSN 0713 · 1 kg (KGS) × ₹140
Value                                 ₹140
Value, Exempt                         ₹140
------------------------------------------
Value                                 ₹939
Taxable value                      ₹760.96
Exempt                                ₹140
CGST                                ₹19.02
SGST                                ₹19.02
Total                                 ₹939
------------------------------------------
Tax by rate
GST       Taxable      CGST      SGST
5%         760.96     19.02     19.02
Exempt        140         0         0
------------------------------------------
Paid by                               Cash
             For Gwalior POS
          Authorised signatory
```

### Bills of ₹50,000 or more to unregistered buyers

Rule 46(f) requires the buyer's name and address, the delivery address, and the state with its code on a bill to an unregistered buyer when the taxable value is ₹50,000 or more. The counter asks for these details when the bill's total including tax is ₹50,000 or more, and refuses to save the bill without them. The total including tax is never lower than the taxable value, so no bill the rule covers is missed. The state starts blank: the cashier chooses it.

The place of supply for such a bill follows the state recorded on it (question 8). For example, 63 shirts at ₹799 including 5% GST (₹50,337) for a buyer whose recorded state is Maharashtra (27), from our Madhya Pradesh shop: the taxable value is ₹47,940 and IGST is ₹2,397.

### Credit notes

A return is a credit note against the original bill (CGST s.34(1), Rule 53(1A)), numbered in the counter's credit note series (WEB1/R2627/0001). It carries the bill's own tax rates, place of supply and rounding, and refunds each line's share of what was charged for it. A credit note dated after 30 November following the bill's financial year, or after that year's annual return was filed if earlier, doesn't reduce GST (s.34(2)): it is a financial credit note, marked "GST can't be reduced", and left out of GSTR-1.

## What we'd like you to check

Each question gives the rule as the software applies it today, where it lives (decision records in `docs/decisions/`, and the code), and the question to answer. The numbers stay fixed, because the decision records cite them.

### GST documents

**1. The particulars on the three documents** (open)

- *As built:* the three samples above.
- *Where:* ADR 0035 §10 and §11; the receipt and the A4 and A5 copies in `packages/ui` (`ReceiptPreview`, `InvoicePage`).
- *Question:* Do the three documents carry every particular Rules 46, 46A and 49 require for a sale to a buyer who isn't registered? If not, which are missing?

**2. The choice of document** (open)

- *As built:* every item taxable makes a tax invoice; every item exempt, nil-rated or non-GST makes a bill of supply; both kinds, for a buyer who isn't registered, make an invoice-cum-bill of supply.
- *Where:* ADR 0035 §10; `App\Sales\DocumentKind`.
- *Question:* Is choosing the document by the items on the bill, as above, right?

**3. Series** (confirm)

- *As built:* bills of supply have their own series per counter (WEB1/B2627/0001). Invoice-cum-bills of supply use the tax invoice series (WEB1/2627/00001). Credit notes have theirs (WEB1/R2627/0001). Every number is at most 16 characters and unique in the company's financial year.
- *Where:* ADR 0035 §11; the setting `billing.bill_of_supply_series_format`, `App\Settings\SeriesCheck`, `DocumentNumbering`.
- *Question:* May bills of supply have their own series per counter, with invoice-cum-bills of supply in the tax invoice series?

**4. A registered buyer's mixed bill** (confirm)

- *As built:* for a GST-registered buyer, a bill that mixes taxable and exempt items is refused ("For a GST-registered buyer, bill exempt items separately"). The cashier bills the exempt items on a separate bill.
- *Where:* ADR 0035 §10; `App\Sales\InvoiceBuilder`.
- *Question:* Is refusing the mixed bill, and billing the exempt items separately, right for a registered buyer?

**5. B2B bills** (confirm)

- *As built:* a bill to a registered buyer prints the buyer's name, address and GSTIN, and the place of supply with the state's name and code. It needs an HSN code on every line: 4 digits up to ₹5 crore aggregate turnover, 6 above. A line without one is refused. E-way bills for delivered goods over ₹50,000 are not handled by the counter.
- *Where:* ADR 0035 §11; `App\Sales\HsnRule`, `InvoiceBuilder`.
- *Question:* Are these particulars enough for a B2B bill, and is leaving e-way bills outside the counter acceptable?

**6. Signature** (confirm)

- *As built:* the "Signatory name" setting prints under "Authorised signatory" on every receipt and A4 or A5 copy. After a B2B bill is saved, the counter offers an A4 copy to sign.
- *Where:* ADR 0035 §11; the setting `business.signatory_name`.
- *Question:* Is a printed name under "Authorised signatory" enough on the thermal receipt, with an A4 copy offered for signing on B2B bills?

**7. Rule 46(f)** (confirm)

- *As built:* for a buyer who isn't registered, the buyer's name, address, delivery address and state are required when the bill's total including tax is ₹50,000 or more. The rule says taxable value; the total including tax is never lower, so no bill the rule covers is missed.
- *Where:* ADR 0035 §11; `InvoiceBuilder::requireBuyerDetails`.
- *Question:* Is testing the total including tax, which is stricter than the rule, acceptable?

**8. Place of supply for a buyer who isn't registered** (confirm)

- *As built:* we follow section 10(1)(ca) of the IGST Act, in force from 1 October 2023. For a supply to anyone who isn't registered, the place of supply is the location in the address recorded on the invoice. Its Explanation, and CBIC Circular 209/3/2024-GST, treat recording the buyer's state as recording the address. So:
  - when the cashier records the buyer's state on the bill (Rule 46(f)), the place of supply is that state, with IGST if it is another state;
  - for a customer chosen from our customers list who isn't registered, it is the state recorded for them;
  - for a walk-in customer with no address recorded, it is the shop's state.
- *Where:* ADR 0035 §15; `InvoiceBuilder`.
- *Question:* Is the place of supply right in each of the three cases?

**9. A registered buyer from another state at the counter** (open)

- *As built:* the place of supply is the buyer's state, with IGST.
- *Where:* ADR 0035 §15; `InvoiceBuilder`.
- *Question:* When such a buyer takes the goods away from the counter themselves, does section 10(1)(a) make it the shop's state instead, with CGST and SGST?

**13. Marking the original and copies (Rule 48)** (open)

- *As built:*
  - **At the sale:** a tax invoice or an invoice-cum-bill of supply printed when it is saved at the counter is marked "Original for recipient". That goes on the thermal receipt and on the A4 or A5 copy printed at the same sale.
  - **Reprints:** a copy printed later from the back office is marked "Duplicate for transporter" (A4 or A5 only), "Triplicate for supplier" or "Copy", with "DUPLICATE / REPRINT · printed" and the time. "Print again" at the counter prints a "Copy" with the same band, after asking (A1b-1).
  - **Bills of supply and credit notes** are marked "Copy" when printed again, and carry no marking when first printed.
- *Where:* ADR 0043 §5; `CopyMark` in `packages/ui`, `App\Sales\BillCopies`.
- *Questions:*
  - May the thermal receipt and the A4 copy printed at the same sale both say "Original for recipient"?
  - Is a "Copy" acceptable for a buyer's input tax credit when the original is lost?

**35. A reprint from the counter app** (open)

- *As planned for A1:* the counter app prints a bill's thermal receipt once, when it is saved, marked as question 13 describes. A reprint needs a deliberate action by the cashier, prints "DUPLICATE / REPRINT" on the receipt with the time, and is written to the audit log: who, when, which bill and how many times. No key press on a minimised or unfocused window can print. (In C0's test, a stray key press reprinted a bill, which is why.)
- *Where:* ADR 0046 §7; question 13 for the back office's reprints ("Duplicate for transporter", "Triplicate for supplier", "Copy").
- *Questions:*
  - Is "DUPLICATE / REPRINT" a correct marking for a second thermal receipt under Rule 48, or should it use Rule 48's words ("Duplicate for transporter", "Triplicate for supplier") or "Copy", as the back office does?
  - Does a reprinted receipt need anything else, such as the original's printing time?

**14. Tax charged at an old rate by a counter that was offline** (open)

- *As built:* a counter that bills offline uses the tax rates it last received. If a rate went up while it was offline, the bill it printed charges less tax than is due on its date. We post such a bill exactly as printed, since the customer already holds it. It is flagged for review with both the printed and the correct figures.
- *Where:* ADR 0044; `App\Sync\Push\DeviceBillPoster`, the flag `figures_differ`.
- *Question:* How should the shop correct the tax it undercharged: a debit note to the buyer (s.34(3)) for the difference, or paying the difference itself without recovering it? Does the answer change for a buyer who isn't registered?

**15. What a credit note prints (Rule 53)** (confirm)

- *As built:* the title "Credit note", a number in the counter's credit note series, and its date. Then "Against invoice" or "Against bill of supply" with the bill's number and date, and the recipient (with the GSTIN only when registered). Each line shows its HSN code, quantity, value and tax. The place of supply and the tax columns show only on a note that reduces GST. Two marks print where they apply:
  - after the cutoff (question 16): "GST can’t be reduced: this credit note is after the time allowed by section 34(2) of the CGST Act.";
  - against a bill of supply (question 10): "No GST: against bill of supply <number>.".
- *Where:* ADR 0041; `App\Sales\CreditNoteDocument`, the credit note in `packages/ui` (`credit-note.tsx`).
- *Question:* Does the credit note carry every particular Rule 53(1A) requires, and is the wording of the two marks acceptable?

**18. Apparel's price slab** (confirm)

- *As built:*
  - **From 22 Sep 2025:** apparel is 5% up to ₹2,500 a piece and 18% above (footwear the same, a pair).
  - **What is tested:** one piece's value after discount, before tax.
  - **A price that includes tax** is first taken at 5%: above ₹2,625 that puts the piece above ₹2,500, and it is taxed at 18%. So a price from ₹2,625.01 to ₹2,950, which fits neither side, takes 18%, and the item form warns about it.
  - **Bills dated before 22 Sep 2025:** apparel's earlier version applies, 5% up to ₹1,000 and 12% above.
- *Where:* ADR 0030 (amendment of 22 Dec 2026), ADR 0026; `App\Sales\InvoiceMath`, `App\Sales\SlabBand`, `DefaultMasters`. The cases are in `server/tests/Fixtures/invoice-tax.json`.
- *Questions:*
  - Is 18% right for a tax-inclusive price from ₹2,625.01 to ₹2,950?
  - Is the slab tested on one piece's value after discount, before tax?
  - Is the earlier version right for apparel billed before 22 Sep 2025?

### Credit notes and GST returns

**10. A return against a bill of supply** (confirm)

- *As built:* a bill of supply carries no tax, so its return has none to reduce. We issue it in the same credit note series, titled "Credit note", with the mark "No GST: against bill of supply <number>.". It is left out of GSTR-1's credit note data, as a financial credit note is.
- *Where:* ADR 0041 §4; `App\Sales\CreditNoteDocument`, `App\Sales\SalesReturns`.
- *Question:* Is a credit note the right document here, rather than a separate document such as a refund voucher?

**11. A registered buyer's ITC reversal** (confirm)

- *As built:* since 1 October 2025 (Finance Act 2025, Notification 16/2025-Central Tax), the proviso to s.34(2) lets us reduce output tax on a credit note to a registered buyer only once the buyer has reversed the matching input tax credit. We still post the tax reduction in our books when the credit note is issued. The note is marked as awaiting the buyer's reversal, for the GSTR-1 and GSTR-3B data. Matching it with the buyer's action on the portal (IMS) comes later.
- *Where:* ADR 0041 §5; `sales_credit_notes.awaits_recipient_reversal`, the flag `itc_reversal_pending`.
- *Question:* Is posting the reduction when the note is issued right, rather than holding it in a separate account until the buyer reverses the credit?

**16. The s.34(2) cutoff** (confirm)

- *As built:* a credit note reduces GST if it is dated on or before 30 November after the end of the bill's financial year. If that year's annual return was filed earlier, the filing day is the last day instead. The cutoff day itself still reduces GST. Each company records its annual return's date per financial year on the Financial years page.
- *Where:* ADR 0031 (amendments of 22 and 23 Dec 2026), ADR 0041; `App\Sales\CreditNoteCutoff`. The cases are in `server/tests/Fixtures/credit-note-cutoff.json`.
- *Question:* Is this the right last day, the cutoff day included?

**17. Posting a credit note after the cutoff** (confirm)

- *As built:* it is allowed, as a financial credit note without GST.
  - It posts Dr Sales returns with the full refund (what was tax included), Cr Cash or the customer.
  - The stock comes back at the sale's own cost: Dr Stock, Cr Cost of goods sold.
  - It doesn't reduce output tax and isn't reported in GSTR-1.
- *Where:* ADR 0031 (amendment of 22 Dec 2026), ADR 0041; `App\Accounting\PostingService::postReturn`.
- *Question:* Is this posting right?

### Income tax: cash

**12. Cash limits** (open in part)

The counter applies two limits from the Income-tax Act. Each warning cites the section of the Act in force on the transaction's day: the 1961 Act before 1 April 2026, and the Income-tax Act, 2025 from that day (s.536). The day is a bill's date, or the day a cash move was recorded. The numbers come from one table, `App\Tax\IncomeTaxSections` (ADR 0044 amendment D1).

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

- **s.269ST** (penalty under s.271DA, equal to the amount): no cash of ₹2,00,000 or more from one person in a day, for one transaction, or for one event.
  - *As built:* the web counter refuses cash of ₹2,00,000 or more on one bill. That includes the cash part of a split payment, and the balance a customer pays in an exchange. A bill a counter app has already printed is never refused: it posts, flagged `cash_receipt_limit`. One customer's bills on the same day are not added up.
  - *Where:* ADR 0042 §14, ADR 0044; `App\Sales\CashReceiptLimit`.
- **s.40A(3)**: a business expense paid in cash above ₹10,000 to one person in a day is disallowed.
  - *As built:* a petty expense paid from the drawer above ₹10,000 shows a warning and needs a second tick. It is never refused.
  - *Where:* ADR 0042 §14; `App\Shifts\CounterShifts::CASH_EXPENSE_WARNING_PAISE`.
- *Questions:*
  - Is refusing per bill at the web counter right, with one customer's bills in a day not added up?
  - Is a warning, never a refusal, right for s.40A(3)?
  - Is the table above right, and is choosing the Act by the transaction's day right?
  - (Open) Which sections of the 2025 Act correspond to s.40A(3) and s.2(22)(e)? We couldn't read the department's mapping utility, and other sources disagree. For s.40A(3) they suggest s.36(4) or s.34(3); for s.2(22)(e), s.2(40)(e). Until you confirm, a warning about a 2026-27 transaction names the 2025 Act without a number.
  - Are the limits and the wording still right under the new Act?

**24. Warnings on a director's cash** (confirm)

- *As built:* for a company's directors (question 23), three warnings. Each is tested on that director's own loan account, as on the day the cash moved and before the move. At the web counter and on the Shifts page each needs a second tick. From a counter app it is a flag on the voucher. None is ever refused. Interest counts only once it is posted to the director's account; the software doesn't work it out.
  - **s.269SS (s.185 of the 2025 Act), a loan taken in cash:** the cash in, plus what the company already owes that director, comes to ₹20,000 or more. A ₹5,000 cash in from a director already owed ₹18,000 is warned about. Flag: `cash_loan_limit`.
  - **s.269T (s.188 of the 2025 Act), a loan repaid in cash:** the company owes that director ₹20,000 or more before the repayment, whatever the amount repaid. A ₹5,000 cash out against a ₹50,000 loan is warned about. The penalty under s.271E (s.453) equals the amount repaid. Flag: `cash_repayment_limit`.
  - **The account left in debit:** the cash out is more than the company owes that director, so the company would be lending to a director. Section 185 of the Companies Act, 2013 restricts loans to directors, and income tax can treat them as a deemed dividend (s.2(22)(e) of the 1961 Act; the 2025 Act's number is in question 12). Flag: `director_loan_debit`, with the debit. A cash out to a director who is owed nothing gets only this warning, not s.269T.
  - **While the shared account isn't split** (question 27), every one of these warnings adds that the shared Directors' loan account still holds an amount not yet split by director, so the check may be too low.
- *Two points we know limit the debit warning*, which is why it says "can":
  - s.2(22)(e) applies only where the director is a shareholder with a substantial holding, and only to the extent of the company's accumulated profits. The software knows neither.
  - Private companies may be exempt from parts of Companies Act s.185 (for example by notification, with conditions).
- *Where:* ADR 0044 (amendment D, D4 and D6); `App\Shifts\OwnerCash::checksOn()`.
- *Questions:*
  - Are these three warnings, never refusals, right?
  - Is counting what is already owed right, for s.269SS on the total and for s.269T on the balance before the repayment?
  - Is a warning that "can" apply right for the debit, given the two points above, or should a business be able to record that s.2(22)(e) or s.185 doesn't apply to it?

**25. A proprietor's or partner's own cash** (confirm)

- *As built:* a sole proprietor's, partner's, LLP's or HUF's cash taken out or put in is owner's drawings or capital. It gets none of the warnings in question 24.
- *Where:* ADR 0044 (C4); `App\Shifts\OwnerCash`.
- *Question:* Is leaving s.269SS and s.269T out for an owner's own capital and drawings right?

**28. Undoing a director's cash in** (confirm)

- *As built:* undoing a director's cash in takes back what the company owes them. If a cash out still stands, that can leave their account in debit. The undo then gives question 24's debit warning, needs the second tick on the web, and flags the reversal `director_loan_debit`. A counter app's undo is never refused, only flagged. The s.269SS and s.269T warnings don't apply, because an undo corrects a mistake and is neither a loan taken nor one repaid. Undoing a cash out only adds to what is owed, so it never warns.
- *Example:* a director puts in ₹1,000 and takes out ₹500. Undoing the ₹1,000 leaves their account ₹500 in debit.
- *Where:* ADR 0044 (amendment of 25 Dec 2026); `App\Shifts\OwnerCash::undoChecks()`.
- *Question:* Is treating the undo like a cash out for the debit warning, and only for that, right?

### Accounts and stock

**19. Books per GSTIN** (confirm)

- *As built:* each company (GSTIN) keeps its own accounts, financial years, lock and voucher numbers. The combined report per PAN (a later phase) removes stock transfers between the PAN's GSTINs. Each transfer is a supply (CGST Schedule I) and appears in both GSTINs' books.
- *Where:* ADR 0031 (amendment of 22 Dec 2026).
- *Question:* Are separate books per GSTIN, with transfers removed in the combined report, right?

**20. Stock and the cost of sales** (confirm)

- *As built:* purchases of stocked goods go to Stock, and each sale moves its cost from Stock to Cost of goods sold when it posts.
- *Where:* ADR 0031, ADR 0040; `App\Accounting\PostingService::postSale`.
- *Question:* Is recording the cost of each sale as it is made, rather than working it out from closing stock at year end, right?

**21. Valuing stock** (confirm)

- *As built:*
  - Weighted average per item variant (each size or colour) per branch is the default; FIFO is an option (AS 2); LIFO is never offered.
  - The method is per company. It may change only while the financial year it would apply to has no stock going out.
  - Today every company is weighted average; FIFO comes before a business may choose it.
- *Where:* ADR 0032 (amendment of 22 Dec 2026), ADR 0040; `App\Accounting\PostingService` (a sale's cost at weighted average).
- *Question:* Are weighted average by default, FIFO as an option and this rule for changing method right?

**22. How long records are kept** (confirm)

- *As built:*
  - **Books and audit log:** kept for at least 8 financial years. Nothing is deleted today.
  - **A customer's details printed on a bill** stay with the bill.
  - **Contact details kept only for lookup or marketing:** erased 3 years after the customer's last purchase, or when they withdraw consent. Built before the DPDP Act's erasure duties apply on 13 May 2027.
  - **Processing logs:** kept for at least 1 year.
- *Where:* ADR 0031 (amendment of 22 Dec 2026).
- *Question:* Are these periods right?

**23. The owner's cash by the business's constitution** (confirm)

- *As built:* each company records its constitution.
  - **A private, one person or public limited company:** the owner's cash taken from or put in the drawer is a director's loan. Each director has their own loan account, named after them, in the group Directors' loan accounts (under Unsecured Loans). The account is used both ways. Directors are added on the Companies page, with an optional DIN. The cash must name the director: the web refuses it until the company has one, and a counter app's move that names none is held for an Admin to choose the director.
  - **A sole proprietorship, partnership, LLP, HUF, any other, or not recorded:** it is owner's drawings or capital.
- *Where:* ADR 0044 (C4, and amendment D, D2 and D3); the setting `business.constitution`, `App\Shifts\OwnerCash`, `App\Business\CompanyDirectors`.
- *Questions:*
  - Is one loan account per director, used both ways, right?
  - Is drawings and capital right for an LLP's partners?

**26. A petty expense the counter paid to an account it may not use** (confirm)

- *As built:* a counter app may record a petty expense to an account that isn't on the company's list of petty expense accounts. The cash has left the drawer, so it is never simply rejected. An Admin posts it one of three ways, with a reason kept in the audit log:
  - to the account as recorded, flagged;
  - to another petty expense account;
  - to Cash short or over, to be recovered from the cashier.
- *Where:* ADR 0044 (B4 and C3); `App\Shifts\HeldPayOuts`.
- *Questions:*
  - Are these three ways right?
  - For an amount to be recovered from the cashier, is Cash short or over the right account, or should it be a receivable from the employee?

**27. Splitting the shared Directors' loan account** (open)

- *As built:* before each director had their own account, a company's directors' cash posted to one shared Directors' loan account. Nothing new posts to it now. Whatever it still holds stays there until a journal moves it to each director's account. Until then, the Companies page shows the amount with a link to post that journal, and every director's-loan warning says its check may be too low.
- *Where:* ADR 0044 (amendment D, D2, D5 and D6); the account `directors_loan`.
- *Questions:*
  - How should the shared balance be split between directors: by each director's own movements, if they can be traced, or another way?
  - Is one journal per company, Dr or Cr the shared account and the opposite to each director's account, dated the day it is posted, right?
  - Should the moves already posted to the shared account be checked again against each director's balance, or left as they are?

**Writing stock down to net realisable value (questions 29 to 34)**

- *As built:* at a year end, or any day, stock worth less than its cost is written down to its net realisable value (NRV): AS 2 para 5, Ind AS 2 para 9.
  - **The page:** for each item held on the day, it offers NRV per unit as the item's current sale price without GST, less a cost of selling typed for the run. The user may change any line's NRV before posting.
  - **The voucher:** a WD voucher dated that day, Dr "Stock written down to net realisable value" (Direct expenses), Cr Stock. Stock's value falls; its quantity doesn't.
  - **What is kept:** each line keeps the quantity, cost, price, cost of selling and NRV. Each run needs a reason, shown on the voucher and kept in the audit log.
  - **Never undone:** a write-down is never reversed. If the value rises, a later run writes it back (question 31).
- *Where:* ADR 0032 (amendments of 25 Dec 2026); `App\Stock\NetRealisableValue`, `App\Stock\StockWriteDowns`, `App\Stock\StockWriteBacks`, `App\Accounting\PostingService::postStockWriteDown` and `::postStockWriteBack`.

**29. The cost of selling** (confirm)

- *As built:* the cost of selling is typed once for a run, either as an amount per unit or as a share of the price without GST (for example 10%). It is taken off every item's price. It can't be 100% or more, and NRV is never below nil. Any line's NRV may then be typed instead.
- *Question:* Is one cost of selling per run, as an amount or a share, with NRV editable per line, an acceptable estimate of "the estimated costs necessary to make the sale"?

**30. GST taken out of the selling price** (confirm)

- *As built:* where a price includes GST, NRV starts from the price without GST and cess, worked out as a bill would (a slab item at its slab's rate). GST collected is paid over, so it isn't realised by the shop.
- *Question:* Is NRV right to exclude GST and cess from the selling price?

**31. Writing back** (confirm)

- *As built:*
  - **The voucher:** a WB voucher, Dr Stock, Cr "Stock written down to net realisable value", so a write-back reduces that year's expense. It needs a reason and is linked both ways to the write-down it writes back.
  - **The limit:** per item, the smaller of the rise in value (NRV × quantity held, less the value on the day) and what is left of its write-downs. So stock never goes back above its cost. The newest write-down is written back first.
  - **What is left under weighted average:** units aren't tracked one by one. Each sale or other move out takes its share of the stock's value, so it takes the same share of a write-down. What is left is the write-down, less each earlier write-back, each less the share the moves out since its own day took.
  - **For example:** ₹314.30 was written down on 10 pieces on 22 Dec, ₹114.30 was written back on 23 Dec, and 4 of the 10 were then sold. What is left is 6/10 of each: ₹188.58 − ₹68.58 = ₹120. With NRV ₹120 against a cost of ₹100, 6 × ₹120 less their value of ₹480 would be ₹240, so only ₹120 is written back. The 6 are back at ₹100 each.
  - **A backdated write-back** is corrected as in question 33, the other way: Dr Cost of goods sold, Cr Stock, for the share of units sold since, which left at the written-down value.
  - **Accounting basis:** Ind AS 2 para 33 limits a reversal to the amount of the original write-down, and para 34 recognises it as a reduction in the amount of inventories recognised as an expense in the period of the reversal. AS 2 has no explicit paragraph on reversals; we follow the same practice.
- *Questions:*
  - For a company under AS 2, is following Ind AS 2 paras 33 and 34 right?
  - Is this limit, worked out under weighted average, right?

**32. No ITC reversal for a write-down in value** (confirm)

- *As built:* a write-off of damaged, lost or stolen goods is flagged for possible ITC reversal under s.17(5)(h). A write-down to NRV isn't, because the goods are still held and will be sold.
- *Question:* Is it right that s.17(5)(h) doesn't apply to a write-down in value?

**33. A backdated write-down** (confirm)

- *As built:* the write-down is dated the day chosen, for the quantity held that day.
  - **The correction:** if some of those units have been sold since, they went out at their old cost, so the same run posts a second WD voucher, dated the day it is posted: Dr Stock, Cr Cost of goods sold, for the sold units' share of the write-down. Under weighted average, each sale since took its quantity ÷ the quantity then held of what was left.
  - **For example:** 10 pieces costing ₹100 each, with NRV ₹68.57, are written down by ₹314.30 on 20 Dec. If 4 were sold on 22 Dec, ₹125.72 comes back to Stock from Cost of goods sold, dated the day the run is posted. The 6 left are then valued at ₹68.57 each.
  - **With purchases since the day:** 10 written down by ₹314.30, then 10 bought, then 15 sold. Three quarters of the write-down left with the 15, so ₹235.73 comes back. The 5 left are worth ₹421.43, as if the write-down had been posted on its day. (The first version counted only units held then and now, and brought back ₹157.15; it was corrected before any real shop used it.)
- *Questions:*
  - Is this correction right, and is dating it the day the run is posted acceptable?
  - Should a backdated run instead be refused once stock has been bought since its day?

**34. Income tax (ICDS II)** (open)

- *As built:* the books use the write-down and write-back as above. ICDS II also values inventory at the lower of cost and NRV.
- *Questions:*
  - Does the computation of income need any adjustment for these entries, including a write-back?
  - Does the method of estimating NRV (questions 29 and 30) meet ICDS II?
