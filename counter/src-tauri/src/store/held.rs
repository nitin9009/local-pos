//! Held bills and the open bill (A4-2; ADR 0047 amendment of 28 Dec 2026).
//!
//! - **The open bill** is kept here as the sale screen changes it, so a
//!   restart or a crash brings it back, to the cashier who had it open
//!   only. Another cashier signing in finds it held instead, under the
//!   name of the cashier who had it. One at a time: the counter has one
//!   window.
//! - **Held bills**: up to `HELD_LIMIT`, the open bill not counted. Any
//!   cashier signed in here recalls one, and it becomes their open bill,
//!   with who held it and who recalled it, which A5 writes on the saved
//!   bill. A bill that would otherwise be lost (another cashier's open bill)
//!   is held even past the limit.
//! - **Discarded bills** keep who, when, the line count and the total,
//!   never the lines or the customer, for the push to send as a count (A6).
//!
//! A bill is the screen's own JSON, kept whole and never read here beyond
//! its line count; the customer is only an ID. Nothing here is logged. A
//! revoke wipes held and open bills (`pull::wipe`); discards stay for the
//! push, as the PIN events do.

use rusqlite::{params, Connection, OptionalExtension, Transaction, TransactionBehavior};
use serde::Serialize;
use serde_json::Value;

/// The most bills held at once (Nitin, 28 Dec 2026).
pub const HELD_LIMIT: usize = 10;

/// A bill's JSON, at most (1,000 lines with their names fit well within).
const MAX_BILL_BYTES: usize = 1024 * 1024;

/// The cashier doing it.
#[derive(Clone, Copy, Debug)]
pub struct Cashier<'a> {
    pub id: &'a str,
    pub name: &'a str,
}

/// What the screen sends: its bill and the figures it last worked out.
#[derive(Clone, Debug, PartialEq)]
pub struct BillInput {
    pub id: String,
    pub bill: Value,
    pub figures: Option<Value>,
}

#[derive(Clone, Debug, PartialEq, Eq, Serialize)]
pub struct Who {
    pub name: String,
    pub at: String,
}

/// The open bill as the screen gets it back.
#[derive(Clone, Debug, PartialEq, Serialize)]
pub struct OpenBill {
    pub id: String,
    pub bill: Value,
    pub figures: Option<Value>,
    pub held: Option<Who>,
    pub recalled: Option<Who>,
}

/// A held bill, as the recall list shows it.
#[derive(Clone, Debug, PartialEq, Eq, Serialize)]
pub struct HeldSummary {
    pub id: String,
    pub held_by: String,
    pub held_at: String,
    pub line_count: i64,
    pub total_paise: Option<i64>,
}

/// Why something was refused, by a key the screen translates.
#[derive(Clone, Copy, Debug, PartialEq, Eq)]
pub enum Refusal {
    /// `HELD_LIMIT` bills are held already.
    Limit,
    /// Recall into a bill that has lines.
    OpenNotEmpty,
    /// Not held (any more): another cashier recalled or discarded it.
    NotFound,
    /// Not a bill the screen made.
    Malformed,
}

impl Refusal {
    pub fn key(self) -> &'static str {
        match self {
            Refusal::Limit => "held_limit",
            Refusal::OpenNotEmpty => "open_not_empty",
            Refusal::NotFound => "not_held",
            Refusal::Malformed => "malformed_bill",
        }
    }
}

#[derive(Debug)]
pub enum HeldError {
    Refused(Refusal),
    Db(rusqlite::Error),
}

impl From<rusqlite::Error> for HeldError {
    fn from(error: rusqlite::Error) -> Self {
        HeldError::Db(error)
    }
}

impl From<Refusal> for HeldError {
    fn from(refusal: Refusal) -> Self {
        HeldError::Refused(refusal)
    }
}

/// The bill's line count, if it is one the screen made: an object with
/// its UUID and a list of at most 1,000 lines, not too big.
pub fn check(input: &BillInput) -> Result<i64, Refusal> {
    if !super::pull::is_id(&input.id) {
        return Err(Refusal::Malformed);
    }
    let lines = input
        .bill
        .get("lines")
        .and_then(Value::as_array)
        .ok_or(Refusal::Malformed)?;
    if lines.len() > super::bill::MAX_IDS
        || input.bill.get("id").and_then(Value::as_str) != Some(input.id.as_str())
    {
        return Err(Refusal::Malformed);
    }
    let size = serde_json::to_string(&input.bill).map_or(usize::MAX, |text| text.len())
        + input
            .figures
            .as_ref()
            .and_then(|figures| serde_json::to_string(figures).ok())
            .map_or(0, |text| text.len());
    if size > MAX_BILL_BYTES {
        return Err(Refusal::Malformed);
    }
    Ok(lines.len() as i64)
}

fn total_of(figures: Option<&Value>) -> Option<i64> {
    figures?.get("total_paise")?.as_i64()
}

fn text(value: Option<&Value>) -> Option<String> {
    value.and_then(|value| serde_json::to_string(value).ok())
}

fn parse(text: Option<String>) -> Option<Value> {
    text.and_then(|text| serde_json::from_str(&text).ok())
}

fn immediate(conn: &mut Connection) -> rusqlite::Result<Transaction<'_>> {
    conn.transaction_with_behavior(TransactionBehavior::Immediate)
}

fn held_count(tx: &Transaction<'_>) -> rusqlite::Result<usize> {
    tx.query_row("SELECT COUNT(*) FROM held_bills", [], |row| {
        row.get::<_, i64>(0)
    })
    .map(|count| count as usize)
}

struct OpenRow {
    membership_id: String,
    name: String,
    bill_id: String,
    bill: String,
    figures: Option<String>,
    line_count: i64,
    held: Option<Who>,
    recalled: Option<Who>,
}

fn open_row(tx: &Connection) -> rusqlite::Result<Option<OpenRow>> {
    tx.query_row(
        "SELECT membership_id, name, bill_id, bill, figures, line_count,
                held_by_name, held_at, recalled_by_name, recalled_at
         FROM open_bill WHERE slot = 1",
        [],
        |row| {
            let who = |name: Option<String>, at: Option<String>| match (name, at) {
                (Some(name), Some(at)) => Some(Who { name, at }),
                _ => None,
            };
            Ok(OpenRow {
                membership_id: row.get(0)?,
                name: row.get(1)?,
                bill_id: row.get(2)?,
                bill: row.get(3)?,
                figures: row.get(4)?,
                line_count: row.get(5)?,
                held: who(row.get(6)?, row.get(7)?),
                recalled: who(row.get(8)?, row.get(9)?),
            })
        },
    )
    .optional()
}

/// Puts a bill on the held list (replacing itself if it was held before).
/// A bill as the held list stores it.
#[derive(Clone, Copy)]
struct Stored<'a> {
    id: &'a str,
    bill: &'a str,
    figures: Option<&'a str>,
    line_count: i64,
    total: Option<i64>,
}

fn put_held(
    tx: &Transaction<'_>,
    stored: &Stored<'_>,
    by: Cashier<'_>,
    at: &str,
) -> rusqlite::Result<()> {
    let Stored {
        id,
        bill,
        figures,
        line_count,
        total,
    } = *stored;
    tx.execute(
        "INSERT INTO held_bills
             (id, bill, figures, line_count, total_paise, held_by, held_by_name, held_at)
         VALUES (?1, ?2, ?3, ?4, ?5, ?6, ?7, ?8)
         ON CONFLICT (id) DO UPDATE SET bill = excluded.bill, figures = excluded.figures,
             line_count = excluded.line_count, total_paise = excluded.total_paise,
             held_by = excluded.held_by, held_by_name = excluded.held_by_name,
             held_at = excluded.held_at",
        params![id, bill, figures, line_count, total, by.id, by.name, at],
    )?;
    Ok(())
}

/// The open bill moves to the held list under the name of the cashier who
/// had it, past the limit if need be: it is never lost.
fn hold_row(tx: &Transaction<'_>, row: &OpenRow, at: &str) -> rusqlite::Result<()> {
    let total = total_of(parse(row.figures.clone()).as_ref());
    put_held(
        tx,
        &Stored {
            id: &row.bill_id,
            bill: &row.bill,
            figures: row.figures.as_deref(),
            line_count: row.line_count,
            total,
        },
        Cashier {
            id: &row.membership_id,
            name: &row.name,
        },
        at,
    )?;
    tx.execute("DELETE FROM open_bill WHERE slot = 1", [])?;
    Ok(())
}

/// Keeps the open bill as it now is. Another cashier's open bill, if any,
/// is held first under their name.
pub fn keep_open(
    conn: &mut Connection,
    by: Cashier<'_>,
    input: &BillInput,
    now: &str,
) -> Result<(), HeldError> {
    let line_count = check(input)?;
    let tx = immediate(conn)?;
    let row = open_row(&tx)?;
    let (held, recalled) = match &row {
        Some(row) if row.membership_id != by.id => {
            hold_row(&tx, row, now)?;
            (None, None)
        }
        // Who held and recalled it stay with the same bill.
        Some(row) if row.bill_id == input.id => (row.held.clone(), row.recalled.clone()),
        _ => (None, None),
    };
    tx.execute(
        "INSERT INTO open_bill (slot, membership_id, name, bill_id, bill, figures, line_count,
                                held_by_name, held_at, recalled_by_name, recalled_at, kept_at)
         VALUES (1, ?1, ?2, ?3, ?4, ?5, ?6, ?7, ?8, ?9, ?10, ?11)
         ON CONFLICT (slot) DO UPDATE SET membership_id = excluded.membership_id,
             name = excluded.name, bill_id = excluded.bill_id, bill = excluded.bill,
             figures = excluded.figures, line_count = excluded.line_count,
             held_by_name = excluded.held_by_name, held_at = excluded.held_at,
             recalled_by_name = excluded.recalled_by_name, recalled_at = excluded.recalled_at,
             kept_at = excluded.kept_at",
        params![
            by.id,
            by.name,
            input.id,
            text(Some(&input.bill)),
            text(input.figures.as_ref()),
            line_count,
            held.as_ref().map(|who| &who.name),
            held.as_ref().map(|who| &who.at),
            recalled.as_ref().map(|who| &who.name),
            recalled.as_ref().map(|who| &who.at),
            now,
        ],
    )?;
    tx.commit()?;
    Ok(())
}

/// Forgets the cashier's open bill (emptied, cleared or saved).
pub fn clear_open(conn: &mut Connection, by: Cashier<'_>) -> rusqlite::Result<()> {
    conn.execute(
        "DELETE FROM open_bill WHERE slot = 1 AND membership_id = ?1",
        [by.id],
    )?;
    Ok(())
}

/// What the cashier finds on signing in: their own open bill, if any.
/// Another cashier's is held instead, and their name is returned.
pub fn load_open(
    conn: &mut Connection,
    by: Cashier<'_>,
    now: &str,
) -> rusqlite::Result<(Option<OpenBill>, Option<String>)> {
    let tx = immediate(conn)?;
    let answer = match open_row(&tx)? {
        None => (None, None),
        // Saved before the app stopped (A5-1): another cashier gets nothing
        // to hold; its own cashier finds it saved by its UUID.
        Some(row) if row.membership_id != by.id && saved(&tx, &row.bill_id)? => {
            tx.execute("DELETE FROM open_bill WHERE slot = 1", [])?;
            (None, None)
        }
        Some(row) if row.membership_id != by.id => {
            hold_row(&tx, &row, now)?;
            (None, Some(row.name))
        }
        Some(row) => match parse(Some(row.bill)) {
            Some(bill) => (
                Some(OpenBill {
                    id: row.bill_id,
                    bill,
                    figures: parse(row.figures),
                    held: row.held,
                    recalled: row.recalled,
                }),
                None,
            ),
            // Unreadable: dropped rather than shown wrong.
            None => {
                tx.execute("DELETE FROM open_bill WHERE slot = 1", [])?;
                (None, None)
            }
        },
    };
    tx.commit()?;
    Ok(answer)
}

fn saved(conn: &Connection, bill_id: &str) -> rusqlite::Result<bool> {
    conn.query_row(
        "SELECT EXISTS (SELECT 1 FROM bills WHERE id = ?1)",
        [bill_id],
        |row| row.get(0),
    )
}

/// The cashier's open bill with lines, as a cleared bill records it
/// (A8-3a): its UUID, line count and total as last worked out (nil when
/// none was), never its lines or customer.
pub fn open_summary(
    conn: &Connection,
    by: Cashier<'_>,
) -> rusqlite::Result<Option<(String, i64, i64)>> {
    Ok(open_row(conn)?
        .filter(|row| row.membership_id == by.id && row.line_count > 0)
        .map(|row| {
            let total = total_of(parse(row.figures.clone()).as_ref()).unwrap_or(0);
            (row.bill_id, row.line_count, total)
        }))
}

/// The cashier's open bill, if it has lines: for signing out.
pub fn open_line_count(conn: &Connection, by: Cashier<'_>) -> rusqlite::Result<i64> {
    Ok(open_row(conn)?
        .filter(|row| row.membership_id == by.id)
        .map_or(0, |row| row.line_count))
}

/// Holds this bill (Shift+F2), and forgets it as the open bill.
pub fn hold(
    conn: &mut Connection,
    by: Cashier<'_>,
    input: &BillInput,
    now: &str,
) -> Result<(), HeldError> {
    let line_count = check(input)?;
    if line_count == 0 {
        return Err(Refusal::Malformed.into());
    }
    let tx = immediate(conn)?;
    let again = tx
        .query_row(
            "SELECT 1 FROM held_bills WHERE id = ?1",
            [&input.id],
            |_| Ok(()),
        )
        .optional()?
        .is_some();
    if !again && held_count(&tx)? >= HELD_LIMIT {
        return Err(Refusal::Limit.into());
    }
    put_held(
        &tx,
        &Stored {
            id: &input.id,
            bill: &text(Some(&input.bill)).unwrap_or_default(),
            figures: text(input.figures.as_ref()).as_deref(),
            line_count,
            total: total_of(input.figures.as_ref()),
        },
        by,
        now,
    )?;
    tx.execute(
        "DELETE FROM open_bill WHERE slot = 1 AND membership_id = ?1",
        [by.id],
    )?;
    tx.commit()?;
    Ok(())
}

/// Holds the cashier's open bill as kept (signing out). False if they had none.
pub fn hold_open(conn: &mut Connection, by: Cashier<'_>, now: &str) -> Result<bool, HeldError> {
    let tx = immediate(conn)?;
    let Some(row) = open_row(&tx)?.filter(|row| row.membership_id == by.id) else {
        return Ok(false);
    };
    if row.line_count == 0 {
        tx.execute("DELETE FROM open_bill WHERE slot = 1", [])?;
        tx.commit()?;
        return Ok(false);
    }
    let again = tx
        .query_row(
            "SELECT 1 FROM held_bills WHERE id = ?1",
            [&row.bill_id],
            |_| Ok(()),
        )
        .optional()?
        .is_some();
    if !again && held_count(&tx)? >= HELD_LIMIT {
        return Err(Refusal::Limit.into());
    }
    let total = total_of(parse(row.figures.clone()).as_ref());
    put_held(
        &tx,
        &Stored {
            id: &row.bill_id,
            bill: &row.bill,
            figures: row.figures.as_deref(),
            line_count: row.line_count,
            total,
        },
        by,
        now,
    )?;
    tx.execute("DELETE FROM open_bill WHERE slot = 1", [])?;
    tx.commit()?;
    Ok(true)
}

/// The held bills, oldest first.
pub fn list(conn: &Connection) -> rusqlite::Result<Vec<HeldSummary>> {
    conn.prepare_cached(
        "SELECT id, held_by_name, held_at, line_count, total_paise
         FROM held_bills ORDER BY held_at, id",
    )?
    .query_map([], |row| {
        Ok(HeldSummary {
            id: row.get(0)?,
            held_by: row.get(1)?,
            held_at: row.get(2)?,
            line_count: row.get(3)?,
            total_paise: row.get(4)?,
        })
    })?
    .collect()
}

/// Makes a held bill the cashier's open bill, recording who held it and
/// who recalled it. Refused while their open bill has lines.
pub fn recall(
    conn: &mut Connection,
    by: Cashier<'_>,
    id: &str,
    now: &str,
) -> Result<OpenBill, HeldError> {
    let tx = immediate(conn)?;
    if let Some(row) = open_row(&tx)? {
        if row.membership_id != by.id {
            hold_row(&tx, &row, now)?;
        } else if row.line_count > 0 && row.bill_id != id {
            return Err(Refusal::OpenNotEmpty.into());
        }
    }
    let held = tx
        .query_row(
            "SELECT bill, figures, line_count, held_by_name, held_at
             FROM held_bills WHERE id = ?1",
            [id],
            |row| {
                Ok((
                    row.get::<_, String>(0)?,
                    row.get::<_, Option<String>>(1)?,
                    row.get::<_, i64>(2)?,
                    Who {
                        name: row.get(3)?,
                        at: row.get(4)?,
                    },
                ))
            },
        )
        .optional()?;
    let Some((bill, figures, line_count, held_by)) = held else {
        return Err(Refusal::NotFound.into());
    };
    let recalled = Who {
        name: by.name.to_string(),
        at: now.to_string(),
    };
    tx.execute("DELETE FROM held_bills WHERE id = ?1", [id])?;
    tx.execute(
        "INSERT INTO open_bill (slot, membership_id, name, bill_id, bill, figures, line_count,
                                held_by_name, held_at, recalled_by_name, recalled_at, kept_at)
         VALUES (1, ?1, ?2, ?3, ?4, ?5, ?6, ?7, ?8, ?9, ?10, ?10)
         ON CONFLICT (slot) DO UPDATE SET membership_id = excluded.membership_id,
             name = excluded.name, bill_id = excluded.bill_id, bill = excluded.bill,
             figures = excluded.figures, line_count = excluded.line_count,
             held_by_name = excluded.held_by_name, held_at = excluded.held_at,
             recalled_by_name = excluded.recalled_by_name, recalled_at = excluded.recalled_at,
             kept_at = excluded.kept_at",
        params![
            by.id,
            by.name,
            id,
            bill,
            figures,
            line_count,
            held_by.name,
            held_by.at,
            recalled.name,
            now,
        ],
    )?;
    tx.commit()?;
    let bill = parse(Some(bill)).ok_or(Refusal::Malformed)?;
    Ok(OpenBill {
        id: id.to_string(),
        bill,
        figures: parse(figures),
        held: Some(held_by),
        recalled: Some(recalled),
    })
}

/// Discards a held bill, recording who, when, its line count and total,
/// never its lines or customer.
pub fn discard(
    conn: &mut Connection,
    by: Cashier<'_>,
    id: &str,
    now: &str,
) -> Result<(), HeldError> {
    let tx = immediate(conn)?;
    let held = tx
        .query_row(
            "SELECT line_count, total_paise FROM held_bills WHERE id = ?1",
            [id],
            |row| Ok((row.get::<_, i64>(0)?, row.get::<_, Option<i64>>(1)?)),
        )
        .optional()?;
    let Some((line_count, total)) = held else {
        return Err(Refusal::NotFound.into());
    };
    tx.execute("DELETE FROM held_bills WHERE id = ?1", [id])?;
    // Recorded with the device signed up now: only it ever sends the discard.
    tx.execute(
        &format!(
            "INSERT INTO discarded_bills (id, discarded_by, discarded_at, line_count, total_paise, device_id)
             VALUES (?1, ?2, ?3, ?4, ?5, {})
             ON CONFLICT (id) DO NOTHING",
            crate::store::outbox::CURRENT_DEVICE
        ),
        params![id, by.id, now, line_count, total],
    )?;
    tx.commit()?;
    Ok(())
}

/// Held and open bills, wiped on revoke; the count wiped.
pub fn wipe(tx: &Transaction<'_>) -> rusqlite::Result<usize> {
    Ok(tx.execute("DELETE FROM held_bills", [])? + tx.execute("DELETE FROM open_bill", [])?)
}

#[cfg(test)]
mod tests;
