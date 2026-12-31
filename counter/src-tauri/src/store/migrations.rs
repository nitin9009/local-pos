//! The local database's schema, written by hand (A3-1): each migration is
//! SQL run once, in order, inside its own transaction, and
//! `PRAGMA user_version` records how many have run. A migration is never
//! edited once released; a change is a new one at the end.

use rusqlite::{Connection, TransactionBehavior};

/// Migration `n` (from 1) is `MIGRATIONS[n - 1]`.
pub const MIGRATIONS: &[&str] = &[
    // 1 (A3-1): what the store keeps about itself, and the escrow blobs
    // waiting to reach the server (A2 sends them).
    "CREATE TABLE meta (
         key TEXT PRIMARY KEY NOT NULL,
         value TEXT NOT NULL
     ) WITHOUT ROWID;
     CREATE TABLE escrow_blobs (
         escrow_key_id TEXT NOT NULL,
         db_key_id TEXT NOT NULL,
         device_id TEXT NOT NULL,
         label TEXT NOT NULL,
         blob TEXT NOT NULL,
         blob_sha256 TEXT NOT NULL,
         made_at TEXT NOT NULL,
         sent_at TEXT,
         PRIMARY KEY (escrow_key_id, db_key_id, device_id)
     ) WITHOUT ROWID;",
    // 2 (A3-2): the pulled tables (store/synced.rs), the cashiers and the
    // settings, and the name search. No foreign keys: a child can arrive a
    // pull before its parent (ADR 0038 §7). Each row records the pull
    // generation that last brought it, so a full pull can drop what the
    // server no longer has (after a restore, say). The search index is
    // contentless (rowid = item_variants.rowid) and holds only variants
    // that can be sold: both they and their item are there, unarchived.
    // Devanagari vowel signs and virama are marks (M*), kept inside words.
    "CREATE TABLE units (
         id TEXT PRIMARY KEY NOT NULL,
         name TEXT, symbol TEXT, uqc_code TEXT, decimals INTEGER, system_key TEXT, archived_at TEXT,
         sync_generation INTEGER NOT NULL
     );
     CREATE TABLE unit_conversions (
         id TEXT PRIMARY KEY NOT NULL,
         from_unit_id TEXT, to_unit_id TEXT, factor TEXT, system_key TEXT, archived_at TEXT,
         sync_generation INTEGER NOT NULL
     );
     CREATE INDEX unit_conversions_from ON unit_conversions (from_unit_id);
     CREATE TABLE tax_rates (
         id TEXT PRIMARY KEY NOT NULL,
         name TEXT, kind TEXT, slab_unit TEXT, system_key TEXT, archived_at TEXT,
         sync_generation INTEGER NOT NULL
     );
     CREATE TABLE tax_rate_versions (
         id TEXT PRIMARY KEY NOT NULL,
         tax_rate_id TEXT, effective_from TEXT, rate TEXT, cess_rate TEXT,
         slab_threshold_paise INTEGER, rate_above TEXT,
         sync_generation INTEGER NOT NULL
     );
     CREATE INDEX tax_rate_versions_rate ON tax_rate_versions (tax_rate_id, effective_from);
     CREATE TABLE item_categories (
         id TEXT PRIMARY KEY NOT NULL,
         name TEXT, parent_id TEXT, archived_at TEXT,
         sync_generation INTEGER NOT NULL
     );
     CREATE TABLE brands (
         id TEXT PRIMARY KEY NOT NULL,
         name TEXT, archived_at TEXT,
         sync_generation INTEGER NOT NULL
     );
     CREATE TABLE items (
         id TEXT PRIMARY KEY NOT NULL,
         name TEXT, kind TEXT, category_id TEXT, brand_id TEXT, hsn_code TEXT,
         tax_rate_id TEXT, base_unit_id TEXT, prices_include_tax INTEGER, archived_at TEXT,
         sync_generation INTEGER NOT NULL
     );
     CREATE INDEX items_brand ON items (brand_id);
     CREATE TABLE item_variants (
         id TEXT PRIMARY KEY NOT NULL,
         item_id TEXT, sku TEXT, options TEXT, mrp_paise INTEGER, sale_price_paise INTEGER,
         is_default INTEGER, archived_at TEXT,
         sync_generation INTEGER NOT NULL
     );
     CREATE INDEX item_variants_item ON item_variants (item_id);
     CREATE INDEX item_variants_sku ON item_variants (sku);
     CREATE TABLE item_packs (
         id TEXT PRIMARY KEY NOT NULL,
         item_id TEXT, unit_id TEXT, factor TEXT, purpose TEXT, price_paise INTEGER, archived_at TEXT,
         sync_generation INTEGER NOT NULL
     );
     CREATE INDEX item_packs_item ON item_packs (item_id);
     CREATE TABLE item_barcodes (
         id TEXT PRIMARY KEY NOT NULL,
         variant_id TEXT, pack_id TEXT, barcode TEXT, symbology TEXT, archived_at TEXT,
         sync_generation INTEGER NOT NULL
     );
     CREATE INDEX item_barcodes_barcode ON item_barcodes (barcode);
     CREATE INDEX item_barcodes_variant ON item_barcodes (variant_id);
     CREATE TABLE price_lists (
         id TEXT PRIMARY KEY NOT NULL,
         name TEXT, discount_basis_points INTEGER, round_to_rupee INTEGER, archived_at TEXT,
         sync_generation INTEGER NOT NULL
     );
     CREATE TABLE price_list_prices (
         id TEXT PRIMARY KEY NOT NULL,
         price_list_id TEXT, variant_id TEXT, pack_id TEXT, price_paise INTEGER, archived_at TEXT,
         sync_generation INTEGER NOT NULL
     );
     CREATE INDEX price_list_prices_list ON price_list_prices (price_list_id, variant_id);
     CREATE TABLE customer_groups (
         id TEXT PRIMARY KEY NOT NULL,
         name TEXT, price_list_id TEXT, archived_at TEXT,
         sync_generation INTEGER NOT NULL
     );
     CREATE TABLE customers (
         id TEXT PRIMARY KEY NOT NULL,
         name TEXT, registration_type TEXT, gstin TEXT, state_code TEXT, customer_group_id TEXT,
         phone TEXT, credit_limit_paise INTEGER, credit_days INTEGER, anonymised_at TEXT, archived_at TEXT,
         sync_generation INTEGER NOT NULL
     );
     CREATE INDEX customers_phone ON customers (phone);
     CREATE INDEX customers_gstin ON customers (gstin);
     CREATE TABLE company_directors (
         id TEXT PRIMARY KEY NOT NULL,
         company_id TEXT, name TEXT, archived_at TEXT,
         sync_generation INTEGER NOT NULL
     );
     CREATE INDEX company_directors_company ON company_directors (company_id);
     CREATE TABLE cashiers (
         membership_id TEXT PRIMARY KEY NOT NULL,
         name TEXT NOT NULL,
         has_pin INTEGER NOT NULL,
         pin_version INTEGER
     ) WITHOUT ROWID;
     CREATE TABLE settings (
         key TEXT PRIMARY KEY NOT NULL,
         value TEXT NOT NULL
     ) WITHOUT ROWID;
     CREATE VIRTUAL TABLE item_search USING fts5(
         name, sku,
         content = '', contentless_delete = 1,
         tokenize = \"unicode61 remove_diacritics 2 categories 'L* N* Co M*'\",
         prefix = '2 3'
     );",
    // 3 (A2-2): the offline PIN checks (ADR 0023 §6). One check per cashier
    // who signed in online here: the keyed verifier (never a PIN), the
    // Argon2id salt and cost on a software-key PC, and the counter
    // permissions and limits of that sign-in. Lockouts per cashier (wrong
    // PINs in a row, and locked until an online sign-in), kept apart so a
    // wiped check never unlocks anyone. PIN events wait here
    // for the push (A6), numbered in the order they happened.
    "CREATE TABLE pin_checks (
         membership_id TEXT PRIMARY KEY NOT NULL,
         pin_version INTEGER NOT NULL,
         verifier TEXT NOT NULL,
         salt TEXT,
         argon TEXT,
         online_at_ms INTEGER NOT NULL,
         permissions TEXT NOT NULL,
         limits TEXT NOT NULL
     ) WITHOUT ROWID;
     CREATE TABLE pin_lockouts (
         membership_id TEXT PRIMARY KEY NOT NULL,
         wrong_in_row INTEGER NOT NULL,
         locked INTEGER NOT NULL CHECK (locked IN (0, 1))
     ) WITHOUT ROWID;
     CREATE TABLE pin_events (
         seq INTEGER PRIMARY KEY AUTOINCREMENT,
         id TEXT NOT NULL UNIQUE,
         kind TEXT NOT NULL,
         membership_id TEXT NOT NULL,
         device_time TEXT NOT NULL,
         detail TEXT NOT NULL
     );",
    // 4 (A4-2): held bills, the open bill (one slot: one window) and
    // discarded bills. A bill is the screen's own JSON; the customer only
    // an ID. A discard keeps who, when, the line count and the total, never
    // the lines or the customer, for the push (A6).
    "CREATE TABLE held_bills (
         id TEXT PRIMARY KEY NOT NULL,
         bill TEXT NOT NULL,
         figures TEXT,
         line_count INTEGER NOT NULL,
         total_paise INTEGER,
         held_by TEXT NOT NULL,
         held_by_name TEXT NOT NULL,
         held_at TEXT NOT NULL
     ) WITHOUT ROWID;
     CREATE TABLE open_bill (
         slot INTEGER PRIMARY KEY CHECK (slot = 1),
         membership_id TEXT NOT NULL,
         name TEXT NOT NULL,
         bill_id TEXT NOT NULL,
         bill TEXT NOT NULL,
         figures TEXT,
         line_count INTEGER NOT NULL,
         held_by_name TEXT,
         held_at TEXT,
         recalled_by_name TEXT,
         recalled_at TEXT,
         kept_at TEXT NOT NULL
     );
     CREATE TABLE discarded_bills (
         id TEXT PRIMARY KEY NOT NULL,
         discarded_by TEXT NOT NULL,
         discarded_at TEXT NOT NULL,
         line_count INTEGER NOT NULL,
         total_paise INTEGER
     ) WITHOUT ROWID;",
    // 5 (A5-0): a registered buyer's address, which the pull sends only
    // for a customer with a GSTIN (ADR 0038 amendment of 28 Dec 2026), for
    // their tax invoice (Rule 46). ALTER TABLE puts the columns after
    // sync_generation. Forgetting the cursor makes the next pull a full one,
    // so customers already kept get their addresses; until then the
    // counter keeps working on what it has.
    "ALTER TABLE customers ADD COLUMN address TEXT;
     ALTER TABLE customers ADD COLUMN city TEXT;
     ALTER TABLE customers ADD COLUMN pin_code TEXT;
     DELETE FROM meta WHERE key = 'sync.cursor';",
    // 6 (A5-1): saved bills, the counter's own series and the outbox
    // (ADR 0047 amendment "saving a bill"). A bill keeps its entry exactly
    // as printed (ADR 0044 format v1); the outbox holds what goes to the
    // server, in the device's order, for A6 to push. Kept through a revoke
    // (ADR 0039 §4), and never logged.
    "CREATE TABLE series (
         doc_type TEXT NOT NULL,
         financial_year INTEGER NOT NULL,
         prefix TEXT NOT NULL,
         width INTEGER NOT NULL,
         last_number INTEGER NOT NULL,
         PRIMARY KEY (doc_type, financial_year, prefix)
     ) WITHOUT ROWID;
     CREATE TABLE bills (
         id TEXT PRIMARY KEY NOT NULL,
         doc_type TEXT NOT NULL,
         financial_year INTEGER NOT NULL,
         number TEXT NOT NULL,
         prefix TEXT NOT NULL,
         running_number INTEGER NOT NULL,
         document_date TEXT NOT NULL,
         issued_at TEXT NOT NULL,
         cashier_membership_id TEXT NOT NULL,
         line_count INTEGER NOT NULL,
         total_paise INTEGER NOT NULL,
         entry TEXT NOT NULL,
         held_by_name TEXT,
         held_at TEXT,
         recalled_by_name TEXT,
         recalled_at TEXT,
         print_count INTEGER NOT NULL DEFAULT 0,
         outbox_seq INTEGER NOT NULL,
         UNIQUE (doc_type, financial_year, number)
     ) WITHOUT ROWID;
     CREATE INDEX bills_date ON bills (document_date);
     CREATE TABLE outbox (
         seq INTEGER PRIMARY KEY AUTOINCREMENT,
         id TEXT NOT NULL UNIQUE,
         kind TEXT NOT NULL,
         at TEXT NOT NULL,
         data TEXT NOT NULL,
         accepted_at TEXT
     );",
    // 7 (A5-2): what each saved bill's receipt prints, and every print of
    // a bill (ADR 0047 amendment "printing bills"). `receipt` is the bill
    // as the screen showed it with the shop's header, saved with the bill,
    // so a reprint prints what was saved, never today's names or prices;
    // bills saved before it have none. `bill_prints` is insert-only (its
    // triggers refuse a change or a removal): the receipts, and the A4 and
    // A5 copies as their dialog opened, with who, when, on which printer,
    // and whether the cashier said nothing came out of the last one. Kept
    // through a revoke for A6 to send (ADR 0039 §4), and never logged.
    "ALTER TABLE bills ADD COLUMN receipt TEXT;
     CREATE TABLE bill_prints (
         id INTEGER PRIMARY KEY AUTOINCREMENT,
         bill_id TEXT NOT NULL,
         format TEXT NOT NULL CHECK (format IN ('receipt', 'A4', 'A5')),
         reprint INTEGER NOT NULL CHECK (reprint IN (0, 1)),
         print_number INTEGER NOT NULL CHECK (print_number >= 1),
         nothing_came_out INTEGER NOT NULL DEFAULT 0 CHECK (nothing_came_out IN (0, 1)),
         printer TEXT,
         membership_id TEXT NOT NULL,
         cashier_name TEXT NOT NULL,
         printed_at TEXT NOT NULL
     );
     CREATE INDEX bill_prints_bill ON bill_prints (bill_id);
     CREATE TRIGGER bill_prints_insert_only_update BEFORE UPDATE ON bill_prints
     BEGIN SELECT RAISE(ABORT, 'bill_prints is insert-only'); END;
     CREATE TRIGGER bill_prints_insert_only_delete BEFORE DELETE ON bill_prints
     BEGIN SELECT RAISE(ABORT, 'bill_prints is insert-only'); END;",
    // 8 (A6-1): the outbox numbered per device (ADR 0047 amendment
    // "pushing the outbox"). An entry belongs to the device signed up when
    // it was written; the server counts each device's entries from 1, so
    // `device_seq` is that device's own number, given when the entry is
    // first claimed for a push and never changed. `source` and `source_id`
    // name the row a PIN event, a discard or a reprint was made from, so it
    // is put in the outbox once. Those rows record the device that wrote
    // them (`device_id`), so a later sign-up never sends another device's.
    // Rows written before this have no device: an entry belongs to the
    // device signed up now only if it was written at or after that device
    // signed up; older ones stay on the PC, unsent and not relabelled.
    "ALTER TABLE pin_events ADD COLUMN device_id TEXT;
     ALTER TABLE discarded_bills ADD COLUMN device_id TEXT;
     ALTER TABLE bill_prints ADD COLUMN device_id TEXT;
     ALTER TABLE outbox ADD COLUMN device_id TEXT;
     ALTER TABLE outbox ADD COLUMN device_seq INTEGER;
     ALTER TABLE outbox ADD COLUMN source TEXT;
     ALTER TABLE outbox ADD COLUMN source_id TEXT;
     CREATE UNIQUE INDEX outbox_device_seq ON outbox (device_id, device_seq)
         WHERE device_seq IS NOT NULL;
     CREATE UNIQUE INDEX outbox_source ON outbox (source, source_id)
         WHERE source IS NOT NULL;
     UPDATE outbox SET device_id = (
         SELECT json_extract(value, '$.device_id') FROM meta WHERE key = 'device.identity'
     ) WHERE device_id IS NULL
       AND julianday(at) >= julianday((
         SELECT json_extract(value, '$.signed_up_at') FROM meta WHERE key = 'device.identity'
       ));",
    // 9 (A7-1a): returns at the counter app (ADR 0047 §18). Each pulled
    // cashier keeps the counter permissions and limits a sign-in here
    // would give, and when the pull brought them (`rights_at`), so an
    // offline sign-in takes the fresher of those and its own check's. A
    // credit note keeps its entry exactly as printed (ADR 0044 format v1)
    // and the bill as it was found (`bill`), for its receipt; it is kept
    // through a revoke (ADR 0039 §4), never removed (its trigger refuses),
    // and never logged.
    "ALTER TABLE cashiers ADD COLUMN permissions TEXT;
     ALTER TABLE cashiers ADD COLUMN limits TEXT;
     ALTER TABLE cashiers ADD COLUMN rights_at TEXT;
     CREATE TABLE credit_notes (
         id TEXT PRIMARY KEY NOT NULL,
         bill_id TEXT NOT NULL,
         bill_number TEXT NOT NULL,
         financial_year INTEGER NOT NULL,
         number TEXT NOT NULL,
         prefix TEXT NOT NULL,
         running_number INTEGER NOT NULL,
         document_date TEXT NOT NULL,
         issued_at TEXT NOT NULL,
         cashier_membership_id TEXT NOT NULL,
         line_count INTEGER NOT NULL,
         total_paise INTEGER NOT NULL,
         entry TEXT NOT NULL,
         bill TEXT NOT NULL,
         print_count INTEGER NOT NULL DEFAULT 0,
         outbox_seq INTEGER NOT NULL,
         UNIQUE (financial_year, number)
     ) WITHOUT ROWID;
     CREATE INDEX credit_notes_bill ON credit_notes (bill_id);
     CREATE INDEX credit_notes_date ON credit_notes (document_date);
     CREATE TRIGGER credit_notes_kept BEFORE DELETE ON credit_notes
     BEGIN SELECT RAISE(ABORT, 'credit_notes are kept'); END;",
    // 10 (A7-1c): printing credit notes on the receipt printer (ADR 0047
    // §18). `receipt` is the note as the screen showed it, with the shop's
    // details written in from the store, saved with the note so a reprint
    // prints what was saved, never today's names; notes saved before it
    // have none. `credit_note_prints` is insert-only (its triggers refuse a
    // change or a removal), as `bill_prints` is: every print of a note, with
    // who, when, on which printer, whether the cashier said nothing came
    // out of the last one, and the device signed up then. Kept through a
    // revoke for the push (ADR 0039 §4), and never logged.
    "ALTER TABLE credit_notes ADD COLUMN receipt TEXT;
     CREATE TABLE credit_note_prints (
         id INTEGER PRIMARY KEY AUTOINCREMENT,
         note_id TEXT NOT NULL,
         format TEXT NOT NULL CHECK (format IN ('receipt', 'A4', 'A5')),
         reprint INTEGER NOT NULL CHECK (reprint IN (0, 1)),
         print_number INTEGER NOT NULL CHECK (print_number >= 1),
         nothing_came_out INTEGER NOT NULL DEFAULT 0 CHECK (nothing_came_out IN (0, 1)),
         printer TEXT,
         membership_id TEXT NOT NULL,
         cashier_name TEXT NOT NULL,
         printed_at TEXT NOT NULL,
         device_id TEXT
     );
     CREATE INDEX credit_note_prints_note ON credit_note_prints (note_id);
     CREATE TRIGGER credit_note_prints_insert_only_update BEFORE UPDATE ON credit_note_prints
     BEGIN SELECT RAISE(ABORT, 'credit_note_prints is insert-only'); END;
     CREATE TRIGGER credit_note_prints_insert_only_delete BEFORE DELETE ON credit_note_prints
     BEGIN SELECT RAISE(ABORT, 'credit_note_prints is insert-only'); END;",
    // 11 (A7-2a): exchanges (ADR 0047 §18). An exchange's credit note and
    // its new bill are saved together and travel in one outbox entry, the
    // note's: each row names the other, the bill by `exchange_bill_id` on
    // the note and the note by `exchange_note_id` on the bill, each once.
    // Rows saved before it name none.
    "ALTER TABLE credit_notes ADD COLUMN exchange_bill_id TEXT;
     ALTER TABLE bills ADD COLUMN exchange_note_id TEXT;
     CREATE UNIQUE INDEX credit_notes_exchange ON credit_notes (exchange_bill_id)
         WHERE exchange_bill_id IS NOT NULL;
     CREATE UNIQUE INDEX bills_exchange ON bills (exchange_note_id)
         WHERE exchange_note_id IS NOT NULL;",
    // 12 (A8-1): customers added at billing on this PC (ADR 0047 §19), by
    // the UUID the PC made, queued as `customer` entries with their save
    // (store::customers). `customers_all` is what billing reads: the pulled
    // customers, and this PC's own until the pull brings one back under its
    // UUID. Never logged; a revoke keeps only those the server hasn't
    // acknowledged.
    "CREATE TABLE counter_customers (
         id TEXT PRIMARY KEY NOT NULL,
         name TEXT NOT NULL,
         phone TEXT,
         gstin TEXT,
         state_code TEXT NOT NULL,
         registration_type TEXT NOT NULL,
         added_by TEXT NOT NULL,
         added_at TEXT NOT NULL,
         device_id TEXT
     ) WITHOUT ROWID;
     CREATE INDEX counter_customers_phone ON counter_customers (phone);
     CREATE INDEX counter_customers_gstin ON counter_customers (gstin);
     CREATE VIEW customers_all AS
         SELECT id, name, registration_type, gstin, state_code, customer_group_id, phone,
                credit_limit_paise, credit_days, anonymised_at, archived_at,
                address, city, pin_code, 0 AS local
         FROM customers
         UNION ALL
         SELECT c.id, c.name, c.registration_type, c.gstin, c.state_code, NULL, c.phone,
                NULL, NULL, NULL, NULL, NULL, NULL, NULL, 1
         FROM counter_customers c
         WHERE NOT EXISTS (SELECT 1 FROM customers p WHERE p.id = c.id);",
    // 13 (A8-2): what each customer with a credit limit owes at the
    // counter's company, from a pull's first page (`credit`, A8-0),
    // replaced in full on every one, for the credit left (store::credit).
    // When it was read and when its page was asked for are in `meta`.
    // Pulled data: wiped on a revoke.
    "CREATE TABLE credit_balances (
         party_id TEXT PRIMARY KEY NOT NULL,
         balance_paise INTEGER NOT NULL
     ) WITHOUT ROWID;",
    // 14 (A8-3a): shifts at the counter app (ADR 0047 §19), kept only
    // through store::shifts, each row written with its outbox entry
    // (`shift_open`, `shift_handover`, `shift_close`, `bill_cleared`).
    // Insert-only, as on the server: who holds a shift is its last
    // handover, and it is closed once it has a close. Bills and credit
    // notes name the shift they were saved in. Kept through a revoke, for
    // the push (ADR 0039 §4), and never logged.
    "CREATE TABLE shifts (
         id TEXT PRIMARY KEY NOT NULL,
         business_date TEXT NOT NULL,
         opened_by TEXT NOT NULL,
         opened_by_name TEXT NOT NULL,
         opened_at TEXT NOT NULL,
         float_paise INTEGER NOT NULL CHECK (float_paise >= 0),
         device_id TEXT
     ) WITHOUT ROWID;
     CREATE TABLE shift_handovers (
         n INTEGER PRIMARY KEY AUTOINCREMENT,
         id TEXT NOT NULL UNIQUE,
         shift_id TEXT NOT NULL,
         from_membership_id TEXT NOT NULL,
         to_membership_id TEXT NOT NULL,
         to_name TEXT NOT NULL,
         handed_at TEXT NOT NULL,
         counted_cash_paise INTEGER,
         expected_cash_paise INTEGER
     );
     CREATE INDEX shift_handovers_shift ON shift_handovers (shift_id);
     CREATE TABLE shift_closes (
         shift_id TEXT PRIMARY KEY NOT NULL,
         count_id TEXT NOT NULL UNIQUE,
         closed_by TEXT NOT NULL,
         closed_at TEXT NOT NULL,
         closed_on TEXT NOT NULL,
         blind INTEGER NOT NULL CHECK (blind IN (0, 1)),
         cash_paise INTEGER NOT NULL,
         denominations TEXT,
         upi_paise INTEGER,
         card_paise INTEGER,
         expected_cash_paise INTEGER NOT NULL,
         expected_upi_paise INTEGER NOT NULL,
         expected_card_paise INTEGER NOT NULL,
         credit_paise INTEGER NOT NULL,
         tolerance_paise INTEGER NOT NULL
     ) WITHOUT ROWID;
     CREATE TABLE cleared_bills (
         id TEXT PRIMARY KEY NOT NULL,
         shift_id TEXT NOT NULL,
         cleared_by TEXT NOT NULL,
         cleared_at TEXT NOT NULL,
         line_count INTEGER NOT NULL,
         total_paise INTEGER NOT NULL
     ) WITHOUT ROWID;
     ALTER TABLE bills ADD COLUMN shift_id TEXT;
     ALTER TABLE credit_notes ADD COLUMN shift_id TEXT;
     CREATE INDEX bills_shift ON bills (shift_id) WHERE shift_id IS NOT NULL;
     CREATE INDEX credit_notes_shift ON credit_notes (shift_id) WHERE shift_id IS NOT NULL;
     CREATE TRIGGER shifts_insert_only_update BEFORE UPDATE ON shifts
     BEGIN SELECT RAISE(ABORT, 'shifts is insert-only'); END;
     CREATE TRIGGER shifts_insert_only_delete BEFORE DELETE ON shifts
     BEGIN SELECT RAISE(ABORT, 'shifts is insert-only'); END;
     CREATE TRIGGER shift_handovers_insert_only_update BEFORE UPDATE ON shift_handovers
     BEGIN SELECT RAISE(ABORT, 'shift_handovers is insert-only'); END;
     CREATE TRIGGER shift_handovers_insert_only_delete BEFORE DELETE ON shift_handovers
     BEGIN SELECT RAISE(ABORT, 'shift_handovers is insert-only'); END;
     CREATE TRIGGER shift_closes_insert_only_update BEFORE UPDATE ON shift_closes
     BEGIN SELECT RAISE(ABORT, 'shift_closes is insert-only'); END;
     CREATE TRIGGER shift_closes_insert_only_delete BEFORE DELETE ON shift_closes
     BEGIN SELECT RAISE(ABORT, 'shift_closes is insert-only'); END;
     CREATE TRIGGER cleared_bills_insert_only_update BEFORE UPDATE ON cleared_bills
     BEGIN SELECT RAISE(ABORT, 'cleared_bills is insert-only'); END;
     CREATE TRIGGER cleared_bills_insert_only_delete BEFORE DELETE ON cleared_bills
     BEGIN SELECT RAISE(ABORT, 'cleared_bills is insert-only'); END;",
];

#[derive(Debug, PartialEq, Eq)]
pub enum MigrationError {
    /// The file is from a newer app than this one: it is left untouched.
    Newer {
        found: u32,
        known: u32,
    },
    Failed {
        version: u32,
        detail: String,
    },
}

/// The schema version this app writes.
pub fn latest() -> u32 {
    MIGRATIONS.len() as u32
}

/// Runs whatever hasn't run. Returns the version before and after.
pub fn migrate(conn: &mut Connection) -> Result<(u32, u32), MigrationError> {
    let read = |conn: &Connection| -> Result<u32, MigrationError> {
        conn.pragma_query_value(None, "user_version", |row| row.get::<_, u32>(0))
            .map_err(|e| MigrationError::Failed {
                version: 0,
                detail: e.to_string(),
            })
    };
    let before = read(conn)?;
    if before > latest() {
        return Err(MigrationError::Newer {
            found: before,
            known: latest(),
        });
    }
    for version in before + 1..=latest() {
        let failed = |e: rusqlite::Error| MigrationError::Failed {
            version,
            detail: e.to_string(),
        };
        let tx = conn
            .transaction_with_behavior(TransactionBehavior::Immediate)
            .map_err(failed)?;
        tx.execute_batch(MIGRATIONS[version as usize - 1])
            .map_err(failed)?;
        tx.pragma_update(None, "user_version", version)
            .map_err(failed)?;
        tx.commit().map_err(failed)?;
    }
    Ok((before, latest()))
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn runs_each_migration_once_in_order() {
        let mut conn = Connection::open_in_memory().unwrap();
        assert_eq!(migrate(&mut conn), Ok((0, latest())));
        assert_eq!(migrate(&mut conn), Ok((latest(), latest())));
        let tables: Vec<String> = conn
            .prepare(
                "SELECT name FROM sqlite_master WHERE type = 'table'
                 AND name NOT LIKE 'item\\_search\\_%' ESCAPE '\\' ORDER BY name",
            )
            .unwrap()
            .query_map([], |row| row.get(0))
            .unwrap()
            .collect::<Result<_, _>>()
            .unwrap();
        let mut expected: Vec<&str> = crate::store::synced::TABLES
            .iter()
            .map(|table| table.name)
            .collect();
        expected.extend([
            "bill_prints",
            "bills",
            "cashiers",
            "cleared_bills",
            "counter_customers",
            "credit_balances",
            "credit_note_prints",
            "credit_notes",
            "discarded_bills",
            "escrow_blobs",
            "held_bills",
            "item_search",
            "meta",
            "open_bill",
            "outbox",
            "pin_checks",
            "pin_events",
            "pin_lockouts",
            "series",
            "settings",
            "shift_closes",
            "shift_handovers",
            "shifts",
            "sqlite_sequence",
        ]);
        expected.sort();
        assert_eq!(tables, expected);
    }

    #[test]
    fn each_pulled_table_has_the_columns_the_pull_sends() {
        let mut conn = Connection::open_in_memory().unwrap();
        migrate(&mut conn).unwrap();
        for table in crate::store::synced::TABLES {
            let columns: Vec<String> = conn
                .prepare(&format!(
                    "SELECT name FROM pragma_table_info('{}')",
                    table.name
                ))
                .unwrap()
                .query_map([], |row| row.get(0))
                .unwrap()
                .collect::<Result<_, _>>()
                .unwrap();
            // A later migration's ALTER TABLE adds columns at the end, after
            // sync_generation: the same columns, in any order after the ID.
            assert_eq!(columns[0], "id", "{}", table.name);
            let mut columns = columns;
            columns.sort();
            let mut expected = vec!["id".to_string(), "sync_generation".to_string()];
            expected.extend(table.columns.iter().map(|(name, _)| name.to_string()));
            expected.sort();
            assert_eq!(columns, expected, "{}", table.name);
        }
    }

    #[test]
    fn migration_5_keeps_the_customers_and_forgets_the_cursor() {
        let mut conn = Connection::open_in_memory().unwrap();
        for sql in &MIGRATIONS[..4] {
            conn.execute_batch(sql).unwrap();
        }
        conn.pragma_update(None, "user_version", 4).unwrap();
        conn.execute_batch(
            "INSERT INTO customers (id, name, gstin, sync_generation)
                 VALUES ('0194f3a0-0000-7000-8000-000000000026', 'Asha Traders', '27AAPFU0939F1ZV', 1);
             INSERT INTO meta (key, value) VALUES ('sync.cursor', 'recorded-cursor-1'), ('sync.generation', '1');",
        )
        .unwrap();

        assert_eq!(migrate(&mut conn), Ok((4, latest())));

        let (name, address): (String, Option<String>) = conn
            .query_row("SELECT name, address FROM customers", [], |row| {
                Ok((row.get(0)?, row.get(1)?))
            })
            .unwrap();
        assert_eq!((name.as_str(), address), ("Asha Traders", None));
        let kept: Vec<String> = conn
            .prepare("SELECT key FROM meta ORDER BY key")
            .unwrap()
            .query_map([], |row| row.get(0))
            .unwrap()
            .collect::<Result<_, _>>()
            .unwrap();
        assert_eq!(kept, ["sync.generation"], "the next pull is a full one");
    }

    #[test]
    fn no_pulled_table_has_a_foreign_key() {
        let mut conn = Connection::open_in_memory().unwrap();
        migrate(&mut conn).unwrap();
        let keys: i64 = conn
            .query_row(
                "SELECT count(*) FROM sqlite_master m, pragma_foreign_key_list(m.name) WHERE m.type = 'table'",
                [],
                |row| row.get(0),
            )
            .unwrap();
        assert_eq!(keys, 0);
    }

    #[test]
    fn leaves_a_newer_file_alone() {
        let mut conn = Connection::open_in_memory().unwrap();
        conn.pragma_update(None, "user_version", latest() + 1)
            .unwrap();
        assert_eq!(
            migrate(&mut conn),
            Err(MigrationError::Newer {
                found: latest() + 1,
                known: latest()
            })
        );
    }

    #[test]
    fn a_failed_migration_changes_nothing() {
        let mut conn = Connection::open_in_memory().unwrap();
        // A table already there makes migration 1 fail partway.
        conn.execute_batch("CREATE TABLE escrow_blobs (x)").unwrap();
        let error = migrate(&mut conn).unwrap_err();
        assert!(matches!(error, MigrationError::Failed { version: 1, .. }));
        let version: u32 = conn
            .pragma_query_value(None, "user_version", |row| row.get(0))
            .unwrap();
        assert_eq!(version, 0);
        let meta: i64 = conn
            .query_row(
                "SELECT count(*) FROM sqlite_master WHERE name = 'meta'",
                [],
                |row| row.get(0),
            )
            .unwrap();
        assert_eq!(meta, 0, "migration 1's first table was rolled back");
    }
}
