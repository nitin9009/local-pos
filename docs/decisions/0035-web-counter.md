# 0035. A web counter, online only, in the back office

- Status: Accepted
- Date: 2026-12-22
- Deciders: Nitin (product owner)
- Relates to: architecture.md §8 (offline sync), §14 (Phase 2), TDR-6, NFR-1, NFR-2, NFR-6, NFR-8; ADRs 0017, 0019, 0022, 0023, 0024, 0025, 0026, 0030, 0031 (amendment of 22 Dec 2026), 0032

## Context

Phase 2 ships the Tauri counter, which bills offline (NFR-1). It can't start until the hardware for the C0 spike is here, and until then billing can't be tested at all. Most of the server work (sales invoices, posting, returns) is done before that.

A counter page in the existing Laravel and Inertia app can use that server work as soon as it exists. That page can't bill offline, so it doesn't replace the Tauri app. Its billing screen is the same one the Tauri app needs. Nitin asked for it on 22 Dec 2026, in the order and with the rules below.

## Decision

### 1. Scope

- **The web counter is a page at `/counter`** in the back office. It works only online.
- **The Tauri app stays the offline counter,** and NFR-1 is proved on it alone. Nothing in `docs/architecture.md` changes. This adds a second, online way to make the same bills.
- **Order:** W1 (the screen and the header button) and W2 (save, print, returns) come right after S3 and S4, and before A1. Billing can then be tested on staging while the hardware for C0 is arranged.

### 2. One billing screen, shared

- **The billing screen is built as shared components in `packages/ui`:** scan or search, quantity, packs, discounts within the role's limit, payment, and the receipt preview.
- **The TypeScript price and tax calculator runs from the shared fixtures** (`tests/Fixtures/price-rules.json`, and S1's tax fixtures), as the server's does.
- **A4 reuses these components in the Tauri app** instead of building its own.

### 3. Numbers come from the server

- **Each web counter is a registered counter** (a `counters` row, ADR 0022), with its own series per company and financial year, like a device counter's.
- **The server issues the number** with `DocumentNumbering::issue()`, inside the transaction that saves the bill. There are no device-issued numbers here; S2's `record()` is for device counters only.
- **A counter's series has one issuer.** A counter is either a web counter or has devices, never both, so two issuers can't collide. W1 settles how a counter is marked.

### 4. Saving

- **The bill goes in a POST to a sales endpoint.** It is saved and posted through S3 (S4 for returns and exchanges) in one transaction.
- **The browser makes the invoice's UUID** (UUIDv7, as every device makes its records' keys). It is the idempotency key:
  - a double-click or a retry with the same UUID returns the first invoice and its number;
  - the same UUID with different content is refused, as the Posting Service does.
- **If the network fails, nothing is saved.** The cart stays on screen, with a clear message in Hindi or English.
- **An unsaved bill is never printed.** The receipt is printed only from a saved invoice, after the server has answered with its number.
- **The same rules as every bill apply:**
  - a bill dated in a locked period posts on the first open day, reported late and flagged (ADR 0031);
  - a B2B bill is refused for a business that e-invoicing applies to (ADR 0026), until Phase 5;
  - payment modes and the amount-filled UPI QR are as the Phase 2 plan decides.

### 5. Printing

- **There are 80 mm and 58 mm receipt views.** They are sized with CSS `@page`, carry the Rule 46 particulars, and use the thermal receipt's layout. They print through the browser and the Windows printer driver.
- **A4 and A5 come from S8's PDF.** Replaced on 22 Dec 2026 by §12: pages the browser prints, made in W2a, which S8 reprints.
- **The deploy runbook will document** Chrome's `--kiosk-printing` for silent printing, and the driver's option to open the cash drawer.
- **No QZ Tray or other print agent.** Nothing is installed on the shop's PC.
- **The receipt page has no inline script.** Printing starts from a bundled script, so the CSP stays as it is.

### 6. Who sees it, and the header button

- **A "POS counter" button sits in the header, just before the notification bell.** It shows only to users who hold `sales.bill` at a branch or counter (a role at the business or company counts for its branches). On narrow screens it shows only its icon, with a translated `aria-label`.
- **`/counter` opens in a full-screen layout without the sidebar.**
  - A branch and counter picker appears when the user may bill at more than one.
  - "Back to back office" shows to users who have other rights.
- **A user whose only right is billing (a Cashier) lands on `/counter` after sign-in.**
- **The route is behind `can:`,** checked at the branch or counter concerned. The picker lists only the user's own scopes.
- **Tests cover** who sees the button, and a 403 on `/counter` without the right.
- **Sign-in is the user's own account and password** (with two-factor where it applies, ADR 0017), not a PIN. PINs stay on registered devices (ADR 0023).
- **Support never bills.** W1 adds `sales.*` to the permissions that boot refuses in `support.write_permissions`.

### 7. Keyboard

- **One key map, in `packages/ui`, is shared with the Tauri app.** It avoids keys the browser keeps: Ctrl+W, Ctrl+T, Ctrl+N, F5 and F12.
- **A sale must work with keyboard and scanner only, in the browser:** the NFR-8 checks, with axe.

### 8. What W1 settles (amendment of 22 Dec 2026)

Nitin approved these on 22 Dec 2026. W1 was built ahead of S3, so it shows the bill and saves nothing.

**How a counter is marked (§3).**

- `counters.kind` is `device` or `web`: NOT NULL, default `device`, with a CHECK. Existing counters are device counters.
- The kind is chosen when the counter is created (`CounterService::create`), shown on the Devices page, and never changes. The form says so: to switch, create a new counter with a new code and archive the old one.
- A web counter never gets a sign-up code or an approved device (`DeviceEnrolments`, `DeviceService` refuse it). A device counter is never offered at `/counter`, and its preview is refused.

**Totals come from the server, for now (§2).**

- The screen asks `POST /counter/preview` for the bill's figures. It runs S1's `InvoiceBuilder` with the user's discount limit at that counter, dated today in India, and saves nothing. A refusal comes back by field, as a save's would (`lines.0.discount`, `bill_discount`, …).
- A scanned line shows at once. The totals say "Updating…" until the answer for the latest change arrives. Each request carries a sequence number, echoed back, and an answer for an older one is ignored.
- **The TypeScript calculator and its fixture parity move to A4,** where the counter has no server to ask. Until then the web counter can't disagree with the server, because the server works out every figure.
- W1 has no customer on the bill. W2 adds a basic picker (by phone or GSTIN), because B2B bills need the buyer's GSTIN; full customer capture at billing stays in A8.

**Who sees it (§6).**

- The button and the page need `sales.bill` covering the counter (the Gate and role coverage, `App\Counter\WebCounters`). This differs from a PIN session, which needs an explicit counter role (ADR 0023): a back-office user signs in with their own account.
- "A user whose only right is billing" is one who holds nothing outside `CounterAccess::PERMISSIONS`. `/dashboard` sends them to `/counter`, and the page shows no way back to the back office.
- Support never bills: `sales.` joins the prefixes that `support.write_permissions` may never hold.
- JSON calls from the page carry the XSRF cookie. A signed-out or expired session reloads the page, which leads to sign-in. W2 keeps the bill on screen when that happens and the cashier signs back in.

**The key map (§7).** It also avoids F1, F3, F6, F7, F10, F11, Alt, and Ctrl+F, Ctrl+L and Ctrl+H, which browsers keep.

| Key | Action |
| --- | --- |
| F2 | Scan or search |
| Enter, in the scan box | Add a barcode or SKU; else list name matches |
| `3*` before a scan | Add 3 |
| ↑ / ↓ | Move through matches, or through the lines |
| F4 / Shift+F4 | Quantity / unit or pack |
| F8 / Shift+F8 | Line discount / bill discount |
| Delete | Remove the line, after asking; only in the list of lines, never in the scan box |
| F9 | Payment, then the receipt |
| Esc | Close a panel, back to the scan box |
| Shift+F2 / Shift+F9 | Hold / recall a bill: reserved now, built in A4 |
| Shift+F12 | Take a return, also from the button "Take a return (Shift+F12)", for those with `sales.return` (W2b-1, ADR 0041 amendment of 23 Dec 2026). On the return screen, F2 or Shift+F12 goes to the bill's number and F9 to the refund |

Ctrl, Alt and Meta combinations never act, so the browser's own keys pass through.

**The receipt (§5).**

- W1 shows a preview in the full Rule 46 layout that the thermal receipt will use, so the CA can review a sample before W2: name, legal name, address and GSTIN; "Invoice no.: given when saved"; date; place of supply; reverse charge; HSN, quantity with UQC, rate, value, discount and taxable value per line; CGST and SGST (or UTGST) or IGST, cess, round-off and total; tax by rate; and "Authorised signatory".
- The supplier's address is a new setting, `business.address` ("Address printed on bills"), at the company or the branch.

**Shared code.**

- `packages/ui` holds the billing screen, the key map, the receipt preview, and money and quantity formatting (`@/lib/money` and `@/lib/quantity` re-export them).
- Shared components translate through a context (`UiTextProvider`). The app passes its own `t` and `tc`, and `TranslationsTest` scans `packages/ui` too.

### 9. After the staging tests (amendment of 22 Dec 2026)

Nitin tested W1 on staging as Admin and as the Cashier. These follow from that.

**A business without a GSTIN doesn't bill, for now.**

- An unregistered business can't charge GST or issue a tax invoice. `/counter` shows why instead of the billing screen, with a link to the business profile for those who may change it (`settings.manage`). `POST /counter/preview` refuses with the same reason.
- **Open, for later:** support unregistered shops with bills that carry no tax (a bill of supply with no GST, or a plain cash memo), and post them without output tax. That needs the CA's view on the format and on posting. It is decided before a pilot shop without a GSTIN goes live.

**The document is named by its lines (CGST Rules 46, 46A and 49).**

- `App\Sales\DocumentKind` names it from each line's tax rate kind:
  - every line taxable: a tax invoice;
  - every line exempt, nil-rated or non-GST: a bill of supply;
  - both: an invoice-cum-bill of supply.
- It is pure, with its cases in `tests/Fixtures/document-kind.json`, which the counter app reads too. A taxable rate at 0% is still taxable.
- The preview carries `document_kind`, each line's `tax_kind`, and tax by rate kept apart by kind. The receipt prints the title and the supplier's GSTIN right under the name. A bill of supply leaves out the taxable value, the taxes, the tax-by-rate table, the place of supply and reverse charge, and says "Bill no.".
- **For W2:** Rule 46A is for buyers who aren't registered. When W2 adds the buyer, a registered buyer's mixed bill needs its own decision (a tax invoice and a bill of supply, or one document).

**The first page after sign-in.**

- Sign-in returns to the page last asked for, which may be one the user can't open now. `LandAfterSignIn` checks the first page after sign-in:
  - a user who holds only the counter's rights always lands on `/counter`;
  - anyone else whose remembered page answers 403 goes to the dashboard instead.

**On screen and on the receipt.**

- "1 pc", not "1 pcs": the unit's symbol for exactly one, in English and Hindi (`DefaultMasters::shownPerSymbol`), on the lines and the receipt.
- A round-off below zero shows as "−₹0.30", like a discount.
- While a change is worked out or refused, the last good figures stay on screen, dimmed, marked "updating…". A line not yet worked out says "updating…".

### 10. After the second staging tests (amendment of 22 Dec 2026)

Nitin retested on staging with the test GSTIN. These follow from that.

**The taxable value is only what GST is charged on.**

- A shirt at ₹799 (5%) and dal at ₹140 (exempt) showed "Taxable value ₹900.96". It is now ₹760.96, with "Exempt ₹140" on its own line.
- `InvoiceMath` keeps each line's tax kind (taxable, exempt, nil-rated or non-GST). The bill's taxable value counts taxable lines only, and the exempt, nil-rated and non-GST values are totalled apart. A line without GST can carry no rate or cess. The cases are in `tests/Fixtures/invoice-tax.json`.
- `sales_invoices` stores the three values (`exempt_paise`, `nil_rated_paise`, `non_gst_paise`), and its total check counts them. Each line stores its `tax_kind`, so it keeps what it was billed as. GSTR-1 (Table 8) reads the same split.
- The preview, the totals panel and the receipt show the taxable value, then each of exempt, nil-rated and non-GST where there is one. A bill with nothing taxable shows no taxable value.

**A refused bill isn't paid for.**

- While a line or the bill is refused, F9 refuses at once: "Correct the bill first: see what needs attention." The payment panel doesn't open.
- **For W2:** the save refuses on the server whatever the preview refuses. The screen's refusal is only a convenience.
- While a line is refused, nothing updates until it is fixed. The total says "Last good total: fix the line to update", not "updating…". The lines keep their last good tax, dimmed.

**The business profile is in Settings.**

- `/setup` says everything can be changed in Settings too. Settings now has a Business profile section: name, legal name, state, GSTIN, and the address printed on bills.
- It saves through `CompanyService::update` (`companies.manage` at the company) and `SettingsService` (`business.address`), in one transaction, each part audited. The company's refusals come by field. A save with nothing changed writes and audits nothing.
- At a company's level the address shows in the profile, not in the list again; a branch still overrides it in the list. For the whole business, the section shows the main company.
- The counter's link for a business without a GSTIN goes there.

**A registered buyer's mixed bill (settles the §9 note for W2).**

- When W2 adds the buyer, a GST-registered buyer's bill with both taxable and exempt (or nil-rated, or non-GST) lines is refused: "For a GST-registered buyer, bill exempt items separately." Rule 46A's invoice-cum-bill of supply is for buyers who aren't registered.
- Splitting such a bill into a tax invoice and a bill of supply waits for a pilot shop that needs it.
- **For the CA:** may bills of supply share the tax invoice series, or do they need their own series per counter? Until the CA answers, a web counter numbers every document from its one series. (Answered provisionally in §11.)

### 11. The CA questions' provisional answers (amendment of 22 Dec 2026)

Nitin answered the sample receipts' questions 3 to 7 (`docs/ca/sample-receipts.md`) on 22 Dec 2026. The answers are **provisional, pending CA confirmation before any real shop bills**: they are his, not yet signed by a practising CA. Questions 1 and 2 (the particulars, and the choice of document) have no answer yet.

**Bills of supply have their own series per counter (question 3).**

- A new setting, `billing.bill_of_supply_series_format`, default `{CTR}/B{FY}/{SEQ:4}` (for example `WEB1/B2627/0001`, 15 characters; 16 with a 5-character counter code). A bill of supply is numbered from it; a tax invoice and an invoice-cum-bill of supply use the tax invoice series (`billing.series_format`).
- `SeriesCheck` treats it like the other two formats: every possible number at most 16 characters with the company's longest codes, unique per year across the company's counters, and no prefix overlapping another document's series. `document_series` gets a bill of supply kind, `issue()` for web counters and `record()` for device counters (ADR 0037), with the same Rule 46 checks in the database.
- **Four digits, like the credit notes'** (Nitin, 22 Dec 2026). With five, a counter code of 5 characters (the most allowed) would make 17 characters (`ABCDE/B2627/00001`), which `SeriesCheck` refuses. Four digits allow 9,999 bills of supply per counter a year; a busier counter's company sets a longer format with shorter counter codes.
- This replaces §10's "a web counter numbers every document from its one series". Built before W2a saves a bill: the series also takes a counter device's bills of supply (pushed with the kind `bill_of_supply`), and a replaced PC's handover asks for its last bill of supply number.

**A registered buyer's mixed bill is refused (question 4).** §10 stands.

**B2B bills (question 5).** A bill to a registered buyer prints the buyer's name, address and GSTIN; the place of supply with the state's name and code; and an HSN code on every line (4 digits up to ₹5 crore aggregate turnover, 6 above), refusing a line without one. W2 builds it. **E-way bills for delivered goods over ₹50,000 are out of scope** for the counter.

**The signatory (question 6).** A new setting, "Signatory name", printed under "Authorised signatory" on every receipt and A4 or A5 copy; left blank, the line is left out. After a B2B bill is saved, the counter offers an A4 copy to sign (the browser-printed A4 page below). *Built before W2a (22 Dec 2026): `business.signatory_name`, on each company's business profile, a branch overriding it; W1's preview prints it.*

**Rule 46(f) (question 7).** W2 requires the buyer's name, address, delivery address, and state with its code when the bill's **total including tax** is ₹50,000 or more, for an unregistered buyer. The rule's wording is on the taxable value; the total including tax is never lower, so this never misses a bill the rule covers. The save refuses without them.

### 12. W2a's prints and the UPI QR (Nitin, 22 Dec 2026)

- **A4 and A5 copies are pages printed by the browser,** not PDFs made on the server. They use the self-hosted fonts and a CSS `@page` size, and the cashier prints them or saves them as PDF from the print dialog. No PDF library is added: the common PHP ones don't shape Hindi text. S8 reprints from the same pages.
- **A PDF made on the server**, to send a bill by email or WhatsApp, is a decision for Phase 3 or later.
- **The 80 mm and 58 mm receipts** both stay in W2a, as CSS page sizes of one receipt layout.
- **The UPI QR** carries the shop's UPI ID (a new setting), its name and the bill's amount, as a standard UPI link (architecture §11, \[R46\]). The server draws it as SVG with `bacon/bacon-qr-code`, already installed with Fortify and added as a pinned direct dependency in W2a (ADR 0008 amendment of 22 Dec 2026). With no gateway yet (PAY-01, Phase 3), the cashier confirms the money arrived: "Check the money has arrived in your UPI app. Never accept a screenshot."
- **The Tauri counter** draws its QR offline, so it needs its own QR generator. C0 names it in its package list.

### 13. W2a in two parts, and the buyer on a large bill (Nitin, 22 Dec 2026)

- **Two PRs.**
  - W2a-1: saving, numbering, posting, payments with the UPI QR, the 80 mm and 58 mm receipts, keeping the bill across a session expiry, and the server's refusals.
  - W2a-2: the customer picker, the B2B rules, Rule 46(f) and the A4 and A5 copies.
- **Rule 46(f)'s buyer details are typed on the bill:** name, address, delivery address and state code. They are saved on the invoice only, never as a customer: new nullable `delivery_address` and `buyer_state_code` columns, an expand-only migration in W2a-2.
  - The place of supply stays the shop's state, because the goods are handed over at the counter, and the form says so.
  - Delivery to another state (place of supply the delivery state, IGST) is out of scope.
  - These details are never kept in the tab's session storage.
- **HSN length** follows aggregate turnover from the latest turnover declaration (E-invoicing). With no declaration, B2B lines need 4 digits, and the business profile shows "Declare your turnover so the right HSN length applies". Above ₹5 crore, every line needs 6 digits, B2B and B2C.

*W2a-1 as built:*

- **Saving.** `POST /counter/invoices` (`sales.bill` at the counter, through `WebCounters`) goes through `App\Counter\WebCounterSales`, in one transaction:
  - `InvoiceBuilder` builds the bill;
  - the payments are checked before a number is issued;
  - `DocumentNumbering::issue()` numbers it in its document's series;
  - `InvoiceStore` saves it and `postSale` posts it.

  A refusal saves nothing and uses no number.
- **The bill's UUID.** The browser makes a UUIDv7 when the bill starts. A retry, a double-click or a save whose answer was lost returns the first invoice, with its number. The same UUID from another user or counter is refused.
- **The receipt** comes from the stored invoice (`App\Counter\ReceiptBill`), never worked out again, and prints at once through the browser.
  - The print shows only the receipt, with no page margin (`@page { margin: 0 }`), at the receipt's own 80 mm or 58 mm width.
  - The printer driver's paper is set to the roll's width (deploy runbook). A CSS `@page` size can't leave a roll's length open, so the width comes from the receipt and the length from the driver.
  - A save that fails prints nothing and keeps the bill on screen.
- **Payments.** One mode, or a split that must come to the total. Cash takes the amount handed over and shows the change. Credit waits for W2a-2's customer picker; the server refuses it without a customer anyway.
- **UPI.** The QR comes from `GET /counter/upi-qr`, as an SVG image from the `billing.upi_id` setting (company, branch or counter). With no UPI ID set, UPI is taken without a QR. Either way the save needs the "UPI payment received" tick.
- **Session expiry.** The open bill (items, quantities, discounts and its UUID) is kept in the tab's session storage, per user and counter. It is cleared once the bill is saved.
### 14. W2a-2 as built (23 Dec 2026)

- **The customer picker.** "Choose a customer" on the billing screen finds an active customer by a 10-digit phone number or a GSTIN, both with `=` (`GET /counter/customers`, `can:sales.bill`, the counter checked like every counter request, 60 a minute), at most 10, newest first. A name is refused: `ILIKE` would scan the whole tenant's rows under row-level security, and the cashier has the customer at the counter. The phone is masked for roles without `parties.manage`. Creating a customer stays in A8 and the back office. It has no function key: every free key is one the browser keeps, so it is a button reached by Tab. The chosen customer is never kept in the tab's session storage.
- **Place of supply** (replaced by §15 for a buyer who isn't registered). A chosen customer's bill keeps the existing rule (ADR 0029, ADR 0036): the place of supply is the customer's state, with IGST for another state. A bill with no customer, or with buyer details typed for Rule 46(f), is at the shop's state (§13). *For the CA:* section 10(1)(a) of the IGST Act puts the place of supply where the goods' movement ends; for goods handed over at the counter to a buyer from another state who carries them away, the shop's state may be the answer. Until the CA confirms it, the existing rule stands.
- **Credit.** Offered only with a customer. The web counter refuses a credit payment that takes the customer over their credit limit, naming what is left ("₹50 is left. Take the rest by another mode."), from their balance on the Customers account. Credit days wait for bill-wise allocation. Posting still never refuses (ADR 0040 §3): two credit bills saved at once may both pass, and the second is flagged `over_credit_limit`.
- **HSN length** (`App\Sales\HsnRule`, checked in `InvoiceBuilder`, so the preview and the save agree). The turnover is the latest declaration for a financial year before the bill's own (`EInvoicing::turnoverBefore`). Above ₹5 crore, every line needs at least 6 digits; otherwise a registered buyer's lines need at least 4; a consumer's bill needs none. The refusal names the line and says to set the code on the item.
- **A registered buyer's mixed bill** is refused: "For a GST-registered buyer, bill exempt items separately."
- **Rule 46(f)** (`InvoiceBuilder::requireBuyerDetails`) is checked at the save only, once the payment panel has shown the fields: for a buyer without a GSTIN, a total including tax of ₹50,000 or more needs the name, address, delivery address and state. The state is chosen from the list, defaulting to the shop's. The fields' refusals show under each field in the panel.
- **The receipt and the copies.** A bill with a buyer prints the buyer's name, GSTIN, address, delivery address and state. After saving, "Print an A4 copy" and "Print an A5 copy" print `InvoicePage` (`packages/ui`) through the browser at its `@page` size, with every Rule 46 particular, the tax by rate (CGST and SGST at half the rate each, or IGST) and the signatory. For a registered buyer the A4 copy comes first, with "A bill to a GST-registered buyer: print an A4 copy for them to sign."
- **After W2a-1's staging test.** Tab into a restored bill's list chooses its last line, so Delete, F4 and F8 act at once. A sale voucher's lines on Sales show their split (rate or kind, B2B or B2C, and the place of supply), and the voucher's narration names the counter and the payments ("Web counter 1 · Cash ₹439, UPI ₹500"), in the language of the user who saved it.
### 15. After W2a-2's staging test (Nitin, 23 Dec 2026)

- **Place of supply for a buyer who isn't registered** (provisional, CA to confirm: `docs/ca/sample-receipts.md`, question 8). IGST Act s.10(1)(ca), in force from 1 Oct 2023, overrides s.10(1)(a) and (c) for a supply to anyone not registered. The place of supply is the location in the address recorded on the invoice, and its Explanation counts recording the state as recording the address (CBIC Circular 209/3/2024-GST). This replaces §13's "the place of supply stays the shop's state" and §14's bullet on it. `InvoiceBuilder` decides it, so the preview and the save agree:
  - a registered buyer: their state, IGST if it is another state (unchanged; whether s.10(1)(a) makes it the shop's state for goods carried away is open, question 9);
  - otherwise, the buyer's state typed for Rule 46(f);
  - else a chosen customer's recorded state (ADR 0029, ADR 0036);
  - else, for a walk-in with no address, the shop's state.

  The preview carries the buyer's state alone, so the payment panel shows the place of supply and the tax as the state changes. A typed state is one a company may have: not legacy, and not Foreign Country (96).
- **The buyer's state starts blank** ("Choose the buyer's state"), never the shop's. Left blank on a walk-in's bill of ₹50,000 or more, the save refuses it under the field. With a chosen customer, blank means the state recorded for them.
- **The A5 copy fits its 132 mm.** The lines table is laid out fixed at the page's width, with set column widths (`A5_COLUMNS`) and the description taking the rest. Value and Discount show only when a line has a discount; the taxable value always shows. Text is 9 px, words wrap anywhere, and an amount breaks only after a comma. The unit prints without the UQC (Rule 46(g) asks for one or the other), and the GST column shows the rate alone. Measured in Chrome at 132 mm, three-line bills with and without a discount fit (498.9 px), with no figure up to ₹99,999.99 wrapping. Larger figures wrap inside their cell. The A4 copy is unchanged.
- **"Clear the bill"** empties an open bill after "Clear this bill?": its lines, customer, buyer's state and payment. The next bill gets a new UUID, and nothing is saved or printed. It has a button, and Shift+Delete in the list of lines; in a text box Windows keeps Shift+Delete for cut.
- **Credit.** With no credit left, the refusal reads "<name> has no credit left (limit ₹1,000). Take the payment by another mode." With a customer chosen where Credit isn't a payment mode (Settings → Payment modes accepted), the payment panel says "Credit isn't turned on for this counter."
- **A sale flagged `over_credit_limit`** (a counter's bill, or two web bills saved at once) sends a notice (`sales.over_credit_limit`) with the bill's number and the amount over. It goes to members holding `sales.approve` through a role covering the bill's branch: the Admins, and that branch's Managers. The catalogue has no `sales.manage`; `sales.approve` ("Approve discounts, returns and voids beyond a cashier's limits") is the nearest. The notice stores the customer's ID, never their name; the Notices page looks the name up when shown, so an anonymised customer stays anonymised.
- **Copy.**
  - The party form's credit hint now reads "Billing checks the credit limit. Credit days are checked from a later update."
  - A line in a refused bill shows its reason, never a stuck "updating…".
  - The customer's Remove button is named "Remove the customer".
  - The buyer's refusals use ’ in English, as the Hindi keys do.

### 16. The counter's calculators pulled ahead (Nitin, 24 Dec 2026)

§8 moved the TypeScript calculator to A4. With the server track done and C0 waiting for the hardware, it comes first as **A4a**, without any UI:

- **What.** `packages/ui/src/calc` ports `InvoiceMath`, `ReturnMath`, `PriceResolver`, `DocumentKind`, `CreditNoteCutoff` and the choice `TaxRates::on` makes in SQL (`versionOn`). They are pure, like the server's, and work in bigint, so a product beyond 2^53 stays exact. Where the server's 64-bit arithmetic would overflow, they answer as it does.
- **One fixture set.** The cases stay in `server/tests/Fixtures`, and Vitest reads those same files (`resources/js/test/calc/calculators.test.ts`). CI runs both suites on any change outside `docs/`, so a rule changed on one side alone fails the other's. `SharedFixturesTest` lists the shared files and fails if either suite stops reading one.
- **New cases.** The fixtures add:
  - the pre-22 Sep 2025 apparel version (5% up to ₹1,000, 12% above) at its boundaries, and the same ₹1,999 shirt under both versions;
  - the bill total's rounding on its own;
  - a partly returned bill with a second line;
  - the s.34(2) cutoff (`credit-note-cutoff.json`, which the server's test now reads too);
  - the version of a tax rate in force on a date (`tax-rate-versions.json`). `TaxRates::on` is tested against it in SQL, and its versions are kept equal to `DefaultMasters`.
- **Not changed.** The web counter still takes every figure from the server. Nothing calls the TypeScript calculators until A4.

## Consequences

- **Easier.**
  - Billing, posting, returns and receipts are tested on staging before the hardware arrives.
  - The billing screen is built once.
  - A shop with steady internet can bill from any Windows PC with Chrome, without installing anything.
- **Harder.**
  - Two counter clients must stay in step. The shared components, the shared key map and the shared fixtures keep the difference to the shell around them.
  - Each save crosses to the US East host. NFR-2's 1-second limit is for the Tauri counter on the reference PC. The web counter aims for it but isn't held to it.
- **Not offline.** If the network goes, the web counter stops saving. A shop that must bill through outages uses the Tauri app.
- **Revisit** once the Tauri counter ships: whether the web counter stays as a backup, or for shops that never go offline.

## Amendment (2026-12-28): the bill builder for the counter app (A4-1a)

**Context.** A4-1 previews a bill in the counter app from its local data. The billing screen asks its host for a preview (`PreviewAnswer`). The web counter answers from the server's `InvoiceBuilder` and `ReceiptBill::ofDraft`, but A4a ported only the arithmetic, not the builder's refusals or the preview's shape. The counter also has no copy of `gst_states`, which names the place of supply and decides which states a buyer may be from. So A4-1 is split in two (Nitin approved A4 in three PRs on 28 Dec 2026, and this one goes first): **A4-1a**, this port, with no UI; then **A4-1b**, the app.

**Decision.**

- `packages/ui/src/calc/bill-builder.ts` (`buildBill`) ports `InvoiceBuilder::build` and `ReceiptBill::ofDraft`. It refuses what the builder refuses, with the same reasons by field and at the same stages:
  1. the customer, e-invoicing, the buyer's state and the number of lines;
  2. each line: for sale, its pack, its quantity, its tax rate on the day, its HSN code (`HsnRule`, ported as `hsnDigits` and `hsnEnough`) and its discount;
  3. the bill: prices that all include tax or none do, a registered buyer's exempt lines, and the bill's discount;
  4. the biller's discount limit, by line and for the bill.

  It is pure: the shop, the request and a catalogue of what the bill names (variants, packs, customers with their price list, states) are passed in, with the translator.
- It leaves to the server what a counter can't know: whether the counter, branch or company is archived, and whether a financial year covers the day. A device's bill posts as printed either way (ADR 0044). Rule 46(f)'s buyer details are asked for on saving, in A5.
- **One fixture set, as §16.** `server/tests/Fixtures/bill-builder.json` holds 28 cases with the shop, units, rates, items, a price list and customers. `BillBuilderFixtureTest` makes those through the services, holds the units and rates it describes to the defaults, and runs each case through `InvoiceBuilder` and `ReceiptBill::ofDraft`. Vitest runs them through `buildBill`. The bills' figures were checked by hand against the rules.
- `server/tests/Fixtures/gst-states.json` is the whole of `gst_states`, held to the table by `GstStatesFixtureTest`. The counter app bundles it.
- Both files join `SharedFixturesTest`'s list.
- A customer's address isn't on a counter (ADR 0038 §7), so the counter's preview never shows one. The server's preview does, for a customer with an address; the cases name customers without one. Whether a registered buyer's printed bill needs their address from the counter is decided in A5.

**Consequences.** A rule of `InvoiceBuilder` or the preview's shape now changes on both sides in one PR, with its cases, as the calculators do.

## Amendment (2026-12-28): the counter app's sale screen (A4-1b)

**Context.** A4-1a ported the bill builder; A4-1b puts it on screen in the counter app. Nitin set its rules on 28 Dec 2026: refuse to bill without a company, GSTIN or state, and say why; show the business name when the legal name is empty ("Gwalior POS" on DEV1); take the preview only from the ported `buildBill` and `InvoiceMath`, never a server call; never log anything searched for; show the branch and counter codes.

**Decision.**

- **One billing screen.** The app renders packages/ui's `BillingScreen` (§2) once a cashier is signed in and doesn't have to change their PIN, one screen per cashier session. `save` becomes optional: without it F9 says payment and saving come in a later update, and F9 leaves the key list. The web counter is unchanged. The screen reads `BillingTill`, the till without its shift, which the app has no use for yet.
- **Everything local.** Four Tauri commands read the counter's own database, each refusing without a signed-in cashier who doesn't have to change their PIN, and the last three without a shop it can bill as:
  - `billing_context`: the shop, why it can't bill if it can't, the rounding, payment modes, paper and UPI ID settings, and the cashier's discount limit from their session;
  - `bill_lookup`: `store::search` with each match's unit and packs; exact for a barcode or SKU; a pack's barcode names the pack;
  - `bill_catalogue`: the variants and packs a bill names (up to 1,000 IDs), with the item's tax rate versions, and the customer with their group's price list and its fixed prices;
  - `find_customers`: `=` on an E.164 phone (`Phone::normalise`, ported) or a GSTIN, the phone masked as the server masks it; anything else is refused.

  The screen works the bill out with `buildBill` on those rows and the bundled `gst-states.json`, by the shop's day in India. An empty bill reads nothing. No command reaches the server, and none logs its text or what it found.
- **The shop.** The pull's `shop` (ADR 0038 amendment of 28 Dec 2026) is kept whole in `meta` by `store::shop`. A first page without one forgets it, a malformed one refuses the page naming only the field, and a wipe forgets it. `shop::refusal` says `no_shop`, `no_gstin` or `no_state`, and the screen shows why in words, with what to do. A day whose financial year has no 6-digit HSN answer in the shop is refused until the next pull.
- **The header** shows the shop's name, the legal name (the business name when empty), the GSTIN, the state with its code, and the branch and counter as "Gwalior (GWLPOS)" and "DEV1" (a code shown once when it is the name).
- **Units** show as the server shows them: `unitShown` and `unitPerShown` in packages/ui port `DefaultMasters::shownSymbol` and `shownPerSymbol`. A new shared fixture, `unit-symbols.json`, is held to `DefaultMasters` by `UnitSymbolsFixtureTest` and read by Vitest.
- **Variant options** come in the server's order: `options` is jsonb, which keeps keys shorter first and then byte by byte, so the counter sorts them the same way.

**Consequences.** The counter app shows a bill's figures offline but can't take payment or save yet (A5). Holding and recalling come in A4-2. A change to the pull's shop, the bill builder or the unit symbols changes the app in the same PR.
