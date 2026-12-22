# 0036. Sales invoices: how tax and totals are worked out

- Status: Accepted
- Date: 2026-12-22
- Deciders: Nitin (product owner)
- Relates to: architecture.md GST-03, BIL-03, BIL-05, NFR-6; ADRs 0026 (tax rates by date, price slabs), 0029 (place of supply), 0030 (prices, shared fixtures), 0031 (Round-off), 0035 (web counter); the Phase 2 plan, S1

## Context

Every counter bill and every back-office invoice must come to the same paise: on the web counter, on the offline Tauri counter, and on the server that posts it. The Phase 2 plan settled the main choices: tax per line, half up to the paisa; the bill total rounded to the nearest rupee by default (`billing.rounding`), with the difference to Round-off; and, for apparel, the higher rate in the band above a slab (11 Dec 2026). What was left is the exact order of the steps and how each amount is rounded. Two calculators can only agree if that is written down.

S1 is split in two, as 13a–c and 16b/16c were:

- **S1a (this record):** the calculator, `App\Sales\InvoiceMath`, and its shared cases, `tests/Fixtures/invoice-tax.json`. Pure: plain values in, paise out, no database.
- **S1b:** the `sales_invoices` and `sales_invoice_lines` tables, and the builder that reads prices (`PriceResolver`) and rates (`TaxRates`, by document date) and refuses what a save would refuse. That includes the place of supply from the party (ADR 0029), discounts beyond the role's limit, a line whose rate has no version on the date, and a B2B bill for a business that e-invoicing applies to.

## Decision

### 1. One line, step by step

1. **Gross** = quantity × the unit's price, half up to the paisa. The unit is the base unit, or a pack holding `factor` pieces.
2. **The line's discount:** a percentage of gross, half up, or an amount. It is never more than gross.
3. **Its share of the bill's discount** (§2).
4. **The net value** is gross less both discounts. It is on the price's own basis: with tax if the item's prices include tax, before tax if not. A discount shown on the invoice reduces the value of supply (CGST s.15(3)(a)).
5. **The rate.** A version with a price slab charges by the value of one piece after discount, before tax.
   - The piece's value is the net value over the quantity, then over the pack's factor, each half up to the paisa.
   - A price that includes tax is first taken out at the lower rate. So a price in the band above the slab (₹2,625–₹2,950 for ₹2,500 apparel) takes the higher rate, as decided on 11 Dec 2026. `TaxedPrice` already works this way.
6. **Tax, each component half up to the paisa:**
   - within the state, CGST and SGST at half the rate each, worked out separately and so always equal;
   - between states, IGST at the whole rate;
   - cess at its own rate, beside either.
7. **A price before tax:** taxable value is the net value, and tax is added.
8. **A price that includes tax:** each component is `net × its rate ÷ (100% + rate + cess)`. Taxable value is what is left, so the line's total is exactly the price the customer saw.

### 2. The bill's discount

- **It is a percentage or an amount for the whole bill.** A percentage is first turned into an amount: the lines' value after their own discounts, times the percentage, half up.
- **The amount is shared over the lines by that value, exactly.** Each line takes its share rounded down. The paise left over go one each to the largest remainders, the earlier line first on a tie. The shares always add up to the bill's discount.
- **Lines whose prices include tax and lines whose prices don't** are shared by their values as they stand. A bill rarely mixes the two, and the rule stays simple enough for both calculators to match. *Changed on 22 Dec 2026: a bill never mixes them (amendment below).*

### 3. The bill

- **Sums:** gross, discount, taxable value, CGST, SGST, IGST and cess are the sums of the lines.
- **Rounding:** the total is rounded half up to the setting's step: none, 50 paise or ₹1. ₹100.50 is ₹101.
- **Round-off** is the rounded total less the unrounded one. It may be negative, and it is posted to Round-off (ADR 0031).

### 4. One set of cases for both calculators

- **`tests/Fixtures/invoice-tax.json` holds the cases.** Every expected figure in it was worked out by hand from these rules, not by running the code.
- **`InvoiceMath` passes them in Pest,** with no database, which proves it reads nothing.
- **The TypeScript calculator in `packages/ui` (W1) must pass the same file in Vitest,** as with `price-rules.json` (ADR 0030).
- **A rule changes only together with its cases.**
- **Amounts are integers and quantities are decimal strings, never floats.** `TaxRateVersion::rateFor()` now uses the same `TaxTerms` as the calculator, so the slab rule exists once.

## Consequences

- **Easier.** Both counters and the server agree to the paisa, and a disagreement is a failing case, not a puzzle at sync. The plan's rule "the server posts the printed figures and flags differences" should then rarely fire.
- **Harder.** Every later change to the arithmetic needs both calculators and the fixtures changed together.
- **Not decided here:**
  - bills of supply for composition dealers and exempt-only bills (no composition flag yet);
  - the Rule 46 ₹200 consolidated invoice (a possible Phase 3 setting);
  - cess beyond carrying a rate (none since 1 Feb 2026).
- **Revisit** if a CA asks for tax worked out on the bill rather than the line. Line-wise is the common practice, and it is what GSTR-1's HSN summary adds up.

## Amendment (2026-12-22): S1b, the tables and the builder

Nitin reviewed S1a on 22 Dec 2026 (7 of the 15 cases checked by hand) and asked for four changes, made in S1b.

### One tax basis per invoice (replaces §2's last bullet)

- **An invoice's lines all have prices that include tax, or all prices before tax.** The bill's discount is shared by the lines' values, and a value with tax and one without can't be compared.
- `InvoiceMath` throws on a mix. The builder refuses it first: "Every item on a bill must have prices that include tax, or every item prices before tax. Bill these items separately."
- The fixture file holds valid input only, so the refusal is tested in PHP.

### Slab boundaries

Seven hand-worked cases join `invoice-tax.json`, for the rule "not exceeding ₹2,500":
- ₹2,500.00 before tax takes 5%, and ₹2,500.01 takes 18%;
- ₹2,625.00 including tax backs out to exactly ₹2,500.00 at 5%, so it takes 5%; ₹2,625.01 takes 18%;
- a share of the bill's discount brings a piece from ₹2,501 to ₹2,496, so 5%;
- between states, including tax, with cess, on both sides of the boundary.

### The tables

- **`sales_invoices`:**
  - the counter, branch, company and financial year;
  - the number, unique in the year across the company (Rule 46);
  - the document date and when it was issued;
  - the buyer's name, GSTIN and address as copied (ADR 0029 §5);
  - the supplier's GSTIN and state, and the place of supply;
  - the tax basis, the rounding, the bill's discount, the totals and the round-off;
  - who issued it: a user or a device.
- **`sales_invoice_lines` keep what each line was taxed at:**
  - the tax rate and its version;
  - the HSN or SAC code;
  - the rate applied, cess, and the slab's threshold and rate above;
  - the tax basis and the UQC;
  - the item's name with its options, the unit, quantity, factor, price, its source and the MRP;
  - every amount.

  A later rate change or a reprint never alters an issued bill.
- **The rules hold in the database too.** CHECKs keep:
  - CGST equal to SGST, and IGST alone between states;
  - each line's total equal to its taxable value plus its taxes;
  - the invoice's total equal to its taxable value, taxes and round-off;
  - round-off within ±50 paise.
- **Both tables are insert-only**, like vouchers:
  - the runtime user has SELECT and INSERT only;
  - each has a `*_immutable` BEFORE UPDATE trigger and `guard_delete`;
  - both triggers are in `PrivilegeGuard::TRIGGERS`.
- **`App\Sales\InvoiceStore` saves a draft exactly as built,** only inside a transaction. Its callers are the code that numbers and posts the invoice (S3, W2, S7); nothing saves an invoice on its own.

### The builder (`App\Sales\InvoiceBuilder`)

It takes a bill as asked for: the invoice's UUID, the counter, the date, the lines, the customer, the bill's discount and the biller's discount limit. It refuses with translated reasons by field:
- an archived counter, branch or company;
- no financial year for the date;
- a customer who isn't an active customer;
- a registered buyer while e-invoicing applies;
- an item, variant or pack not for sale;
- a quantity that doesn't fit its unit's decimal places;
- an item whose rate has no version on the date;
- a mixed tax basis;
- a discount above the line's or the bill's value;
- discounts beyond the limit.

The place of supply is the customer's (ADR 0029), or the company's state with no customer. Prices come from `PriceResolver` with the customer's price list, and rates from `TaxRates`. It runs a fixed number of queries, however many lines there are (tested).

### Discount limits

- **The role's limit applies to each line:** its own discount plus its share of the bill's discount, as a part of the line's gross. Two discounts within the limit can't add up past it.
- **It also applies to the bill as a whole:** all discounts against all gross.
- **A paisa of rounding is allowed.** The most a limit allows is rounded up to the paisa, because a shared or percentage discount rounds half up and may land a paisa over the exact figure. One basis point above the limit is refused (tested at the limit and one above).
- **The limit comes from the caller:** the role's limit at the counter (`TenantAccess::limits`) or the PIN session's (`CounterSessions::limits`). A manager's approval beyond it comes with the counter PRs.
