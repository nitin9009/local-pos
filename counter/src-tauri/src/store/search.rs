//! Finding items at the counter (A3-2, NFR-2: under 50 ms).
//!
//! - **A code** (no spaces, printable ASCII) is looked up by `=` on an
//!   index: the barcode first, in the stored form (`Barcodes::lookupForm`:
//!   a 12-digit UPC-A gains its leading 0), then the SKU, upper-cased as
//!   the server keeps it (`ItemList::bySku`).
//! - **Names** go through FTS5: each word a quoted prefix term, all
//!   required, ranked, 20 at most (C0). The tokenizer keeps Devanagari
//!   vowel signs and virama inside words (`categories 'L* N* Co M*'`), so
//!   "चावल" is one word, not pieces.
//! - Only what can be sold is found: the variant, its item and, for a pack
//!   barcode, the pack, all there and unarchived. A variant whose item
//!   hasn't arrived yet waits for it (ADR 0038 §7).
//!
//! The index (`item_search`, contentless, rowid = the variant's rowid)
//! holds a variant's item name, brand and option values, and its SKU.

use std::collections::BTreeSet;

use rusqlite::{params, Connection, Row, Transaction};
use serde::Serialize;
use serde_json::Value;

/// At most this many names are found.
pub const LIMIT: usize = 20;

/// Longer input is cut here, and only this many words are used.
const MAX_CHARS: usize = 100;
const MAX_WORDS: usize = 8;

#[derive(Clone, Copy, Debug, PartialEq, Eq, Serialize)]
#[serde(rename_all = "snake_case")]
pub enum By {
    Barcode,
    Sku,
    Name,
    Nothing,
}

#[derive(Clone, Debug, PartialEq, Serialize)]
pub struct Pack {
    pub id: String,
    pub unit_id: Option<String>,
    pub factor: Option<String>,
    pub price_paise: Option<i64>,
}

/// A variant that can be sold, with what the list shows and billing needs.
#[derive(Clone, Debug, PartialEq, Serialize)]
pub struct Found {
    pub variant_id: String,
    pub item_id: String,
    pub name: String,
    pub brand: Option<String>,
    pub options: Value,
    pub sku: Option<String>,
    pub mrp_paise: Option<i64>,
    pub sale_price_paise: Option<i64>,
    pub prices_include_tax: bool,
    pub tax_rate_id: Option<String>,
    pub hsn_code: Option<String>,
    pub base_unit_id: Option<String>,
    /// The pack a pack barcode names.
    pub pack: Option<Pack>,
}

const FOUND_COLUMNS: &str = "v.id, v.item_id, i.name, b.name, v.options, v.sku, v.mrp_paise,
     v.sale_price_paise, i.prices_include_tax, i.tax_rate_id, i.hsn_code, i.base_unit_id";

const SELLABLE: &str = "v.archived_at IS NULL AND i.archived_at IS NULL";

fn found(row: &Row<'_>) -> rusqlite::Result<Found> {
    let options: Option<String> = row.get(4)?;
    Ok(Found {
        variant_id: row.get(0)?,
        item_id: row.get(1)?,
        name: row.get::<_, Option<String>>(2)?.unwrap_or_default(),
        brand: row.get(3)?,
        options: options
            .and_then(|text| serde_json::from_str(&text).ok())
            .unwrap_or(Value::Null),
        sku: row.get(5)?,
        mrp_paise: row.get(6)?,
        sale_price_paise: row.get(7)?,
        prices_include_tax: row.get::<_, Option<bool>>(8)?.unwrap_or(false),
        tax_rate_id: row.get(9)?,
        hsn_code: row.get(10)?,
        base_unit_id: row.get(11)?,
        pack: None,
    })
}

/// Barcode, then SKU, then names.
pub fn find(conn: &Connection, text: &str) -> rusqlite::Result<(By, Vec<Found>)> {
    if let Some(code) = as_code(text) {
        let by_barcode = barcode(conn, code)?;
        if !by_barcode.is_empty() {
            return Ok((By::Barcode, by_barcode));
        }
        let by_sku = sku(conn, code)?;
        if !by_sku.is_empty() {
            return Ok((By::Sku, by_sku));
        }
    }
    let by_name = names(conn, text)?;
    Ok((
        if by_name.is_empty() {
            By::Nothing
        } else {
            By::Name
        },
        by_name,
    ))
}

/// The text as a code to look up, if it can be one: printable ASCII with
/// no spaces, as `Barcodes::normalise` and SKUs allow.
fn as_code(text: &str) -> Option<&str> {
    let code = text.trim();
    (!code.is_empty() && code.len() <= 32 && code.bytes().all(|b| (b'!'..=b'~').contains(&b)))
        .then_some(code)
}

/// `Barcodes::lookupForm`: a 12-digit UPC-A is stored as EAN-13.
pub fn lookup_form(code: &str) -> String {
    let code = code.trim();
    if code.len() == 12 && code.bytes().all(|b| b.is_ascii_digit()) {
        format!("0{code}")
    } else {
        code.to_string()
    }
}

pub fn barcode(conn: &Connection, code: &str) -> rusqlite::Result<Vec<Found>> {
    let mut statement = conn.prepare_cached(&format!(
        "SELECT {FOUND_COLUMNS}, p.id, p.unit_id, p.factor, p.price_paise
         FROM item_barcodes c
         JOIN item_variants v ON v.id = c.variant_id
         JOIN items i ON i.id = v.item_id
         LEFT JOIN brands b ON b.id = i.brand_id AND b.archived_at IS NULL
         LEFT JOIN item_packs p ON p.id = c.pack_id
         WHERE c.barcode = ?1 AND c.archived_at IS NULL AND {SELLABLE}
           AND (c.pack_id IS NULL OR (p.id IS NOT NULL AND p.archived_at IS NULL))
         ORDER BY v.id
         LIMIT {LIMIT}"
    ))?;
    let rows = statement.query_map([lookup_form(code)], |row| {
        let mut item = found(row)?;
        let pack_id: Option<String> = row.get(12)?;
        item.pack = match pack_id {
            Some(id) => Some(Pack {
                id,
                unit_id: row.get(13)?,
                factor: row.get(14)?,
                price_paise: row.get(15)?,
            }),
            None => None,
        };
        Ok(item)
    })?;
    rows.collect()
}

pub fn sku(conn: &Connection, code: &str) -> rusqlite::Result<Vec<Found>> {
    let mut statement = conn.prepare_cached(&format!(
        "SELECT {FOUND_COLUMNS}
         FROM item_variants v
         JOIN items i ON i.id = v.item_id
         LEFT JOIN brands b ON b.id = i.brand_id AND b.archived_at IS NULL
         WHERE v.sku = ?1 AND {SELLABLE}
         ORDER BY v.id
         LIMIT {LIMIT}"
    ))?;
    let rows = statement.query_map([code.trim().to_uppercase()], found)?;
    rows.collect()
}

pub fn names(conn: &Connection, text: &str) -> rusqlite::Result<Vec<Found>> {
    let Some(query) = fts_query(text) else {
        return Ok(Vec::new());
    };
    let mut statement = conn.prepare_cached(&format!(
        "SELECT {FOUND_COLUMNS}
         FROM (SELECT rowid, rank FROM item_search WHERE item_search MATCH ?1
               ORDER BY rank LIMIT {LIMIT}) s
         JOIN item_variants v ON v.rowid = s.rowid
         JOIN items i ON i.id = v.item_id
         LEFT JOIN brands b ON b.id = i.brand_id AND b.archived_at IS NULL
         WHERE {SELLABLE}
         ORDER BY s.rank, v.rowid"
    ))?;
    let rows = statement.query_map([query], found)?;
    rows.collect()
}

/// "asha basmati 5 kg" → `"asha"* "basmati"* "5"* "kg"*`. Quotes are
/// doubled, so nothing typed is read as FTS5 syntax. A word with no letter
/// or digit is left out. None when nothing is left.
pub fn fts_query(text: &str) -> Option<String> {
    let text: String = text.chars().take(MAX_CHARS).collect();
    let terms: Vec<String> = text
        .split_whitespace()
        .filter(|word| word.chars().any(char::is_alphanumeric))
        .take(MAX_WORDS)
        .map(|word| format!("\"{}\"*", word.replace('"', "\"\"")))
        .collect();
    (!terms.is_empty()).then(|| terms.join(" "))
}

/// The text a variant is found by, for the rows chosen by `which`.
const ENTRY: &str = "INSERT INTO item_search (rowid, name, sku)
     SELECT v.rowid,
            trim(coalesce(i.name, '') || ' ' || coalesce(b.name, '') || ' ' ||
                 coalesce((SELECT group_concat(o.value, ' ') FROM json_each(
                     CASE WHEN json_valid(v.options) THEN v.options END) o
                     WHERE o.type IN ('text', 'integer', 'real')), '')),
            coalesce(v.sku, '')
     FROM item_variants v
     JOIN items i ON i.id = v.item_id
     LEFT JOIN brands b ON b.id = i.brand_id AND b.archived_at IS NULL
     WHERE v.archived_at IS NULL AND i.archived_at IS NULL";

/// Brings the entries of these items', variants' and brands' variants up
/// to date.
pub fn refresh(
    tx: &Transaction<'_>,
    items: &BTreeSet<String>,
    variants: &BTreeSet<String>,
    brands: &BTreeSet<String>,
) -> rusqlite::Result<()> {
    let mut rowids = BTreeSet::new();
    {
        let mut by_variant = tx.prepare_cached("SELECT rowid FROM item_variants WHERE id = ?1")?;
        for id in variants {
            if let Some(rowid) = by_variant
                .query_map([id], |row| row.get::<_, i64>(0))?
                .next()
            {
                rowids.insert(rowid?);
            }
        }
        let mut by_item =
            tx.prepare_cached("SELECT rowid FROM item_variants WHERE item_id = ?1")?;
        for id in items {
            for rowid in by_item.query_map([id], |row| row.get::<_, i64>(0))? {
                rowids.insert(rowid?);
            }
        }
        let mut by_brand = tx.prepare_cached(
            "SELECT v.rowid FROM items i JOIN item_variants v ON v.item_id = i.id WHERE i.brand_id = ?1",
        )?;
        for id in brands {
            for rowid in by_brand.query_map([id], |row| row.get::<_, i64>(0))? {
                rowids.insert(rowid?);
            }
        }
    }

    let mut delete = tx.prepare_cached("DELETE FROM item_search WHERE rowid = ?1")?;
    let mut insert = tx.prepare_cached(&format!("{ENTRY} AND v.rowid = ?1"))?;
    for rowid in rowids {
        delete.execute(params![rowid])?;
        insert.execute(params![rowid])?;
    }
    Ok(())
}

/// Every entry made again: after a full pull drops rows.
pub fn rebuild(tx: &Transaction<'_>) -> rusqlite::Result<()> {
    tx.execute(
        "INSERT INTO item_search (item_search) VALUES ('delete-all')",
        [],
    )?;
    tx.execute(ENTRY, [])?;
    Ok(())
}

#[cfg(test)]
mod tests;
