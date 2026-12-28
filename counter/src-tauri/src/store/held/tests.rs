//! Held bills and the open bill (A4-2): Nitin's rules of 28 Dec 2026.

use rusqlite::Connection;
use serde_json::{json, Value};

use super::*;
use crate::store::migrations::migrate;

const ASHA: Cashier<'static> = Cashier {
    id: "0194f3a0-0000-7000-8000-000000000101",
    name: "Asha",
};
const RAJU: Cashier<'static> = Cashier {
    id: "0194f3a0-0000-7000-8000-000000000102",
    name: "Raju",
};
const AT: &str = "2026-12-28T10:00:00.000Z";
const LATER: &str = "2026-12-28T11:00:00.000Z";

fn db() -> Connection {
    let mut conn = Connection::open_in_memory().unwrap();
    migrate(&mut conn).unwrap();
    conn
}

fn bill_id(n: usize) -> String {
    format!("0194f3a0-0000-7000-8000-{:012}", 900 + n)
}

/// A bill of `lines` lines, worked out at `total` paise.
fn bill(n: usize, lines: usize, total: i64) -> BillInput {
    let id = bill_id(n);
    BillInput {
        bill: json!({
            "id": id,
            "lines": (0..lines).map(|key| json!({"key": key, "quantity": "1"})).collect::<Vec<_>>(),
            "billDiscount": null,
            "customer": {"id": "0194f3a0-0000-7000-8000-000000000026"},
        }),
        figures: Some(json!({"lines": [], "total_paise": total})),
        id,
    }
}

fn count(conn: &Connection, table: &str) -> i64 {
    conn.query_row(&format!("SELECT COUNT(*) FROM {table}"), [], |row| {
        row.get(0)
    })
    .unwrap()
}

fn refused(result: Result<impl std::fmt::Debug, HeldError>) -> Refusal {
    match result {
        Err(HeldError::Refused(refusal)) => refusal,
        other => panic!("not refused: {other:?}"),
    }
}

#[test]
fn the_open_bill_comes_back_to_the_cashier_who_had_it() {
    let mut conn = db();
    keep_open(&mut conn, ASHA, &bill(1, 2, 5000), AT).unwrap();
    keep_open(&mut conn, ASHA, &bill(1, 3, 7000), AT).unwrap();

    let (open, moved) = load_open(&mut conn, ASHA, LATER).unwrap();
    let open = open.unwrap();
    assert_eq!(moved, None);
    assert_eq!(open.id, bill_id(1));
    assert_eq!(open.bill["lines"].as_array().unwrap().len(), 3);
    assert_eq!(open.figures.unwrap()["total_paise"], 7000);
    assert_eq!(open_line_count(&conn, ASHA).unwrap(), 3);
    assert_eq!(open_line_count(&conn, RAJU).unwrap(), 0);
}

#[test]
fn another_cashier_finds_it_held_under_the_name_of_who_had_it() {
    let mut conn = db();
    keep_open(&mut conn, ASHA, &bill(1, 2, 5000), AT).unwrap();

    let (open, moved) = load_open(&mut conn, RAJU, LATER).unwrap();
    assert_eq!(open, None);
    assert_eq!(moved.as_deref(), Some("Asha"));
    assert_eq!(
        list(&conn).unwrap(),
        vec![HeldSummary {
            id: bill_id(1),
            held_by: "Asha".into(),
            held_at: LATER.into(),
            line_count: 2,
            total_paise: Some(5000),
        }]
    );
    assert_eq!(count(&conn, "open_bill"), 0);
}

#[test]
fn clearing_forgets_only_the_cashiers_own_open_bill() {
    let mut conn = db();
    keep_open(&mut conn, ASHA, &bill(1, 2, 5000), AT).unwrap();
    clear_open(&mut conn, RAJU).unwrap();
    assert_eq!(count(&conn, "open_bill"), 1);
    clear_open(&mut conn, ASHA).unwrap();
    assert_eq!(count(&conn, "open_bill"), 0);
}

#[test]
fn up_to_ten_are_held_and_the_open_bill_does_not_count() {
    let mut conn = db();
    for n in 1..=HELD_LIMIT {
        hold(&mut conn, ASHA, &bill(n, 1, 100), AT).unwrap();
    }
    keep_open(&mut conn, ASHA, &bill(11, 1, 100), AT).unwrap();
    assert_eq!(
        refused(hold(&mut conn, ASHA, &bill(11, 1, 100), AT)),
        Refusal::Limit
    );
    assert_eq!(count(&conn, "held_bills"), 10);
    assert_eq!(
        count(&conn, "open_bill"),
        1,
        "a refused hold keeps the open bill"
    );

    // Holding a held bill again replaces it, within the limit.
    hold(&mut conn, RAJU, &bill(3, 4, 900), LATER).unwrap();
    let three = list(&conn)
        .unwrap()
        .into_iter()
        .find(|h| h.id == bill_id(3))
        .unwrap();
    assert_eq!((three.held_by.as_str(), three.line_count), ("Raju", 4));
}

#[test]
fn a_bill_that_would_be_lost_is_held_past_the_limit() {
    let mut conn = db();
    for n in 1..=HELD_LIMIT {
        hold(&mut conn, ASHA, &bill(n, 1, 100), AT).unwrap();
    }
    keep_open(&mut conn, ASHA, &bill(11, 1, 100), AT).unwrap();
    load_open(&mut conn, RAJU, LATER).unwrap();
    assert_eq!(count(&conn, "held_bills"), 11);
}

#[test]
fn holding_forgets_the_open_bill_and_an_empty_bill_is_not_held() {
    let mut conn = db();
    keep_open(&mut conn, ASHA, &bill(1, 2, 5000), AT).unwrap();
    hold(&mut conn, ASHA, &bill(1, 2, 5000), AT).unwrap();
    assert_eq!(count(&conn, "open_bill"), 0);
    assert_eq!(
        refused(hold(&mut conn, ASHA, &bill(2, 0, 0), AT)),
        Refusal::Malformed
    );
}

#[test]
fn recall_makes_it_the_open_bill_with_who_held_and_who_recalled() {
    let mut conn = db();
    hold(&mut conn, ASHA, &bill(1, 2, 5000), AT).unwrap();

    let open = recall(&mut conn, RAJU, &bill_id(1), LATER).unwrap();
    assert_eq!(
        open.held,
        Some(Who {
            name: "Asha".into(),
            at: AT.into()
        })
    );
    assert_eq!(
        open.recalled,
        Some(Who {
            name: "Raju".into(),
            at: LATER.into()
        })
    );
    assert_eq!(open.figures.unwrap()["total_paise"], 5000);
    assert_eq!(count(&conn, "held_bills"), 0);

    // Kept again as it changes, it still says who held and recalled it.
    keep_open(&mut conn, RAJU, &bill(1, 3, 6000), LATER).unwrap();
    let (again, _) = load_open(&mut conn, RAJU, LATER).unwrap();
    let again = again.unwrap();
    assert_eq!(again.held.unwrap().name, "Asha");
    assert_eq!(again.recalled.unwrap().name, "Raju");

    // A new bill starts without them.
    keep_open(&mut conn, RAJU, &bill(2, 1, 100), LATER).unwrap();
    let (fresh, _) = load_open(&mut conn, RAJU, LATER).unwrap();
    assert_eq!(fresh.unwrap().held, None);
}

#[test]
fn recall_is_refused_into_a_bill_with_lines_or_once_gone() {
    let mut conn = db();
    hold(&mut conn, ASHA, &bill(1, 2, 5000), AT).unwrap();
    keep_open(&mut conn, RAJU, &bill(2, 1, 100), AT).unwrap();
    assert_eq!(
        refused(recall(&mut conn, RAJU, &bill_id(1), LATER)),
        Refusal::OpenNotEmpty
    );
    clear_open(&mut conn, RAJU).unwrap();
    recall(&mut conn, RAJU, &bill_id(1), LATER).unwrap();
    assert_eq!(
        refused(recall(&mut conn, RAJU, &bill_id(1), LATER)),
        Refusal::NotFound
    );
}

#[test]
fn a_discard_keeps_who_when_and_the_counts_never_the_bill() {
    let mut conn = db();
    hold(&mut conn, ASHA, &bill(1, 2, 5000), AT).unwrap();
    discard(&mut conn, RAJU, &bill_id(1), LATER).unwrap();

    assert_eq!(count(&conn, "held_bills"), 0);
    let row: (String, String, String, i64, Option<i64>) = conn
        .query_row("SELECT * FROM discarded_bills", [], |row| {
            Ok((
                row.get(0)?,
                row.get(1)?,
                row.get(2)?,
                row.get(3)?,
                row.get(4)?,
            ))
        })
        .unwrap();
    assert_eq!(
        row,
        (bill_id(1), RAJU.id.into(), LATER.into(), 2, Some(5000))
    );
    assert_eq!(
        refused(discard(&mut conn, RAJU, &bill_id(1), LATER)),
        Refusal::NotFound
    );
}

#[test]
fn signing_out_holds_the_open_bill_within_the_limit() {
    let mut conn = db();
    assert!(!hold_open(&mut conn, ASHA, AT).unwrap());
    keep_open(&mut conn, ASHA, &bill(1, 2, 5000), AT).unwrap();
    assert!(hold_open(&mut conn, ASHA, LATER).unwrap());
    assert_eq!(count(&conn, "open_bill"), 0);
    assert_eq!(list(&conn).unwrap()[0].held_by, "Asha");

    for n in 2..=HELD_LIMIT {
        hold(&mut conn, ASHA, &bill(n, 1, 100), AT).unwrap();
    }
    keep_open(&mut conn, ASHA, &bill(11, 1, 100), AT).unwrap();
    assert_eq!(refused(hold_open(&mut conn, ASHA, LATER)), Refusal::Limit);
    assert_eq!(count(&conn, "open_bill"), 1);
}

#[test]
fn only_a_bill_the_screen_made_is_kept() {
    let mut conn = db();
    let mut wrong_id = bill(1, 1, 100);
    wrong_id.id = "bill-1".into();
    let mut other_id = bill(1, 1, 100);
    other_id.bill["id"] = Value::from(bill_id(2));
    let mut no_lines = bill(1, 1, 100);
    no_lines.bill = json!({"id": bill_id(1)});
    let mut too_many = bill(1, 1, 100);
    too_many.bill["lines"] = Value::Array(vec![json!({}); 1001]);

    for input in [wrong_id, other_id, no_lines, too_many] {
        assert_eq!(
            refused(keep_open(&mut conn, ASHA, &input, AT)),
            Refusal::Malformed
        );
    }
    assert_eq!(count(&conn, "open_bill"), 0);
}

#[test]
fn a_revoke_wipes_held_and_open_bills_and_keeps_the_discards() {
    let mut conn = db();
    hold(&mut conn, ASHA, &bill(1, 1, 100), AT).unwrap();
    hold(&mut conn, ASHA, &bill(2, 1, 100), AT).unwrap();
    discard(&mut conn, ASHA, &bill_id(2), AT).unwrap();
    keep_open(&mut conn, ASHA, &bill(3, 1, 100), AT).unwrap();

    let wiped = crate::store::pull::wipe(&mut conn).unwrap();
    assert_eq!(wiped.bills, 2);
    assert_eq!(count(&conn, "held_bills"), 0);
    assert_eq!(count(&conn, "open_bill"), 0);
    assert_eq!(count(&conn, "discarded_bills"), 1);
}
