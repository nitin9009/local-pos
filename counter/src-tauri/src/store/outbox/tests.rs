//! The outbox on bills saved from the recorded pull answers: whose each
//! entry is, its number for that device, adopting PIN events, discards and
//! reprints once, and settling on what the server says it has.

use rusqlite::Connection;
use serde_json::json;

use super::*;
use crate::store::bills::tests::{id, pulled, saved, taxable, CASHIER};
use crate::store::migrations::{migrate, MIGRATIONS};

const A: &str = "01a2c000-0000-7000-8000-00000000000a";
const B: &str = "01a2c000-0000-7000-8000-00000000000b";

/// Before every row these tests write without a device.
const EARLY: &str = "2026-12-28T00:00:00.000Z";

fn signed_up(conn: &Connection, device: &str) {
    signed_up_at(conn, device, EARLY);
}

fn signed_up_at(conn: &Connection, device: &str, at: &str) {
    conn.execute(
        "INSERT INTO meta (key, value) VALUES ('device.identity', ?1)
         ON CONFLICT (key) DO UPDATE SET value = excluded.value",
        [json!({ "device_id": device, "tenant_id": "t", "signed_up_at": at }).to_string()],
    )
    .unwrap();
}

/// A PIN event as the app records one: with the device signed up now.
fn pin_event(conn: &Connection, id: &str, at: &str) {
    crate::store::pins::record_event(conn, id, "pin_failed_offline", CASHIER, at, &json!({}))
        .unwrap();
}

/// A row of `pin_events` with no device, as migration 8 finds one.
fn unmarked_pin_event(conn: &Connection, id: &str, at: &str) {
    conn.execute(
        "INSERT INTO pin_events (id, kind, membership_id, device_time, detail)
         VALUES (?1, 'pin_failed_offline', ?2, ?3, '{}')",
        rusqlite::params![id, CASHIER, at],
    )
    .unwrap();
}

fn batch_ids(conn: &Connection, device: &str) -> Vec<String> {
    next_batch(conn, device, 100)
        .unwrap()
        .into_iter()
        .map(|entry| entry.id)
        .collect()
}

fn rows(conn: &Connection) -> Vec<(String, Option<String>, Option<i64>)> {
    let mut statement = conn
        .prepare("SELECT kind, device_id, device_seq FROM outbox ORDER BY seq")
        .unwrap();
    statement
        .query_map([], |row| Ok((row.get(0)?, row.get(1)?, row.get(2)?)))
        .unwrap()
        .map(Result::unwrap)
        .collect()
}

fn ids() -> impl FnMut() -> String {
    let mut n = 0;
    move || {
        n += 1;
        format!("01a2c0ff-0000-7000-8000-{n:012}")
    }
}

#[test]
fn an_entry_belongs_to_the_device_signed_up_when_written_and_is_numbered_for_it() {
    let mut conn = pulled();
    signed_up(&conn, A);
    saved(&mut conn, &id(1), "2026-12-29", &taxable());
    saved(&mut conn, &id(2), "2026-12-29", &taxable());
    // Revoked and signed up again: a new device, numbered from 1.
    signed_up(&conn, B);
    saved(&mut conn, &id(3), "2026-12-29", &taxable());

    assert_eq!(claim(&mut conn, A).unwrap(), 2);
    assert_eq!(claim(&mut conn, B).unwrap(), 1);
    assert_eq!(claim(&mut conn, A).unwrap(), 0, "numbered once");
    saved(&mut conn, &id(4), "2026-12-29", &taxable());
    assert_eq!(claim(&mut conn, B).unwrap(), 1);
    assert_eq!(
        rows(&conn),
        [
            ("sales_invoice".into(), Some(A.into()), Some(1)),
            ("sales_invoice".into(), Some(A.into()), Some(2)),
            ("sales_invoice".into(), Some(B.into()), Some(1)),
            ("sales_invoice".into(), Some(B.into()), Some(2)),
        ]
    );
    assert_eq!(devices_waiting(&conn).unwrap(), [A, B]);
}

#[test]
fn migration_8_gives_the_device_signed_up_only_what_was_written_since_it_signed_up() {
    let mut conn = Connection::open_in_memory().unwrap();
    for sql in &MIGRATIONS[..7] {
        conn.execute_batch(sql).unwrap();
    }
    conn.pragma_update(None, "user_version", 7).unwrap();
    // Revoked at 08:37, signed up again at 13:42 on the same database.
    signed_up_at(&conn, B, "2026-12-28T13:42:07.728Z");
    conn.execute(
        "INSERT INTO outbox (id, kind, at, data)
         VALUES ('old', 'sales_invoice', '2026-12-28T08:20:00.000Z', '{}'),
                ('new', 'sales_invoice', '2026-12-29T02:36:05.062Z', '{}')",
        [],
    )
    .unwrap();
    unmarked_pin_event(
        &conn,
        "01a2c0ee-0000-7000-8000-000000000001",
        "2026-12-28T08:15:29.930Z",
    );
    unmarked_pin_event(
        &conn,
        "01a2c0ee-0000-7000-8000-000000000002",
        "2026-12-28T14:18:31.219Z",
    );

    migrate(&mut conn).unwrap();
    assert_eq!(
        rows(&conn),
        [
            ("sales_invoice".into(), None, None),
            ("sales_invoice".into(), Some(B.into()), None),
        ],
        "the older bill is nobody's: not relabelled"
    );
    assert_eq!(adopt(&mut conn, &mut ids()).unwrap(), 1);
    claim(&mut conn, B).unwrap();
    assert_eq!(
        batch_ids(&conn, B),
        ["new", "01a2c0ee-0000-7000-8000-000000000002"]
    );
    assert_eq!(
        devices_waiting(&conn).unwrap(),
        [B],
        "the older rows stay on the PC"
    );
}

#[test]
fn a_new_sign_up_never_sends_the_old_device_s_pin_events_discards_or_reprints() {
    let mut conn = pulled();
    signed_up_at(&conn, A, "2026-12-28T07:51:58.625Z");
    saved(&mut conn, &id(1), "2026-12-28", &taxable());
    // Written by A and not yet put in the outbox when B signs up.
    pin_event(
        &conn,
        "01a2c0ee-0000-7000-8000-00000000000a",
        "2026-12-28T08:15:29.930Z",
    );
    conn.execute(
        &format!(
            "INSERT INTO discarded_bills (id, discarded_by, discarded_at, line_count, total_paise, device_id)
             VALUES ('01a2c0dd-0000-7000-8000-00000000000a', ?1, '2026-12-28T08:16:00.000Z', 1, 100, {CURRENT_DEVICE})"
        ),
        [CASHIER],
    )
    .unwrap();
    conn.execute(
        &format!(
            "INSERT INTO bill_prints (bill_id, format, reprint, print_number, nothing_came_out,
                                      printer, membership_id, cashier_name, printed_at, device_id)
             VALUES (?1, 'receipt', 1, 2, 0, 'P', ?2, 'Priya', '2026-12-28T08:17:00.000Z', {CURRENT_DEVICE})"
        ),
        rusqlite::params![id(1), CASHIER],
    )
    .unwrap();

    // Revoked, and signed up again later on the same database.
    signed_up_at(&conn, B, "2026-12-28T13:42:07.728Z");
    pin_event(
        &conn,
        "01a2c0ee-0000-7000-8000-00000000000b",
        "2026-12-28T14:18:31.219Z",
    );

    assert_eq!(
        adopt(&mut conn, &mut ids()).unwrap(),
        1,
        "B's own event only"
    );
    claim(&mut conn, B).unwrap();
    assert_eq!(
        batch_ids(&conn, B),
        ["01a2c0ee-0000-7000-8000-00000000000b"]
    );
    let theirs: i64 = conn
        .query_row(
            "SELECT count(*) FROM outbox WHERE source IS NOT NULL AND device_id IS NOT ?1",
            [B],
            |row| row.get(0),
        )
        .unwrap();
    assert_eq!(theirs, 0, "nothing of A's relabelled");

    // While A was signed up, its rows were its own.
    signed_up_at(&conn, A, "2026-12-28T07:51:58.625Z");
    assert_eq!(adopt(&mut conn, &mut ids()).unwrap(), 3);
    claim(&mut conn, A).unwrap();
    let kinds: Vec<String> = next_batch(&conn, A, 10)
        .unwrap()
        .into_iter()
        .map(|entry| entry.kind)
        .collect();
    assert_eq!(
        kinds,
        [
            "sales_invoice",
            "pin_event",
            "bill_discarded",
            "bill_reprinted"
        ]
    );
}

#[test]
fn adopts_pin_events_discards_and_reprints_once_without_a_bill_s_contents() {
    let mut conn = pulled();
    // Nobody signed up: nothing is adopted yet.
    conn.execute(
        "INSERT INTO pin_events (id, kind, membership_id, device_time, detail)
         VALUES ('01a2c0ee-0000-7000-8000-000000000001', 'pin_failed_offline', ?1, '2026-12-29T04:00:00.000Z', '{}'),
                ('01a2c0ee-0000-7000-8000-000000000002', 'session_ended_offline', ?1, '2026-12-29T04:01:00.000Z', '{\"reason\":\"idle\"}')",
        [CASHIER],
    )
    .unwrap();
    assert_eq!(adopt(&mut conn, &mut ids()).unwrap(), 0);

    signed_up(&conn, A);
    saved(&mut conn, &id(1), "2026-12-29", &taxable());
    conn.execute(
        "INSERT INTO discarded_bills (id, discarded_by, discarded_at, line_count, total_paise)
         VALUES ('01a2c0dd-0000-7000-8000-000000000001', ?1, '2026-12-29T04:02:00.000Z', 3, 45000)",
        [CASHIER],
    )
    .unwrap();
    for (number, reprint, nothing) in [(1, 0, 0), (2, 1, 1)] {
        conn.execute(
            "INSERT INTO bill_prints (bill_id, format, reprint, print_number, nothing_came_out,
                                      printer, membership_id, cashier_name, printed_at)
             VALUES (?1, 'receipt', ?2, ?3, ?4, 'Receipt printer', ?5, 'Priya', '2026-12-29T04:03:00.000Z')",
            rusqlite::params![id(1), reprint, number, nothing, CASHIER],
        )
        .unwrap();
    }

    let mut new_id = ids();
    assert_eq!(
        adopt(&mut conn, &mut new_id).unwrap(),
        4,
        "two PIN events, a discard, a reprint"
    );
    assert_eq!(adopt(&mut conn, &mut new_id).unwrap(), 0, "each once");

    claim(&mut conn, A).unwrap();
    let batch = next_batch(&conn, A, 10).unwrap();
    let kinds: Vec<&str> = batch.iter().map(|entry| entry.kind.as_str()).collect();
    assert_eq!(
        kinds,
        [
            "sales_invoice",
            "pin_event",
            "pin_event",
            "bill_discarded",
            "bill_reprinted"
        ]
    );
    assert_eq!(
        batch.iter().map(|e| e.seq).collect::<Vec<_>>(),
        [1, 2, 3, 4, 5]
    );
    assert_eq!(batch[1].id, "01a2c0ee-0000-7000-8000-000000000001");
    assert_eq!(batch[1].at, "2026-12-29T04:00:00.000Z");
    assert_eq!(
        batch[1].data,
        json!({ "event": "failed", "membership_id": CASHIER })
    );
    assert_eq!(batch[2].data["event"], "session_ended");
    assert_eq!(
        batch[3].data,
        json!({
            "held_bill_id": "01a2c0dd-0000-7000-8000-000000000001",
            "line_count": 3,
            "total_paise": 45000,
            "membership_id": CASHIER,
        })
    );
    assert_eq!(batch[3].id, "01a2c0ff-0000-7000-8000-000000000001");
    assert_eq!(
        batch[4].data,
        json!({
            "bill_id": id(1),
            "format": "receipt",
            "print_number": 2,
            "printer": "Receipt printer",
            "nothing_came_out": true,
            "membership_id": CASHIER,
        })
    );
}

#[test]
fn adopts_a_credit_note_s_reprints_once_and_only_the_device_s_own() {
    let mut conn = pulled();
    signed_up(&conn, A);
    let note = "01a2c0cc-0000-7000-8000-000000000001";
    for (number, reprint, nothing, device) in
        [(1, 0, 0, Some(A)), (2, 1, 1, Some(A)), (3, 1, 0, Some(B))]
    {
        conn.execute(
            "INSERT INTO credit_note_prints (note_id, format, reprint, print_number, nothing_came_out,
                                             printer, membership_id, cashier_name, printed_at, device_id)
             VALUES (?1, 'receipt', ?2, ?3, ?4, 'Receipt printer', ?5, 'Priya', '2026-12-30T04:03:00.000Z', ?6)",
            rusqlite::params![note, reprint, number, nothing, CASHIER, device],
        )
        .unwrap();
    }

    let mut new_id = ids();
    assert_eq!(
        adopt(&mut conn, &mut new_id).unwrap(),
        1,
        "A's reprint: the first print is the note's own entry, and B's isn't A's"
    );
    assert_eq!(adopt(&mut conn, &mut new_id).unwrap(), 0, "once");

    claim(&mut conn, A).unwrap();
    let batch = next_batch(&conn, A, 10).unwrap();
    assert_eq!(batch.len(), 1);
    assert_eq!(batch[0].kind, "credit_note_reprinted");
    assert_eq!(batch[0].at, "2026-12-30T04:03:00.000Z");
    assert_eq!(
        batch[0].data,
        json!({
            "credit_note_id": note,
            "format": "receipt",
            "print_number": 2,
            "printer": "Receipt printer",
            "nothing_came_out": true,
            "membership_id": CASHIER,
        })
    );
}

#[test]
fn a_batch_runs_from_the_lowest_entry_not_accepted_without_a_gap() {
    let mut conn = pulled();
    signed_up(&conn, A);
    for n in 1..=5 {
        saved(&mut conn, &id(n), "2026-12-29", &taxable());
    }
    claim(&mut conn, A).unwrap();

    assert_eq!(next_batch(&conn, A, 2).unwrap().len(), 2);
    assert_eq!(mark_accepted(&mut conn, A, &[1, 2], "now").unwrap(), 2);
    // 4 accepted out of turn: the batch stops before it.
    mark_accepted(&mut conn, A, &[4], "now").unwrap();
    let seqs: Vec<i64> = next_batch(&conn, A, 10)
        .unwrap()
        .iter()
        .map(|e| e.seq)
        .collect();
    assert_eq!(seqs, [3]);
    assert_eq!(report(&conn, A).unwrap().0, 2);
}

#[test]
fn settling_marks_what_the_server_has_and_sends_again_what_it_lost() {
    let mut conn = pulled();
    signed_up(&conn, A);
    for n in 1..=6 {
        saved(&mut conn, &id(n), "2026-12-29", &taxable());
    }
    claim(&mut conn, A).unwrap();
    mark_accepted(&mut conn, A, &[1, 2, 3, 4, 5], "t1").unwrap();
    assert_eq!(report(&conn, A).unwrap().0, 1);

    // A restored server has entries 1 to 3 only.
    assert_eq!(
        settle(&mut conn, A, 3, "t2").unwrap(),
        Settled {
            accepted: 0,
            resend: 2
        }
    );
    let seqs: Vec<i64> = next_batch(&conn, A, 10)
        .unwrap()
        .iter()
        .map(|e| e.seq)
        .collect();
    assert_eq!(seqs, [4, 5, 6]);
    let (count, oldest) = report(&conn, A).unwrap();
    assert_eq!(count, 3);
    assert!(oldest.is_some());

    // Later it has them all.
    assert_eq!(
        settle(&mut conn, A, 6, "t3").unwrap(),
        Settled {
            accepted: 3,
            resend: 0
        }
    );
    assert!(next_batch(&conn, A, 10).unwrap().is_empty());
    assert_eq!(report(&conn, A).unwrap(), (0, None));
    assert!(devices_waiting(&conn).unwrap().is_empty());
}

#[test]
fn the_report_counts_only_bills() {
    let mut conn = pulled();
    signed_up(&conn, A);
    saved(&mut conn, &id(1), "2026-12-29", &taxable());
    conn.execute(
        "INSERT INTO pin_events (id, kind, membership_id, device_time, detail)
         VALUES ('01a2c0ee-0000-7000-8000-000000000003', 'pin_failed_offline', ?1, 't', '{}')",
        [CASHIER],
    )
    .unwrap();
    adopt(&mut conn, &mut ids()).unwrap();
    assert_eq!(report(&conn, A).unwrap().0, 1);
}

#[test]
fn remembers_why_a_device_s_push_stopped() {
    let conn = pulled();
    assert_eq!(attention(&conn, A).unwrap(), None);
    set_attention(&conn, A, "sequence_conflict").unwrap();
    assert_eq!(
        attention(&conn, A).unwrap().as_deref(),
        Some("sequence_conflict")
    );
    assert_eq!(attention(&conn, B).unwrap(), None);
}
