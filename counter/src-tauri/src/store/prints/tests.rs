//! Printing saved bills, on bills saved from the recorded pull answers.

use rusqlite::Connection;
use serde_json::json;

use super::*;
use crate::store::bills::tests::{cash, id, pulled, saved, taxable, ASHA, CASHIER};

fn print(bill_id: &str, number: i64) -> Print<'_> {
    Print {
        bill_id,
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

    let bill = printable(&conn, &id(1)).unwrap().unwrap();
    assert_eq!(bill.number, first.number);
    assert_eq!(bill.doc_type, "sales_invoice");
    assert_eq!(bill.financial_year, 2026);
    assert_eq!(bill.document_date, "2026-12-29");
    assert_eq!(bill.print_count, 0);
    assert!(bill.receipt.is_some());
    assert_eq!(printable(&conn, &id(99)).unwrap(), None);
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
    assert_eq!(printable(&conn, &id(1)).unwrap().unwrap().print_count, 2);

    // A count that moved meanwhile records nothing.
    assert!(record(&mut conn, &print(&id(1), 2)).is_err());
    assert_eq!(
        prints(&conn),
        vec![
            ("receipt".to_string(), 1, false, false),
            ("A4".to_string(), 2, true, true),
        ]
    );
    assert_eq!(printable(&conn, &id(1)).unwrap().unwrap().print_count, 2);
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

    let bill = printable(&conn, &id(1)).unwrap().unwrap();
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

    let receipt = receipt_of(&printable(&conn, &id(1)).unwrap().unwrap()).unwrap();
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
