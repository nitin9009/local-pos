//! Exchanges on the recorded pull answers (the shop P1 of Saanvi Fashions):
//! the returned bill is P1/2627/00001, one ₹100 line at 18% (₹118, cash),
//! saved here on 26 December; the exchange is on 27 December.

use rusqlite::Connection;
use serde_json::{json, Value};

use super::*;
use crate::device::lease::parse_iso;
use crate::store::bills::tests::{bill, cash, id, pulled, saved, taxable, ASHA, CASHIER};
use crate::store::bills::Clock;
use crate::store::pull;
use crate::store::returns::tests::{receipt_for, refund, whole_back, with_bill};
use crate::store::returns::Rights;
use crate::store::series;

/// The PC's sample exchange entry, read and checked by the server's own
/// classes (`ExchangeEntryFixtureTest`).
const FIXTURE: &str = include_str!("../../../../../server/tests/Fixtures/sync/exchange-entry.json");

const NOTE: u32 = 600;
const NEW_BILL: u32 = 700;

struct How {
    permissions: Vec<String>,
    limits: Value,
    found: Option<Value>,
    day: &'static str,
}

impl Default for How {
    fn default() -> Self {
        How {
            permissions: vec!["sales.bill".into(), "sales.return".into()],
            limits: json!({ "max_return_paise": 200_000 }),
            found: None,
            day: "2026-12-27",
        }
    }
}

/// The returned line's note, refunded `refunds`, with its receipt.
fn note_of(bill_id: &str, refunds: Value) -> Value {
    let mut note = whole_back(bill_id, true, refunds);
    note["receipt"] = receipt_for(&note, "P1/2627/00001");
    note
}

/// The ₹118 line `times` over, paid `payments`.
fn new_bill(times: i64, payments: Value) -> Value {
    let mut sold = bill("taxable", payments);
    sold["id"] = json!(id(NEW_BILL));
    let line = &mut sold["lines"][0];
    line["quantity"] = json!(times.to_string());
    for (key, each) in [
        ("gross_paise", 10_000),
        ("taxable_paise", 10_000),
        ("cgst_paise", 900),
        ("sgst_paise", 900),
        ("total_paise", 11_800),
    ] {
        line[key] = json!(each * times);
    }
    sold["total_paise"] = json!(11_800 * times);
    let shown = &mut sold["receipt"]["bill"];
    shown["lines"][0]["quantity"] = json!(times.to_string());
    shown["lines"][0]["taxable_paise"] = json!(10_000 * times);
    shown["lines"][0]["total_paise"] = json!(11_800 * times);
    shown["totals"]["taxable_paise"] = json!(10_000 * times);
    shown["totals"]["cgst_paise"] = json!(900 * times);
    shown["totals"]["sgst_paise"] = json!(900 * times);
    shown["totals"]["total_paise"] = json!(11_800 * times);
    sold
}

/// A ₹100 bill of supply (no GST), paid `payments`.
fn supply_bill(payments: Value) -> Value {
    let mut sold = bill("exempt", payments);
    sold["id"] = json!(id(NEW_BILL));
    sold
}

fn try_exchange(
    conn: &mut Connection,
    note: &Value,
    sold: &Value,
    how: &How,
) -> Result<SavedExchange, SaveError> {
    let issued_at = format!("{}T04:30:00.000Z", how.day);
    save(
        conn,
        &ExchangeInput {
            note: NoteInput {
                id: &id(NOTE),
                now_ms: parse_iso(&format!("{}T04:30:00Z", how.day)).unwrap(),
                issued_at: &issued_at,
                clock: Clock::Ok,
                cashier_membership_id: CASHIER,
                rights: Rights {
                    permissions: &how.permissions,
                    limits: &how.limits,
                },
                note,
                found: how.found.as_ref(),
            },
            bill: sold,
        },
    )
}

fn refusal(conn: &mut Connection, note: &Value, sold: &Value, how: &How) -> Refusal {
    match try_exchange(conn, note, sold, how) {
        Err(SaveError::Refused(refusal)) => refusal,
        other => panic!("expected a refusal, got {other:?}"),
    }
}

fn count(conn: &Connection, table: &str) -> i64 {
    conn.query_row(&format!("SELECT COUNT(*) FROM {table}"), [], |row| {
        row.get(0)
    })
    .unwrap()
}

fn nothing_saved(conn: &Connection) {
    assert_eq!(count(conn, "credit_notes"), 0);
    assert_eq!(count(conn, "bills"), 1);
    assert_eq!(count(conn, "outbox"), 1);
}

#[test]
fn an_even_exchange_saves_both_documents_with_both_numbers_in_one_entry() {
    let (mut conn, bill_id) = with_bill();
    let pair = try_exchange(
        &mut conn,
        &note_of(&bill_id, json!([])),
        &new_bill(1, json!([])),
        &How::default(),
    )
    .unwrap();

    assert_eq!(pair.note.number, "P1/R2627/0001");
    assert_eq!(pair.bill.number, "P1/2627/00002");
    assert_eq!(pair.bill.doc_type, "sales_invoice");
    let note = &pair.note.entry;
    assert_eq!(
        note["refunds"],
        json!([{ "mode": "exchange", "amount_paise": 11_800 }])
    );
    let carried = &note["exchange"];
    assert_eq!(carried["doc_type"], json!("sales_invoice"));
    assert_eq!(carried["id"], json!(id(NEW_BILL)));
    assert_eq!(carried["number"], json!("P1/2627/00002"));
    assert_eq!(carried["date"], note["date"]);
    assert_eq!(carried["issued_at"], note["issued_at"]);
    assert_eq!(carried["cashier_membership_id"], json!(CASHIER));
    assert_eq!(
        carried["payments"],
        json!([{ "mode": "exchange", "amount_paise": 11_800, "tendered_paise": null }])
    );
    // The bill's own entry is the one the note carries, less its type.
    let mut own = carried.clone();
    own.as_object_mut().unwrap().remove("doc_type");
    assert_eq!(pair.bill.entry, own);

    // One entry for the pair, the note's; each row names the other.
    assert_eq!(count(&conn, "outbox"), 2);
    let (kind, data, seq): (String, String, i64) = conn
        .query_row(
            "SELECT kind, data, seq FROM outbox WHERE id = ?1",
            [id(NOTE)],
            |row| Ok((row.get(0)?, row.get(1)?, row.get(2)?)),
        )
        .unwrap();
    assert_eq!(kind, "credit_note");
    assert_eq!(serde_json::from_str::<Value>(&data).unwrap(), *note);
    let linked: (Option<String>, Option<String>, i64) = conn
        .query_row(
            "SELECT c.exchange_bill_id, b.exchange_note_id, b.outbox_seq
             FROM credit_notes c JOIN bills b ON b.id = c.exchange_bill_id WHERE c.id = ?1",
            [id(NOTE)],
            |row| Ok((row.get(0)?, row.get(1)?, row.get(2)?)),
        )
        .unwrap();
    assert_eq!(linked, (Some(id(NEW_BILL)), Some(id(NOTE)), seq));

    // Both numbers are taken: the next of each follows them.
    let next = saved(&mut conn, &id(701), "2026-12-27", &taxable());
    assert_eq!(next.number, "P1/2627/00003");
}

#[test]
fn a_new_bill_above_the_return_takes_the_difference_as_payment() {
    let (mut conn, bill_id) = with_bill();
    let pair = try_exchange(
        &mut conn,
        &note_of(&bill_id, json!([])),
        &new_bill(2, cash(11_800)),
        &How::default(),
    )
    .unwrap();
    assert_eq!(
        pair.note.entry["refunds"],
        json!([{ "mode": "exchange", "amount_paise": 11_800 }])
    );
    assert_eq!(
        pair.bill.entry["payments"],
        json!([
            { "mode": "exchange", "amount_paise": 11_800, "tendered_paise": null },
            { "mode": "cash", "amount_paise": 11_800, "tendered_paise": null },
        ])
    );
    assert_eq!(pair.bill.entry["total_paise"], json!(23_600));
}

#[test]
fn a_return_above_the_new_bill_refunds_the_difference() {
    let (mut conn, bill_id) = with_bill();
    let pair = try_exchange(
        &mut conn,
        &note_of(&bill_id, refund("cash", 1_800)),
        &supply_bill(json!([])),
        &How::default(),
    )
    .unwrap();
    assert_eq!(pair.bill.doc_type, "bill_of_supply");
    assert_eq!(pair.bill.number, "P1/B2627/0001");
    assert_eq!(
        pair.note.entry["exchange"]["doc_type"],
        json!("bill_of_supply")
    );
    assert_eq!(pair.bill.entry["copy"], Value::Null);
    assert_eq!(
        pair.note.entry["refunds"],
        json!([
            { "mode": "exchange", "amount_paise": 10_000 },
            { "mode": "cash", "amount_paise": 1_800 },
        ])
    );
    assert_eq!(
        pair.bill.entry["payments"],
        json!([{ "mode": "exchange", "amount_paise": 10_000, "tendered_paise": null }])
    );
}

#[test]
fn the_difference_is_refunded_or_paid_never_both() {
    let (mut conn, bill_id) = with_bill();
    let how = How::default();
    // Even: neither.
    assert_eq!(
        refusal(
            &mut conn,
            &note_of(&bill_id, json!([])),
            &new_bill(1, cash(100)),
            &how
        ),
        Refusal::PaymentsNotNeeded
    );
    assert_eq!(
        refusal(
            &mut conn,
            &note_of(&bill_id, refund("cash", 100)),
            &new_bill(1, json!([])),
            &how
        ),
        Refusal::RefundsNotNeeded
    );
    // The bill above the return: no refund.
    assert_eq!(
        refusal(
            &mut conn,
            &note_of(&bill_id, refund("cash", 1_800)),
            &new_bill(2, cash(11_800)),
            &how
        ),
        Refusal::RefundsNotNeeded
    );
    // The return above the bill: no payment.
    assert_eq!(
        refusal(
            &mut conn,
            &note_of(&bill_id, refund("cash", 1_800)),
            &supply_bill(cash(1_800)),
            &how
        ),
        Refusal::PaymentsNotNeeded
    );
    // What is paid or refunded makes up the difference exactly.
    assert_eq!(
        refusal(
            &mut conn,
            &note_of(&bill_id, json!([])),
            &new_bill(2, cash(11_000)),
            &how
        ),
        Refusal::Bill(bills::Refusal::PaymentsDontAdd)
    );
    assert_eq!(
        refusal(
            &mut conn,
            &note_of(&bill_id, refund("cash", 1_000)),
            &supply_bill(json!([])),
            &how
        ),
        Refusal::Return(returns::Refusal::RefundsDontAdd)
    );
    nothing_saved(&conn);
}

#[test]
fn the_same_note_uuid_gives_back_the_pair_and_a_part_saved_refuses() {
    let (mut conn, bill_id) = with_bill();
    let note = note_of(&bill_id, json!([]));
    let first = try_exchange(&mut conn, &note, &new_bill(1, json!([])), &How::default()).unwrap();
    let again = try_exchange(&mut conn, &note, &new_bill(1, json!([])), &How::default()).unwrap();
    assert_eq!(first, again);
    assert_eq!(count(&conn, "outbox"), 2);

    // A note saved on its own under the exchange's UUID.
    let (mut conn, bill_id) = with_bill();
    crate::store::returns::tests::try_save(
        &mut conn,
        &id(NOTE),
        &whole_back(&bill_id, true, refund("cash", 11_800)),
        crate::store::returns::tests::Try::default(),
    )
    .unwrap();
    assert_eq!(
        refusal(&mut conn, &note, &new_bill(1, json!([])), &How::default()),
        Refusal::PartSaved
    );

    // A bill saved on its own under the new bill's UUID.
    let (mut conn, bill_id) = with_bill();
    saved(&mut conn, &id(NEW_BILL), "2026-12-27", &taxable());
    assert_eq!(
        refusal(
            &mut conn,
            &note_of(&bill_id, json!([])),
            &new_bill(1, json!([])),
            &How::default()
        ),
        Refusal::PartSaved
    );

    // The new bill's UUID is its own.
    let (mut conn, bill_id) = with_bill();
    let mut same = new_bill(1, json!([]));
    same["id"] = json!(id(NOTE));
    assert_eq!(
        refusal(
            &mut conn,
            &note_of(&bill_id, json!([])),
            &same,
            &How::default()
        ),
        Refusal::Bill(bills::Refusal::Malformed("id"))
    );
    nothing_saved(&conn);
}

#[test]
fn the_new_bill_bills_the_returned_bill_s_customer() {
    // A walk-in's bill: the new bill names nobody.
    let (mut conn, bill_id) = with_bill();
    let mut to_asha = new_bill(1, json!([]));
    to_asha["party_id"] = json!(ASHA);
    assert_eq!(
        refusal(
            &mut conn,
            &note_of(&bill_id, json!([])),
            &to_asha,
            &How::default()
        ),
        Refusal::OtherCustomer
    );
    nothing_saved(&conn);

    // Asha's bill: the new bill is hers, and goes to her by ID.
    let mut conn = pulled();
    let mut hers = taxable();
    hers["party_id"] = json!(ASHA);
    saved(&mut conn, &id(500), "2026-12-26", &hers);
    assert_eq!(
        refusal(
            &mut conn,
            &note_of(&id(500), json!([])),
            &new_bill(1, json!([])),
            &How::default()
        ),
        Refusal::OtherCustomer
    );
    let pair = try_exchange(
        &mut conn,
        &note_of(&id(500), json!([])),
        &to_asha,
        &How::default(),
    )
    .unwrap();
    assert_eq!(pair.bill.entry["customer"], json!({ "party_id": ASHA }));
}

#[test]
fn another_counter_s_bill_is_exchanged_only_as_found_online_for_its_customer() {
    let mut conn = pulled();
    let mut found = crate::store::returns::tests::from_server();
    found["party_id"] = json!(ASHA);
    let note = |refunds: Value| {
        let mut note = whole_back(&id(900), true, refunds);
        note["receipt"] = receipt_for(&note, "P2/2627/00007");
        note
    };

    // Offline, or not found in this run: find it again.
    assert_eq!(
        refusal(
            &mut conn,
            &note(json!([])),
            &new_bill(1, json!([])),
            &How::default()
        ),
        Refusal::Return(returns::Refusal::FindAgain)
    );
    let online = How {
        found: Some(found),
        ..How::default()
    };
    assert_eq!(
        refusal(
            &mut conn,
            &note(json!([])),
            &new_bill(1, json!([])),
            &online
        ),
        Refusal::OtherCustomer
    );
    let mut to_asha = new_bill(1, json!([]));
    to_asha["party_id"] = json!(ASHA);
    let pair = try_exchange(&mut conn, &note(json!([])), &to_asha, &online).unwrap();
    assert_eq!(pair.note.entry["invoice_id"], json!(id(900)));
    assert_eq!(pair.bill.entry["customer"], json!({ "party_id": ASHA }));
}

#[test]
fn the_cashier_needs_both_rights_and_the_note_its_limits() {
    let (mut conn, bill_id) = with_bill();
    let note = note_of(&bill_id, json!([]));
    let sold = new_bill(1, json!([]));
    let only = |permission: &str| How {
        permissions: vec![permission.into()],
        ..How::default()
    };
    assert_eq!(
        refusal(&mut conn, &note, &sold, &only("sales.return")),
        Refusal::NotAllowed
    );
    assert_eq!(
        refusal(&mut conn, &note, &sold, &only("sales.bill")),
        Refusal::Return(returns::Refusal::NotAllowed)
    );
    let low = How {
        limits: json!({ "max_return_paise": 10_000 }),
        ..How::default()
    };
    assert_eq!(
        refusal(&mut conn, &note, &sold, &low),
        Refusal::Return(returns::Refusal::OverLimit)
    );
    // A refund of the difference keeps within what the bill took in it.
    assert_eq!(
        refusal(
            &mut conn,
            &note_of(&bill_id, refund("upi", 1_800)),
            &supply_bill(json!([])),
            &How::default()
        ),
        Refusal::Return(returns::Refusal::OverModeCap("upi".into()))
    );
    nothing_saved(&conn);
}

#[test]
fn cash_of_two_lakh_or_more_on_the_difference_is_refused() {
    let (mut conn, bill_id) = with_bill();
    // 2,000 lines' worth: ₹2,36,000 less the ₹118 returned, in cash.
    let sold = new_bill(2_000, cash(23_600_000 - 11_800));
    assert_eq!(
        refusal(
            &mut conn,
            &note_of(&bill_id, json!([])),
            &sold,
            &How::default()
        ),
        Refusal::Bill(bills::Refusal::CashLimit)
    );
    nothing_saved(&conn);
}

#[test]
fn both_documents_are_numbered_or_neither() {
    let series_without = |doc_type: &str| -> Value {
        let all: Value =
            serde_json::from_str(&pull::meta(&pulled(), series::SERIES).unwrap().unwrap()).unwrap();
        Value::Array(
            all.as_array()
                .unwrap()
                .iter()
                .filter(|series| series["doc_type"] != json!(doc_type))
                .cloned()
                .collect(),
        )
    };
    for (doc_type, refused) in [
        ("credit_note", Refusal::Return(returns::Refusal::NoSeries)),
        (
            "sales_invoice",
            Refusal::Bill(bills::Refusal::NoSeries("sales_invoice")),
        ),
    ] {
        let (mut conn, bill_id) = with_bill();
        pull::set_meta(&conn, series::SERIES, &series_without(doc_type).to_string()).unwrap();
        let got = refusal(
            &mut conn,
            &note_of(&bill_id, json!([])),
            &new_bill(1, json!([])),
            &How::default(),
        );
        assert_eq!(got, refused);
        assert_eq!(got.view().doc_type, Some(doc_type));
        nothing_saved(&conn);
    }
}

#[test]
fn a_refusal_says_which_document_it_is_about() {
    let view = Refusal::Return(returns::Refusal::OverLimit).view();
    assert_eq!((view.key, view.document), ("over_limit", Some("return")));
    let view = Refusal::Bill(bills::Refusal::CashLimit).view();
    assert_eq!((view.key, view.document), ("cash_limit", Some("bill")));
    let view = Refusal::Return(returns::Refusal::ClockBehind).view();
    assert_eq!((view.key, view.document), ("clock_behind", None));
    let view = Refusal::Return(returns::Refusal::MoreThanLeft(2)).view();
    assert_eq!(view.line_no, Some(2));
    let view = Refusal::OtherCustomer.view();
    assert_eq!((view.key, view.document), ("other_customer", None));
}

#[test]
fn the_entry_is_the_sample_the_server_reads() {
    let (mut conn, bill_id) = with_bill();
    let returned: String = conn
        .query_row("SELECT entry FROM bills WHERE id = ?1", [&bill_id], |row| {
            row.get(0)
        })
        .unwrap();
    let pair = try_exchange(
        &mut conn,
        &note_of(&bill_id, json!([])),
        &new_bill(2, cash(11_800)),
        &How::default(),
    )
    .unwrap();
    let fixture: Value = serde_json::from_str(FIXTURE).unwrap();
    assert_eq!(
        fixture["returned"],
        serde_json::from_str::<Value>(&returned).unwrap(),
        "the returned bill's entry changed: update the fixture with\n{}",
        serde_json::to_string_pretty(&serde_json::from_str::<Value>(&returned).unwrap()).unwrap()
    );
    assert_eq!(
        fixture["note"],
        pair.note.entry,
        "the exchange's entry changed: update the fixture with\n{}",
        serde_json::to_string_pretty(&pair.note.entry).unwrap()
    );
}

#[test]
fn each_document_prints_naming_the_other_and_both_prints_record_together() {
    use crate::store::prints::{self, Document, Format, Partner, Print};

    let (mut conn, bill_id) = with_bill();
    try_exchange(
        &mut conn,
        &note_of(&bill_id, json!([])),
        &new_bill(1, json!([])),
        &How::default(),
    )
    .unwrap();

    let note = prints::printable(&conn, Document::CreditNote, &id(NOTE))
        .unwrap()
        .unwrap();
    let sold = prints::printable(&conn, Document::Bill, &id(NEW_BILL))
        .unwrap()
        .unwrap();
    assert_eq!(
        note.exchange,
        Some(Partner {
            id: id(NEW_BILL),
            number: "P1/2627/00002".into()
        })
    );
    assert_eq!(
        sold.exchange,
        Some(Partner {
            id: id(NOTE),
            number: "P1/R2627/0001".into()
        })
    );
    assert_eq!(
        prints::note_receipt_of(&note)
            .unwrap()
            .exchange_bill
            .as_deref(),
        Some("P1/2627/00002")
    );
    assert_eq!(
        prints::receipt_of(&sold).unwrap().exchange_note.as_deref(),
        Some("P1/R2627/0001")
    );
    // The returned bill is in no exchange.
    let returned = prints::printable(&conn, Document::Bill, &bill_id)
        .unwrap()
        .unwrap();
    assert_eq!(returned.exchange, None);

    fn print(document: Document, doc_id: &str, number: i64) -> Print<'_> {
        Print {
            document,
            id: doc_id,
            format: Format::Receipt,
            reprint: false,
            print_number: number,
            nothing_came_out: false,
            printer: Some("Receipt printer"),
            membership_id: CASHIER,
            cashier_name: "Priya",
            printed_at: "2026-12-30T04:31:00.000Z",
        }
    }
    let prints_of = |conn: &Connection| -> (i64, i64, i64) {
        conn.query_row(
            "SELECT (SELECT print_count FROM credit_notes WHERE id = ?1),
                    (SELECT print_count FROM bills WHERE id = ?2),
                    (SELECT COUNT(*) FROM credit_note_prints) + (SELECT COUNT(*) FROM bill_prints)",
            [id(NOTE), id(NEW_BILL)],
            |row| Ok((row.get(0)?, row.get(1)?, row.get(2)?)),
        )
        .unwrap()
    };

    // The bill's print can't be recorded (its count moved): neither is.
    assert!(prints::record_all(
        &mut conn,
        &[
            &print(Document::CreditNote, &id(NOTE), 1),
            &print(Document::Bill, &id(NEW_BILL), 2),
        ],
    )
    .is_err());
    assert_eq!(prints_of(&conn), (0, 0, 0));

    prints::record_all(
        &mut conn,
        &[
            &print(Document::CreditNote, &id(NOTE), 1),
            &print(Document::Bill, &id(NEW_BILL), 1),
        ],
    )
    .unwrap();
    assert_eq!(prints_of(&conn), (1, 1, 2));
}
