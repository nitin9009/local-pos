//! Lookup timings with 20,000 variants (A3-2, NFR-2, ADR 0047 §8).
//!
//! Both tests are ignored, so CI never runs them; they are run by hand,
//! in a release build, on the dev PC and on the reference PC
//! (runbook `counter-timing.md`):
//!
//! - `lookup_timings_with_20000_variants` builds an encrypted database in
//!   a scratch folder through the real applier, times each kind of lookup
//!   (the "query" part of the budget) and prints a table.
//! - `seed_the_apps_database_for_timing` puts the same 20,000 variants into
//!   the app's own database, for timing the whole search from the screen
//!   (query, IPC and render). It runs only with
//!   `LOCAL_POS_SEED_TIMING=yes`, and only into a database that has never
//!   pulled from a server. Its rows go when the first real pull runs: the
//!   server can't read the placeholder cursor, answers `full_resync`, and
//!   the full pull that follows drops every row it doesn't bring.

use std::time::Instant;

use serde_json::{json, Value};

use super::*;
use crate::store::pull;

const VARIANTS: usize = 20_000;
const PAGE: usize = 500;
/// What a seeded database's cursor says, so a real pull starts over.
const SEED_CURSOR: &str = "timing-seed-not-a-server-cursor";

const BRANDS: [&str; 50] = [
    "Asha",
    "Tara",
    "Shakti",
    "Gold Leaf",
    "Sunrise",
    "Himalaya Valley",
    "Ganga",
    "Nirmal",
    "Kesar",
    "Amrit",
    "Sagar",
    "Vimal",
    "Prakash",
    "Shree",
    "Laxmi",
    "Annapurna",
    "Swastik",
    "Mangal",
    "Navratna",
    "Sona",
    "Moti",
    "Hira",
    "Rajdhani",
    "Pushp",
    "Kamal",
    "Gulab",
    "Chandan",
    "Tulsi",
    "Neem Tree",
    "Ruchi",
    "Patanjali Farms",
    "Desi Swad",
    "Ghar Ka",
    "Maa",
    "Bharat",
    "Indus",
    "Deccan",
    "Malabar",
    "Kaveri",
    "Narmada",
    "आशा",
    "तारा",
    "शक्ति",
    "गंगा",
    "केसर",
    "अमृत",
    "लक्ष्मी",
    "अन्नपूर्णा",
    "स्वस्तिक",
    "मंगल",
];
const PRODUCTS: [&str; 40] = [
    "Basmati Rice",
    "Sona Masoori Rice",
    "Toor Dal",
    "Moong Dal",
    "Chana Dal",
    "Wheat Atta",
    "Sugar",
    "Rock Salt",
    "Turmeric Powder",
    "Red Chilli Powder",
    "Coriander Powder",
    "Garam Masala",
    "Mustard Oil",
    "Sunflower Oil",
    "Groundnut Oil",
    "Desi Ghee",
    "Herbal Shampoo",
    "Anti-dandruff Shampoo",
    "Bathing Soap",
    "Detergent Powder",
    "Dishwash Bar",
    "Tea Leaves",
    "Instant Coffee",
    "Glucose Biscuits",
    "Cream Biscuits",
    "Namkeen Mixture",
    "Poha",
    "Suji",
    "Besan",
    "Jaggery",
    "बासमती चावल",
    "तुअर दाल",
    "मूँग दाल",
    "गेहूँ आटा",
    "चीनी",
    "हल्दी पाउडर",
    "सरसों तेल",
    "देसी घी",
    "चाय पत्ती",
    "नमकीन",
];
const LINES: [&str; 5] = ["Classic", "Premium", "Gold", "Family Pack", "Value"];
const SIZES: [&str; 2] = ["500 g", "5 kg"];

fn seed_id(kind: u32, n: usize) -> String {
    format!("0194f3a0-5eed-7000-8{kind:03}-{n:012}")
}

/// An EAN-13 with a right check digit, from a running number.
fn ean13(n: usize) -> String {
    let payload = format!("890{:09}", n);
    let sum: u32 = payload
        .bytes()
        .rev()
        .enumerate()
        .map(|(i, b)| u32::from(b - b'0') * if i % 2 == 0 { 3 } else { 1 })
        .sum();
    format!("{payload}{}", (10 - sum % 10) % 10)
}

fn item_name(n: usize) -> String {
    format!(
        "{} {} {}",
        BRANDS[n % BRANDS.len()],
        PRODUCTS[(n / BRANDS.len()) % PRODUCTS.len()],
        LINES[(n / (BRANDS.len() * PRODUCTS.len())) % LINES.len()]
    )
}

/// Pull pages for `variants` variants (two to an item), each with a barcode.
pub(super) fn synthetic_pages(variants: usize) -> Vec<Value> {
    let items = variants / 2;
    let mut rows: Vec<(&str, Value)> = Vec::new();
    for n in 0..items {
        rows.push((
            "items",
            json!({
                "id": seed_id(1, n), "name": item_name(n), "kind": "goods", "category_id": null,
                "brand_id": null, "hsn_code": "1006", "tax_rate_id": null, "base_unit_id": null,
                "prices_include_tax": true, "archived_at": null,
            }),
        ));
    }
    for n in 0..variants {
        rows.push((
            "item_variants",
            json!({
                "id": seed_id(2, n), "item_id": seed_id(1, n / 2), "sku": format!("SKU-{n:06}"),
                "options": { "Size": SIZES[n % 2] }, "mrp_paise": 10_000 + (n as i64 % 900) * 100,
                "sale_price_paise": 9_000 + (n as i64 % 900) * 100, "is_default": n % 2 == 0,
                "archived_at": null,
            }),
        ));
        rows.push((
            "item_barcodes",
            json!({
                "id": seed_id(3, n), "variant_id": seed_id(2, n), "pack_id": null,
                "barcode": ean13(n), "symbology": "ean13", "archived_at": null,
            }),
        ));
    }

    let chunks: Vec<&[(&str, Value)]> = rows.chunks(PAGE).collect();
    let last = chunks.len() - 1;
    chunks
        .into_iter()
        .enumerate()
        .map(|(index, chunk)| {
            let mut changes = serde_json::Map::new();
            for (table, row) in chunk {
                changes
                    .entry(table.to_string())
                    .or_insert_with(|| Value::Array(Vec::new()))
                    .as_array_mut()
                    .unwrap()
                    .push(row.clone());
            }
            let mut page = json!({
                "changes": changes,
                "has_more": index < last,
                "cursor": SEED_CURSOR,
                "accepted_through": 0,
            });
            if index == 0 {
                page["cashiers"] = json!([]);
                page["settings"] = json!({});
                page["escrow"] = json!({ "key_id": null, "stored_db_key_ids": [] });
            }
            page
        })
        .collect()
}

fn percentile(sorted: &[f64], p: f64) -> f64 {
    sorted[((sorted.len() as f64 - 1.0) * p).round() as usize]
}

#[test]
fn the_synthetic_catalogue_is_what_it_says() {
    let pages = synthetic_pages(2_000);
    let mut conn = Connection::open_in_memory().unwrap();
    migrations::migrate(&mut conn).unwrap();
    for page in &pages {
        pull::apply(&mut conn, page, STAMP).unwrap();
    }
    let count = |sql: &str| -> i64 { conn.query_row(sql, [], |row| row.get(0)).unwrap() };
    assert_eq!(count("SELECT count(*) FROM item_variants"), 2_000);
    assert_eq!(
        count("SELECT count(DISTINCT barcode) FROM item_barcodes"),
        2_000
    );
    assert_eq!(count("SELECT count(*) FROM item_search"), 2_000);
    assert_eq!(ean13(0), "8900000000005");
    assert_eq!(ean13(123_456_789), "8901234567890");
    assert!(
        crate::store::search::find(&conn, &ean13(1_234))
            .unwrap()
            .1
            .len()
            == 1
    );
}

#[test]
#[ignore = "by hand, in a release build: cargo test --release -- --ignored --nocapture lookup_timings"]
fn lookup_timings_with_20000_variants() {
    let dir = scratch("timing");
    let lines = Lines(RefCell::new(Vec::new()));
    let mut store = ready(open(&dir, &Fake::default(), &lines));

    let pages = synthetic_pages(VARIANTS);
    let started = Instant::now();
    for page in &pages {
        pull::apply(store.connection_mut(), page, STAMP).unwrap();
    }
    let load = started.elapsed();
    store
        .connection()
        .execute_batch("PRAGMA wal_checkpoint(TRUNCATE)")
        .unwrap();
    let bytes = fs::metadata(dir.join(DB_FILE)).unwrap().len();

    let lookups: [(&str, String); 11] = [
        ("barcode =", ean13(10)),
        ("barcode =", ean13(19_990)),
        ("sku =", "sku-012345".into()),
        ("name, 2 letters", "sh".into()),
        ("name, prefix", "sham".into()),
        ("name, two words", "herbal shampoo".into()),
        ("name, four words", "asha basmati rice 5".into()),
        ("name, nothing found", "zzqx".into()),
        ("name, Devanagari", "चावल".into()),
        ("name, Devanagari prefix", "बासमती चा".into()),
        ("name, Devanagari brand", "आशा".into()),
    ];

    println!();
    println!("| Lookup | Text | Found | By | p50 ms | p95 ms | max ms |");
    println!("| --- | --- | --- | --- | --- | --- | --- |");
    for (label, text) in &lookups {
        for _ in 0..20 {
            store.find(text).unwrap();
        }
        let mut times = Vec::with_capacity(300);
        let mut answer = None;
        for _ in 0..300 {
            let started = Instant::now();
            let found = store.find(text).unwrap();
            times.push(started.elapsed().as_secs_f64() * 1000.0);
            answer = Some(found);
        }
        times.sort_by(f64::total_cmp);
        let (by, found) = answer.unwrap();
        println!(
            "| {label} | {text} | {} | {by:?} | {:.3} | {:.3} | {:.2} |",
            found.len(),
            percentile(&times, 0.5),
            percentile(&times, 0.95),
            times[times.len() - 1],
        );
    }
    println!();
    println!(
        "Loaded {VARIANTS} variants in {} pages through the applier: {:.2} s. Database file: {bytes} bytes.",
        pages.len(),
        load.as_secs_f64()
    );

    drop(store);
    let _ = fs::remove_dir_all(&dir);
}

#[cfg(windows)]
#[test]
#[ignore = "by hand, with LOCAL_POS_SEED_TIMING=yes, the app closed (runbook counter-timing.md)"]
fn seed_the_apps_database_for_timing() {
    if std::env::var("LOCAL_POS_SEED_TIMING").as_deref() != Ok("yes") {
        println!("Not seeded: set LOCAL_POS_SEED_TIMING=yes to put 20,000 test variants into this PC's counter app.");
        return;
    }
    let dir = PathBuf::from(std::env::var("LOCALAPPDATA").expect("LOCALAPPDATA"))
        .join("com.adaptiveenterprisesolutions.localpos.counter");
    fs::create_dir_all(&dir).unwrap();
    let quiet = |_: Level, _: &str, _: Map<String, Value>| {};
    let mut store = match Store::open(&dir, &WinProtector, &now_stamp, &quiet) {
        Opened::Ready(store) => store,
        Opened::Unopened { reason, .. } => {
            panic!("the app's database couldn't be unlocked: {reason}")
        }
        Opened::Failed(reason) => panic!("the app's database couldn't be opened: {reason}"),
    };
    let cursor = pull::next_cursor(store.connection()).unwrap();
    assert!(
        cursor.is_none() || cursor.as_deref() == Some(SEED_CURSOR),
        "this counter has pulled from a server: not seeded"
    );
    let started = Instant::now();
    for page in synthetic_pages(VARIANTS) {
        pull::apply(store.connection_mut(), &page, &now_stamp()).unwrap();
    }
    println!(
        "Seeded {VARIANTS} test variants into {} in {:.2} s. The first real pull removes them.",
        dir.display(),
        started.elapsed().as_secs_f64()
    );
}
