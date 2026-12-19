# 0033. Importing items, customers and suppliers from CSV files

- Status: Accepted
- Date: 2026-12-19
- Deciders: Nitin (product owner)
- Relates to: architecture.md §7 (data model); ADRs 0014 (tenant tables), 0015 (audit log), 0018 (permissions), 0024 (support access), 0028 (item master), 0029 (parties and personal data), 0032 (stock ledger)

## Context

A shop that moves to Local POS already has hundreds of items, customers and suppliers in a spreadsheet or another program. Typing them in one at a time is the first thing that would put a new business off. Imports come in two steps:

| PR | What |
| --- | --- |
| 16a | The import framework, items, and customers and suppliers |
| 16b | Opening stock, party opening balances, and packs, each as its own file |

Nitin answered the plan's questions on 19 Dec 2026:

1. **CSV only, in UTF-8.**
   - A file that isn't valid UTF-8 is refused, with how to save it as "CSV UTF-8".
   - A sku, barcode or phone in scientific notation ("8.90123E+12") is refused: "format the column as Text".
   - A semicolon-separated file is recognised and the user is told so.
   - The column guide says to format SKU, barcode, phone and pincode as Text.
2. **Only create, never update.** The check also reports skipped records whose file values differ from what is saved: "15 already exist and will be skipped; 4 of them have different prices in the file".
3. **Party opening balances are not in the parties file.** They come in 16b as their own file (party, amount, Dr/Cr), through the opening balances path.
4. **One barcode per variant line in 16a.** A packs file comes in 16b.

## Decision

### 1. Check, then confirm, then run

One page per kind: Masters → Import items, and Import customers and suppliers. Each upload goes through three steps.

1. **Check.** `App\Imports\Imports::upload()` reads the file and checks every line. It saves nothing but the import itself:
   - The file is never stored. Only its name, size and SHA-256 are kept.
   - A file that can't be read at all is refused under the file field, and no import is kept. This covers a workbook, another encoding, semicolons or tabs, and unknown, doubled or missing columns.
   - A file with problems is kept as `invalid`, with up to 500 problems by line and column and the total count. None of its lines are kept.
   - A clean file is kept as `ready`. Its records go into `import_rows`, each either to create (`pending`) or already there (`skip`, with the columns that differ).
2. **Confirm.** Only the person who uploaded the file can confirm it, and only within 24 hours:
   - An atomic update from `ready` to `running` makes a second confirm fail.
   - It is audited as `import.confirmed`.
   - It queues `App\Jobs\RunImport` after commit.
3. **Run.** The job holds only the import's ID and its business's ID, never a line of the file. Each run saves up to 100 records in one transaction, with the import locked:
   - Each record goes in its own savepoint, through the service the forms use (`ItemService`, `ItemCatalogueService`, `PartyService`, `CustomerGroupService`), and is checked again as it is saved.
   - A refusal marks that record "not added", with the service's reason.
   - A refusal of rights stops the whole import.
   - The job queues itself again until every record is done, then audits `import.completed`.
   - If the job fails, the import stops (`import.stopped`). Whoever has the right can carry on from where it got to (`import.carried_on`), and what was saved stays saved. A running import with no progress for 15 minutes can be carried on too.

The page checks a running import every 3 seconds.

### 2. Reading the file

- **CSV UTF-8 only.** `App\Imports\CsvFile`:
  - strips a byte-order mark;
  - refuses a workbook (a zip), UTF-16, invalid UTF-8, semicolons and tabs, each with how to save "CSV UTF-8 (Comma delimited)" from Excel.
- **Limits:** 1 MB and 2,000 lines of data.
- **Headers** match whatever their case and spacing ("Sale price" is `sale_price`), in any order. Columns not needed can be left out. An unknown or doubled column is refused by name.
- **Line numbers** are the file's own, with the header as line 1. Blank lines are skipped but still counted.
- **Values:**
  - Amounts are rupees and paise with Indian grouping ("1,250.50"), through `App\Support\Rupees`.
  - Yes and no accept y and n.
  - Excel's scientific notation in a sku, barcode or phone is refused, saying to format the column as Text.
- **Templates** are built in the browser: the header row only, as CSV UTF-8 with a byte-order mark. They have no example line, so an untouched template adds nothing. No download route.

### 3. Items

- **Columns:**
  - `name`*, `kind` (goods or service; empty is goods), `unit`*, `tax_rate`*, `hsn_code`;
  - `prices_include_tax` (empty follows the setting), `sale_price`*, `mrp`, `cost`;
  - `sku`, `barcode`, `category`, `brand`;
  - `option1_name` … `option3_value`.
- **Units and tax rates** are found by symbol or name, as stored or as shown in the reader's language.
- **Lines with the same name are one item.** The first line is the main variant; each line is a variant with its own options, SKU, barcode and prices. The lines of one item share its kind, unit, tax rate, HSN code, category, brand and prices_include_tax.
- **Already there** means matched by SKU, or else by name and options:
  - An item whose lines all match is skipped, with the columns that differ.
  - A name that matches without its variants is a problem: the variants are added on the item's page.
- **A category or brand that isn't there yet is created,** and listed in the check. Two categories with the same name is a problem.
- The rules are the item form's, through `ItemService`'s public checks: MRP, SKU, barcodes and their check digits, HSN codes, options.

### 4. Customers and suppliers

- **Columns:**
  - `name`*, `customer`, `supplier`, `registration`, `gstin`;
  - `phone`, `email`, `address`, `city`, `state`, `pincode`;
  - `customer_group`, `credit_limit`, `credit_days`.
- **The place of supply** follows ADR 0029:
  - A registered party's state comes from its GSTIN, and a `state` column that disagrees is a problem.
  - An unregistered party or a consumer is placed by its `state` column, or the business's own state.
  - An overseas party is placed in 96.
  - `registration` empty means regular with a GSTIN, unregistered without.
- **Already there** means the same GSTIN; or else the same phone and name; or else, for a party with neither, the same name among parties with neither. A file line without a phone can therefore add a party that matches one with a phone by name only.
- **A customer group that isn't there yet is created.** Only a customer goes in a group.
- Party opening balances are not in this file (16b).

### 5. Rights

- **No new permission.** Items need `items.manage`; customers and suppliers need `parties.manage`. Each route has its own `can:`, `Imports` asks again, and each service checks once more for every record.
- **Columns that need more:**
  - A cost column with values needs "Cost and margin visibility".
  - Credit columns with values need `parties.manage` for the whole business.
  - Either is one problem for the whole file, saying which columns to empty or take out.
- **Support access never imports,** whatever write access is approved ("Support access never imports files.").
- **No download of results.** The results are on the page, and exports are their own permission.

### 6. Data

- **Two tenant tables,** made with `TenantSchema`:
  - `imports`: kind, status, file name, size, SHA-256, locale, counts, problems, summary, who and when;
  - `import_rows`: lines, status, the record's data, what it matched, what it created, and the reason it wasn't added.
  - Default rights; no new triggers.
- **"This file was imported before":** a file whose SHA-256 matches a confirmed import says when and by whom. Importing it again adds only what isn't there yet.
- **`imports:prune` runs hourly,** business by business:
  - A check not confirmed within 24 hours expires, and its lines' data is cleared.
  - A parties file's data and reasons are cleared 7 days after it finishes ("details cleared"). A party's name may appear in a refusal, so reasons go too.
  - A stopped parties import then can't carry on, and is marked done.
- **Audit.** `import.confirmed` (kind, file name, SHA-256, lines, records), `import.completed`, `import.stopped` and `import.carried_on` hold names and counts, never a line's values. Each record created is audited by its own service, with `import_id` in its context, through the scoped `App\Audit\AuditSource`.

### 7. Queries

- **The check runs a fixed number of queries,** however long the file. For items, these are units, tax rates, categories, brands, the HSN codes used, the variants by SKU, the items by name, and the barcodes. For parties, these are states, the home state, the parties by GSTIN, by phone and by name, and the groups.
- Lines are inserted in batches of 500.
- Saving is per record, through the services, in the queue.

## Consequences

- A new business can bring its masters in at once, through the same rules as the forms, without anything being overwritten.
- What a file would do is seen before anything is saved, and a mistake found later is fixed in the masters, record by record.
- 16b adds three more kinds to the same framework: opening stock, party opening balances and packs. Each is a new `ImportKind`.
- Revisit:
  - updating existing records from a file, if shops ask for price changes in bulk (a separate permission, audited old and new, as price lists are);
  - Excel workbooks, if CSV UTF-8 proves too hard to save.

## Amendment, 19 Dec 2026: after testing #90 on staging

Nitin tested #90 on staging and decided the following.

- **Tax rates as the form lists them.** `tax_rate` takes the label the item form shows, with today's rate in brackets where the name doesn't say it ("Exempt (0%)"), as well as the bare name, in any case. `App\Tax\TaxRateLabels` makes that label for the form, the guide and the import alike. The column guide lists this business's tax rates, and its units' symbols and names, to copy.
- **One spelling per item.** Lines are grouped by name without capitals or spaces. Lines that spell one name in different ways are refused ("Lines 4 and 9 spell 'Tea' differently: use one spelling"), never grouped or made into two items. A name that matches an item in use except for capitals or spaces is refused too, naming the item's spelling. The items are found by `lower(replace(name, ' ', ''))` in the check's one query.
- **Scientific notation in a SKU.** Only the shape Excel writes counts: digits, optionally a point and digits, then "E+" and digits ("8.90123E+12", "8E+12"). A SKU such as "12E3" is allowed. Barcode and phone stay strict, as they are digits only.
- **Parties without a GSTIN:**
  - A line with no phone is the party of its exact name, if there is one, whatever its phone or GSTIN. It is skipped as already there.
  - A line with a phone is the party with that phone and exact name; else the party of its exact name that has no phone yet.
  - Otherwise it is added as a new party. When parties of its exact name exist with other phones, the check counts and marks it: "Same name as an existing party, different phone: added as a new party."
  - `Preview` carries such counts as `notes`, kept in the import's summary.
- **Nothing to add.** A check that would add nothing says so and has no Import button.
- **Plurals.** The front end has `tc()`, in Laravel's `trans_choice` format ("…:count problem|…:count problems", optionally with `{0}`, `{1}` or `[2,*]`). Every form repeats `:count`, so the Hindi can too. Hindi takes the first form for 0 and 1, as Laravel does.
