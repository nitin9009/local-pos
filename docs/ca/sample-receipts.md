# Sample receipts for review

These are the three documents our billing counter prints on 80 mm thermal paper. They come from the counter's receipt preview, with the test business on our staging system and a test GSTIN (23ZZZCQ9999Z1Z0, Madhya Pradesh). The software works out the figures exactly as shown.

The counter chooses the document from the items on the bill:

- every item taxable: **Tax invoice** (CGST Rule 46);
- every item exempt, nil-rated or non-GST: **Bill of supply** (Rule 49);
- both kinds, for a buyer who isn't registered: **Invoice-cum-bill of supply** (Rule 46A).

The prices include GST. Tax is worked out per line, and each tax is rounded to the paisa. The bill total is rounded to the rupee, with any difference shown as "Round off". The shirt's rate is 5% because it costs up to ₹2,500 a piece; above that, the rate would be 18%.

Each counter numbers its documents consecutively within the financial year, in the format counter code / year / sequence. For example, the first invoice at the counter coded WEB1 in 2026-27 is WEB1/2627/00001 (15 characters; Rule 46(b) allows 16). Bills of supply have their own series per counter, for example WEB1/B2627/0001 (15 characters). Invoice-cum-bills of supply use the tax invoice series. Credit notes have their own series, for example WEB1/R2627/0001. Numbers are given when a bill is saved. The samples show the numbers the three bills would get if they were the counter's first bills of the year.


## 1. Tax invoice: one shirt at ₹799, GST 5%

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

## 2. Bill of supply: 1 kg of toor dal at ₹140, exempt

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

## 3. Invoice-cum-bill of supply: the shirt and the dal on one bill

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

## Bills of ₹50,000 or more to unregistered buyers

Rule 46(f) requires the buyer's name and address, the delivery address, and the state with its code on a bill to an unregistered buyer when the taxable value is ₹50,000 or more. The counter asks for these details when the bill's total including tax is ₹50,000 or more, and refuses to save the bill without them. The total including tax is never lower than the taxable value, so no bill the rule covers is missed. The state starts blank: the cashier chooses it.

The place of supply for such a bill follows the state recorded on it (question 8). For example, 63 shirts at ₹799 including 5% GST (₹50,337) for a buyer whose recorded state is Maharashtra (27), from our Madhya Pradesh shop: the taxable value is ₹47,940 and IGST is ₹2,397.

## Credit notes

A return is a credit note against the original bill (CGST s.34(1), Rule 53(1A)), numbered in the counter's credit note series (WEB1/R2627/0001). It carries the bill's own tax rates, place of supply and rounding, and refunds each line's share of what was charged for it. A credit note dated after 30 November following the bill's financial year, or after that year's annual return was filed if earlier, doesn't reduce GST (s.34(2)): it is a financial credit note, marked "GST can't be reduced", and left out of GSTR-1.

## What we'd like you to check

Questions 1, 2, 9, 12, 13 and 14 are open. For questions 3 to 8, 10 and 11 we have working answers, which we are building on. Please confirm them or correct them before any real shop bills.

1. Do the three documents carry every particular Rules 46, 46A and 49 require for a sale to a buyer who isn't registered?
2. Is the choice of document right: a tax invoice, a bill of supply or an invoice-cum-bill of supply, by the items on the bill?
3. **Series.** Bills of supply have their own series per counter (WEB1/B2627/0001, as in the samples). Invoice-cum-bills of supply use the tax invoice series.
4. **Registered buyers' mixed bills.** For a GST-registered buyer, a bill that mixes taxable and exempt items is refused, and the cashier bills the exempt items separately.
5. **B2B bills.** They print the buyer's name, address and GSTIN; the place of supply with the state's name and code; and an HSN code on every line (4 digits up to ₹5 crore turnover, 6 above), refusing a line without one. E-way bills for delivered goods over ₹50,000 are not handled by the counter.
6. **Signature.** A "Signatory name" setting prints the name under "Authorised signatory". For B2B bills, the counter offers an A4 copy to sign.
7. **Rule 46(f).** The buyer's name, address, delivery address and state are required when the bill's total including tax is ₹50,000 or more, as above.
8. **Place of supply for a buyer who isn't registered** (provisional; please confirm). We follow section 10(1)(ca) of the IGST Act, in force from 1 October 2023. For a supply to anyone who isn't registered, the place of supply is the location in the address recorded on the invoice. Its Explanation, and CBIC Circular 209/3/2024-GST, treat recording the buyer's state as recording the address. So:
   - when the cashier records the buyer's state on the bill (Rule 46(f)), the place of supply is that state, with IGST if it is another state;
   - for a customer chosen from our customers list who isn't registered, it is the state recorded for them;
   - for a walk-in customer with no address recorded, it is the shop's state.
9. **A registered buyer from another state at the counter** (open). We take the place of supply as the buyer's state and charge IGST. When such a buyer takes the goods away from the counter themselves, does section 10(1)(a) make it the shop's state instead, with CGST and SGST?
10. **A return against a bill of supply** (provisional; please confirm). A bill of supply carries no tax, so its return has none to reduce. We issue it in the same credit note series, titled "Credit note", with the line "No GST: against bill of supply <number>.", and leave it out of GSTR-1's credit note data, as for a financial credit note. Is a credit note the right document, or should it be a separate document such as a refund voucher?
11. **A registered buyer's ITC reversal** (provisional; please confirm). Since 1 October 2025 (Finance Act 2025, Notification 16/2025-Central Tax), the proviso to s.34(2) lets us reduce output tax on a credit note to a registered buyer only once the buyer has reversed the matching input tax credit. We still post the tax reduction in our books when the credit note is issued, and mark the note as awaiting the buyer's reversal, for the GSTR-1 and GSTR-3B data. Matching it against the buyer's action on the portal (IMS) comes later. Is posting the reduction at once right, or should it wait in a separate account until the buyer reverses the credit?
12. **Cash limits under the Income-tax Act, 2025** (open). The counter applies two limits from the Income-tax Act, 1961, cited by their old section numbers:
    - **s.269ST** (penalty under s.271DA, equal to the amount): no cash of ₹2,00,000 or more from one person in a day, for one transaction, or for one event. The counter refuses cash of ₹2,00,000 or more on one bill, including the cash part of a split payment, and on the balance a customer pays in an exchange. It doesn't yet add up one customer's bills on the same day.
    - **s.40A(3)**: a business expense paid in cash above ₹10,000 to one person in a day is disallowed. A petty expense paid from the drawer above ₹10,000 shows a warning and needs a second tick; it is never refused.

    Which sections of the Income-tax Act, 2025 correspond to these, and from what date do they apply? Sources we found disagree. Are the limits and the wording above still right under the new Act?
13. **Marking the original and copies (Rule 48)** (open). A tax invoice or an invoice-cum-bill of supply printed when it is saved at the counter is marked "Original for recipient", on the thermal receipt and on the A4 or A5 copy printed at the same sale. A copy printed later from the back office is marked "Duplicate for transporter" (A4 or A5 only), "Triplicate for supplier" or "Copy", with "Reprint · printed" and the time. A bill of supply and a credit note are marked "Copy" when printed again, and carry no marking when first printed.
    - May the thermal receipt and the A4 copy printed at the same sale both say "Original for recipient"?
    - Is a "Copy" acceptable for a buyer's input tax credit when the original is lost?
14. **Tax charged at an old rate by a counter that was offline** (open). A counter that bills offline uses the tax rates it last received. If a rate went up while it was offline, the bill it printed charges less tax than due on its date. We post such a bill exactly as printed, since the customer already holds it, and flag it for review with both the printed and the correct figures (ADR 0044). How should the shop correct the tax it undercharged: a debit note to the buyer (s.34(3)) for the difference, or paying the difference itself without recovering it? Does the answer change for a buyer who isn't registered?
