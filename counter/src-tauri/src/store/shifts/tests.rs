//! Shifts on the recorded pull answers (shop P1 of Saanvi Fashions, which
//! bills only in an open shift, counts blind and allows no difference).
//! Priya (the recorded cashier) opens a shift with a ₹500 float; Ravi
//! takes it over.

use rusqlite::Connection;
use serde_json::{json, Value};

use super::*;
use crate::device::lease::parse_iso;
use crate::store::bills::tests::{
    bill, cash, count, id, pulled, refusal as bill_refusal, saved, shifts_required, try_save,
    CASHIER, MEENA,
};
use crate::store::bills::Refusal as BillRefusal;
use crate::store::held::{self, BillInput};
use crate::store::returns::tests::{refund, try_save as try_return, whole_back, Try};
use crate::store::returns::Refusal as ReturnRefusal;

const TOTALS: &str = include_str!("../../../../../server/tests/Fixtures/shift-totals.json");
/// The PC's sample shift entries, read by the server's own classes
/// (`ShiftEntryFixtureTest`).
const ENTRIES: &str = include_str!("../../../../../server/tests/Fixtures/sync/shift-entries.json");

const DEVICE: &str = "0194f3a0-0000-7000-8000-000000000a01";
const OTHER_DEVICE: &str = "0194f3a0-0000-7000-8000-000000000a02";
const RAVI: &str = "0194f3a0-0000-7000-8000-000000000102";
/// 9 am in India on 26 December, before the day's bills (10 am).
const OPENED: &str = "2026-12-26T03:30:00.000Z";
const LATER: &str = "2026-12-26T12:30:00.000Z";

fn priya() -> Cashier<'static> {
    Cashier {
        id: CASHIER,
        name: "Priya",
    }
}

fn ravi() -> Cashier<'static> {
    Cashier {
        id: RAVI,
        name: "Ravi",
    }
}

fn signed_up(conn: &Connection, device: &str) {
    conn.execute(
        "INSERT INTO meta (key, value) VALUES ('device.identity', ?1)
         ON CONFLICT (key) DO UPDATE SET value = excluded.value",
        [json!({ "device_id": device, "tenant_id": "t", "signed_up_at": "2026-12-01T00:00:00.000Z" })
            .to_string()],
    )
    .unwrap();
}

/// The recorded shop with a device signed up, billing only in a shift.
fn shop() -> Connection {
    let conn = pulled();
    signed_up(&conn, DEVICE);
    shifts_required(&conn, true);
    conn
}

fn ms(at: &str) -> i64 {
    parse_iso(at).unwrap()
}

fn try_open(
    conn: &mut Connection,
    n: u32,
    float: i64,
    by: Cashier<'_>,
    may_own: bool,
    clock: Clock,
) -> Result<Shift, ShiftError> {
    open(
        conn,
        &OpenInput {
            id: &id(n),
            float_paise: float,
            by,
            may_own,
            now_ms: ms(OPENED),
            at: OPENED,
            clock,
        },
    )
}

fn opened(conn: &mut Connection, n: u32, float: i64, by: Cashier<'_>) -> Shift {
    try_open(conn, n, float, by, true, Clock::Ok).unwrap()
}

fn try_take_over(
    conn: &mut Connection,
    n: u32,
    counted: Option<i64>,
    by: Cashier<'_>,
) -> Result<Shift, ShiftError> {
    take_over(
        conn,
        &TakeOverInput {
            id: &id(n),
            counted_paise: counted,
            by,
            may_own: true,
            at: LATER,
            clock: Clock::Ok,
        },
    )
}

fn by_cash(n: u32, cash: i64) -> Count {
    Count {
        id: id(n),
        cash_paise: Some(cash),
        ..Count::default()
    }
}

fn try_close(conn: &mut Connection, count: &Count, by: Cashier<'_>) -> Result<Closed, ShiftError> {
    close(
        conn,
        &CloseInput {
            count,
            by,
            may_own: true,
            now_ms: ms(LATER),
            at: LATER,
        },
    )
}

fn refused<T: std::fmt::Debug>(result: Result<T, ShiftError>) -> Refusal {
    match result {
        Err(ShiftError::Refused(refusal)) => refusal,
        other => panic!("expected a refusal, got {other:?}"),
    }
}

/// The outbox's kinds in the order they go.
fn kinds(conn: &Connection) -> Vec<String> {
    let mut statement = conn
        .prepare("SELECT kind FROM outbox ORDER BY seq")
        .unwrap();
    let rows = statement.query_map([], |row| row.get(0)).unwrap();
    rows.collect::<Result<_, _>>().unwrap()
}

fn entry(conn: &Connection, entry_id: &str) -> Value {
    let data: String = conn
        .query_row("SELECT data FROM outbox WHERE id = ?1", [entry_id], |row| {
            row.get(0)
        })
        .unwrap();
    serde_json::from_str(&data).unwrap()
}

fn bill_shift(conn: &Connection, bill_id: &str) -> Option<String> {
    conn.query_row(
        "SELECT shift_id FROM bills WHERE id = ?1",
        [bill_id],
        |row| row.get(0),
    )
    .unwrap()
}

fn to_meena(payments: Value) -> Value {
    let mut bill = bill("taxable", payments);
    bill["party_id"] = json!(MEENA);
    bill
}

fn set(conn: &Connection, key: &str, value: Value) {
    conn.execute(
        "INSERT INTO settings (key, value) VALUES (?1, ?2)
         ON CONFLICT (key) DO UPDATE SET value = excluded.value",
        rusqlite::params![key, value.to_string()],
    )
    .unwrap();
}

#[test]
fn the_expected_figures_follow_the_shared_cases() {
    let file: Value = serde_json::from_str(TOTALS).unwrap();
    let modes = |value: &Value| -> BTreeMap<String, i64> {
        value
            .as_object()
            .unwrap()
            .iter()
            .map(|(mode, paise)| (mode.clone(), paise.as_i64().unwrap()))
            .collect()
    };
    let cases = file["cases"].as_array().unwrap();
    assert!(!cases.is_empty());
    for case in cases {
        let totals = Totals {
            float_paise: case["float_paise"].as_i64().unwrap(),
            paid: modes(&case["paid"]),
            refunded: modes(&case["refunded"]),
            cash_in_paise: case["cash_in_paise"].as_i64().unwrap(),
            cash_out_paise: case["cash_out_paise"].as_i64().unwrap(),
        };
        let expected = &case["expected"];
        assert_eq!(
            totals.expected(),
            Expected {
                cash_paise: expected["cash_paise"].as_i64().unwrap(),
                upi_paise: expected["upi_paise"].as_i64().unwrap(),
                card_paise: expected["card_paise"].as_i64().unwrap(),
                credit_paise: expected["credit_paise"].as_i64().unwrap(),
            },
            "{}",
            case["name"]
        );
    }
}

#[test]
fn a_shift_opens_is_taken_over_and_closes_each_with_its_entry() {
    let mut conn = shop();
    let shift = opened(&mut conn, 700, 50_000, priya());
    assert_eq!(shift.business_date, "2026-12-26");
    assert_eq!(
        (shift.holder.as_str(), shift.holder_name.as_str()),
        (CASHIER, "Priya")
    );

    saved(
        &mut conn,
        &id(701),
        "2026-12-26",
        &bill("taxable", cash(11_800)),
    );
    assert_eq!(bill_shift(&conn, &id(701)), Some(id(700)));
    assert_eq!(entry(&conn, &id(701))["shift_id"], json!(id(700)));

    // Ravi counts ₹610 against the ₹618 expected: recorded, never posted.
    let taken = try_take_over(&mut conn, 702, Some(61_000), ravi()).unwrap();
    assert_eq!(
        (taken.holder.as_str(), taken.holder_name.as_str()),
        (RAVI, "Ravi")
    );
    assert_eq!(taken.opened_by_name, "Priya");
    let handover = entry(&conn, &id(702));
    assert_eq!(handover["from_membership_id"], json!(CASHIER));
    assert_eq!(handover["to_membership_id"], json!(RAVI));
    assert_eq!(handover["counted_cash_paise"], json!(61_000));
    assert_eq!(handover["expected_cash_paise"], json!(61_800));

    // A ₹500 note, a ₹100 note and ₹18 in coins: what was expected.
    let counted = Count {
        id: id(703),
        notes: Some(BTreeMap::from([("500".into(), 1), ("100".into(), 1)])),
        coins_paise: Some(1_800),
        upi_paise: Some(0),
        ..Count::default()
    };
    let closed = try_close(&mut conn, &counted, ravi()).unwrap();
    assert_eq!(
        closed,
        Closed {
            shift_id: id(700),
            cash_paise: 61_800,
            upi_paise: Some(0),
            card_paise: None,
            expected: Expected {
                cash_paise: 61_800,
                upi_paise: 0,
                card_paise: 0,
                credit_paise: 0,
            },
            difference_paise: 0,
            needs_approval: false,
        }
    );
    let close_entry = entry(&conn, &id(703));
    assert_eq!(close_entry["blind"], json!(true));
    assert_eq!(close_entry["closed_on"], json!("2026-12-26"));
    assert_eq!(
        close_entry["denominations"],
        json!({ "500": 1, "200": 0, "100": 1, "50": 0, "20": 0, "10": 0, "coins": 1_800 })
    );

    assert_eq!(current(&conn).unwrap(), None);
    assert_eq!(
        kinds(&conn),
        [
            "shift_open",
            "sales_invoice",
            "shift_handover",
            "shift_close"
        ]
    );
    // The same count again gives back the close, and queues nothing more.
    assert_eq!(try_close(&mut conn, &counted, ravi()).unwrap(), closed);
    assert_eq!(count(&conn, "outbox"), 4);
}

#[test]
fn opening_and_taking_over_are_refused_as_a_bill_is() {
    let mut conn = shop();
    assert_eq!(
        refused(try_open(&mut conn, 700, 0, priya(), false, Clock::Ok)),
        Refusal::NotAllowed
    );
    assert_eq!(
        refused(try_open(&mut conn, 700, 0, priya(), true, Clock::Behind)),
        Refusal::ClockBehind
    );
    assert_eq!(
        refused(try_open(&mut conn, 700, 0, priya(), true, Clock::Expired)),
        Refusal::LeaseExpired
    );
    assert_eq!(
        refused(try_open(&mut conn, 700, -1, priya(), true, Clock::Ok)),
        Refusal::Float
    );
    assert_eq!(
        refused(try_take_over(&mut conn, 701, None, ravi())),
        Refusal::NoShift
    );
    assert_eq!(count(&conn, "outbox"), 0);

    let shift = opened(&mut conn, 700, 0, priya());
    // The same UUID again: the same shift, not a second one.
    assert_eq!(opened(&mut conn, 700, 0, priya()), shift);
    assert_eq!(
        refused(try_open(&mut conn, 700, 0, ravi(), true, Clock::Ok)),
        Refusal::Malformed("id")
    );
    assert_eq!(
        refused(try_open(&mut conn, 702, 0, ravi(), true, Clock::Ok)),
        Refusal::AlreadyOpen("Priya".into())
    );
    assert_eq!(
        refused(try_take_over(&mut conn, 703, Some(-5), ravi())),
        Refusal::Counted
    );
    // The holder taking it again changes nothing.
    assert_eq!(try_take_over(&mut conn, 704, None, priya()).unwrap(), shift);
    assert_eq!(count(&conn, "shift_handovers"), 0);
    assert_eq!(kinds(&conn), ["shift_open"]);
}

#[test]
fn the_close_is_the_holder_s_and_waits_for_the_open_bill() {
    let mut conn = shop();
    opened(&mut conn, 700, 50_000, priya());
    assert_eq!(
        refused(try_close(&mut conn, &by_cash(701, 50_000), ravi())),
        Refusal::NotHolder("Priya".into())
    );

    let open_bill = BillInput {
        id: id(800),
        bill: json!({ "id": id(800), "lines": [{ "variantId": "x" }] }),
        figures: Some(json!({ "total_paise": 11_800 })),
    };
    held::keep_open(&mut conn, priya(), &open_bill, OPENED).unwrap();
    assert_eq!(
        refused(try_close(&mut conn, &by_cash(701, 50_000), priya())),
        Refusal::OpenBill
    );
    held::clear_open(&mut conn, priya()).unwrap();

    let notes = |pairs: &[(&str, i64)]| Count {
        id: id(701),
        notes: Some(
            pairs
                .iter()
                .map(|(note, n)| (note.to_string(), *n))
                .collect(),
        ),
        ..Count::default()
    };
    assert_eq!(
        refused(try_close(&mut conn, &notes(&[("2000", 1)]), priya())),
        Refusal::Malformed("notes")
    );
    assert_eq!(
        refused(try_close(&mut conn, &notes(&[("500", -1)]), priya())),
        Refusal::Notes(500)
    );
    assert_eq!(
        refused(try_close(
            &mut conn,
            &Count {
                id: id(701),
                ..Count::default()
            },
            priya()
        )),
        Refusal::Cash
    );
    let upi = Count {
        upi_paise: Some(-1),
        ..by_cash(701, 50_000)
    };
    assert_eq!(refused(try_close(&mut conn, &upi, priya())), Refusal::Upi);
    assert_eq!(count(&conn, "shift_closes"), 0);

    // ₹1 short, with no difference allowed: the back office approves it.
    let closed = try_close(&mut conn, &by_cash(701, 49_900), priya()).unwrap();
    assert_eq!(closed.difference_paise, -100);
    assert!(closed.needs_approval);
    assert_eq!(
        refused(try_close(&mut conn, &by_cash(702, 0), priya())),
        Refusal::NoShift
    );
}

#[test]
fn a_document_takes_the_open_shift_and_the_setting_decides_who_saves() {
    let mut conn = shop();
    let taxable = bill("taxable", cash(11_800));
    assert_eq!(
        bill_refusal(&mut conn, &id(701), "2026-12-26", Clock::Ok, &taxable),
        BillRefusal::NoShift
    );

    // Ravi holds the shift: Priya can't save in it.
    opened(&mut conn, 700, 0, ravi());
    assert_eq!(
        bill_refusal(&mut conn, &id(701), "2026-12-26", Clock::Ok, &taxable),
        BillRefusal::ShiftNotYours
    );
    try_take_over(&mut conn, 702, None, priya()).unwrap();
    saved(&mut conn, &id(701), "2026-12-26", &taxable);
    assert_eq!(bill_shift(&conn, &id(701)), Some(id(700)));

    // A return in the shift carries it too.
    let note = try_return(
        &mut conn,
        &id(703),
        &whole_back(&id(701), true, refund("cash", 11_800)),
        Try::default(),
    )
    .unwrap();
    assert_eq!(note.entry["shift_id"], json!(id(700)));
    let note_shift: Option<String> = conn
        .query_row(
            "SELECT shift_id FROM credit_notes WHERE id = ?1",
            [id(703)],
            |row| row.get(0),
        )
        .unwrap();
    assert_eq!(note_shift, Some(id(700)));

    // Off: whoever holds the shift, a document carries it; with none open, none.
    shifts_required(&conn, false);
    try_take_over(&mut conn, 704, None, ravi()).unwrap();
    saved(&mut conn, &id(705), "2026-12-27", &taxable);
    assert_eq!(bill_shift(&conn, &id(705)), Some(id(700)));
    let closed = try_close(&mut conn, &by_cash(706, 0), ravi()).unwrap();
    assert_eq!(closed.expected.cash_paise, 11_800);
    saved(&mut conn, &id(707), "2026-12-27", &taxable);
    assert_eq!(bill_shift(&conn, &id(707)), None);
    assert_eq!(entry(&conn, &id(707))["shift_id"], Value::Null);
}

#[test]
fn a_return_needs_the_shift_as_a_bill_does() {
    let mut conn = shop();
    shifts_required(&conn, false);
    saved(
        &mut conn,
        &id(701),
        "2026-12-26",
        &bill("taxable", cash(11_800)),
    );
    shifts_required(&conn, true);
    match try_return(
        &mut conn,
        &id(703),
        &whole_back(&id(701), true, refund("cash", 11_800)),
        Try::default(),
    ) {
        Err(crate::store::returns::SaveError::Refused(refusal)) => {
            assert_eq!(refusal, ReturnRefusal::NoShift)
        }
        other => panic!("expected a refusal, got {other:?}"),
    }
}

#[test]
fn the_expected_figures_come_from_the_shift_s_own_documents() {
    let mut conn = shop();
    shifts_required(&conn, false);
    // Before the shift: not counted in it.
    saved(
        &mut conn,
        &id(690),
        "2026-12-26",
        &bill("taxable", cash(11_800)),
    );
    let shift = opened(&mut conn, 700, 50_000, priya());
    saved(
        &mut conn,
        &id(701),
        "2026-12-26",
        &bill("taxable", cash(11_800)),
    );
    let upi = json!([{ "mode": "upi", "amount_paise": 11_800, "tendered_paise": null }]);
    saved(&mut conn, &id(702), "2026-12-26", &bill("taxable", upi));
    let credit = json!([
        { "mode": "credit", "amount_paise": 5_000, "tendered_paise": null },
        { "mode": "cash", "amount_paise": 6_800, "tendered_paise": null }
    ]);
    saved(&mut conn, &id(703), "2026-12-26", &to_meena(credit));
    try_return(
        &mut conn,
        &id(704),
        &whole_back(&id(701), true, refund("cash", 11_800)),
        Try::default(),
    )
    .unwrap();

    let totals = totals(&conn, &shift).unwrap();
    assert_eq!(
        totals.paid,
        BTreeMap::from([
            ("cash".into(), 18_600),
            ("credit".into(), 5_000),
            ("upi".into(), 11_800)
        ])
    );
    assert_eq!(totals.refunded, BTreeMap::from([("cash".into(), 11_800)]));
    assert_eq!(
        totals.expected(),
        Expected {
            cash_paise: 56_800,
            upi_paise: 11_800,
            card_paise: 0,
            credit_paise: 5_000,
        }
    );
}

fn clearing(bill_id: &str, lines: i64) -> ClearInput<'_> {
    ClearInput {
        id: bill_id,
        line_count: lines,
        total_paise: 23_600,
        by: CASHIER,
        at: LATER,
    }
}

#[test]
fn a_cleared_bill_is_recorded_only_in_a_shift() {
    let mut conn = shop();
    let (first, second) = (id(800), id(801));
    assert!(!clear_bill(&mut conn, &clearing(&first, 2)).unwrap());
    assert_eq!(count(&conn, "outbox"), 0);

    opened(&mut conn, 700, 0, priya());
    assert_eq!(
        refused(clear_bill(&mut conn, &clearing(&second, 0))),
        Refusal::Malformed("line_count")
    );
    assert!(clear_bill(&mut conn, &clearing(&second, 2)).unwrap());
    assert!(clear_bill(&mut conn, &clearing(&second, 2)).unwrap());
    assert_eq!(count(&conn, "cleared_bills"), 1);
    assert_eq!(kinds(&conn), ["shift_open", "bill_cleared"]);
    let cleared = entry(&conn, &id(801));
    assert_eq!(cleared["shift_id"], json!(id(700)));
    assert_eq!(cleared["line_count"], json!(2));
    assert_eq!(cleared["total_paise"], json!(23_600));
}

#[test]
fn the_screen_sees_the_expected_figures_only_unblind_and_only_as_holder() {
    let mut conn = shop();
    let none = till(&conn, CASHIER, true, "2026-12-26").unwrap();
    assert!(none.required && none.blind_count && none.may_own && !none.may_approve);
    assert_eq!(none.open, None);
    assert!(!none.cash_moves);

    opened(&mut conn, 700, 50_000, priya());
    let blind = till(&conn, CASHIER, true, "2026-12-26")
        .unwrap()
        .open
        .unwrap();
    assert!(blind.held_by_me);
    assert_eq!(blind.expected, None);
    assert_eq!(
        (blind.opened_by.as_str(), blind.holder.as_str()),
        ("Priya", "Priya")
    );

    set(&conn, "shifts.blind_count", json!(false));
    let shown = till(&conn, CASHIER, true, "2026-12-26")
        .unwrap()
        .open
        .unwrap();
    assert_eq!(
        shown.expected.map(|expected| expected.cash_paise),
        Some(50_000)
    );
    let other = till(&conn, RAVI, false, "2026-12-26").unwrap();
    assert!(!other.may_own);
    let other = other.open.unwrap();
    assert!(!other.held_by_me);
    assert_eq!(other.expected, None);
}

#[test]
fn an_older_device_s_open_shift_is_left_as_it_was() {
    let mut conn = shop();
    opened(&mut conn, 700, 0, priya());
    signed_up(&conn, OTHER_DEVICE);
    assert_eq!(current(&conn).unwrap(), None);
    let mine = opened(&mut conn, 701, 0, priya());
    assert_eq!(current(&conn).unwrap(), Some(mine));
    assert_eq!(count(&conn, "shifts"), 2);
}

#[test]
fn the_rows_are_insert_only() {
    let mut conn = shop();
    opened(&mut conn, 700, 0, priya());
    for sql in ["UPDATE shifts SET float_paise = 1", "DELETE FROM shifts"] {
        assert!(conn.execute(sql, []).is_err(), "{sql}");
    }
}

#[test]
fn the_entries_are_the_sample_the_server_reads() {
    let mut conn = shop();
    opened(&mut conn, 700, 50_000, priya());
    try_take_over(&mut conn, 701, Some(50_000), ravi()).unwrap();
    clear_bill(
        &mut conn,
        &ClearInput {
            id: &id(702),
            line_count: 1,
            total_paise: 11_800,
            by: RAVI,
            at: LATER,
        },
    )
    .unwrap();
    let counted = Count {
        id: id(703),
        notes: Some(BTreeMap::from([("500".into(), 1)])),
        coins_paise: Some(0),
        upi_paise: None,
        card_paise: Some(0),
        cash_paise: None,
    };
    try_close(&mut conn, &counted, ravi()).unwrap();

    let mut statement = conn
        .prepare("SELECT kind, at, data FROM outbox ORDER BY seq")
        .unwrap();
    let made: Vec<Value> = statement
        .query_map([], |row| {
            let data: String = row.get(2)?;
            Ok(json!({
                "kind": row.get::<_, String>(0)?,
                "at": row.get::<_, String>(1)?,
                "data": serde_json::from_str::<Value>(&data).unwrap(),
            }))
        })
        .unwrap()
        .collect::<Result<_, _>>()
        .unwrap();
    let fixture: Value = serde_json::from_str(ENTRIES).unwrap();
    assert_eq!(
        fixture["entries"],
        json!(made),
        "the shift entries changed: update the fixture's \"entries\" with\n{}",
        serde_json::to_string_pretty(&made).unwrap()
    );
}

#[test]
fn a_bill_saved_without_a_shift_is_refused_before_it_is_numbered() {
    let mut conn = shop();
    let taxable = bill("taxable", cash(11_800));
    assert!(matches!(
        try_save(&mut conn, &id(701), "2026-12-26", Clock::Ok, &taxable),
        Err(crate::store::bills::SaveError::Refused(
            BillRefusal::NoShift
        ))
    ));
    assert_eq!(count(&conn, "bills"), 0);
    assert_eq!(count(&conn, "outbox"), 0);
}
