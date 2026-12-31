//! Applying one page of a pull (ADR 0038, A3-2). A2 fetches the pages;
//! this stores them.
//!
//! - **One transaction a page,** with the cursor it ends at, so a cursor is
//!   never stored past rows that aren't.
//! - **Any order.** Rows are upserted by ID with no foreign keys: a child
//!   can arrive a pull before its parent (ADR 0038 §7). Lookups join to
//!   the parent, so a variant can't be found until its item is there.
//! - **Archived rows stay,** with `archived_at`; lookups leave them out.
//!   A party that isn't a customer (`is_customer: false`) is deleted here.
//!   No synced table is tombstoned yet (ADR 0038 §3), so a page has no
//!   deletions to apply; that section comes with the first one.
//! - **A pull's first page** (it carries `cashiers`) replaces the cashiers,
//!   the settings, the shop (`shop::Shop`), the counter's series
//!   (`series::Series`) and the customers' credit balances
//!   (`store::credit`, with when the page was asked for; none of any if
//!   it carries none) in full, and
//!   keeps what the escrow key is. Offline PIN
//!   checks the new list no longer allows go in the same transaction
//!   (`pins::drop_stale`, ADR 0023 §6).
//! - **A full pull is the whole truth.** A first page with no cursor stored
//!   begins a full pull under a new generation; when it ends, rows of
//!   older generations are deleted, since the server no longer has them
//!   (a restore, say). Until then the counter keeps working on what it has.
//! - **`full_resync`** forgets the cursor, so the next pull is full.
//! - **A malformed page changes nothing:** it is refused whole, and the
//!   error names the table and column, never a value.
//! - A table or column this app doesn't know is skipped, and the table's
//!   name logged. A migration that adds one forgets the cursor, so the next
//!   pull brings its rows.
//!
//! The name search index is refreshed for the variants a page touches, in
//! the same transaction.

use std::collections::BTreeSet;
use std::fmt;

use rusqlite::types::Value as Sql;
use rusqlite::{
    params, params_from_iter, Connection, OptionalExtension, Transaction, TransactionBehavior,
};
use serde::Serialize;
use serde_json::{Map, Value};

use super::search;
use super::synced::{self, Kind, Table};

pub const CURSOR: &str = "sync.cursor";
pub const GENERATION: &str = "sync.generation";
pub const FULL_PULL: &str = "sync.full_pull";
pub const FINISHED_AT: &str = "sync.finished_at";
pub const ACCEPTED_THROUGH: &str = "sync.accepted_through";
pub const ESCROW_KEY_ID: &str = "escrow.key_id";
pub const ESCROW_STORED: &str = "escrow.stored_db_key_ids";

/// What one page did, for the log: counts and table names, never a row.
#[derive(Debug, Default, PartialEq, Eq, Serialize)]
pub struct Applied {
    pub resync: bool,
    pub first_page: bool,
    pub full_pull: bool,
    pub finished: bool,
    pub rows: usize,
    pub dropped: usize,
    pub pruned: usize,
    pub skipped_tables: Vec<String>,
    /// Offline PIN checks the cashiers on a first page no longer allow.
    /// Named so the log's redaction by name (`pin`, `key`…) leaves it.
    pub checks_dropped: usize,
    pub skipped_columns: usize,
}

#[derive(Debug, PartialEq, Eq)]
pub enum PullError {
    /// The page isn't what ADR 0038 §7 describes. Names a place, never a value.
    Malformed(String),
    Database(String),
}

impl fmt::Display for PullError {
    fn fmt(&self, f: &mut fmt::Formatter<'_>) -> fmt::Result {
        match self {
            Self::Malformed(at) => write!(f, "malformed pull page: {at}"),
            Self::Database(detail) => write!(f, "database error: {detail}"),
        }
    }
}

impl From<rusqlite::Error> for PullError {
    fn from(error: rusqlite::Error) -> Self {
        Self::Database(error.to_string())
    }
}

fn malformed(at: impl Into<String>) -> PullError {
    PullError::Malformed(at.into())
}

/// The cursor to send with the next request: none for a full pull.
pub fn next_cursor(conn: &Connection) -> rusqlite::Result<Option<String>> {
    meta(conn, CURSOR)
}

/// Applies one page, all or nothing. `now` is when it was applied (UTC),
/// taken as when it was asked for too.
pub fn apply(conn: &mut Connection, page: &Value, now: &str) -> Result<Applied, PullError> {
    apply_at(conn, page, now, now)
}

/// Applies one page, all or nothing: `asked_at` is when this PC asked for
/// it and `now` when it is applied (both UTC, this PC's clock). A first
/// page's credit balances are kept with `asked_at` (store::credit).
pub fn apply_at(
    conn: &mut Connection,
    page: &Value,
    asked_at: &str,
    now: &str,
) -> Result<Applied, PullError> {
    let page = page.as_object().ok_or_else(|| malformed("page"))?;
    let tx = conn.transaction_with_behavior(TransactionBehavior::Immediate)?;
    let mut applied = Applied::default();

    if let Some(accepted) = page.get("accepted_through") {
        match accepted {
            Value::Null => delete_meta(&tx, ACCEPTED_THROUGH)?,
            Value::Number(n) if n.is_u64() => set_meta(&tx, ACCEPTED_THROUGH, &n.to_string())?,
            _ => return Err(malformed("accepted_through")),
        }
    }

    if page.get("full_resync") == Some(&Value::Bool(true)) {
        delete_meta(&tx, CURSOR)?;
        tx.commit()?;
        applied.resync = true;
        return Ok(applied);
    }

    let more = match page.get("has_more") {
        Some(Value::Bool(more)) => *more,
        _ => return Err(malformed("has_more")),
    };
    let cursor = match page.get("cursor") {
        Some(Value::String(cursor)) if !cursor.is_empty() => cursor.clone(),
        _ => return Err(malformed("cursor")),
    };

    let mut generation: i64 = meta(&tx, GENERATION)?
        .and_then(|g| g.parse().ok())
        .unwrap_or(0);

    if let Some(cashiers) = page.get("cashiers") {
        applied.first_page = true;
        if meta(&tx, CURSOR)?.is_none() {
            generation += 1;
            set_meta(&tx, GENERATION, &generation.to_string())?;
            set_meta(&tx, FULL_PULL, &generation.to_string())?;
        }
        replace_cashiers(&tx, cashiers, now)?;
        applied.checks_dropped = super::pins::drop_stale(&tx)?;
        replace_settings(
            &tx,
            page.get("settings").ok_or_else(|| malformed("settings"))?,
        )?;
        keep_shop(&tx, page.get("shop"))?;
        keep_series(&tx, page.get("series"))?;
        keep_credit(&tx, page.get("credit"), asked_at)?;
        if let Some(escrow) = page.get("escrow") {
            keep_escrow(&tx, escrow)?;
        }
    }
    let full_pull = meta(&tx, FULL_PULL)?.is_some();
    applied.full_pull = full_pull;

    let mut touched = Touched::default();
    let changes = page
        .get("changes")
        .and_then(Value::as_object)
        .ok_or_else(|| malformed("changes"))?;
    for (name, rows) in changes {
        let Some(table) = synced::table(name) else {
            applied.skipped_tables.push(name.clone());
            continue;
        };
        let rows = rows.as_array().ok_or_else(|| malformed(name.as_str()))?;
        apply_rows(&tx, table, rows, generation, &mut applied, &mut touched)?;
    }

    set_meta(&tx, CURSOR, &cursor)?;

    if !more {
        applied.finished = true;
        set_meta(&tx, FINISHED_AT, now)?;
        if full_pull {
            applied.pruned = prune(&tx, generation)?;
            delete_meta(&tx, FULL_PULL)?;
        }
    }

    if applied.pruned > 0 {
        search::rebuild(&tx)?;
    } else {
        search::refresh(&tx, &touched.items, &touched.variants, &touched.brands)?;
    }

    tx.commit()?;
    Ok(applied)
}

/// IDs whose search entries may have changed.
#[derive(Default)]
struct Touched {
    items: BTreeSet<String>,
    variants: BTreeSet<String>,
    brands: BTreeSet<String>,
}

fn apply_rows(
    tx: &Transaction<'_>,
    table: &Table,
    rows: &[Value],
    generation: i64,
    applied: &mut Applied,
    touched: &mut Touched,
) -> Result<(), PullError> {
    let names: Vec<&str> = table.columns.iter().map(|(name, _)| *name).collect();
    let upsert = format!(
        "INSERT INTO {t} (id, {cols}, sync_generation) VALUES (?1, {marks}, ?{gen})
         ON CONFLICT (id) DO UPDATE SET {sets}, sync_generation = excluded.sync_generation",
        t = table.name,
        cols = names.join(", "),
        marks = (2..names.len() + 2)
            .map(|n| format!("?{n}"))
            .collect::<Vec<_>>()
            .join(", "),
        gen = names.len() + 2,
        sets = names
            .iter()
            .map(|name| format!("{name} = excluded.{name}"))
            .collect::<Vec<_>>()
            .join(", "),
    );
    let mut statement = tx.prepare_cached(&upsert)?;

    for (index, row) in rows.iter().enumerate() {
        let at = |column: &str| format!("{}[{index}].{column}", table.name);
        let row = row.as_object().ok_or_else(|| malformed(at("")))?;
        let id = match row.get("id") {
            Some(Value::String(id)) if is_id(id) => id.to_ascii_lowercase(),
            _ => return Err(malformed(at("id"))),
        };

        if table.name == "customers" {
            match row.get("is_customer") {
                Some(Value::Bool(true)) => {}
                Some(Value::Bool(false)) => {
                    applied.dropped += tx.execute("DELETE FROM customers WHERE id = ?1", [&id])?;
                    continue;
                }
                _ => return Err(malformed(at("is_customer"))),
            }
        }

        let mut values: Vec<Sql> = Vec::with_capacity(names.len() + 2);
        values.push(Sql::Text(id.clone()));
        for (name, kind) in table.columns {
            let value = row.get(*name).ok_or_else(|| malformed(at(name)))?;
            values.push(to_sql(value, *kind).ok_or_else(|| malformed(at(name)))?);
        }
        values.push(Sql::Integer(generation));
        statement.execute(params_from_iter(values))?;

        let known = table.columns.len() + 1 + usize::from(table.name == "customers");
        applied.skipped_columns += row.len().saturating_sub(known);
        applied.rows += 1;

        match table.name {
            "items" => {
                touched.items.insert(id);
            }
            "item_variants" => {
                touched.variants.insert(id);
            }
            "brands" => {
                touched.brands.insert(id);
            }
            _ => {}
        }
    }
    Ok(())
}

/// A pulled value as SQLite keeps it, or None if it isn't of its kind.
fn to_sql(value: &Value, kind: Kind) -> Option<Sql> {
    if value.is_null() {
        return Some(Sql::Null);
    }
    Some(match kind {
        Kind::Text => Sql::Text(value.as_str()?.to_string()),
        Kind::Integer => Sql::Integer(value.as_i64()?),
        Kind::Bool => Sql::Integer(i64::from(value.as_bool()?)),
        Kind::Decimal => {
            let text = value.as_str()?;
            is_decimal(text).then(|| Sql::Text(text.to_string()))?
        }
        Kind::Json => Sql::Text(value.to_string()),
        Kind::Timestamp => {
            let text = value.as_str()?;
            is_timestamp(text).then(|| Sql::Text(text.to_string()))?
        }
        Kind::Date => {
            let text = value.as_str()?;
            is_date(text).then(|| Sql::Text(text.to_string()))?
        }
    })
}

/// The cashiers, replaced whole. Each keeps the counter permissions and
/// limits a sign-in here would give, when the page carries them (A7-0),
/// stamped `now`, for an offline sign-in (A7-1a).
fn replace_cashiers(tx: &Transaction<'_>, cashiers: &Value, now: &str) -> Result<(), PullError> {
    let cashiers = cashiers.as_array().ok_or_else(|| malformed("cashiers"))?;
    tx.execute("DELETE FROM cashiers", [])?;
    let mut insert = tx.prepare_cached(
        "INSERT INTO cashiers (membership_id, name, has_pin, pin_version, permissions, limits, rights_at)
         VALUES (?1, ?2, ?3, ?4, ?5, ?6, ?7)",
    )?;
    for (index, cashier) in cashiers.iter().enumerate() {
        let at = |field: &str| format!("cashiers[{index}].{field}");
        let id = match cashier.get("membership_id") {
            Some(Value::String(id)) if is_id(id) => id.to_ascii_lowercase(),
            _ => return Err(malformed(at("membership_id"))),
        };
        let name = cashier
            .get("name")
            .and_then(Value::as_str)
            .ok_or_else(|| malformed(at("name")))?;
        let has_pin = cashier
            .get("has_pin")
            .and_then(Value::as_bool)
            .ok_or_else(|| malformed(at("has_pin")))?;
        let pin_version = match cashier.get("pin_version") {
            Some(Value::Null) => None,
            Some(Value::Number(n)) => Some(n.as_i64().ok_or_else(|| malformed(at("pin_version")))?),
            _ => return Err(malformed(at("pin_version"))),
        };
        let permissions = match cashier.get("permissions") {
            None => None,
            Some(Value::Array(list)) if list.iter().all(Value::is_string) => {
                Some(Value::Array(list.clone()).to_string())
            }
            _ => return Err(malformed(at("permissions"))),
        };
        let limits = match cashier.get("limits") {
            None => None,
            Some(Value::Object(limits)) => Some(Value::Object(limits.clone()).to_string()),
            _ => return Err(malformed(at("limits"))),
        };
        let rights_at = (permissions.is_some() && limits.is_some()).then_some(now);
        insert.execute(params![
            id,
            name,
            has_pin,
            pin_version,
            permissions,
            limits,
            rights_at
        ])?;
    }
    Ok(())
}

fn replace_settings(tx: &Transaction<'_>, settings: &Value) -> Result<(), PullError> {
    let settings = settings.as_object().ok_or_else(|| malformed("settings"))?;
    tx.execute("DELETE FROM settings", [])?;
    let mut insert = tx.prepare_cached("INSERT INTO settings (key, value) VALUES (?1, ?2)")?;
    for (key, value) in settings {
        insert.execute(params![key, value.to_string()])?;
    }
    Ok(())
}

/// The shop the counter bills as, replaced whole; none without one.
fn keep_shop(tx: &Transaction<'_>, shop: Option<&Value>) -> Result<(), PullError> {
    match shop {
        None | Some(Value::Null) => delete_meta(tx, super::shop::SHOP)?,
        Some(value) => {
            let shop = super::shop::parse(value).map_err(malformed)?;
            let text = serde_json::to_string(&shop).map_err(|_| malformed("shop"))?;
            set_meta(tx, super::shop::SHOP, &text)?;
        }
    }
    Ok(())
}

/// The counter's series, replaced whole; none without them.
fn keep_series(tx: &Transaction<'_>, series: Option<&Value>) -> Result<(), PullError> {
    match series {
        None | Some(Value::Null) => delete_meta(tx, super::series::SERIES)?,
        Some(value) => {
            let series = super::series::parse(value).map_err(malformed)?;
            let text = serde_json::to_string(&series).map_err(|_| malformed("series"))?;
            set_meta(tx, super::series::SERIES, &text)?;
        }
    }
    Ok(())
}

/// The first page's credit balances (A8-0), in full: none if it carries
/// none, so a limited customer's credit waits for a page that does.
fn keep_credit(
    tx: &Transaction<'_>,
    credit: Option<&Value>,
    asked_at: &str,
) -> Result<(), PullError> {
    tx.execute("DELETE FROM credit_balances", [])?;
    let credit = match credit {
        None | Some(Value::Null) => {
            delete_meta(tx, super::credit::AS_OF)?;
            delete_meta(tx, super::credit::ASKED_AT)?;
            return Ok(());
        }
        Some(Value::Object(credit)) => credit,
        Some(_) => return Err(malformed("credit")),
    };
    let as_of = credit
        .get("as_of")
        .and_then(Value::as_str)
        .filter(|at| !at.is_empty() && at.len() <= 40)
        .ok_or_else(|| malformed("credit.as_of"))?;
    let balances = credit
        .get("balances")
        .and_then(Value::as_array)
        .ok_or_else(|| malformed("credit.balances"))?;
    let mut insert = tx.prepare(
        "INSERT OR REPLACE INTO credit_balances (party_id, balance_paise) VALUES (?1, ?2)",
    )?;
    for balance in balances {
        let id = balance
            .get("party_id")
            .and_then(Value::as_str)
            .filter(|id| is_id(id))
            .ok_or_else(|| malformed("credit.balances.party_id"))?;
        let paise = balance
            .get("balance_paise")
            .and_then(Value::as_i64)
            .ok_or_else(|| malformed("credit.balances.balance_paise"))?;
        insert.execute(params![id.to_ascii_lowercase(), paise])?;
    }
    set_meta(tx, super::credit::AS_OF, as_of)?;
    set_meta(tx, super::credit::ASKED_AT, asked_at)?;
    Ok(())
}

fn keep_escrow(tx: &Transaction<'_>, escrow: &Value) -> Result<(), PullError> {
    let escrow: &Map<String, Value> = escrow.as_object().ok_or_else(|| malformed("escrow"))?;
    match escrow.get("key_id") {
        Some(Value::Null) => delete_meta(tx, ESCROW_KEY_ID)?,
        Some(Value::String(id)) if super::escrow::is_key_id(id) => set_meta(tx, ESCROW_KEY_ID, id)?,
        _ => return Err(malformed("escrow.key_id")),
    }
    let stored = escrow
        .get("stored_db_key_ids")
        .and_then(Value::as_array)
        .ok_or_else(|| malformed("escrow.stored_db_key_ids"))?;
    if !stored.iter().all(|id| id.as_str().is_some_and(is_id)) {
        return Err(malformed("escrow.stored_db_key_ids"));
    }
    set_meta(tx, ESCROW_STORED, &Value::Array(stored.clone()).to_string())?;
    Ok(())
}

/// Deletes rows a full pull didn't bring. Returns how many.
fn prune(tx: &Transaction<'_>, generation: i64) -> Result<usize, PullError> {
    let mut pruned = 0;
    for table in synced::TABLES {
        pruned += tx.execute(
            &format!("DELETE FROM {} WHERE sync_generation < ?1", table.name),
            [generation],
        )?;
    }
    Ok(pruned)
}

/// What a wipe removed, for the log: counts only.
#[derive(Debug, Default, PartialEq, Eq, Serialize)]
pub struct Wiped {
    pub rows: usize,
    pub cashiers: usize,
    pub settings: usize,
    /// Offline PIN checks and lockouts: named so the log's redaction by
    /// name (`pin`, `key`…) leaves the counts.
    pub checks: usize,
    pub lockouts: usize,
    /// Held bills and the open bill (A4-2).
    pub bills: usize,
    /// This PC’s customers the server has acknowledged (A8-1).
    pub customers: usize,
    /// Customers’ credit balances from the last first page (A8-2).
    pub balances: usize,
}

/// Wipes everything pulled, in one transaction: the synced tables, the
/// cashiers, the settings, the shop, the series, the credit balances, the name search and the pull's own place, with
/// every offline PIN check and lockout and the PIN key's record (ADR 0023
/// §6: on a revoke or a rejection, before anything else; the caller
/// deletes the PIN key itself), the held and open bills (A4-2), and this
/// PC's customers the server has acknowledged (A8-1). Kept:
/// the database itself and its key, the escrow blobs, the device's own
/// records and keys, the PIN events, the discarded bills' counts, and the
/// saved bills, the counter's own series and the outbox (A5-1), so what is
/// unsent still reaches the server and no number is used twice.
pub fn wipe(conn: &mut Connection) -> rusqlite::Result<Wiped> {
    let tx = conn.transaction_with_behavior(TransactionBehavior::Immediate)?;
    let mut wiped = Wiped::default();
    for table in synced::TABLES {
        wiped.rows += tx.execute(&format!("DELETE FROM {}", table.name), [])?;
    }
    wiped.cashiers = tx.execute("DELETE FROM cashiers", [])?;
    wiped.settings = tx.execute("DELETE FROM settings", [])?;
    wiped.checks = super::pins::forget_all(&tx)?;
    wiped.lockouts = tx.execute("DELETE FROM pin_lockouts", [])?;
    wiped.bills = super::held::wipe(&tx)?;
    wiped.customers = super::customers::wipe_sent(&tx)?;
    wiped.balances = tx.execute("DELETE FROM credit_balances", [])?;
    super::pins::save_window(&tx, 0, false)?;
    for key in [
        CURSOR,
        GENERATION,
        FULL_PULL,
        FINISHED_AT,
        ACCEPTED_THROUGH,
        ESCROW_KEY_ID,
        ESCROW_STORED,
        super::shop::SHOP,
        super::series::SERIES,
        super::credit::AS_OF,
        super::credit::ASKED_AT,
    ] {
        delete_meta(&tx, key)?;
    }
    search::rebuild(&tx)?;
    tx.commit()?;
    Ok(wiped)
}

pub(crate) fn meta(conn: &Connection, key: &str) -> rusqlite::Result<Option<String>> {
    conn.query_row("SELECT value FROM meta WHERE key = ?1", [key], |row| {
        row.get(0)
    })
    .optional()
}

pub(crate) fn set_meta(conn: &Connection, key: &str, value: &str) -> rusqlite::Result<()> {
    conn.execute(
        "INSERT INTO meta (key, value) VALUES (?1, ?2)
         ON CONFLICT (key) DO UPDATE SET value = excluded.value",
        [key, value],
    )
    .map(|_| ())
}

pub(crate) fn delete_meta(conn: &Connection, key: &str) -> rusqlite::Result<()> {
    conn.execute("DELETE FROM meta WHERE key = ?1", [key])
        .map(|_| ())
}

/// A UUID as the server writes it: 36 characters, hex and four dashes.
pub(crate) fn is_id(text: &str) -> bool {
    text.len() == 36
        && text.bytes().enumerate().all(|(i, b)| match i {
            8 | 13 | 18 | 23 => b == b'-',
            _ => b.is_ascii_hexdigit(),
        })
}

/// "12", "-0.5", "18.000": what PostgreSQL's numeric sends as text.
fn is_decimal(text: &str) -> bool {
    let digits = text.strip_prefix('-').unwrap_or(text);
    let (whole, fraction) = digits.split_once('.').unwrap_or((digits, "0"));
    !whole.is_empty()
        && !fraction.is_empty()
        && whole.bytes().all(|b| b.is_ascii_digit())
        && fraction.bytes().all(|b| b.is_ascii_digit())
}

/// `2026-12-26`.
fn is_date(text: &str) -> bool {
    is_date_bytes(text.as_bytes())
}

fn is_date_bytes(b: &[u8]) -> bool {
    b.len() == 10
        && b[4] == b'-'
        && b[7] == b'-'
        && b.iter()
            .enumerate()
            .all(|(i, c)| i == 4 || i == 7 || c.is_ascii_digit())
}

/// `2026-12-26T10:15:00Z`, as the server sends every timestamp.
fn is_timestamp(text: &str) -> bool {
    let b = text.as_bytes();
    b.len() == 20
        && is_date_bytes(&b[..10])
        && b[10] == b'T'
        && b[13] == b':'
        && b[16] == b':'
        && b[19] == b'Z'
        && [11, 12, 14, 15, 17, 18]
            .iter()
            .all(|&i| b[i].is_ascii_digit())
}

#[cfg(test)]
mod tests;
