# Sample receipts for review

These are the three documents our billing counter prints on 80 mm thermal paper. They come from the counter's receipt preview, with the test business on our staging system and a test GSTIN (23ZZZCQ9999Z1Z0, Madhya Pradesh). The software works out the figures exactly as shown.

The counter chooses the document from the items on the bill:

- every item taxable: **Tax invoice** (CGST Rule 46);
- every item exempt, nil-rated or non-GST: **Bill of supply** (Rule 49);
- both kinds, for a buyer who isn't registered: **Invoice-cum-bill of supply** (Rule 46A).

The prices include GST. Tax is worked out per line, and each tax is rounded to the paisa. The bill total is rounded to the rupee, with any difference shown as "Round off". The shirt's rate is 5% because it costs up to ₹2,500 a piece; above that, the rate would be 18%.

Each counter numbers its documents consecutively within the financial year, in the format counter code / year / sequence. For example, the first invoice at the counter coded WEB1 in 2026-27 is WEB1/2627/00001 (15 characters; Rule 46(b) allows 16). Credit notes have their own series, for example WEB1/R2627/0001. Numbers are given when a bill is saved. The samples show the numbers the three bills would get if they were the counter's first three of the year.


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
Bill no.         WEB1/2627/00002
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
Invoice no.      WEB1/2627/00003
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

Rule 46(f) requires the buyer's name and address, the delivery address, and the state with its code on a bill to an unregistered buyer when the value is ₹50,000 or more. The counter can't record a customer yet. We plan for the next step to require these details on such bills, and to refuse to save the bill without them.

## What we'd like you to check

1. Do the three documents carry every particular Rules 46, 46A and 49 require for a sale to a buyer who isn't registered?
2. Is the choice of document right: a tax invoice, a bill of supply or an invoice-cum-bill of supply, by the items on the bill?
3. May bills of supply share the tax invoice series, as in the samples (00001, 00002, 00003), or do they need their own series per counter?
4. For a GST-registered buyer, we plan to refuse a bill that mixes taxable and exempt items and ask the cashier to bill the exempt items separately. Is that acceptable for now?
5. Bills to registered buyers come next. They will print the buyer's name, address and GSTIN, and refuse a line without an HSN code (4 digits up to ₹5 crore turnover, 6 above). Is anything else needed on a B2B bill at the counter?
6. A thermal receipt carries "Authorised signatory" with no signature. Is that acceptable for a counter bill?
7. For a bill of ₹50,000 or more to an unregistered buyer, is it right to require the buyer's name, address, delivery address and state, and to refuse to save the bill without them (Rule 46(f))? Is the ₹50,000 threshold the taxable value or the invoice value?
