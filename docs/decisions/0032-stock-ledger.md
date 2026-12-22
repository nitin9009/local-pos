# 0032. The stock ledger and opening stock

- Status: Accepted
- Date: 2026-12-18
- Deciders: Nitin (product owner)
- Relates to: architecture.md §4 (posting), §7 (data model); brief PR-14; ADRs 0014 (tenant tables), 0015 (audit log), 0018 (permissions), 0021 (guards), 0024 (support access), 0028 (item master), 0031 (accounts and the Posting Service)

## Context

PR-14 brings stock into the books. Every quantity that goes into or out of a godown must agree with what the Stock account says it is worth, and, like the books, it is never changed after it is posted. PR-14 comes in two steps:

| PR | What |
| --- | --- |
| 14a | The `stock_moves` table and its checks, a main godown for every branch, opening stock, reversing it, and the trial balance flagging a difference in opening balances |
| 14b | Reading the stock: on hand, an item's stock ledger, a stock summary with a "below zero" list, on hand on the item page |

Nitin answered the plan's nine questions on 18 Dec 2026 (below).

## Decision

### 1. One table of moves, written only with a voucher

`stock_moves` (a tenant table) holds one row for each item a voucher moves:

| Column | Holds |
| --- | --- |
| `company_id`, `voucher_id`, `line_no`, `posting_date` | The voucher, with its posting date (a composite foreign key) |
| `godown_id` | Where the stock went in or came out |
| `variant_id` | The item variant: stock attaches to variants (ADR 0028) |
| `quantity` | `numeric(15,3)` in the item's base unit; above 0 is in, below 0 is out, never 0 |
| `value_paise` | `bigint`, its cost; 0 or more in, 0 or less out |

- **Only `App\Accounting\PostingService` writes it**, in the same transaction as the voucher and its audit entry (`voucher.posted` / `voucher.reversed` list the moves and what was typed). The runtime user has SELECT and INSERT only.
- **Posted means posted.** No UPDATE, DELETE or TRUNCATE for the runtime user, the `stock_moves_immutable` owner trigger refuses UPDATE for everyone, and `guard_delete` and `guard_truncate` hold while grants drift (ADR 0021). A mistake is reversed: the reversal moves the same quantities back at the same values.
- **The database checks**, as the voucher balance check does (ADR 0031 §5):
  - `vouchers_stock_value` and `stock_moves_stock_value`: deferred constraint triggers that make every voucher's moves worth exactly what its lines move the Stock account by (debits less credits). A voucher that touches neither passes. The function runs with the invoker's rights, so row-level security applies. With no business set it can't see the voucher and refuses it: it fails closed. The Posting Service sets both checks IMMEDIATE before it returns.
  - `stock_moves_valid`: a move's godown is in its voucher's company, and its variant is goods, never a service.
- **Journals can't touch the Stock account** any more, and neither can opening balances. Stock changes only with stock entries, so the books and the stock agree.

### 2. Valuation: cost on incoming moves only, for now

A move records its value when stock comes in. Opening stock is the only kind in 14a. How stock going out is valued is a company setting to come, weighted average or FIFO. **Weighted average will be the default**; *Nitin is confirming with his CA.* It is decided before the first outward move (sales or purchase returns).

### 3. Negative stock is allowed and flagged

Nothing checks the quantity on hand. A sale is never refused because stock entry is behind. 14b's stock summary lists everything below zero. The schema leaves room for a per-company setting that refuses negative stock later, but nothing more is built for it now.

### 4. One main godown per branch

Every branch has a godown with the code `MAIN` ("Main godown", shown in the reader's language until renamed), made by `App\Stock\Godowns`:

- with the branch (`CompanyService::createBranch`);
- for branches made before the stock ledger, by `CompanyBooks::prepareAll()`. `permissions:sync` runs it on every deploy, `financial-years:open` runs it nightly, and `TenantService::create` runs it for a new business.

Each one made is audited (`godown.created`). Several godowns, and transfers between them, come in Phase 3.

### 5. Opening stock

Stock → Opening stock enters what each item had in a branch's main godown on the day the books begin.

- **It posts Dr Stock, Cr Difference in opening balances**, kind `opening_stock`, numbered in the opening balances series, dated (document and posting date) the day the books begin. It goes through `App\Stock\OpeningStock` and `PostingService::postOpeningStock`, with the same idempotency as other postings (an entry ID sent twice posts once).
- **The trial balance flags a non-zero Difference in opening balances**, more strongly once opening entry is finished. Opening entry is finished once the day the books begin is locked.
- **If the day the books begin is locked, it is refused**, asking for an Admin to unlock it. Opening stock is never posted late on a later day.
- **Quantities** are typed in the item's base unit or one of its packs, and converted to the base unit. A quantity must come to whole thousandths and keep to the unit's decimal places (a piece isn't split).
- **Value:** someone whose role allows `see_cost_and_margin` may type a rate per unit entered. Otherwise the variant's saved cost is used. A typed rate from anyone else is refused, and so is a line with no saved cost and no rate. Each line is rounded half up, once.
- **Goods only**, not archived, up to 500 lines.

### 6. Rights

- **`stock.adjust` at the branch** to enter opening stock. The page lists only those branches; another is not found.
- **Costs and values are shown and accepted only where `see_cost_and_margin` allows.** That covers the page, the saved cost, the list of entries and a voucher's stock lines. No separate permission.
- **Reversing** opening stock is reversing a voucher: `vouchers.reverse` at the company (ADR 0031).
- **Support never changes the books**, so it never enters stock either: the Posting Service refuses any request in support mode.

### 7. Later

- **Import (after 14b, before the pilot):** one PR that imports items, parties and opening stock from CSV, with a dry-run preview and errors by row. Opening stock from a file goes through `OpeningStock` like the page.
- **Batches, expiry and serial numbers:** Phase 7, expand-only, with expiry early in that phase.

## Consequences

- Every voucher, of any kind, is checked for its stock value at commit. That is one indexed query each on `voucher_lines` and `stock_moves`.
- A future document that moves stock (a sale, a purchase, a transfer) passes its moves to the Posting Service with its voucher, and the database keeps them in step. Nothing else may write `stock_moves`.
- Stock may go below zero until the per-company setting exists. 14b makes it visible.
- The opening balances series now also numbers opening stock entries.

## Amendment (19 Dec 2026): fixed moves, the opening difference, write-offs

Nitin asked for these after testing 14a on staging.

- **A voucher's moves are fixed when it is posted,** as its lines are. Before this, moves could be added to an old voucher later, as long as they were worth nothing in all (a +5 and a −5), and the stock value check still passed. `vouchers.stock_move_count` now holds how many moves the voucher carries: the Posting Service sets it, and `check_voucher_stock()` refuses a voucher whose moves number anything else. That mirrors `line_count`, which already kept `voucher_lines` closed the same way.
  - Existing vouchers were counted by the migration, so they are protected too. That wrote only this derived column; no amount, date or number changed.
  - The column is nullable, and a null count isn't checked, so the previous release still posts during a deploy or after a rollback (expand/contract). A later contract step counts those and makes it NOT NULL.
- **Journals can't post to Difference in opening balances** (`opening_difference`), just as they can't post to Stock. The account takes only what the opening entries leave over: opening balances and opening stock post to it themselves, and a difference is cleared by correcting those entries. `PostingService::checkLines` refuses it for any kind but opening balances ("Difference in opening balances changes only with opening balances and opening stock. Correct those instead."), and the journal form doesn't offer it. Reversals still post to it, because they mirror an opening entry.
- **Write-offs, damage and shortages** come in as stock entries: a stock adjustment with a reason, which moves the stock out and posts Cr Stock against an expense or loss account, through the Posting Service like opening stock. Journals never do it. It lands in 14b or early Phase 3, so there is a path for it before the pilot.
- **The opening stock page**, for those who can see costs, shows the saved cost as the rate's placeholder (per pack when a pack is chosen), each line's value, and a total. An item without a saved cost is marked before saving, and is refused with "Enter its rate" rather than "Ask someone who can see costs". Search results show the base unit, the SKU and the saved cost. When the books are locked, someone who can unlock them is sent to Financial years.
- **A voucher's stock shows "50 kg in" or "50 kg out",** as a balance shows Dr or Cr, never with a minus sign.

## Amendment (19 Dec 2026): reading stock (PR-14b)

- **Stock → Stock summary** shows what a branch has on hand on a day (today by default), one row per variant that has moved there, in the item's base unit, a hundred a page, keyset on the variant ID. A search narrows it to the goods it finds, archived ones too, since they may still hold stock. **Below zero** lists only the variants with less than nothing, and its count shows beside it.
- **A variant's stock ledger** at a branch lists each move between two days (the financial year so far by default), by posting date and ID, with what was on hand before, the running balance, In, Out and what is on hand at the end. Pages of a hundred carry the balance forward, as account ledgers do. A voucher number links to the voucher only for those who can see accounts at the company.
- **The item page** shows what each variant has on hand today at each branch the user can see stock at, with a link to its stock ledger.
- **Reads go only through `App\Stock\StockLedger`.** It filters `stock_moves` by company and the branch's godowns with `=` and `IN`, and by posting date: leakproof under row-level security (ADR 0014), and served by the existing (tenant, company, variant, posting date, id) index. One query each for the rows, the below-zero count, a ledger's totals and its lines.
- **Rights:** `stock.view` at the branch (`StockAccess::canView`, through the Gate, so support mode reads stock as it reads any `*.view`). Branches the user can't see aren't listed, and asking for one is "not found". The value on hand is shown only where `see_cost_and_margin` allows.
- **The value on hand is the sum of the moves' values.** That holds while stock is valued only coming in (§2). When outward valuation arrives, the moves out will carry their value and the sum still holds.
- **Below zero can't be reached on staging yet:** nothing posts stock out except a reversal of opening stock, which returns to zero. Sales, purchase returns and stock adjustments will. The tests write raw moves out to cover it.
- **Units in rates** read "₹300 / pc": the unit's singular symbol where the default has one (`DefaultMasters::shownPerSymbol`), never "per pcs". Opening stock search results group an item's variants under its name, because stock is kept by variant.
- **Still to do (contract step):** count any voucher whose `stock_move_count` is null, then make the column NOT NULL. Every voucher on staging has one, but the previous release still posts without it until this release has been live for one deploy.
- **After testing on staging (19 Dec 2026):**
  - The summary lists items by name (A to Z, any case), then variant options, then ID. A later page starts after a variant ID, compared by those three. Comparing names with text `>` filters after the scan under row-level security; the sums read every move of the branch anyway.
  - A stock ledger shows each move's value with its sign, and, where costs can be seen, the value on hand after each move and at the end: the running sum of the moves' values (§2).
  - A summary search narrows to at most 50 items, and says so when it found more.

## Amendment (19 Dec 2026): stock adjustments

Nitin asked for stock adjustments before the CSV import (16a), in their own PR.

- **Stock → Adjust stock** writes stock off with a reason, or adds stock found in a count, at a branch's main godown. Each saving is one voucher of kind `stock_adjustment`, numbered in its own company series (`SA/26-27/00001`), posted through `PostingService::postStockAdjustment` with its stock moves, so the deferred stock value and count checks (§1) apply. It goes through `App\Stock\StockAdjustments`, with the same idempotency as other postings (an entry ID sent twice posts once).
- **Two new built-in accounts**, installed for every company on deploy (`ChartInstaller`): **Stock written off** (`stock_written_off`) under Indirect Expenses, and **Stock found** (`stock_found`) under Indirect Incomes. A write-off posts Dr Stock written off, Cr Stock; stock found posts Dr Stock, Cr Stock found.
- **Reasons** (`App\Stock\AdjustmentReasons`, stored as keys, never renamed): damaged, past its expiry date, short in a count, stolen, given as a gift or free sample, other (a note is required), and found extra in a count. The reason, the note and who posted it are kept in `stock_adjustments`, one row per voucher, written in the same transaction. Like the books, the table is SELECT and INSERT only for the runtime user, with `stock_adjustments_immutable` refusing any change and `guard_delete` any delete. The reason also goes into the voucher's audit entry (`meta`).
- **Input tax credit:** CGST Act s.17(5)(h) blocks credit on goods lost, stolen, destroyed, written off, or given away as gifts or free samples. Each reason records whether that may apply (every reason out does; "found" doesn't), and the voucher says "Input tax credit on these goods may need reversing in GSTR-3B; check with your CA." Nothing is worked out yet: there are no purchase records to work it from. The amount comes with the GST module.
- **Valuation: weighted average per variant per branch (this replaces "for now" in §2 for moves out).** A move's value is fixed when it is posted, from what the branch has of the variant on the posting date (all its godowns), in `App\Stock\AdjustmentValue`:
  - with stock on hand (quantity and value both above zero): value on hand × quantity moved ÷ quantity on hand, rounded half up, once;
  - a move out that takes the whole quantity on hand takes the whole value left, so no paise stay behind; anything beyond it goes at the same average, and the stock goes below zero;
  - with nothing on hand to average (quantity or value at or below zero): the variant's saved cost per base unit;
  - with no saved cost either: a rate typed by someone whose role allows `see_cost_and_margin`. Anyone else is refused, and a typed rate is refused wherever the stock or the saved cost can value the line.
  - "Found extra" takes the same order: the average, else the saved cost, else a typed rate.
  - **Later moves never revalue earlier ones.** A move posted on an earlier day, or reported late, changes the average for moves after it but not the value of any move already posted.
  - Two adjustments of one variant at once are serialised: the Posting Service takes an advisory lock per godown and variant (class 7215), in a fixed order, before valuing, and every other posting that moves stock takes the same locks.
- **Dates:** today by default, never later. A day in a locked period posts on the first open day, reported late, as journals do.
- **Rights:** `stock.adjust` at the branch to adjust; the form shows quantities on hand only with `stock.view` there, and costs, averages and values only with `see_cost_and_margin`. Support mode never posts.
- **Stock → Stock adjustments** lists a branch's adjustments between two days (the financial year so far by default), latest first, fifty a page, keyset on posting date and ID: date, voucher, each item and quantity, its value (cost visibility only), reason and note, and who posted it, filtered by reason. Where costs can be seen, it totals what was written off and found in the days, leaving out reversed adjustments. It needs `stock.view` at the branch. Write-offs are where shrinkage hides.
- **The stock ledger no longer has a Godown column:** the godown shows under the voucher, so the table fits the page from 960px wide.

## Amendment (19 Dec 2026): stock found below zero, write-offs below zero, quantities shown

Nitin tested the stock adjustments PR on staging and asked for four fixes before the CSV import (16a).

- **Stock found while the branch is below zero fills the hole at the hole's own average.** With quantity and value on hand both below zero, a move in values the part that brings the stock up to zero at value on hand ÷ quantity on hand, rounded half up, once; a move that brings it exactly to zero takes the hole's whole value. Only the rest goes by the rule above: the saved cost, or a typed rate (the typed value is shared out by quantity). Before this, the saved cost valued all of it, so if the saved cost had changed since the write-off, the item ended at nil quantity with a value left over. This is in `App\Stock\AdjustmentValue`, which stays pure (no queries). A move out, or a hole with no value below zero, is unchanged.
- **`books:check` reports stock with nothing on hand but a value left over:** any variant at a branch whose moves up to today add to a quantity of 0 and a value that isn't 0 (`StockLedger::leftovers`). Each is a problem, logged at ERROR with the business, company, branch, variant and value, and the command fails as for an unbalanced trial balance.
- **A write-off that takes stock below zero needs confirming, for those who can see the stock.** Usually it's a typo. When a line writes off more than the branch has (after the lines before it in the same adjustment), the form says so before saving ("Only 10 kg on hand: stock will go 2 kg below zero.") and shows "I know, write it off anyway". The server refuses the line with the same sentence unless that box is ticked, and refuses the box itself ("If these quantities are right, tick …"), so the box shows even when the stock changed after the form was filled in. Only users with `stock.view` at the branch are asked: telling anyone else would show them the stock. Below zero stays allowed (§3).
- **Quantities are shown with a minus sign, "−2 kg", as values are, and "1 pc" for exactly one** where the unit has a singular. Through one helper on each side: `formatQuantity` in `@/lib/quantity`, and `Quantity::shown` on the server. Pages that show stock get the singular (`per_unit`) with the unit.
- **The stock ledger fits a 1024px window:** the unit goes in the In, Out and Balance headings ("Balance (kg)"), as ₹ does for values, rather than in every cell; the voucher's kind and godown wrap under its number, as does a "reported late" badge; cells are narrower. Measured in Edge with the self-hosted font, with 9,999.999 kg and ₹99,99,999 on every line: 694px wide, in the 694px a 1024px window leaves. Larger figures scroll inside the table's frame, never the page.

## Amendment (22 Dec 2026): the valuation method, a provisional CA answer

Nitin answered the CA question on valuation on 22 Dec 2026. The answer is **provisional, pending CA confirmation before any real shop bills**: it is his, not yet signed by a practising CA.

- **Weighted average is the default, and FIFO is an option** (AS 2). LIFO is never offered.
- **The method is per company.** It replaces §2's "decided before the first outward move": a company may change it only while the financial year it would apply to has no outward stock moves (sales or purchase returns). A change is refused otherwise, with the reason. A change made at the start of a year applies from that year; earlier years keep the method they were valued by.
- S3 values every sale at weighted average. The setting, FIFO and the refusal come in their own PR before a business may choose FIFO; until then every company is weighted average.
- **Year-end write-down to net realisable value (#121):** a stock adjustment with its own reason, posted to Stock written off through `StockAdjustments`, never a journal. Backlog, not before S3.

## Amendment (22 Dec 2026): stock coming in below zero corrects the cost of sales

ADR 0040 §5 replaces the 19 Dec rule that stock found below zero fills the hole at the hole's own average. A move in that meets stock below zero now comes in at its incoming cost (the saved cost or a typed rate, for the whole quantity). For the quantity that fills the hole, the difference between that cost and the cost already taken out for it goes to Cost of goods sold in the same voucher, so the stock ends at the incoming cost and a sale made without a cost, or at a stale average, is corrected. Opening stock does the same, meeting every move posted so far. Only where there is neither a saved cost nor a typed rate, and the move no more than fills the hole, does the hole's own average still value it. Moves already posted are never revalued.
