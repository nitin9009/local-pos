//! The offline PIN checks' rows (A2-2, ADR 0023 §6): the SQL only. What a
//! check is and when it may be used are `cashiers`' business.
//!
//! - **Checks** (`pin_checks`): one per cashier who signed in online on
//!   this device, replaced at each such sign-in. Never a PIN.
//! - **Lockouts** (`pin_lockouts`): wrong PINs in a row, and whether the
//!   cashier is locked offline (until an online sign-in). Kept apart from
//!   the checks, so wiping a check never unlocks anyone; only an online
//!   sign-in clears them.
//! - **Events** (`pin_events`): failures, locks and offline sessions, in
//!   the order they happened, waiting for the push (A6). Never a PIN.
//! - **The device's window**: how many offline failures are still inside
//!   the 15 minutes, and whether PIN entry is paused, in `meta`.
//!
//! Wiped: every check when the device is revoked or rejected (`pull::wipe`)
//! or its lease runs out; one cashier's when the pull drops them or changes
//! their `pin_version` (`pull`), or their last online sign-in here is more
//! than 7 days old (`sweep`).

use rusqlite::{params, Connection, OptionalExtension};
use serde_json::Value;

use super::pull::{delete_meta, meta, set_meta};

/// The PIN key's record: its name, store and function, as JSON.
pub const KEY: &str = "pins.key";
/// Offline failures still inside the device's 15-minute window.
pub const WINDOW: &str = "pins.window";
/// Set while PIN entry is paused on this device.
pub const PAUSED: &str = "pins.paused";

/// A check older than this is wiped: 7 days since that cashier's last
/// online sign-in on this device.
pub const CHECK_DAYS_MS: i64 = 7 * 86_400_000;

/// One cashier's offline check, as stored.
#[derive(Debug, Clone, PartialEq, Eq)]
pub struct Check {
    pub membership_id: String,
    pub pin_version: i64,
    /// Base64 of the 32-byte verifier.
    pub verifier: String,
    /// Base64 of the Argon2id salt, on a software-key PC.
    pub salt: Option<String>,
    /// Argon2id's cost, as `m=<KiB>,t=<passes>,p=<lanes>`.
    pub argon: Option<String>,
    pub online_at_ms: i64,
    /// JSON list of the counter permissions that sign-in had.
    pub permissions: String,
    /// JSON object of its limits.
    pub limits: String,
}

pub fn save_check(conn: &Connection, check: &Check) -> rusqlite::Result<()> {
    conn.execute(
        "INSERT INTO pin_checks
             (membership_id, pin_version, verifier, salt, argon, online_at_ms, permissions, limits)
         VALUES (?1, ?2, ?3, ?4, ?5, ?6, ?7, ?8)
         ON CONFLICT (membership_id) DO UPDATE SET
             pin_version = excluded.pin_version, verifier = excluded.verifier,
             salt = excluded.salt, argon = excluded.argon,
             online_at_ms = excluded.online_at_ms,
             permissions = excluded.permissions, limits = excluded.limits",
        params![
            check.membership_id,
            check.pin_version,
            check.verifier,
            check.salt,
            check.argon,
            check.online_at_ms,
            check.permissions,
            check.limits,
        ],
    )
    .map(|_| ())
}

pub fn check_for(conn: &Connection, membership_id: &str) -> rusqlite::Result<Option<Check>> {
    conn.query_row(
        "SELECT membership_id, pin_version, verifier, salt, argon, online_at_ms, permissions, limits
         FROM pin_checks WHERE membership_id = ?1",
        [membership_id],
        |row| {
            Ok(Check {
                membership_id: row.get(0)?,
                pin_version: row.get(1)?,
                verifier: row.get(2)?,
                salt: row.get(3)?,
                argon: row.get(4)?,
                online_at_ms: row.get(5)?,
                permissions: row.get(6)?,
                limits: row.get(7)?,
            })
        },
    )
    .optional()
}

pub fn forget_check(conn: &Connection, membership_id: &str) -> rusqlite::Result<usize> {
    conn.execute(
        "DELETE FROM pin_checks WHERE membership_id = ?1",
        [membership_id],
    )
}

/// Wipes every check, and the PIN key's record (the key itself is the
/// caller's to delete). Returns how many checks went.
pub fn forget_all(conn: &Connection) -> rusqlite::Result<usize> {
    let wiped = conn.execute("DELETE FROM pin_checks", [])?;
    delete_meta(conn, KEY)?;
    Ok(wiped)
}

/// Wipes the checks the pulled cashiers no longer allow: a cashier the
/// pull didn't list (deactivated, or no longer assigned here), one with no
/// PIN, or one whose `pin_version` changed (a reset or a change). Runs in
/// the pull's own transaction, so revocations come first (ADR 0023 §6).
pub fn drop_stale(conn: &Connection) -> rusqlite::Result<usize> {
    conn.execute(
        "DELETE FROM pin_checks WHERE NOT EXISTS (
             SELECT 1 FROM cashiers c
             WHERE c.membership_id = pin_checks.membership_id
               AND c.has_pin = 1
               AND c.pin_version = pin_checks.pin_version
         )",
        [],
    )
}

/// What a sweep wiped: counts only.
#[derive(Debug, Default, PartialEq, Eq)]
pub struct Swept {
    pub aged: usize,
    pub lease: usize,
}

/// Wipes checks whose last online sign-in is more than 7 days before
/// `now_ms`, or every check when the lease has run out (`lease_over`).
pub fn sweep(conn: &Connection, now_ms: i64, lease_over: bool) -> rusqlite::Result<Swept> {
    if lease_over {
        return Ok(Swept {
            aged: 0,
            lease: forget_all(conn)?,
        });
    }
    let aged = conn.execute(
        "DELETE FROM pin_checks WHERE online_at_ms < ?1 OR online_at_ms > ?2",
        params![now_ms - CHECK_DAYS_MS, now_ms + CHECK_DAYS_MS],
    )?;
    Ok(Swept { aged, lease: 0 })
}

/// A cashier's lockout as stored; zero and unlocked when there is none.
#[derive(Debug, Clone, Copy, Default, PartialEq, Eq)]
pub struct LockoutRow {
    pub wrong_in_row: i64,
    /// Locked offline until an online sign-in.
    pub locked: bool,
}

pub fn lockout_for(conn: &Connection, membership_id: &str) -> rusqlite::Result<LockoutRow> {
    conn.query_row(
        "SELECT wrong_in_row, locked FROM pin_lockouts WHERE membership_id = ?1",
        [membership_id],
        |row| {
            Ok(LockoutRow {
                wrong_in_row: row.get(0)?,
                locked: row.get::<_, i64>(1)? != 0,
            })
        },
    )
    .optional()
    .map(Option::unwrap_or_default)
}

pub fn save_lockout(
    conn: &Connection,
    membership_id: &str,
    lockout: &LockoutRow,
) -> rusqlite::Result<()> {
    if *lockout == LockoutRow::default() {
        return clear_lockout(conn, membership_id);
    }
    conn.execute(
        "INSERT INTO pin_lockouts (membership_id, wrong_in_row, locked)
         VALUES (?1, ?2, ?3)
         ON CONFLICT (membership_id) DO UPDATE SET
             wrong_in_row = excluded.wrong_in_row, locked = excluded.locked",
        params![
            membership_id,
            lockout.wrong_in_row,
            i64::from(lockout.locked)
        ],
    )
    .map(|_| ())
}

/// An online sign-in: the server's state decides, so the local one goes.
pub fn clear_lockout(conn: &Connection, membership_id: &str) -> rusqlite::Result<()> {
    conn.execute(
        "DELETE FROM pin_lockouts WHERE membership_id = ?1",
        [membership_id],
    )
    .map(|_| ())
}

/// The device's window and pause, as stored.
pub fn window(conn: &Connection) -> rusqlite::Result<(usize, bool)> {
    let count = meta(conn, WINDOW)?
        .and_then(|text| text.parse().ok())
        .unwrap_or(0);
    Ok((count, meta(conn, PAUSED)?.is_some()))
}

pub fn save_window(conn: &Connection, count: usize, paused: bool) -> rusqlite::Result<()> {
    if count == 0 {
        delete_meta(conn, WINDOW)?;
    } else {
        set_meta(conn, WINDOW, &count.to_string())?;
    }
    if paused {
        set_meta(conn, PAUSED, "1")
    } else {
        delete_meta(conn, PAUSED)
    }
}

/// The pulled cashiers for the sign-in list, by name, each with whether
/// an offline check is kept for them.
pub fn cashier_rows(conn: &Connection) -> rusqlite::Result<Vec<crate::cashiers::CashierRow>> {
    conn.prepare(
        "SELECT c.membership_id, c.name, c.has_pin, p.membership_id IS NOT NULL
         FROM cashiers c LEFT JOIN pin_checks p ON p.membership_id = c.membership_id
         ORDER BY lower(c.name), c.membership_id",
    )?
    .query_map([], |row| {
        Ok(crate::cashiers::CashierRow {
            membership_id: row.get(0)?,
            name: row.get(1)?,
            has_pin: row.get(2)?,
            offline_ready: row.get(3)?,
        })
    })?
    .collect()
}

/// A cashier's `pin_version` as last pulled.
pub fn pulled_pin_version(conn: &Connection, membership_id: &str) -> rusqlite::Result<Option<i64>> {
    conn.query_row(
        "SELECT pin_version FROM cashiers WHERE membership_id = ?1",
        [membership_id],
        |row| row.get(0),
    )
    .optional()
    .map(Option::flatten)
}

/// A cashier's name as last pulled.
/// A pulled cashier's counter permissions and limits as JSON, and when the
/// pull brought them (A7-1a), if the pull carried them.
pub fn pulled_rights(
    conn: &Connection,
    membership_id: &str,
) -> rusqlite::Result<Option<(String, String, String)>> {
    Ok(conn
        .query_row(
            "SELECT permissions, limits, rights_at FROM cashiers WHERE membership_id = ?1",
            [membership_id],
            |row| {
                Ok((
                    row.get::<_, Option<String>>(0)?,
                    row.get::<_, Option<String>>(1)?,
                    row.get::<_, Option<String>>(2)?,
                ))
            },
        )
        .optional()?
        .and_then(|(permissions, limits, at)| Some((permissions?, limits?, at?))))
}

pub fn pulled_name(conn: &Connection, membership_id: &str) -> rusqlite::Result<Option<String>> {
    conn.query_row(
        "SELECT name FROM cashiers WHERE membership_id = ?1",
        [membership_id],
        |row| row.get(0),
    )
    .optional()
}

/// A PIN event for the push (ADR 0023 amendment of 22 Dec 2026):
/// `pin_failed_offline`, `pin_locked_offline`, `session_started_offline`
/// or `session_ended_offline`, at the device's own time. `detail` holds
/// counts and reasons only.
pub fn record_event(
    conn: &Connection,
    id: &str,
    kind: &str,
    membership_id: &str,
    device_time: &str,
    detail: &Value,
) -> rusqlite::Result<()> {
    // Recorded with the device signed up now: only it ever sends the event.
    conn.execute(
        &format!(
            "INSERT INTO pin_events (id, kind, membership_id, device_time, detail, device_id)
             VALUES (?1, ?2, ?3, ?4, ?5, {})",
            crate::store::outbox::CURRENT_DEVICE
        ),
        params![id, kind, membership_id, device_time, detail.to_string()],
    )
    .map(|_| ())
}

/// The events waiting, oldest first: `(kind, membership_id)`, for tests
/// and the log's counts.
pub fn events(conn: &Connection) -> rusqlite::Result<Vec<(String, String)>> {
    conn.prepare("SELECT kind, membership_id FROM pin_events ORDER BY seq")?
        .query_map([], |row| Ok((row.get(0)?, row.get(1)?)))?
        .collect()
}

#[cfg(test)]
mod tests {
    use super::*;
    use crate::store::migrations::migrate;

    const A: &str = "0190a000-0000-7000-8000-00000000000a";
    const B: &str = "0190a000-0000-7000-8000-00000000000b";

    fn conn() -> Connection {
        let mut conn = Connection::open_in_memory().unwrap();
        migrate(&mut conn).unwrap();
        conn
    }

    fn check(id: &str, version: i64, online_at_ms: i64) -> Check {
        Check {
            membership_id: id.into(),
            pin_version: version,
            verifier: "dmVyaWZpZXI=".into(),
            salt: None,
            argon: None,
            online_at_ms,
            permissions: "[\"sales.bill\"]".into(),
            limits: "{}".into(),
        }
    }

    fn cashier(conn: &Connection, id: &str, has_pin: bool, version: Option<i64>) {
        conn.execute(
            "INSERT INTO cashiers (membership_id, name, has_pin, pin_version) VALUES (?1, 'x', ?2, ?3)",
            params![id, has_pin, version],
        )
        .unwrap();
    }

    #[test]
    fn a_check_is_replaced_at_each_online_sign_in() {
        let conn = conn();
        save_check(&conn, &check(A, 1, 10)).unwrap();
        save_check(&conn, &check(A, 2, 20)).unwrap();
        let kept = check_for(&conn, A).unwrap().unwrap();
        assert_eq!((kept.pin_version, kept.online_at_ms), (2, 20));
        assert_eq!(check_for(&conn, B).unwrap(), None);
    }

    #[test]
    fn the_pull_drops_checks_it_no_longer_allows() {
        let conn = conn();
        cashier(&conn, A, true, Some(3));
        cashier(&conn, B, true, Some(5));
        save_check(&conn, &check(A, 3, 0)).unwrap();
        save_check(&conn, &check(B, 4, 0)).unwrap();
        assert_eq!(drop_stale(&conn).unwrap(), 1, "B's PIN changed");
        assert!(check_for(&conn, A).unwrap().is_some());

        conn.execute(
            "UPDATE cashiers SET has_pin = 0 WHERE membership_id = ?1",
            [A],
        )
        .unwrap();
        assert_eq!(drop_stale(&conn).unwrap(), 1, "A has no PIN now");

        save_check(&conn, &check(B, 5, 0)).unwrap();
        conn.execute("DELETE FROM cashiers WHERE membership_id = ?1", [B])
            .unwrap();
        assert_eq!(drop_stale(&conn).unwrap(), 1, "B was dropped");
    }

    #[test]
    fn a_sweep_wipes_checks_older_than_7_days_and_all_when_the_lease_is_over() {
        let conn = conn();
        let now = 100 * 86_400_000;
        save_check(&conn, &check(A, 1, now - CHECK_DAYS_MS + 1)).unwrap();
        save_check(&conn, &check(B, 1, now - CHECK_DAYS_MS - 1)).unwrap();
        assert_eq!(
            sweep(&conn, now, false).unwrap(),
            Swept { aged: 1, lease: 0 }
        );
        assert!(check_for(&conn, A).unwrap().is_some());

        set_meta(&conn, KEY, "{}").unwrap();
        assert_eq!(
            sweep(&conn, now, true).unwrap(),
            Swept { aged: 0, lease: 1 }
        );
        assert_eq!(meta(&conn, KEY).unwrap(), None);
    }

    #[test]
    fn a_check_from_the_far_future_is_wiped_too() {
        // Signed in while the clock was years ahead: it can't be dated.
        let conn = conn();
        let now = 100 * 86_400_000;
        save_check(&conn, &check(A, 1, now + CHECK_DAYS_MS + 1)).unwrap();
        assert_eq!(sweep(&conn, now, false).unwrap().aged, 1);
    }

    #[test]
    fn lockouts_outlive_their_checks_and_clear_only_when_told() {
        let conn = conn();
        let row = LockoutRow {
            wrong_in_row: 5,
            locked: true,
        };
        save_check(&conn, &check(A, 1, 0)).unwrap();
        save_lockout(&conn, A, &row).unwrap();
        forget_all(&conn).unwrap();
        assert_eq!(lockout_for(&conn, A).unwrap(), row);
        clear_lockout(&conn, A).unwrap();
        assert_eq!(lockout_for(&conn, A).unwrap(), LockoutRow::default());
    }

    #[test]
    fn the_window_and_pause_round_trip() {
        let conn = conn();
        assert_eq!(window(&conn).unwrap(), (0, false));
        save_window(&conn, 7, true).unwrap();
        assert_eq!(window(&conn).unwrap(), (7, true));
        save_window(&conn, 0, false).unwrap();
        assert_eq!(window(&conn).unwrap(), (0, false));
    }

    #[test]
    fn events_keep_their_order() {
        let conn = conn();
        let none = Value::Object(Default::default());
        record_event(&conn, "e1", "pin_failed_offline", A, "t", &none).unwrap();
        record_event(&conn, "e2", "session_started_offline", B, "t", &none).unwrap();
        assert_eq!(
            events(&conn).unwrap(),
            vec![
                ("pin_failed_offline".to_string(), A.to_string()),
                ("session_started_offline".to_string(), B.to_string()),
            ]
        );
    }
}
