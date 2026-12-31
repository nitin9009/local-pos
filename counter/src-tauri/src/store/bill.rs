//! What the billing screen reads from the local data (A4-1b). The preview
//! itself is worked out in the screens, by `buildBill` and `InvoiceMath`
//! from `packages/ui/src/calc`, never by the server; this only reads rows.
//!
//! - **`lookup`**: what a search or scan found (`search::find`), as the
//!   billing screen lists it: the variant's name with its options, its
//!   unit, and the packs it is sold in. A barcode or SKU is exact.
//! - **`catalogue`**: what a bill names, for the builder: each variant with
//!   its item, unit and tax rate versions, each pack, and the customer with
//!   their group's price list and its fixed prices for those variants
//!   (`PriceListReader::forGroup`). A variant whose item, unit or rate
//!   hasn't arrived is left out, so the builder says it isn't for sale.
//! - **`customers`**: by phone or GSTIN with `=` only, never by name, as
//!   `GET /counter/customers` finds them, the phone masked (a counter's
//!   cashiers can't manage customers). With them, the customers this PC
//!   added (`store::customers`, through `customers_all`), except one whose
//!   GSTIN a pulled customer now has: the server linked it to them.
//!
//! Nothing here logs what was searched for.

use std::cmp::Ordering;
use std::collections::{BTreeMap, BTreeSet};

use rusqlite::{params, Connection, OptionalExtension, Row};
use serde::Serialize;
use serde_json::Value;

use super::search;

/// At most this many customers are found (`WebCounterController::CUSTOMERS`).
pub const CUSTOMERS: usize = 10;

/// A bill names at most this many lines (`InvoiceBuilder::MAX_LINES`).
pub const MAX_IDS: usize = 1000;

#[derive(Clone, Debug, PartialEq, Eq, Serialize)]
pub struct UnitRow {
    pub symbol: String,
    pub system_key: Option<String>,
    pub uqc: String,
    pub decimals: i64,
}

#[derive(Clone, Debug, PartialEq, Eq, Serialize)]
pub struct MatchPack {
    pub id: String,
    pub unit: UnitRow,
    pub factor: String,
}

/// One thing to sell, as the billing screen lists it (`CounterMatch`).
#[derive(Clone, Debug, PartialEq, Eq, Serialize)]
pub struct Match {
    pub variant_id: String,
    pub name: String,
    pub sku: Option<String>,
    pub unit: UnitRow,
    /// The pack a scanned barcode belongs to, if it is sold.
    pub pack_id: Option<String>,
    pub packs: Vec<MatchPack>,
}

#[derive(Clone, Debug, PartialEq, Eq, Serialize)]
pub struct Lookup {
    /// A barcode or SKU matched: add it at once.
    pub exact: bool,
    pub matches: Vec<Match>,
}

pub fn lookup(conn: &Connection, text: &str) -> rusqlite::Result<Lookup> {
    let (by, found) = search::find(conn, text)?;
    let mut matches = Vec::new();
    for one in found {
        let Some(unit) = unit(conn, one.base_unit_id.as_deref())? else {
            continue;
        };
        let packs = sold_packs(conn, &one.item_id)?;
        let pack_id = one
            .pack
            .as_ref()
            .map(|pack| pack.id.clone())
            .filter(|id| packs.iter().any(|pack| &pack.id == id));
        matches.push(Match {
            variant_id: one.variant_id,
            name: shown_name(&one.name, &option_values(&one.options)),
            sku: one.sku,
            unit,
            pack_id,
            packs,
        });
    }
    Ok(Lookup {
        exact: matches!(by, search::By::Barcode | search::By::Sku) && !matches.is_empty(),
        matches,
    })
}

/// "Kurta (M, Blue)": the item's name with its variant's options
/// (`DraftLine::name`).
pub fn shown_name(name: &str, options: &[String]) -> String {
    if options.is_empty() {
        name.to_string()
    } else {
        format!("{name} ({})", options.join(", "))
    }
}

/// A variant's option values: `{"Size": "M"}` → `["M"]`.
///
/// In the order the server shows them: its `options` column is jsonb,
/// which keeps keys shorter first, then byte by byte ("Size" before
/// "Colour"), so the counter sorts them the same way whatever order the
/// JSON arrived in.
pub fn option_values(options: &Value) -> Vec<String> {
    let Value::Object(map) = options else {
        return Vec::new();
    };
    let mut entries: Vec<(&String, &Value)> = map.iter().collect();
    entries.sort_by(|(a, _), (b, _)| {
        a.len()
            .cmp(&b.len())
            .then_with(|| a.as_bytes().cmp(b.as_bytes()))
    });
    entries
        .into_iter()
        .filter_map(|(_, value)| match value {
            Value::String(text) => Some(text.clone()),
            Value::Number(number) => Some(number.to_string()),
            _ => None,
        })
        .collect()
}

fn unit_row(row: &Row<'_>, at: usize) -> rusqlite::Result<UnitRow> {
    Ok(UnitRow {
        symbol: row.get::<_, Option<String>>(at)?.unwrap_or_default(),
        system_key: row.get(at + 1)?,
        uqc: row.get::<_, Option<String>>(at + 2)?.unwrap_or_default(),
        decimals: row.get::<_, Option<i64>>(at + 3)?.unwrap_or(0),
    })
}

fn unit(conn: &Connection, id: Option<&str>) -> rusqlite::Result<Option<UnitRow>> {
    let Some(id) = id else { return Ok(None) };
    conn.prepare_cached("SELECT symbol, system_key, uqc_code, decimals FROM units WHERE id = ?1")?
        .query_row([id], |row| unit_row(row, 0))
        .optional()
}

/// The packs an item is sold in: there, unarchived, not for purchase only,
/// with their unit, smallest first (as the web counter lists them).
fn sold_packs(conn: &Connection, item_id: &str) -> rusqlite::Result<Vec<MatchPack>> {
    let mut statement = conn.prepare_cached(
        "SELECT p.id, p.factor, u.symbol, u.system_key, u.uqc_code, u.decimals
         FROM item_packs p JOIN units u ON u.id = p.unit_id
         WHERE p.item_id = ?1 AND p.archived_at IS NULL AND coalesce(p.purpose, '') <> 'purchase'
         ORDER BY p.id",
    )?;
    let mut packs: Vec<MatchPack> = statement
        .query_map([item_id], |row| {
            Ok(MatchPack {
                id: row.get(0)?,
                factor: trim_decimal(&row.get::<_, Option<String>>(1)?.unwrap_or_default()),
                unit: unit_row(row, 2)?,
            })
        })?
        .collect::<rusqlite::Result<_>>()?;
    packs.sort_by(|a, b| compare_decimal(&a.factor, &b.factor).then_with(|| a.id.cmp(&b.id)));
    Ok(packs)
}

/// "30.000" → "30", "0.500" → "0.5" (`Decimal::trim`).
pub fn trim_decimal(text: &str) -> String {
    let text = text.trim();
    let (integer, fraction) = text.split_once('.').unwrap_or((text, ""));
    let integer = integer.trim_start_matches('0');
    let integer = if integer.is_empty() { "0" } else { integer };
    let fraction = fraction.trim_end_matches('0');
    if fraction.is_empty() {
        integer.to_string()
    } else {
        format!("{integer}.{fraction}")
    }
}

/// Orders two non-negative decimals by value, without floats.
pub fn compare_decimal(a: &str, b: &str) -> Ordering {
    let (a, b) = (trim_decimal(a), trim_decimal(b));
    let (ai, af) = a.split_once('.').unwrap_or((&a, ""));
    let (bi, bf) = b.split_once('.').unwrap_or((&b, ""));
    ai.len()
        .cmp(&bi.len())
        .then_with(|| ai.cmp(bi))
        .then_with(|| {
            let width = af.len().max(bf.len());
            format!("{af:0<width$}").cmp(&format!("{bf:0<width$}"))
        })
}

#[derive(Clone, Debug, PartialEq, Eq, Serialize)]
pub struct Version {
    pub effective_from: String,
    pub rate: String,
    pub cess_rate: String,
    pub slab_threshold_paise: Option<i64>,
    pub rate_above: Option<String>,
}

#[derive(Clone, Debug, PartialEq, Eq, Serialize)]
pub struct CatalogueItem {
    pub id: String,
    pub name: String,
    pub hsn: Option<String>,
    pub tax_kind: String,
    pub versions: Vec<Version>,
    pub unit: UnitRow,
    pub prices_include_tax: bool,
    pub archived: bool,
}

#[derive(Clone, Debug, PartialEq, Eq, Serialize)]
pub struct CatalogueVariant {
    pub id: String,
    pub item: CatalogueItem,
    pub options: Vec<String>,
    pub sale_paise: i64,
    pub archived: bool,
}

#[derive(Clone, Debug, PartialEq, Eq, Serialize)]
pub struct CataloguePack {
    pub id: String,
    pub item_id: String,
    pub unit: UnitRow,
    pub factor: String,
    pub price_paise: Option<i64>,
    pub purpose: String,
    pub archived: bool,
}

#[derive(Clone, Debug, PartialEq, Eq, Serialize)]
pub struct CatalogueList {
    pub id: String,
    pub discount_basis_points: Option<i64>,
    pub round_to_rupee: bool,
    /// Paise by variant ID, then by pack ID, or "" for one base unit.
    pub fixed: BTreeMap<String, BTreeMap<String, i64>>,
}

#[derive(Clone, Debug, PartialEq, Eq, Serialize)]
pub struct CatalogueCustomer {
    pub id: String,
    pub name: String,
    pub gstin: Option<String>,
    pub state_code: Option<String>,
    pub archived: bool,
    pub list: Option<CatalogueList>,
}

#[derive(Clone, Debug, Default, PartialEq, Eq, Serialize)]
pub struct Catalogue {
    pub variants: Vec<CatalogueVariant>,
    pub packs: Vec<CataloguePack>,
    /// None when none was asked for, or the counter doesn't have them.
    pub customer: Option<CatalogueCustomer>,
}

fn distinct(ids: &[String]) -> BTreeSet<&str> {
    ids.iter().take(MAX_IDS).map(String::as_str).collect()
}

pub fn catalogue(
    conn: &Connection,
    variant_ids: &[String],
    pack_ids: &[String],
    party_id: Option<&str>,
) -> rusqlite::Result<Catalogue> {
    let variant_ids = distinct(variant_ids);
    let mut catalogue = Catalogue::default();

    let mut variant = conn.prepare_cached(
        "SELECT v.id, v.options, v.sale_price_paise, v.archived_at IS NOT NULL,
                i.id, i.name, i.hsn_code, i.prices_include_tax, i.archived_at IS NOT NULL,
                i.tax_rate_id, r.kind, u.symbol, u.system_key, u.uqc_code, u.decimals
         FROM item_variants v
         JOIN items i ON i.id = v.item_id
         JOIN tax_rates r ON r.id = i.tax_rate_id
         JOIN units u ON u.id = i.base_unit_id
         WHERE v.id = ?1 AND v.sale_price_paise IS NOT NULL",
    )?;
    for id in &variant_ids {
        let found = variant
            .query_row([id], |row| {
                let options: Option<String> = row.get(1)?;
                let options = options
                    .and_then(|text| serde_json::from_str::<Value>(&text).ok())
                    .unwrap_or(Value::Null);
                Ok((
                    CatalogueVariant {
                        id: row.get(0)?,
                        options: option_values(&options),
                        sale_paise: row.get(2)?,
                        archived: row.get(3)?,
                        item: CatalogueItem {
                            id: row.get(4)?,
                            name: row.get::<_, Option<String>>(5)?.unwrap_or_default(),
                            hsn: row.get(6)?,
                            prices_include_tax: row.get::<_, Option<bool>>(7)?.unwrap_or(false),
                            archived: row.get(8)?,
                            tax_kind: row.get::<_, Option<String>>(10)?.unwrap_or_default(),
                            versions: Vec::new(),
                            unit: unit_row(row, 11)?,
                        },
                    },
                    row.get::<_, String>(9)?,
                ))
            })
            .optional()?;
        if let Some((mut found, rate_id)) = found {
            found.item.versions = versions(conn, &rate_id)?;
            catalogue.variants.push(found);
        }
    }

    let mut pack = conn.prepare_cached(
        "SELECT p.id, p.item_id, p.factor, p.price_paise, p.purpose, p.archived_at IS NOT NULL,
                u.symbol, u.system_key, u.uqc_code, u.decimals
         FROM item_packs p JOIN units u ON u.id = p.unit_id
         WHERE p.id = ?1",
    )?;
    for id in distinct(pack_ids) {
        if let Some(found) = pack
            .query_row([id], |row| {
                Ok(CataloguePack {
                    id: row.get(0)?,
                    item_id: row.get::<_, Option<String>>(1)?.unwrap_or_default(),
                    factor: trim_decimal(&row.get::<_, Option<String>>(2)?.unwrap_or_default()),
                    price_paise: row.get(3)?,
                    purpose: row.get::<_, Option<String>>(4)?.unwrap_or_default(),
                    archived: row.get(5)?,
                    unit: unit_row(row, 6)?,
                })
            })
            .optional()?
        {
            catalogue.packs.push(found);
        }
    }

    if let Some(party_id) = party_id {
        catalogue.customer = customer(conn, party_id, &variant_ids)?;
    }
    Ok(catalogue)
}

fn versions(conn: &Connection, rate_id: &str) -> rusqlite::Result<Vec<Version>> {
    conn.prepare_cached(
        "SELECT effective_from, rate, cess_rate, slab_threshold_paise, rate_above
         FROM tax_rate_versions WHERE tax_rate_id = ?1 ORDER BY effective_from DESC",
    )?
    .query_map([rate_id], |row| {
        Ok(Version {
            effective_from: row.get::<_, Option<String>>(0)?.unwrap_or_default(),
            rate: row
                .get::<_, Option<String>>(1)?
                .unwrap_or_else(|| "0".into()),
            cess_rate: row
                .get::<_, Option<String>>(2)?
                .unwrap_or_else(|| "0".into()),
            slab_threshold_paise: row.get(3)?,
            rate_above: row.get(4)?,
        })
    })?
    .collect()
}

fn customer(
    conn: &Connection,
    id: &str,
    variant_ids: &BTreeSet<&str>,
) -> rusqlite::Result<Option<CatalogueCustomer>> {
    let found = conn
        .prepare_cached(
            "SELECT c.id, c.name, c.gstin, c.state_code, c.archived_at IS NOT NULL,
                    l.id, l.discount_basis_points, l.round_to_rupee
             FROM customers_all c
             LEFT JOIN customer_groups g ON g.id = c.customer_group_id
             LEFT JOIN price_lists l ON l.id = g.price_list_id AND l.archived_at IS NULL
             WHERE c.id = ?1",
        )?
        .query_row([id], |row| {
            let list = match row.get::<_, Option<String>>(5)? {
                Some(list_id) => Some(CatalogueList {
                    id: list_id,
                    discount_basis_points: row.get(6)?,
                    round_to_rupee: row.get::<_, Option<bool>>(7)?.unwrap_or(false),
                    fixed: BTreeMap::new(),
                }),
                None => None,
            };
            Ok(CatalogueCustomer {
                id: row.get(0)?,
                name: row.get::<_, Option<String>>(1)?.unwrap_or_default(),
                gstin: row.get(2)?,
                state_code: row.get(3)?,
                archived: row.get(4)?,
                list,
            })
        })
        .optional()?;
    let Some(mut found) = found else {
        return Ok(None);
    };
    if let Some(list) = found.list.as_mut() {
        let mut prices = conn.prepare_cached(
            "SELECT pack_id, price_paise FROM price_list_prices
             WHERE price_list_id = ?1 AND variant_id = ?2 AND archived_at IS NULL
               AND price_paise IS NOT NULL",
        )?;
        for variant_id in variant_ids {
            let rows = prices.query_map(params![list.id, variant_id], |row| {
                Ok((row.get::<_, Option<String>>(0)?, row.get::<_, i64>(1)?))
            })?;
            for row in rows {
                let (pack_id, paise) = row?;
                list.fixed
                    .entry((*variant_id).to_string())
                    .or_default()
                    .insert(pack_id.unwrap_or_default(), paise);
            }
        }
    }
    Ok(Some(found))
}

/// A customer the picker found (`CounterCustomer`, the state's name added
/// by the screens).
#[derive(Clone, Debug, PartialEq, Eq, Serialize)]
pub struct CustomerFound {
    pub id: String,
    pub name: String,
    pub gstin: Option<String>,
    /// Masked: "98xxxxxx21".
    pub phone: Option<String>,
    pub state_code: Option<String>,
    /// Whether an address is on file (A5-1): a registered buyer without
    /// one has it typed on the bill. Never the address itself.
    pub has_address: bool,
}

/// The columns a `CustomerFound` is read from.
const CUSTOMER_COLUMNS: &str = "id, name, gstin, phone, state_code,
    (address IS NOT NULL AND TRIM(address) <> '') AS has_address";

fn customer_found(row: &rusqlite::Row<'_>) -> rusqlite::Result<CustomerFound> {
    Ok(CustomerFound {
        id: row.get(0)?,
        name: row.get::<_, Option<String>>(1)?.unwrap_or_default(),
        gstin: row.get(2)?,
        phone: row
            .get::<_, Option<String>>(3)?
            .map(|phone| mask_phone(&phone)),
        state_code: row.get(4)?,
        has_address: row.get(5)?,
    })
}

#[derive(Clone, Debug, PartialEq, Eq)]
pub enum CustomerQuery {
    Phone(String),
    Gstin(String),
}

/// What was typed, as a phone number (E.164) or a GSTIN, if it is one.
pub fn customer_query(text: &str) -> Option<CustomerQuery> {
    if let Some(phone) = normalise_phone(text) {
        return Some(CustomerQuery::Phone(phone));
    }
    let gstin: String = text
        .chars()
        .filter(|c| !c.is_whitespace())
        .collect::<String>()
        .to_uppercase();
    let bytes = gstin.as_bytes();
    (bytes.len() == 15
        && bytes[..2].iter().all(u8::is_ascii_digit)
        && bytes[2..]
            .iter()
            .all(|b| b.is_ascii_digit() || b.is_ascii_uppercase()))
    .then_some(CustomerQuery::Gstin(gstin))
}

/// Customers by phone or GSTIN, `=` only, newest first: the pulled ones
/// and this PC's own, less one of its own whose GSTIN a pulled customer has.
pub fn customers(conn: &Connection, query: &CustomerQuery) -> rusqlite::Result<Vec<CustomerFound>> {
    let (column, value) = match query {
        CustomerQuery::Phone(phone) => ("phone", phone),
        CustomerQuery::Gstin(gstin) => ("gstin", gstin),
    };
    conn.prepare_cached(&format!(
        "SELECT {CUSTOMER_COLUMNS} FROM customers_all a
         WHERE {column} = ?1 AND archived_at IS NULL
           AND NOT (a.local = 1 AND a.gstin IS NOT NULL AND EXISTS (
               SELECT 1 FROM customers p WHERE p.gstin = a.gstin AND p.archived_at IS NULL))
         ORDER BY id DESC LIMIT {CUSTOMERS}"
    ))?
    .query_map([value], customer_found)?
    .collect()
}

/// The customer a held or kept bill names, by its ID, archived or not: the
/// preview then refuses an archived one, as the server's builder does.
/// This PC's own customers too.
pub fn customer_by_id(conn: &Connection, id: &str) -> rusqlite::Result<Option<CustomerFound>> {
    conn.prepare_cached(&format!(
        "SELECT {CUSTOMER_COLUMNS} FROM customers_all WHERE id = ?1"
    ))?
    .query_row([id], customer_found)
    .optional()
}

/// An Indian number as E.164 (`Phone::normalise`): "098123 45621",
/// "+91 98123-45621" → "+919812345621". None for anything else.
pub fn normalise_phone(input: &str) -> Option<String> {
    let text = input.trim();
    if text.is_empty()
        || !text
            .chars()
            .enumerate()
            .all(|(i, c)| c.is_ascii_digit() || " ().-".contains(c) || (i == 0 && c == '+'))
    {
        return None;
    }
    let plus = text.starts_with('+');
    let digits: String = text.chars().filter(char::is_ascii_digit).collect();
    let national = match (plus, digits.len()) {
        (true, 12) if digits.starts_with("91") => &digits[2..],
        (true, _) => return None,
        (false, 10) => &digits[..],
        (false, 11) if digits.starts_with('0') => &digits[1..],
        (false, 12) if digits.starts_with("91") => &digits[2..],
        (false, 13) if digits.starts_with("091") => &digits[3..],
        _ => return None,
    };
    let first = national.as_bytes().first().copied()?;
    (national.len() == 10 && first != b'0').then(|| format!("+91{national}"))
}

/// "+919812345621" → "98xxxxxx21" (`Phone::mask`).
pub fn mask_phone(e164: &str) -> String {
    let national = e164.strip_prefix("+91").unwrap_or(e164);
    let chars: Vec<char> = national.chars().collect();
    if chars.len() < 5 {
        return "x".repeat(chars.len());
    }
    let head: String = chars[..2].iter().collect();
    let tail: String = chars[chars.len() - 2..].iter().collect();
    format!("{head}{}{tail}", "x".repeat(chars.len() - 4))
}

#[cfg(test)]
mod tests;
