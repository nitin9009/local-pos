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
- **Lines whose prices include tax and lines whose prices don't** are shared by their values as they stand. A bill rarely mixes the two, and the rule stays simple enough for both calculators to match.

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
