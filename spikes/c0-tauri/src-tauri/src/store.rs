//! The counter's local database (C0 spike): SQLCipher, items, FTS5 lookup.
//!
//! The key is 32 random bytes given as a raw key (`x'…'`), so SQLCipher
//! skips PBKDF2 on open. Barcodes and SKUs are found with `=` on an index;
//! names through an FTS5 table (unicode61, prefix indexes 2 and 3).

use std::path::Path;
use std::time::Instant;

use rusqlite::{params, Connection, OptionalExtension};
use serde::Serialize;

use crate::keys::hex;

pub fn open(path: &Path, key: &[u8; 32]) -> rusqlite::Result<Connection> {
    let conn = Connection::open(path)?;
    conn.execute_batch(&format!("PRAGMA key = \"x'{}'\";", hex(key)))?;
    // Fails here, not later, if the key is wrong.
    conn.query_row("SELECT count(*) FROM sqlite_master", [], |r| r.get::<_, i64>(0))?;
    conn.execute_batch("PRAGMA journal_mode = WAL; PRAGMA synchronous = NORMAL; PRAGMA foreign_keys = ON;")?;
    Ok(conn)
}

#[derive(Debug, Serialize)]
pub struct CipherInfo {
    pub sqlite_version: String,
    pub cipher_version: String,
    pub cipher_provider: String,
    pub cipher_provider_version: String,
    pub fts5: bool,
    pub page_size: i64,
    pub kdf_iter: String,
}

pub fn cipher_info(conn: &Connection) -> rusqlite::Result<CipherInfo> {
    let text = |sql: &str| -> rusqlite::Result<String> {
        conn.query_row(sql, [], |r| r.get::<_, String>(0)).optional().map(|v| v.unwrap_or_default())
    };
    let options: Vec<String> = conn
        .prepare("PRAGMA compile_options")?
        .query_map([], |r| r.get::<_, String>(0))?
        .collect::<Result<_, _>>()?;
    Ok(CipherInfo {
        sqlite_version: text("SELECT sqlite_version()")?,
        cipher_version: text("PRAGMA cipher_version")?,
        cipher_provider: text("PRAGMA cipher_provider")?,
        cipher_provider_version: text("PRAGMA cipher_provider_version")?,
        fts5: options.iter().any(|o| o == "ENABLE_FTS5"),
        page_size: conn.query_row("PRAGMA cipher_page_size", [], |r| r.get(0)).unwrap_or(0),
        kdf_iter: text("PRAGMA kdf_iter").unwrap_or_default(),
    })
}

pub const SCHEMA: &str = "
CREATE TABLE IF NOT EXISTS items (
    variant_id  TEXT PRIMARY KEY,
    name        TEXT NOT NULL,
    sku         TEXT,
    barcode     TEXT,
    unit        TEXT NOT NULL,
    per_unit    TEXT NOT NULL,
    decimals    INTEGER NOT NULL,
    price_paise INTEGER NOT NULL,
    rate        TEXT NOT NULL,
    hsn         TEXT
);
CREATE INDEX IF NOT EXISTS items_barcode ON items (barcode);
CREATE INDEX IF NOT EXISTS items_sku ON items (sku);
CREATE VIRTUAL TABLE IF NOT EXISTS items_fts USING fts5 (
    name, sku,
    content = 'items', content_rowid = 'rowid',
    tokenize = 'unicode61 remove_diacritics 2',
    prefix = '2 3'
);
";

const BRANDS: &[&str] = &[
    "Asha", "Ganga", "Himalaya Gold", "Kaveri", "Nilgiri", "Sahyadri", "Tara", "Vindhya", "Indus", "Malabar",
    "Deccan", "Konkan", "Shivam", "Lotus", "Peacock", "Banyan", "Monsoon", "Saffron", "Tulsi", "Narmada",
];
const PRODUCTS: &[(&str, &str, &str, &str)] = &[
    // name, unit, rate, hsn
    ("Herbal shampoo", "pcs", "18", "33051090"),
    ("Basmati rice", "kg", "5", "10063020"),
    ("Mint toothpaste", "pcs", "18", "33061020"),
    ("Toor dal", "kg", "0", "07136000"),
    ("Sunflower oil", "l", "5", "15121110"),
    ("Masala tea", "pcs", "5", "09024020"),
    ("Washing powder", "pcs", "18", "34022010"),
    ("Bathing soap", "pcs", "18", "34011190"),
    ("Wheat atta", "kg", "5", "11010000"),
    ("Sugar", "kg", "5", "17019990"),
    ("Biscuits cream", "pcs", "18", "19053100"),
    ("Instant noodles", "pcs", "12", "19023010"),
    ("Coconut hair oil", "pcs", "18", "33059019"),
    ("Dishwash bar", "pcs", "18", "34022090"),
    ("Turmeric powder", "pcs", "5", "09103030"),
    ("Red chilli powder", "pcs", "5", "09042211"),
    ("Ghee", "pcs", "12", "04059020"),
    ("Paneer", "kg", "5", "04061000"),
    ("Notebook ruled", "pcs", "12", "48202000"),
    ("Ball pen blue", "pcs", "18", "96081019"),
    ("बासमती चावल", "kg", "5", "10063020"),
    ("अरहर दाल", "kg", "0", "07136000"),
    ("सरसों का तेल", "l", "5", "15149920"),
    ("हल्दी पाउडर", "pcs", "5", "09103030"),
];
const SIZES: &[&str] = &["50 g", "100 g", "200 g", "500 g", "1 kg", "5 kg", "100 ml", "200 ml", "500 ml", "1 l", "Family pack", "Pouch", "Jar", "Refill", "Value pack"];

fn ean13(body12: u64) -> String {
    let digits = format!("{body12:012}");
    let sum: u32 = digits
        .bytes()
        .enumerate()
        .map(|(i, b)| u32::from(b - b'0') * if i % 2 == 0 { 1 } else { 3 })
        .sum();
    format!("{digits}{}", (10 - sum % 10) % 10)
}

/// The barcode the probe and the scan test use for item `n`.
pub fn barcode_for(n: u64) -> String {
    ean13(890_100_000_000 + n)
}

/// `count` synthetic items, deterministic, in one transaction; FTS rebuilt.
pub fn seed(conn: &mut Connection, count: u64) -> rusqlite::Result<f64> {
    let started = Instant::now();
    conn.execute_batch(SCHEMA)?;
    let tx = conn.transaction()?;
    {
        let mut insert = tx.prepare(
            "INSERT OR IGNORE INTO items (variant_id, name, sku, barcode, unit, per_unit, decimals, price_paise, rate, hsn)
             VALUES (?1, ?2, ?3, ?4, ?5, ?6, ?7, ?8, ?9, ?10)",
        )?;
        for n in 0..count {
            let (product, unit, rate, hsn) = PRODUCTS[(n as usize) % PRODUCTS.len()];
            let brand = BRANDS[(n as usize / PRODUCTS.len()) % BRANDS.len()];
            let size = SIZES[(n as usize / (PRODUCTS.len() * BRANDS.len())) % SIZES.len()];
            let batch = n / (PRODUCTS.len() * BRANDS.len() * SIZES.len()) as u64;
            let name = if batch == 0 { format!("{brand} {product} {size}") } else { format!("{brand} {product} {size} V{batch}") };
            let (per_unit, decimals) = match unit {
                "kg" => ("kg", 3),
                "l" => ("l", 3),
                _ => ("pc", 0),
            };
            insert.execute(params![
                format!("v-{n:06}"),
                name,
                format!("SKU-{n:06}"),
                barcode_for(n),
                unit,
                per_unit,
                decimals,
                1_000 + ((n * 7_919) % 99_000) as i64,
                rate,
                hsn,
            ])?;
        }
    }
    tx.execute("INSERT INTO items_fts (items_fts) VALUES ('rebuild')", [])?;
    tx.commit()?;
    Ok(started.elapsed().as_secs_f64() * 1000.0)
}

// The billing screen's CounterLookup (packages/ui/src/counter/types.ts).
#[derive(Debug, Serialize, Clone)]
pub struct CounterMatch {
    pub variant_id: String,
    pub name: String,
    pub sku: Option<String>,
    pub unit: String,
    pub per_unit: String,
    pub decimals: i64,
    pub pack_id: Option<String>,
    pub packs: Vec<serde_json::Value>,
}

#[derive(Debug, Serialize)]
pub struct CounterLookup {
    pub exact: bool,
    pub matches: Vec<CounterMatch>,
}

const COLUMNS: &str = "i.variant_id, i.name, i.sku, i.unit, i.per_unit, i.decimals";

fn row(r: &rusqlite::Row<'_>) -> rusqlite::Result<CounterMatch> {
    Ok(CounterMatch {
        variant_id: r.get(0)?,
        name: r.get(1)?,
        sku: r.get(2)?,
        unit: r.get(3)?,
        per_unit: r.get(4)?,
        decimals: r.get(5)?,
        pack_id: None,
        packs: Vec::new(),
    })
}

/// Words to an FTS5 query: each word quoted, as a prefix, all required.
pub fn fts_query(text: &str) -> Option<String> {
    let words: Vec<String> = text
        .split(|c: char| !c.is_alphanumeric() && !is_mark(c))
        .filter(|w| !w.is_empty())
        .map(|w| format!("\"{w}\"*"))
        .collect();
    if words.is_empty() {
        None
    } else {
        Some(words.join(" "))
    }
}

/// Devanagari vowel signs and virama are marks, not alphanumeric.
fn is_mark(c: char) -> bool {
    matches!(c as u32, 0x0900..=0x0903 | 0x093A..=0x094F | 0x0951..=0x0957 | 0x0962..=0x0963)
}

pub fn lookup(conn: &Connection, text: &str) -> rusqlite::Result<CounterLookup> {
    let text = text.trim();
    if text.is_empty() {
        return Ok(CounterLookup { exact: false, matches: Vec::new() });
    }
    // A barcode or SKU, exactly (= on an index).
    let exact: Vec<CounterMatch> = conn
        .prepare_cached(&format!("SELECT {COLUMNS} FROM items i WHERE i.barcode = ?1 OR i.sku = ?2 LIMIT 2"))?
        .query_map(params![text, text.to_uppercase()], row)?
        .collect::<Result<_, _>>()?;
    if exact.len() == 1 {
        return Ok(CounterLookup { exact: true, matches: exact });
    }
    let Some(query) = fts_query(text) else {
        return Ok(CounterLookup { exact: false, matches: Vec::new() });
    };
    let matches = conn
        .prepare_cached(&format!(
            "SELECT {COLUMNS} FROM items_fts f JOIN items i ON i.rowid = f.rowid
             WHERE items_fts MATCH ?1 ORDER BY rank LIMIT 20"
        ))?
        .query_map(params![query], row)?
        .collect::<Result<_, _>>()?;
    Ok(CounterLookup { exact: false, matches })
}

#[derive(Debug, Serialize)]
pub struct ItemTerms {
    pub variant_id: String,
    pub name: String,
    pub hsn: Option<String>,
    pub unit: String,
    pub per_unit: String,
    pub price_paise: i64,
    pub rate: String,
}

pub fn terms(conn: &Connection, ids: &[String]) -> rusqlite::Result<Vec<ItemTerms>> {
    let mut stmt = conn.prepare_cached(
        "SELECT variant_id, name, hsn, unit, per_unit, price_paise, rate FROM items WHERE variant_id = ?1",
    )?;
    let mut out = Vec::new();
    for id in ids {
        if let Some(t) = stmt
            .query_row([id], |r| {
                Ok(ItemTerms {
                    variant_id: r.get(0)?,
                    name: r.get(1)?,
                    hsn: r.get(2)?,
                    unit: r.get(3)?,
                    per_unit: r.get(4)?,
                    price_paise: r.get(5)?,
                    rate: r.get(6)?,
                })
            })
            .optional()?
        {
            out.push(t);
        }
    }
    Ok(out)
}

#[derive(Debug, Serialize)]
pub struct Timing {
    pub query: String,
    pub kind: String,
    pub runs: usize,
    pub found: usize,
    pub p50_ms: f64,
    pub p95_ms: f64,
    pub max_ms: f64,
}

pub fn time_lookup(conn: &Connection, query: &str, kind: &str, runs: usize) -> rusqlite::Result<Timing> {
    let mut found = 0;
    let mut times = Vec::with_capacity(runs);
    for _ in 0..runs {
        let started = Instant::now();
        let answer = lookup(conn, query)?;
        times.push(started.elapsed().as_secs_f64() * 1000.0);
        found = answer.matches.len();
    }
    times.sort_by(|a, b| a.total_cmp(b));
    let at = |p: f64| times[((times.len() as f64 - 1.0) * p).round() as usize];
    Ok(Timing {
        query: query.into(),
        kind: kind.into(),
        runs,
        found,
        p50_ms: at(0.50),
        p95_ms: at(0.95),
        max_ms: *times.last().unwrap_or(&0.0),
    })
}
