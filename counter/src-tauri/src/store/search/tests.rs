use rusqlite::Connection;
use serde_json::{json, Value};

use super::*;
use crate::store::migrations::migrate;
use crate::store::pull;

const NOW: &str = "2026-12-26T10:15:00.000Z";

fn id(n: usize) -> String {
    format!("0194f3a0-0000-7000-8000-{n:012}")
}

fn item(n: usize, name: &str) -> Value {
    json!({
        "id": id(n), "name": name, "kind": "goods", "category_id": null, "brand_id": null,
        "hsn_code": null, "tax_rate_id": null, "base_unit_id": null, "prices_include_tax": true,
        "archived_at": null,
    })
}

fn variant(n: usize, item: usize, sku: Option<&str>) -> Value {
    json!({
        "id": id(n), "item_id": id(item), "sku": sku, "options": [], "mrp_paise": 1000,
        "sale_price_paise": 900, "is_default": true, "archived_at": null,
    })
}

/// A database holding these items, one variant each (variant n + 10,000).
fn with_items(names: &[&str]) -> Connection {
    let mut conn = Connection::open_in_memory().unwrap();
    migrate(&mut conn).unwrap();
    let items: Vec<Value> = names
        .iter()
        .enumerate()
        .map(|(n, name)| item(n + 1, name))
        .collect();
    let variants: Vec<Value> = (1..=names.len())
        .map(|n| variant(n + 10_000, n, None))
        .collect();
    apply(
        &mut conn,
        json!({ "items": items, "item_variants": variants }),
    );
    conn
}

fn apply(conn: &mut Connection, changes: Value) {
    let page = json!({
        "cashiers": [], "settings": {}, "changes": changes, "has_more": true,
        "cursor": "test-cursor", "accepted_through": 0,
    });
    pull::apply(conn, &page, NOW).unwrap();
}

fn found_names(conn: &Connection, text: &str) -> Vec<String> {
    let mut found: Vec<String> = names(conn, text)
        .unwrap()
        .into_iter()
        .map(|f| f.name)
        .collect();
    found.sort();
    found
}

#[test]
fn builds_quoted_prefix_terms_all_required() {
    assert_eq!(
        fts_query("asha basmati 5 kg").as_deref(),
        Some("\"asha\"* \"basmati\"* \"5\"* \"kg\"*")
    );
    assert_eq!(
        fts_query("  बासमती   चा ").as_deref(),
        Some("\"बासमती\"* \"चा\"*")
    );
    assert_eq!(
        fts_query("say \"hi\"").as_deref(),
        Some("\"say\"* \"\"\"hi\"\"\"*")
    );
    assert_eq!(fts_query("- / *"), None, "nothing to search for");
    assert_eq!(
        fts_query("OR AND NOT").as_deref(),
        Some("\"OR\"* \"AND\"* \"NOT\"*")
    );
    assert_eq!(fts_query(&"a ".repeat(20)).unwrap().matches('*').count(), 8);
}

#[test]
fn typed_syntax_is_searched_for_not_obeyed() {
    let conn = with_items(&["Rice NEAR Dal", "Sugar"]);
    for text in [
        "NEAR(", "\"", "rice OR", "sugar*", "-sugar", "^rice", "col:rice", "rice\"*",
    ] {
        assert!(names(&conn, text).is_ok(), "{text}");
    }
    assert_eq!(found_names(&conn, "near"), ["Rice NEAR Dal"]);
}

#[test]
fn keeps_devanagari_vowel_signs_inside_words() {
    let conn = with_items(&["चावल", "चीनी", "दाल", "दलिया", "किताब", "काजू", "मूँग दाल"]);
    assert_eq!(found_names(&conn, "चाव"), ["चावल"]);
    assert_eq!(found_names(&conn, "चावल"), ["चावल"]);
    assert_eq!(found_names(&conn, "ची"), ["चीनी"]);
    assert_eq!(found_names(&conn, "दाल"), ["दाल", "मूँग दाल"]);
    assert_eq!(found_names(&conn, "दल"), ["दलिया"], "दल is not दाल");
    assert_eq!(found_names(&conn, "का"), ["काजू"], "का is not कि");
    assert_eq!(found_names(&conn, "कि"), ["किताब"]);
    assert_eq!(found_names(&conn, "मूँ"), ["मूँग दाल"], "candrabindu kept too");
}

#[test]
fn fts5s_default_tokenizer_would_split_hindi_words() {
    // Why the index sets categories 'L* N* Co M*': without M*, vowel signs
    // separate words, so "का" (क + ा) finds "किताब" (क + ि + त…) as well.
    let conn = Connection::open_in_memory().unwrap();
    conn.execute_batch(
        "CREATE VIRTUAL TABLE plain USING fts5(name, tokenize = 'unicode61 remove_diacritics 2');
         INSERT INTO plain (name) VALUES ('किताब'), ('काजू');",
    )
    .unwrap();
    let found: i64 = conn
        .query_row(
            "SELECT count(*) FROM plain WHERE plain MATCH ?1",
            [fts_query("का").unwrap()],
            |row| row.get(0),
        )
        .unwrap();
    assert_eq!(found, 2);
}

#[test]
fn finds_latin_names_without_their_accents() {
    let conn = with_items(&["Café Coffee", "Naïve Tea", "Coffee Mug"]);
    assert_eq!(found_names(&conn, "cafe"), ["Café Coffee"]);
    assert_eq!(found_names(&conn, "CAFÉ"), ["Café Coffee"]);
    assert_eq!(found_names(&conn, "naive"), ["Naïve Tea"]);
    assert_eq!(found_names(&conn, "coff"), ["Café Coffee", "Coffee Mug"]);
    assert_eq!(
        found_names(&conn, "coffee mug"),
        ["Coffee Mug"],
        "every word is required"
    );
}

#[test]
fn finds_twenty_names_at_most() {
    let names: Vec<String> = (1..=30).map(|n| format!("Shampoo {n}")).collect();
    let refs: Vec<&str> = names.iter().map(String::as_str).collect();
    let conn = with_items(&refs);
    assert_eq!(super::names(&conn, "sham").unwrap().len(), LIMIT);
    assert_eq!(super::names(&conn, "shampoo 17").unwrap().len(), 1);
}

#[test]
fn looks_codes_up_by_barcode_then_sku() {
    let mut conn = with_items(&["Rice", "Dal", "Soap"]);
    apply(
        &mut conn,
        json!({
            "item_variants": [variant(10_001, 1, Some("RICE-5")), variant(10_002, 2, Some("8901234567890"))],
            "item_barcodes": [
                { "id": id(20_001), "variant_id": id(10_001), "pack_id": null, "barcode": "8901234567890",
                  "symbology": "ean13", "archived_at": null },
                { "id": id(20_002), "variant_id": id(10_003), "pack_id": null, "barcode": "0036000291452",
                  "symbology": "upca", "archived_at": null },
            ],
        }),
    );
    let (by, found) = find(&conn, " 8901234567890 ").unwrap();
    assert_eq!(
        (by, found[0].name.as_str()),
        (By::Barcode, "Rice"),
        "the barcode wins over a SKU"
    );
    let (by, found) = find(&conn, "rice-5").unwrap();
    assert_eq!(
        (by, found[0].name.as_str()),
        (By::Sku, "Rice"),
        "SKUs are kept upper-case"
    );
    let (by, found) = find(&conn, "036000291452").unwrap();
    assert_eq!((by, found[0].name.as_str()), (By::Barcode, "Soap"));
    let (by, found) = find(&conn, "dal").unwrap();
    assert_eq!((by, found[0].name.as_str()), (By::Name, "Dal"));
    assert_eq!(find(&conn, "4006381333931").unwrap(), (By::Nothing, vec![]));
    assert_eq!(find(&conn, "").unwrap(), (By::Nothing, vec![]));
}

#[test]
fn finds_only_what_can_be_sold() {
    let mut conn = with_items(&["Rice", "Dal", "Soap", "Oil"]);
    apply(
        &mut conn,
        json!({
            "items": [{ "id": id(2), "name": "Dal", "kind": "goods", "category_id": null, "brand_id": null,
                        "hsn_code": null, "tax_rate_id": null, "base_unit_id": null,
                        "prices_include_tax": true, "archived_at": "2026-12-20T00:00:00Z" }],
            "item_variants": [
                { "id": id(10_003), "item_id": id(3), "sku": null, "options": [], "mrp_paise": 1, "sale_price_paise": 1,
                  "is_default": true, "archived_at": "2026-12-20T00:00:00Z" },
                variant(10_099, 99, Some("ORPHAN")),
            ],
            "item_packs": [{ "id": id(30_001), "item_id": id(4), "unit_id": null, "factor": "6.000",
                             "purpose": "sale", "price_paise": 5000, "archived_at": "2026-12-20T00:00:00Z" }],
            "item_barcodes": [
                { "id": id(20_001), "variant_id": id(10_001), "pack_id": null, "barcode": "1111",
                  "symbology": "other", "archived_at": "2026-12-20T00:00:00Z" },
                { "id": id(20_004), "variant_id": id(10_004), "pack_id": id(30_001), "barcode": "4444",
                  "symbology": "other", "archived_at": null },
                { "id": id(20_005), "variant_id": id(10_004), "pack_id": id(30_404), "barcode": "5555",
                  "symbology": "other", "archived_at": null },
            ],
        }),
    );
    assert_eq!(found_names(&conn, "rice"), ["Rice"]);
    assert!(found_names(&conn, "dal").is_empty(), "an archived item");
    assert!(found_names(&conn, "soap").is_empty(), "an archived variant");
    assert!(
        barcode(&conn, "1111").unwrap().is_empty(),
        "an archived barcode"
    );
    assert!(
        barcode(&conn, "4444").unwrap().is_empty(),
        "an archived pack"
    );
    assert!(
        barcode(&conn, "5555").unwrap().is_empty(),
        "a pack not arrived yet"
    );
    assert!(
        sku(&conn, "ORPHAN").unwrap().is_empty(),
        "a variant whose item hasn't arrived"
    );
    assert_eq!(found_names(&conn, "oil"), ["Oil"]);
}

#[test]
fn a_brand_renamed_or_archived_changes_what_finds_its_items() {
    let mut conn = with_items(&["Basmati Rice"]);
    let brand = |name: &str, archived: Value| json!({ "brands": [{ "id": id(40_001), "name": name, "archived_at": archived }] });
    let mut rice = item(1, "Basmati Rice");
    rice["brand_id"] = json!(id(40_001));
    apply(&mut conn, json!({ "items": [rice] }));
    assert!(
        found_names(&conn, "asha").is_empty(),
        "the brand hasn't arrived"
    );
    apply(&mut conn, brand("Asha", Value::Null));
    assert_eq!(found_names(&conn, "asha rice"), ["Basmati Rice"]);
    apply(&mut conn, brand("Tara", Value::Null));
    assert!(found_names(&conn, "asha").is_empty());
    assert_eq!(found_names(&conn, "tara"), ["Basmati Rice"]);
    apply(&mut conn, brand("Tara", json!("2026-12-20T00:00:00Z")));
    assert!(found_names(&conn, "tara").is_empty());
    assert_eq!(found_names(&conn, "basmati"), ["Basmati Rice"]);
}

#[test]
fn the_lookups_use_their_indexes() {
    let conn = with_items(&["Rice"]);
    let plan = |sql: &str| -> String {
        let mut statement = conn.prepare(&format!("EXPLAIN QUERY PLAN {sql}")).unwrap();
        let rows = statement
            .query_map([], |row| row.get::<_, String>(3))
            .unwrap()
            .collect::<Result<Vec<_>, _>>()
            .unwrap();
        rows.join(" | ")
    };
    assert!(
        plan("SELECT * FROM item_barcodes WHERE barcode = 'x'").contains("item_barcodes_barcode")
    );
    assert!(plan("SELECT * FROM item_variants WHERE sku = 'x'").contains("item_variants_sku"));
    assert!(plan("SELECT * FROM item_variants WHERE item_id = 'x'").contains("item_variants_item"));
}
