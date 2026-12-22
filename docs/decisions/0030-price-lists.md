# 0030. Price lists by customer group

- Status: Accepted
- Date: 2026-12-11
- Deciders: Nitin (product owner)
- Relates to: architecture.md INV-08 and §6 (masters); ADRs 0005 (price lists come forward from Phase 3), 0014 (tenant tables), 0015 (audit log), 0021 (guards), 0026 (tax rates and slabs), 0028 (items, variants, packs, MRP, cost), 0029 (customer groups)

## Context

PR-12c lets a business sell at different prices to different customers: wholesale, dealers, staff. Billing (PR-13 on) and the offline counter (Phase 2) will both work out these prices, and must agree.

Nitin decided the five questions of the PR-12c plan on 11 Dec 2026:
1. a list has an optional percentage off the normal price, and fixed prices that override it;
2. the order in which a pack's price is found;
3. a list price follows its item's own tax setting, shown both with and without tax;
4. an MRP that falls below a list price is saved, with a warning;
5. a cashier's discount limit counts only what is taken off the list price.

He also asked that the resolver be pure, and that "where the price came from" be stable.

## Decision

### 1. Tables

| Table | Holds |
| --- | --- |
| `price_lists` | Name, `discount_basis_points` (1 to 9999, or NULL for none), `round_to_rupee`, `archived_at`. |
| `price_list_prices` | The list, a variant, an optional pack of its item, `price_paise`, `archived_at`. |
| `customer_groups.price_list_id` | New and nullable: the list the group's customers pay by. |

- Both new tables are tenant tables made with `TenantSchema::create`: FORCE row-level security, composite foreign keys, never deleted, and `(tenant_id, updated_at)` for counter sync.
- **One price per list and variant, and one per list, variant and pack.** PostgreSQL 10 has no `NULLS NOT DISTINCT`, so there are two partial unique indexes. They cover archived rows too: a price taken off and set again reuses its row, and the audit log holds its history.

### 2. Who pays by a list

A customer is in one group at most (ADR 0029), and a group is on one list at most. So a customer has one list or none, and there is never a choice to make between two.

- Putting a group on a list takes it off any list it was on. The page shows which.
- A customer in an **archived** group keeps it, and so keeps its prices. A list can't be archived while any group, archived or not, is on it.
- A walk-in, a customer in no group, and a group on no list pay the normal price.

### 3. Finding the price

`App\Pricing\PriceResolver` takes a variant's price, an optional pack, and an optional list, and returns the price and its source. **It is pure:** plain values in and out, with no queries. `PriceListReader::forGroup()` loads a customer's list in two queries, whatever the number of lines.

For one unit, the first that applies:

| | Price | Source |
| --- | --- | --- |
| 1 | The list's fixed price for the variant | `list_item_price` |
| 2 | The sale price less the list's percentage | `list_percentage` |
| 3 | The sale price | `item_price` |

For a pack, the first that applies:

| | Price | Source |
| --- | --- | --- |
| 1 | The list's fixed price for the pack | `list_pack_price` |
| 2 | The list's fixed price for the variant × the pack's factor | `list_item_price_times_pack` |
| 3 | The normal pack price less the list's percentage | `list_percentage` |
| 4 | The pack's own price | `pack_price` |
| 5 | The sale price × the pack's factor | `item_price_times_pack` |

Nitin's example: a shirt sells at ₹500, and a box of 10 at ₹4,800. A list fixes the shirt at ₹450. A box on that list costs ₹4,500.

- **The source is stable.** `PriceSource`'s values are stored by invoice lines and sent by offline counters. A value is never renamed or removed, and a test pins them. `ResolvedPrice::toArray()` is what a line stores: the price, its source, the list, and the normal price.
- **The counter runs the same rules.** `server/tests/Fixtures/price-rules.json` holds 30 cases that name their own rule. PHP passes them now; the counter's version must pass the same file. It must use `BigInt` (or split its products as `App\Support\Ratio` does), because a product of paise and a ratio can pass JavaScript's safe integers.

### 4. Rounding

Prices the list works out are rounded **half up**, once, from the exact amount: to the paisa, or to ₹1 if the list says so. Integers only.

- **A fixed price is never rounded.** It is charged as typed.
- **₹1 rounding covers both kinds of worked-out price:** the percentage, and the list's item price × a pack.
- **Once, not twice.** ₹10.495 is ₹10, not ₹10.50 and then ₹11.
- **Never down to nothing.** 30 paise stays 30 paise; it doesn't become free.
- **A percentage off never ends above the normal price.** 0.5% off ₹10.60 is ₹10.547, which would round up to ₹11; the price is ₹10.60.
- **A normal pack price is a price** (pack row 5 rounds to the paisa first), and the percentage comes off that. A calculator gets the same answer.

### 5. Tax, MRP and cost

- **Tax.** A list price is typed with or without tax, whichever way its item is. Every place that shows one shows both, using the rate in force today (`TaxedPrice`). It is for reading and quoting: billing works out an invoice's tax from its date.
  - A price slab (ADR 0026) goes by the value of one piece before tax, so a box's price is divided by its factor.
  - Some prices that include tax fit neither side of a slab: ₹2,800 is ₹2,667 before tax at 5% (over ₹2,500) and ₹2,373 at 18% (under it). The lower rate is tried first, so these show at the higher rate, and invoices will charge it (§7, point 4).
- **MRP.** For an item whose prices include tax, a fixed price above the MRP is refused, and a pack's above the MRP of what it holds. For one whose prices don't, the page marks a price that passes the MRP once tax is added.
- **An MRP that falls below a list price** is saved. The item's page then names each list affected, with a link, and the list's page marks the price until it is corrected.
- **Cost and margin** go only to those who may see cost (ADR 0028 §4). The margin is the price before tax less the cost as entered. A price below cost is marked, never refused.

### 6. Rights

- `price_lists.view` is new: the pages, and each list's prices on an item's page. Manager, Accountant and Inventory staff have it; a migration gives it to existing businesses' unedited roles, and to any role that already holds `price_lists.manage`.
- Every change needs `price_lists.manage` **for the whole business**, like an item's price (ADR 0028 §3): a list applies at every branch.
- Every change is audited. Prices record the old and the new: `price_list.price_set`, `price_list.price_changed`, `price_list.price_removed`. A group's list is `customer_group.price_list_changed`.

### 7. Acceptance tests for the billing PR

`PriceListsTest` names these in a skipped test until then:

1. **The MRP is a ceiling.** A line whose price, tax included, is above the MRP is charged at the MRP, and the cashier sees "Price capped at MRP".
2. **The cashier's discount limit counts only what is taken off the list price.** A list that saves 20% uses up none of a 5% limit.
3. **An invoice line keeps its price's source and list,** whatever the list says later.
4. **A tax-inclusive price that fits neither side of a price slab takes the higher rate.** For apparel, that is above ₹2,625 and up to and including ₹2,950. (Nitin, 11 December 2026; his CA confirms it when the test is written.)

## Consequences

- **Easier.** Billing asks one function for a price. An old invoice can say why a price was charged.
- **Harder.** Changing a pack's factor or an item's sale price now moves prices on lists too, where they aren't fixed. That is the point of a percentage, but the item page is where it shows.
- **Not included, on purpose:** quantity breaks and offers (schemes, Phase 3), start and end dates, a list for one customer or one branch, and CSV import.
- **Revisit** when schemes arrive: they come off the price this resolves.

## Amendment (22 Dec 2026): the apparel band, a provisional CA answer

Nitin answered the CA question on the apparel band on 22 Dec 2026. The answer is **provisional, pending CA confirmation before any real shop bills**: it is his, not yet signed by a practising CA.

- **18% stays** for a tax-inclusive price that fits neither side of a slab. For apparel and footwear (₹2,500 a piece at 5%, above it at 18%), that is above ₹2,625 and up to and including ₹2,950. §5 and §7 point 4 stand.
- **The item form warns** when a price that includes tax falls in that band, for an item whose tax rate has a price slab. For apparel it reads: "At this price the 18% rate applies. ₹2,625 or less is taxed at 5%; ₹2,951 or more is clear of the band." It is a warning, never a refusal: the price is saved, and the warning shows through `SaveWarnings` (ADR 0028 amendment of 9 Dec 2026).
- **The band comes from the rate's own slab,** not from fixed figures: above the threshold plus tax at the lower rate, and up to the threshold plus tax at the higher rate, from `TaxRateVersion` in force today. A rate without a slab never warns. The warning names the two prices either side of the band, worked out the same way.
- It is built in its own small PR, before the counter bills apparel. List prices and pack prices keep §5's display (both with and without tax); whether they warn too is decided with that PR.

*Built before W2a (23 Dec 2026):*

- **`App\Sales\SlabBand`** works the band out from a version's `TaxTerms`, with cess. Its lower edge is billing's own test (InvoiceMath: the value before tax at the lower rate, half up, within the threshold), so the warning and billing never disagree; a unit test checks the edge against InvoiceMath itself. The upper side is one paisa past the threshold plus tax at the higher rate. Prices are typed in rupees and paise, so for apparel the warning reads "₹2,950.01 or more is clear of the band", not the "₹2,951" of the example above.
- **What warns:** a variant's own price that includes tax, when an item is added, a variant is added, a variant's price changes, or the item's tax rate or "prices include tax" changes (then every active variant in the band is named). Saving without those changes doesn't warn again. The rate is the version in force today.
- **What doesn't warn, decided here:** pack prices and price lists. A pack's price over its factor is a piece's value, but packs of apparel are rare and the pack row already shows its price with and without tax; a list's percentage moves with the item's price, so a warning at the list would repeat the item's. Revisit if a pilot shop prices packs or lists in the band.
