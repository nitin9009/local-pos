//! The outbox (A6-1, ADR 0047 amendment "pushing the outbox"): what goes
//! to the server, in each device's order, kept for at least 30 days after
//! the server has it (ADR 0039 §11; nothing is deleted yet).
//!
//! - **Whose entry.** An entry belongs to the device signed up when it was
//!   written (`device_id`). A bill's entry is written with the bill
//!   (`store::bills`). PIN events, discarded held bills and reprints (of
//!   bills, and of credit notes from A7-1c) are
//!   kept in their own tables, each row with the device that wrote it, and
//!   **adopted** into the outbox once, by the row they were made from
//!   (`source`, `source_id`), before each push and before a device is
//!   retired: only the device signed up now's rows, never another's. A row
//!   from before migration 8 has no device: it is that device's only if it
//!   was written at or after the device signed up; older ones stay on the
//!   PC, unsent and never relabelled.
//! - **Its number.** The server counts each device's entries from 1,
//!   without gaps (`accepted_through`), so an entry is numbered for its
//!   device (`device_seq`) when it is first **claimed**, in the order it
//!   was written, and keeps that number.
//! - **Accepted.** An entry the server answered (stored or held) is marked
//!   `accepted_at`. **Settling** on an `accepted_through` from a push or a
//!   pull marks everything up to it and unmarks everything after it, so
//!   what the server lost (a restore) or never got goes again.
//!
//! Never logged: an entry's data.

use rusqlite::{params, Connection, OptionalExtension, Transaction, TransactionBehavior};
use serde_json::Value;

/// The device signed up now, as SQL: the identity's device ID in `meta`.
pub const CURRENT_DEVICE: &str =
    "(SELECT json_extract(value, '$.device_id') FROM meta WHERE key = 'device.identity')";

/// One entry as it goes in a batch.
#[derive(Debug, Clone, PartialEq)]
pub struct Entry {
    pub id: String,
    pub seq: i64,
    pub kind: String,
    pub at: String,
    pub data: Value,
}

/// What settling on an `accepted_through` changed.
#[derive(Debug, Default, Clone, Copy, PartialEq, Eq)]
pub struct Settled {
    /// Entries marked as accepted that weren't.
    pub accepted: usize,
    /// Entries that were marked and go again: the server lacks them.
    pub resend: usize,
}

fn immediate(conn: &mut Connection) -> rusqlite::Result<Transaction<'_>> {
    conn.transaction_with_behavior(TransactionBehavior::Immediate)
}

/// When the device signed up now did, as SQL.
const CURRENT_SIGNED_UP: &str =
    "(SELECT json_extract(value, '$.signed_up_at') FROM meta WHERE key = 'device.identity')";

/// A row of `table` written at `at` belongs to the device signed up now
/// (`?1`): it recorded that device, or it recorded none (written before
/// migration 8) and was written at or after the device signed up.
fn belongs(table: &str, at: &str) -> String {
    format!(
        "({table}.device_id = ?1
          OR ({table}.device_id IS NULL AND julianday({table}.{at}) >= julianday({CURRENT_SIGNED_UP})))"
    )
}

/// The device signed up now, if any.
pub fn current_device(conn: &Connection) -> rusqlite::Result<Option<String>> {
    conn.query_row(&format!("SELECT {CURRENT_DEVICE}"), [], |row| row.get(0))
}

/// Puts the device signed up now's PIN events, discarded held bills and
/// reprints not yet in the outbox into it, each once (see [`belongs`]). `new_id` makes
/// an entry's UUID. Answers how many were added.
pub fn adopt(conn: &mut Connection, new_id: &mut dyn FnMut() -> String) -> rusqlite::Result<usize> {
    let tx = immediate(conn)?;
    let Some(device) = current_device(&tx)? else {
        return Ok(0);
    };
    let mut added = 0;

    // PIN events keep their own UUID; the server names the event plainly.
    added += tx.execute(
        &format!(
            "INSERT INTO outbox (id, kind, at, data, device_id, source, source_id)
             SELECT pin_events.id, 'pin_event', pin_events.device_time,
                    json_object(
                        'event', CASE pin_events.kind
                            WHEN 'pin_failed_offline' THEN 'failed'
                            WHEN 'pin_locked_offline' THEN 'locked'
                            WHEN 'session_started_offline' THEN 'session_started'
                            WHEN 'session_ended_offline' THEN 'session_ended'
                            ELSE pin_events.kind END,
                        'membership_id', pin_events.membership_id),
                    ?1, 'pin_events', pin_events.id
             FROM pin_events
             WHERE {}
               AND NOT EXISTS (SELECT 1 FROM outbox WHERE source = 'pin_events' AND source_id = pin_events.id)
             ORDER BY pin_events.seq",
            belongs("pin_events", "device_time")
        ),
        [&device],
    )?;

    let discards: Vec<(String, String, String, i64, Option<i64>)> = {
        let mut statement = tx.prepare(&format!(
            "SELECT id, discarded_by, discarded_at, line_count, total_paise FROM discarded_bills
             WHERE {}
               AND NOT EXISTS (SELECT 1 FROM outbox WHERE source = 'discarded_bills' AND source_id = discarded_bills.id)
             ORDER BY discarded_at, id",
            belongs("discarded_bills", "discarded_at")
        ))?;
        let rows = statement.query_map([&device], |row| {
            Ok((
                row.get(0)?,
                row.get(1)?,
                row.get(2)?,
                row.get(3)?,
                row.get(4)?,
            ))
        })?;
        rows.collect::<rusqlite::Result<_>>()?
    };
    for (held_id, by, at, line_count, total) in discards {
        let data = serde_json::json!({
            "held_bill_id": held_id,
            "line_count": line_count,
            "total_paise": total,
            "membership_id": by,
        });
        added += tx.execute(
            "INSERT INTO outbox (id, kind, at, data, device_id, source, source_id)
             VALUES (?1, 'bill_discarded', ?2, ?3, ?4, 'discarded_bills', ?5)",
            params![new_id(), at, data.to_string(), device, held_id],
        )?;
    }

    // Only reprints: the first print is the bill's own entry.
    // Each as (its row's ID, when it printed, the entry's data).
    let reprints: Vec<(i64, String, Value)> = {
        let mut statement = tx.prepare(&format!(
            "SELECT id, bill_id, format, print_number, nothing_came_out, printer, membership_id, printed_at
             FROM bill_prints
             WHERE reprint = 1
               AND {}
               AND NOT EXISTS (SELECT 1 FROM outbox WHERE source = 'bill_prints' AND source_id = CAST(bill_prints.id AS TEXT))
             ORDER BY id",
            belongs("bill_prints", "printed_at")
        ))?;
        let rows = statement.query_map([&device], |row| {
            let data = serde_json::json!({
                "bill_id": row.get::<_, String>(1)?,
                "format": row.get::<_, String>(2)?,
                "print_number": row.get::<_, i64>(3)?,
                "printer": row.get::<_, Option<String>>(5)?,
                "nothing_came_out": row.get::<_, i64>(4)? == 1,
                "membership_id": row.get::<_, String>(6)?,
            });
            Ok((row.get(0)?, row.get(7)?, data))
        })?;
        rows.collect::<rusqlite::Result<_>>()?
    };
    for (print_id, at, data) in reprints {
        added += tx.execute(
            "INSERT INTO outbox (id, kind, at, data, device_id, source, source_id)
             VALUES (?1, 'bill_reprinted', ?2, ?3, ?4, 'bill_prints', ?5)",
            params![new_id(), at, data.to_string(), device, print_id.to_string()],
        )?;
    }

    // A credit note's reprints (A7-1c), the same way: its first print is
    // the note's own entry.
    let note_reprints: Vec<(i64, String, Value)> = {
        let mut statement = tx.prepare(&format!(
            "SELECT id, note_id, format, print_number, nothing_came_out, printer, membership_id, printed_at
             FROM credit_note_prints
             WHERE reprint = 1
               AND {}
               AND NOT EXISTS (SELECT 1 FROM outbox WHERE source = 'credit_note_prints' AND source_id = CAST(credit_note_prints.id AS TEXT))
             ORDER BY id",
            belongs("credit_note_prints", "printed_at")
        ))?;
        let rows = statement.query_map([&device], |row| {
            let data = serde_json::json!({
                "credit_note_id": row.get::<_, String>(1)?,
                "format": row.get::<_, String>(2)?,
                "print_number": row.get::<_, i64>(3)?,
                "printer": row.get::<_, Option<String>>(5)?,
                "nothing_came_out": row.get::<_, i64>(4)? == 1,
                "membership_id": row.get::<_, String>(6)?,
            });
            Ok((row.get(0)?, row.get(7)?, data))
        })?;
        rows.collect::<rusqlite::Result<_>>()?
    };
    for (print_id, at, data) in note_reprints {
        added += tx.execute(
            "INSERT INTO outbox (id, kind, at, data, device_id, source, source_id)
             VALUES (?1, 'credit_note_reprinted', ?2, ?3, ?4, 'credit_note_prints', ?5)",
            params![new_id(), at, data.to_string(), device, print_id.to_string()],
        )?;
    }

    tx.commit()?;
    Ok(added)
}

/// Numbers `device`'s entries that have no number yet, after its highest,
/// in the order they were written. Answers how many were numbered.
pub fn claim(conn: &mut Connection, device: &str) -> rusqlite::Result<usize> {
    let tx = immediate(conn)?;
    let highest: i64 = tx.query_row(
        "SELECT COALESCE(MAX(device_seq), 0) FROM outbox WHERE device_id = ?1",
        [device],
        |row| row.get(0),
    )?;
    let waiting: Vec<i64> = {
        let mut statement = tx.prepare(
            "SELECT seq FROM outbox WHERE device_id = ?1 AND device_seq IS NULL ORDER BY seq",
        )?;
        let rows = statement.query_map([device], |row| row.get(0))?;
        rows.collect::<rusqlite::Result<_>>()?
    };
    for (n, seq) in waiting.iter().enumerate() {
        tx.execute(
            "UPDATE outbox SET device_seq = ?1 WHERE seq = ?2",
            params![highest + n as i64 + 1, seq],
        )?;
    }
    tx.commit()?;
    Ok(waiting.len())
}

/// The devices with entries the server hasn't accepted, oldest entry first.
pub fn devices_waiting(conn: &Connection) -> rusqlite::Result<Vec<String>> {
    let mut statement = conn.prepare(
        "SELECT device_id FROM outbox WHERE accepted_at IS NULL AND device_id IS NOT NULL
         GROUP BY device_id ORDER BY MIN(seq)",
    )?;
    let rows = statement.query_map([], |row| row.get(0))?;
    rows.collect()
}

/// Up to `limit` of `device`'s numbered entries the server hasn't
/// accepted: from the lowest, without a gap in their numbers.
pub fn next_batch(conn: &Connection, device: &str, limit: usize) -> rusqlite::Result<Vec<Entry>> {
    let mut statement = conn.prepare_cached(
        "SELECT id, device_seq, kind, at, data FROM outbox
         WHERE device_id = ?1 AND device_seq IS NOT NULL AND accepted_at IS NULL
         ORDER BY device_seq LIMIT ?2",
    )?;
    let rows = statement.query_map(params![device, limit as i64], |row| {
        let text: String = row.get(4)?;
        Ok(Entry {
            id: row.get(0)?,
            seq: row.get(1)?,
            kind: row.get(2)?,
            at: row.get(3)?,
            data: serde_json::from_str(&text).unwrap_or(Value::Null),
        })
    })?;
    let mut entries: Vec<Entry> = Vec::new();
    for row in rows {
        let entry = row?;
        if entries.last().is_some_and(|last| entry.seq != last.seq + 1) {
            break;
        }
        entries.push(entry);
    }
    Ok(entries)
}

/// Marks the entries numbered `seqs` of `device` as accepted at `at`.
pub fn mark_accepted(
    conn: &mut Connection,
    device: &str,
    seqs: &[i64],
    at: &str,
) -> rusqlite::Result<usize> {
    let tx = immediate(conn)?;
    let mut marked = 0;
    for seq in seqs {
        marked += tx.execute(
            "UPDATE outbox SET accepted_at = ?1
             WHERE device_id = ?2 AND device_seq = ?3 AND accepted_at IS NULL",
            params![at, device, seq],
        )?;
    }
    tx.commit()?;
    Ok(marked)
}

/// The server has every entry of `device` up to `through`, and none after
/// it that it doesn't say so of: everything up to it is accepted, and
/// what was marked after it goes again.
pub fn settle(
    conn: &mut Connection,
    device: &str,
    through: i64,
    at: &str,
) -> rusqlite::Result<Settled> {
    let tx = immediate(conn)?;
    let accepted = tx.execute(
        "UPDATE outbox SET accepted_at = ?1
         WHERE device_id = ?2 AND device_seq <= ?3 AND accepted_at IS NULL",
        params![at, device, through],
    )?;
    let resend = tx.execute(
        "UPDATE outbox SET accepted_at = NULL
         WHERE device_id = ?1 AND device_seq > ?2 AND accepted_at IS NOT NULL",
        params![device, through],
    )?;
    tx.commit()?;
    Ok(Settled { accepted, resend })
}

/// How many of `device`'s entries, of every kind, the server hasn't
/// accepted (the revoked screen's count, and whether a sign-up waits).
pub fn waiting(conn: &Connection, device: &str) -> rusqlite::Result<i64> {
    conn.query_row(
        "SELECT COUNT(*) FROM outbox WHERE device_id = ?1 AND accepted_at IS NULL",
        [device],
        |row| row.get(0),
    )
}

/// The outbox report for `device` (ADR 0039 §8): how many of its bills
/// the server hasn't accepted, and when the oldest was saved.
pub fn report(conn: &Connection, device: &str) -> rusqlite::Result<(i64, Option<String>)> {
    conn.query_row(
        "SELECT COUNT(*), MIN(at) FROM outbox
         WHERE device_id = ?1 AND accepted_at IS NULL
           AND kind IN ('sales_invoice', 'bill_of_supply', 'credit_note')",
        [device],
        |row| Ok((row.get(0)?, row.get(1)?)),
    )
}

/// Why pushing `device`'s entries stopped (a sequence conflict, ADR 0039
/// §3), if it has.
pub fn attention(conn: &Connection, device: &str) -> rusqlite::Result<Option<String>> {
    conn.query_row(
        "SELECT value FROM meta WHERE key = ?1",
        [attention_key(device)],
        |row| row.get(0),
    )
    .optional()
}

pub fn set_attention(conn: &Connection, device: &str, reason: &str) -> rusqlite::Result<()> {
    conn.execute(
        "INSERT INTO meta (key, value) VALUES (?1, ?2)
         ON CONFLICT (key) DO UPDATE SET value = excluded.value",
        params![attention_key(device), reason],
    )?;
    Ok(())
}

fn attention_key(device: &str) -> String {
    format!("outbox.attention.{device}")
}

#[cfg(test)]
mod tests;
