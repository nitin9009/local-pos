//! Printing saved bills, on bills saved from the recorded pull answers.

use rusqlite::Connection;
use serde_json::json;

use super::*;
use crate::store::bills::tests::{cash, id, pulled, saved, taxable, ASHA, CASHIER};

fn print(bill_id: &str, number: i64) -> Print<'_> {
    Print {
        document: Document::Bill,
        id: bill_id,
        format: Format::Receipt,
        reprint: number > 1,
        print_number: number,
        nothing_came_out: false,
        printer: Some("Receipt printer"),
        membership_id: CASHIER,
        cashier_name: "Priya",
        printed_at: "2026-12-29T04:30:00.000Z",
    }
}

fn prints(conn: &Connection) -> Vec<(String, i64, bool, bool)> {
    let mut statement = conn
        .prepare(
            "SELECT format, print_number, reprint, nothing_came_out FROM bill_prints ORDER BY id",
        )
        .unwrap();
    statement
        .query_map([], |row| {
            Ok((row.get(0)?, row.get(1)?, row.get(2)?, row.get(3)?))
        })
        .unwrap()
        .map(Result::unwrap)
        .collect()
}

#[test]
fn reads_a_saved_bill_with_its_receipt_and_count() {
    let mut conn = pulled();
    let first = saved(&mut conn, &id(1), "2026-12-29", &taxable());

    let bill = printable(&conn, Document::Bill, &id(1)).unwrap().unwrap();
    assert_eq!(bill.number, first.number);
    assert_eq!(bill.doc_type, "sales_invoice");
    assert_eq!(bill.financial_year, 2026);
    assert_eq!(bill.document_date, "2026-12-29");
    assert_eq!(bill.print_count, 0);
    assert!(bill.receipt.is_some());
    assert_eq!(printable(&conn, Document::Bill, &id(99)).unwrap(), None);
}

#[test]
fn records_prints_and_moves_the_count_one_at_a_time() {
    let mut conn = pulled();
    saved(&mut conn, &id(1), "2026-12-29", &taxable());

    record(&mut conn, &print(&id(1), 1)).unwrap();
    record(
        &mut conn,
        &Print {
            format: Format::A4,
            nothing_came_out: true,
            printer: None,
            ..print(&id(1), 2)
        },
    )
    .unwrap();
    assert_eq!(
        printable(&conn, Document::Bill, &id(1))
            .unwrap()
            .unwrap()
            .print_count,
        2
    );

    // A count that moved meanwhile records nothing.
    assert!(record(&mut conn, &print(&id(1), 2)).is_err());
    assert_eq!(
        prints(&conn),
        vec![
            ("receipt".to_string(), 1, false, false),
            ("A4".to_string(), 2, true, true),
        ]
    );
    assert_eq!(
        printable(&conn, Document::Bill, &id(1))
            .unwrap()
            .unwrap()
            .print_count,
        2
    );
}

#[test]
fn prints_can_t_be_changed_or_removed() {
    let mut conn = pulled();
    saved(&mut conn, &id(1), "2026-12-29", &taxable());
    record(&mut conn, &print(&id(1), 1)).unwrap();

    assert!(conn
        .execute("UPDATE bill_prints SET nothing_came_out = 1", [])
        .is_err());
    assert!(conn.execute("DELETE FROM bill_prints", []).is_err());
    assert_eq!(prints(&conn).len(), 1);
}

#[test]
fn the_last_bill_is_the_last_saved_here() {
    let mut conn = pulled();
    assert_eq!(last(&conn).unwrap(), None);
    saved(&mut conn, &id(1), "2026-12-29", &taxable());
    let second = saved(&mut conn, &id(2), "2026-12-29", &taxable());
    record(&mut conn, &print(&id(2), 1)).unwrap();

    assert_eq!(
        last(&conn).unwrap(),
        Some(LastBill {
            id: id(2),
            number: second.number,
            prints: 1,
            printable: true,
        })
    );
    assert_eq!(waiting(&conn).unwrap(), 2);
}

#[test]
fn a_bill_saved_before_printing_came_has_no_receipt() {
    let mut conn = pulled();
    saved(&mut conn, &id(1), "2026-12-29", &taxable());
    conn.execute_batch("UPDATE bills SET receipt = NULL")
        .unwrap();

    let bill = printable(&conn, Document::Bill, &id(1)).unwrap().unwrap();
    assert_eq!(receipt_of(&bill), None);
    assert!(!last(&conn).unwrap().unwrap().printable);
}

#[test]
fn the_drawer_opens_for_cash_alone_or_in_a_split() {
    assert!(took_cash(&json!({"payments": cash(11_800)})));
    assert!(took_cash(&json!({"payments": [
        {"mode": "upi", "amount_paise": 10_000},
        {"mode": "cash", "amount_paise": 1_800},
    ]})));
    assert!(!took_cash(&json!({"payments": [
        {"mode": "upi", "amount_paise": 11_800},
    ]})));
    assert!(!took_cash(&json!({"payments": [
        {"mode": "cash", "amount_paise": 0},
        {"mode": "card", "amount_paise": 11_800},
    ]})));
    assert!(!took_cash(&json!({})));
}

#[test]
fn the_receipt_carries_the_number_date_payments_and_the_buyer_as_saved() {
    let mut conn = pulled();
    let mut sale = taxable();
    sale["party_id"] = json!(ASHA);
    sale["buyer"] = json!({
        "name": "",
        "address": "",
        "delivery_address": "Godown 2, Hadapsar, Pune 411028",
        "state_code": "",
    });
    let first = saved(&mut conn, &id(1), "2026-12-29", &sale);

    let receipt = receipt_of(&printable(&conn, Document::Bill, &id(1)).unwrap().unwrap()).unwrap();
    assert_eq!(receipt.number, first.number);
    assert_eq!(receipt.date, "29 Dec 2026");
    assert_eq!(receipt.payments.len(), 1);
    assert_eq!(receipt.saved.header.name, "Saanvi Fashions");
    let buyer = receipt.buyer.unwrap();
    assert_eq!(buyer.name.as_deref(), Some("Asha Traders"));
    assert_eq!(buyer.gstin.as_deref(), Some("27AAPFU0939F1ZV"));
    assert_eq!(
        buyer.address.as_deref(),
        Some("Shop 4, Laxmi Road, Pune 411030")
    );
    assert_eq!(
        buyer.delivery_address.as_deref(),
        Some("Godown 2, Hadapsar, Pune 411028")
    );
    assert_eq!(
        buyer.state,
        Some(State {
            code: "27".into(),
            name: "Maharashtra".into()
        })
    );
}

// ---------------------------------------------------------------------------
// Credit notes (A7-1c).

use crate::store::returns::tests::{refund, try_save, whole_back, with_bill, Try};

/// A note of the whole ₹118 line, saved with its receipt, refunded as given.
fn with_note(refunds: serde_json::Value) -> (Connection, String) {
    let (mut conn, bill_id) = with_bill();
    let note_id = id(600);
    try_save(
        &mut conn,
        &note_id,
        &whole_back(&bill_id, true, refunds),
        Try::default(),
    )
    .unwrap();
    (conn, note_id)
}

fn note_print(note_id: &str, number: i64) -> Print<'_> {
    Print {
        document: Document::CreditNote,
        ..print(note_id, number)
    }
}

#[test]
fn reads_a_saved_note_with_its_receipt_and_count() {
    let (conn, note_id) = with_note(refund("cash", 11_800));

    let note = printable(&conn, Document::CreditNote, &note_id)
        .unwrap()
        .unwrap();
    assert_eq!(note.document, Document::CreditNote);
    assert_eq!(note.doc_type, "credit_note");
    assert_eq!(note.number, "P1/R2627/0001");
    assert_eq!(note.running_number, 1);
    assert_eq!(note.document_date, "2026-12-27");
    assert_eq!(note.print_count, 0);
    // A bill's ID isn't a note's, nor a note's a bill's.
    assert_eq!(printable(&conn, Document::Bill, &note_id).unwrap(), None);

    let receipt = note_receipt_of(&note).unwrap();
    assert_eq!(receipt.number, "P1/R2627/0001");
    assert_eq!(receipt.date, "27 Dec 2026");
    assert_eq!(receipt.saved.note.supplier.name, "Saanvi Fashions");
    assert_eq!(receipt.refunds.len(), 1);
    assert_eq!(receipt.refunds[0].mode, "cash");
    assert_eq!(receipt.refunds[0].amount_paise, 11_800);
    assert!(refunded_cash(&note.entry));
}

#[test]
fn records_a_note_s_prints_apart_from_its_bill_s() {
    let (mut conn, note_id) = with_note(refund("cash", 11_800));

    record(&mut conn, &note_print(&note_id, 1)).unwrap();
    record(
        &mut conn,
        &Print {
            nothing_came_out: true,
            ..note_print(&note_id, 2)
        },
    )
    .unwrap();
    assert!(record(&mut conn, &note_print(&note_id, 2)).is_err());
    let note = printable(&conn, Document::CreditNote, &note_id)
        .unwrap()
        .unwrap();
    assert_eq!(note.print_count, 2);

    let rows: Vec<(String, i64, bool, bool)> = conn
        .prepare(
            "SELECT note_id, print_number, reprint, nothing_came_out FROM credit_note_prints ORDER BY id",
        )
        .unwrap()
        .query_map([], |row| {
            Ok((row.get(0)?, row.get(1)?, row.get(2)?, row.get(3)?))
        })
        .unwrap()
        .map(Result::unwrap)
        .collect();
    assert_eq!(
        rows,
        vec![
            (note_id.clone(), 1, false, false),
            (note_id.clone(), 2, true, true)
        ]
    );
    assert!(prints(&conn).is_empty(), "no bill printed");
    assert!(conn
        .execute("UPDATE credit_note_prints SET nothing_came_out = 0", [])
        .is_err());
    assert!(conn.execute("DELETE FROM credit_note_prints", []).is_err());
}

#[test]
fn a_note_saved_before_printing_came_has_no_receipt() {
    let (conn, note_id) = with_note(refund("cash", 11_800));
    conn.execute_batch("UPDATE credit_notes SET receipt = NULL")
        .unwrap();
    let note = printable(&conn, Document::CreditNote, &note_id)
        .unwrap()
        .unwrap();
    assert_eq!(note_receipt_of(&note), None);
}

#[test]
fn the_drawer_opens_for_a_cash_refund_alone_or_in_a_split() {
    assert!(refunded_cash(&json!({"refunds": [
        {"mode": "upi", "amount_paise": 10_000},
        {"mode": "cash", "amount_paise": 1_800},
    ]})));
    assert!(!refunded_cash(&json!({"refunds": [
        {"mode": "card", "amount_paise": 11_800},
    ]})));
    assert!(!refunded_cash(&json!({})));
}
