//! The applier on the recorded pull answers
//! (`server/tests/Fixtures/sync/pull-answers.json`, held to the server's
//! pull by `PullFixtureTest`).

use rusqlite::Connection;
use serde_json::{json, Value};

use super::*;
use crate::store::migrations::migrate;
use crate::store::search::{self, By};
use crate::store::settings::{CounterSettings, Paper, Rounding};

const ANSWERS: &str = include_str!("../../../../../server/tests/Fixtures/sync/pull-answers.json");
const NOW: &str = "2026-12-26T10:15:00.000Z";

fn answers() -> Vec<Value> {
    let fixture: Value = serde_json::from_str(ANSWERS).unwrap();
    fixture["pages"]
        .as_array()
        .unwrap()
        .iter()
        .map(|page| page["answer"].clone())
        .collect()
}

fn database() -> Connection {
    let mut conn = Connection::open_in_memory().unwrap();
    migrate(&mut conn).unwrap();
    conn
}

fn count(conn: &Connection, table: &str) -> i64 {
    conn.query_row(&format!("SELECT count(*) FROM {table}"), [], |row| {
        row.get(0)
    })
    .unwrap()
}

/// The item names found for this text, and how.
fn found(conn: &Connection, text: &str) -> (By, Vec<String>) {
    let (by, found) = search::find(conn, text).unwrap();
    (by, found.into_iter().map(|item| item.name).collect())
}

fn names(conn: &Connection, text: &str) -> Vec<String> {
    found(conn, text).1
}

#[test]
fn applies_the_recorded_pull_answers_in_order() {
    let mut conn = database();
    let pages = answers();
    assert_eq!(pages.len(), 5);

    // 1. A full pull begins: the kurta's variant is there, its item isn't.
    let applied = apply(&mut conn, &pages[0], NOW).unwrap();
    assert!(applied.first_page && applied.full_pull && !applied.finished);
    assert_eq!(applied.rows, 13);
    assert_eq!(
        next_cursor(&conn).unwrap().as_deref(),
        Some("recorded-cursor-1")
    );
    assert_eq!(meta(&conn, GENERATION).unwrap().as_deref(), Some("1"));
    assert_eq!(count(&conn, "cashiers"), 2);
    assert_eq!(count(&conn, "settings"), 12);
    assert_eq!(meta(&conn, ESCROW_KEY_ID).unwrap(), None);
    assert_eq!(meta(&conn, ESCROW_STORED).unwrap().as_deref(), Some("[]"));
    assert_eq!(meta(&conn, ACCEPTED_THROUGH).unwrap().as_deref(), Some("0"));
    let series = crate::store::series::load(&conn).unwrap();
    assert_eq!(series.len(), 6);
    assert!(
        series.iter().all(|s| s.last_number == 0),
        "nothing numbered yet"
    );
    assert_eq!(count(&conn, "item_variants"), 4);
    assert!(
        names(&conn, "kurta").is_empty(),
        "a variant waits for its item"
    );
    assert!(names(&conn, "KRT-M-BLU").is_empty());
    assert_eq!(names(&conn, "बासमती"), ["बासमती चावल"]);
    assert_eq!(
        found(&conn, "RICE-5KG"),
        (By::Sku, vec!["बासमती चावल".to_string()])
    );

    // 2. The full pull ends: the item arrives, and the kurta can be found.
    let applied = apply(&mut conn, &pages[1], NOW).unwrap();
    assert!(applied.finished && applied.full_pull && !applied.first_page);
    assert_eq!(applied.pruned, 0, "nothing older than this pull");
    assert_eq!(applied.dropped, 0, "the supplier was never kept");
    assert_eq!(meta(&conn, FULL_PULL).unwrap(), None);
    assert_eq!(meta(&conn, FINISHED_AT).unwrap().as_deref(), Some(NOW));
    assert_eq!(names(&conn, "cotton kur"), ["Cotton Kurta"]);
    assert_eq!(
        names(&conn, "blue"),
        ["Cotton Kurta"],
        "option values are found"
    );
    assert_eq!(
        found(&conn, "krt-m-blu"),
        (By::Sku, vec!["Cotton Kurta".to_string()])
    );
    assert_eq!(
        found(&conn, "036000291452"),
        (By::Barcode, vec!["Cotton Kurta".to_string()]),
        "a scanned UPC-A finds the EAN-13 kept"
    );
    let (_, dal_box) = search::find(&conn, "8901234500002").unwrap();
    let pack = dal_box[0]
        .pack
        .as_ref()
        .expect("the pack barcode names its pack");
    assert_eq!(
        (pack.factor.as_deref(), pack.price_paise),
        (Some("12.000"), Some(190_000))
    );
    assert_eq!(names(&conn, "asha"), ["बासमती चावल"], "brands are found");
    assert_eq!(count(&conn, "customers"), 2);
    let addresses: Vec<(String, Option<String>, Option<String>)> = conn
        .prepare("SELECT name, address, pin_code FROM customers ORDER BY name")
        .unwrap()
        .query_map([], |row| Ok((row.get(0)?, row.get(1)?, row.get(2)?)))
        .unwrap()
        .collect::<Result<_, _>>()
        .unwrap();
    assert_eq!(
        addresses,
        [
            (
                "Asha Traders".to_string(),
                Some("Shop 4, Laxmi Road".to_string()),
                Some("411030".to_string())
            ),
            ("Meena Joshi".to_string(), None, None),
        ],
        "an address only with a GSTIN"
    );

    // 3. The next pull: cashiers and settings replaced, a rename, archives.
    let applied = apply(&mut conn, &pages[2], NOW).unwrap();
    assert!(applied.first_page && applied.finished && !applied.full_pull);
    assert_eq!(applied.dropped, 1, "Meena is no longer a customer");
    assert_eq!(
        meta(&conn, GENERATION).unwrap().as_deref(),
        Some("1"),
        "not a full pull"
    );
    assert_eq!(count(&conn, "cashiers"), 1);
    let pin_version: i64 = conn
        .query_row("SELECT pin_version FROM cashiers", [], |row| row.get(0))
        .unwrap();
    assert_eq!(pin_version, 2);
    let settings = CounterSettings::load(&conn).unwrap();
    assert_eq!(settings.rounding(), Rounding::FiftyPaise);
    assert_eq!(settings.paper(), Paper::Thermal58);
    assert_eq!(settings.scan_max_gap_ms(), 50);
    assert_eq!(settings.unpushed_warning_hours(), 12);
    assert_eq!(meta(&conn, ESCROW_KEY_ID).unwrap().as_deref(), Some("v1"));
    assert_eq!(meta(&conn, ACCEPTED_THROUGH).unwrap().as_deref(), Some("2"));
    let series = crate::store::series::load(&conn).unwrap();
    let invoices = crate::store::series::find(&series, "sales_invoice", 2026).unwrap();
    assert_eq!(
        (invoices.prefix.as_str(), invoices.last_number),
        ("P1/2627/", 41),
        "replaced by the next first page"
    );
    assert_eq!(names(&conn, "arhar"), ["Arhar Dal (तुअर दाल)"]);
    assert_eq!(names(&conn, "तुअर"), ["Arhar Dal (तुअर दाल)"]);
    assert!(
        names(&conn, "toor").is_empty(),
        "the old name is gone from the index"
    );
    assert!(
        names(&conn, "cafe").is_empty(),
        "an archived variant isn't found"
    );
    assert!(
        names(&conn, "8901234511114").is_empty(),
        "nor an archived barcode"
    );
    assert_eq!(count(&conn, "customers"), 1);

    // 4. The server can't use the cursor: forget it, keep the data.
    let applied = apply(&mut conn, &pages[3], NOW).unwrap();
    assert!(applied.resync);
    assert_eq!(next_cursor(&conn).unwrap(), None);
    assert_eq!(
        names(&conn, "बासमती"),
        ["बासमती चावल"],
        "the counter keeps working"
    );

    // 5. A full pull after a restore: what it doesn't bring is dropped.
    let applied = apply(&mut conn, &pages[4], NOW).unwrap();
    assert!(applied.first_page && applied.full_pull && applied.finished);
    assert_eq!(meta(&conn, GENERATION).unwrap().as_deref(), Some("2"));
    assert_eq!(applied.pruned, 15);
    for (table, left) in [
        ("units", 2),
        ("unit_conversions", 0),
        ("item_categories", 0),
        ("items", 2),
        ("item_variants", 2),
        ("item_packs", 0),
        ("item_barcodes", 1),
        ("price_lists", 0),
        ("price_list_prices", 0),
        ("customer_groups", 0),
        ("customers", 1),
        ("company_directors", 0),
    ] {
        assert_eq!(count(&conn, table), left, "{table}");
    }
    assert!(names(&conn, "kurta").is_empty());
    assert!(names(&conn, "036000291452").is_empty());
    assert_eq!(names(&conn, "toor"), ["Toor Dal"]);
    assert_eq!(names(&conn, "चावल"), ["बासमती चावल"]);
    assert_eq!(count(&conn, "item_search"), 2, "the index was rebuilt");
}

#[test]
fn rows_apply_in_any_order() {
    let pages = answers();
    let mut forward = database();
    apply(&mut forward, &pages[0], NOW).unwrap();
    apply(&mut forward, &pages[1], NOW).unwrap();

    // The second page's rows first: barcodes, packs, prices and the
    // kurta's item before units, tax rates and the other items. (Within a
    // page, tables come in name order, so item_variants is applied before
    // items there too.)
    let mut backward = database();
    let first = &pages[0];
    let late = &pages[1];
    let children_first = json!({
        "cashiers": first["cashiers"], "settings": first["settings"], "escrow": first["escrow"],
        "changes": late["changes"], "has_more": true, "cursor": "recorded-cursor-1", "accepted_through": 0,
    });
    let parents_last = json!({
        "changes": first["changes"], "has_more": false, "cursor": "recorded-cursor-2", "accepted_through": 0,
    });
    apply(&mut backward, &children_first, NOW).unwrap();
    apply(&mut backward, &parents_last, NOW).unwrap();

    for table in crate::store::synced::TABLES
        .iter()
        .map(|t| t.name)
        .chain(["item_search"])
    {
        assert_eq!(count(&backward, table), count(&forward, table), "{table}");
    }
    for text in ["kurta", "बासमती", "8901234500002", "krt-m-blu", "asha"] {
        assert_eq!(found(&backward, text), found(&forward, text), "{text}");
    }
}

#[test]
fn a_page_applied_twice_changes_nothing_more() {
    let pages = answers();
    let mut conn = database();
    apply(&mut conn, &pages[0], NOW).unwrap();
    apply(&mut conn, &pages[1], NOW).unwrap();
    let before: Vec<i64> = crate::store::synced::TABLES
        .iter()
        .map(|t| count(&conn, t.name))
        .collect();
    apply(&mut conn, &pages[1], NOW).unwrap();
    let after: Vec<i64> = crate::store::synced::TABLES
        .iter()
        .map(|t| count(&conn, t.name))
        .collect();
    assert_eq!(before, after);
    assert_eq!(count(&conn, "item_search"), 4);
}

#[test]
fn a_malformed_page_is_refused_whole_and_names_no_value() {
    let pages = answers();
    type Spoil = Box<dyn Fn(&mut Value)>;
    let cases: Vec<(&str, Spoil, &str)> = vec![
        (
            "a price as text",
            Box::new(|page| page["changes"]["item_variants"][1]["mrp_paise"] = json!("18000")),
            "item_variants[1].mrp_paise",
        ),
        (
            "a column missing",
            Box::new(|page| {
                page["changes"]["items"][0]
                    .as_object_mut()
                    .unwrap()
                    .remove("tax_rate_id");
            }),
            "items[0].tax_rate_id",
        ),
        (
            "an ID that isn't one",
            Box::new(|page| page["changes"]["brands"][0]["id"] = json!("asha")),
            "brands[0].id",
        ),
        (
            "a decimal as a float",
            Box::new(|page| page["changes"]["tax_rate_versions"][0]["rate"] = json!(5.0)),
            "tax_rate_versions[0].rate",
        ),
        (
            "a timestamp in another form",
            Box::new(|page| page["changes"]["units"][0]["archived_at"] = json!("26/12/2026")),
            "units[0].archived_at",
        ),
        (
            "no cursor",
            Box::new(|page| {
                page.as_object_mut().unwrap().remove("cursor");
            }),
            "cursor",
        ),
        (
            "a cashier's PIN version as text",
            Box::new(|page| page["cashiers"][0]["pin_version"] = json!("1")),
            "cashiers[0].pin_version",
        ),
        (
            "an escrow key that isn't one",
            Box::new(|page| page["escrow"]["key_id"] = json!("current")),
            "escrow.key_id",
        ),
    ];

    for (what, spoil, at) in cases {
        let mut conn = database();
        let mut page = pages[0].clone();
        spoil(&mut page);
        let error = apply(&mut conn, &page, NOW).unwrap_err();
        assert_eq!(error, PullError::Malformed(at.to_string()), "{what}");
        assert!(!error.to_string().contains("18000") && !error.to_string().contains("asha"));
        for table in crate::store::synced::TABLES
            .iter()
            .map(|t| t.name)
            .chain(["cashiers", "settings", "meta"])
        {
            assert_eq!(count(&conn, table), 0, "{what}: {table} kept nothing");
        }
    }
}

#[test]
fn a_table_or_column_this_app_doesnt_know_is_skipped() {
    let mut conn = database();
    let mut page = answers()[0].clone();
    page["changes"]["gift_cards"] = json!([{ "id": "0194f3a0-0000-7000-8000-00000000ffff" }]);
    page["changes"]["brands"][0]["logo"] = json!("asha.png");
    let applied = apply(&mut conn, &page, NOW).unwrap();
    assert_eq!(applied.skipped_tables, ["gift_cards"]);
    assert_eq!(applied.skipped_columns, 1);
    assert_eq!(count(&conn, "brands"), 1);
}

#[test]
fn a_full_pull_interrupted_resumes_and_prunes_only_when_it_ends() {
    let pages = answers();
    let mut conn = database();
    for page in &pages[..3] {
        apply(&mut conn, page, NOW).unwrap();
    }
    apply(&mut conn, &pages[3], NOW).unwrap();

    // The new full pull's first page, in two parts: the app stops after
    // the first and resumes from the cursor it kept.
    let mut part = pages[4].clone();
    part["has_more"] = json!(true);
    part["cursor"] = json!("recorded-cursor-4");
    let applied = apply(&mut conn, &part, NOW).unwrap();
    assert!(applied.full_pull && !applied.finished);
    assert_eq!(applied.pruned, 0);
    assert_eq!(
        count(&conn, "item_packs"),
        1,
        "kept until the full pull ends"
    );
    assert_eq!(meta(&conn, FULL_PULL).unwrap().as_deref(), Some("2"));

    let end = json!({ "changes": {}, "has_more": false, "cursor": "recorded-cursor-5", "accepted_through": 2 });
    let applied = apply(&mut conn, &end, NOW).unwrap();
    assert!(applied.full_pull && applied.finished);
    assert_eq!(applied.pruned, 15);
    assert_eq!(count(&conn, "item_packs"), 0);
}

#[test]
fn checks_the_forms_the_server_sends() {
    assert!(is_id("0194f3a0-0000-7000-8000-000000000001"));
    assert!(!is_id("0194f3a0-0000-7000-8000-00000000000"));
    assert!(!is_id("0194f3a0x0000-7000-8000-000000000001"));
    for ok in ["5", "5.000", "-0.5", "1000.125"] {
        assert!(is_decimal(ok), "{ok}");
    }
    for bad in ["", "5.", ".5", "1e3", "5,0", "--1"] {
        assert!(!is_decimal(bad), "{bad}");
    }
    assert!(is_date("2026-12-26"));
    assert!(!is_date("26-12-2026"));
    assert!(is_timestamp("2026-12-26T10:15:00Z"));
    assert!(!is_timestamp("2026-12-26T10:15:00+05:30"));
    assert!(
        !is_timestamp("२०२६-12-26T10:15:00Z"),
        "not ASCII: refused, not a panic"
    );
}
