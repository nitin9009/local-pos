//! Returns on the recorded pull answers (the shop P1 of Saanvi Fashions,
//! its credit note series P1/R2627/ and P1/R2728/), against bills saved
//! here by `store::bills` and one found online.

use rusqlite::Connection;
use serde_json::{json, Value};

use super::*;
use crate::device::lease::parse_iso;
use crate::store::bills::tests::{bill, cash, id, pulled, saved, taxable, CASHIER};
use crate::store::pull;

/// Toor Dal's default variant: its item is pulled, sold in pieces.
const DAL_VARIANT: &str = "0194f3a0-0000-7000-8000-000000000013";

/// Milliseconds at 10 am in India on `day`.
fn at(day: &str) -> i64 {
    parse_iso(&format!("{day}T04:30:00Z")).unwrap()
}

fn cashier_rights() -> (Vec<String>, Value) {
    (
        vec!["sales.bill".into(), "sales.return".into()],
        json!({ "max_return_paise": 200_000 }),
    )
}

/// The whole of the ₹100 + 18% line back, refunded as given.
pub(crate) fn whole_back(bill_id: &str, gst_reduced: bool, refunds: Value) -> Value {
    let (cgst, sgst, taxable, total) = if gst_reduced {
        (900, 900, 10_000, 11_800)
    } else {
        (0, 0, 11_800, 11_800)
    };
    json!({
        "bill_id": bill_id,
        "gst_reduced": gst_reduced,
        "lines": [{
            "invoice_line_no": 1,
            "quantity": "1",
            "gross_paise": 10_000,
            "line_discount_paise": 0,
            "bill_discount_paise": 0,
            "taxable_paise": taxable,
            "cgst_paise": cgst,
            "sgst_paise": sgst,
            "igst_paise": 0,
            "cess_paise": 0,
            "total_paise": total,
        }],
        "round_off_paise": 0,
        "total_paise": total,
        "refunds": refunds,
    })
}

pub(crate) fn refund(mode: &str, amount: i64) -> Value {
    json!([{ "mode": mode, "amount_paise": amount }])
}

pub(crate) struct Try<'a> {
    day: &'a str,
    clock: Clock,
    permissions: Vec<String>,
    limits: Value,
    found: Option<&'a Value>,
}

impl Default for Try<'_> {
    fn default() -> Self {
        let (permissions, limits) = cashier_rights();
        Try {
            day: "2026-12-27",
            clock: Clock::Ok,
            permissions,
            limits,
            found: None,
        }
    }
}

/// The receipt the screen sends with `note` (A7-1c), as `creditNoteOf`
/// would make it, against the bill numbered `bill_number`.
pub(crate) fn receipt_for(note: &Value, bill_number: &str) -> Value {
    let lines: Vec<Value> = note["lines"]
        .as_array()
        .map(|lines| {
            lines
                .iter()
                .map(|line| {
                    let tax: i64 = ["cgst_paise", "sgst_paise", "igst_paise", "cess_paise"]
                        .iter()
                        .map(|key| line[*key].as_i64().unwrap_or(0))
                        .sum();
                    json!({
                        "name": "Toor Dal",
                        "hsn": "0713",
                        "quantity": line["quantity"],
                        "unit": "pc",
                        "per_unit": "pc",
                        "uqc": "PCS",
                        "price_paise": line["gross_paise"],
                        "gross_paise": line["gross_paise"],
                        "discount_paise": 0,
                        "tax_kind": "taxable",
                        "rate": "18",
                        "taxable_paise": line["taxable_paise"],
                        "tax_paise": tax,
                        "total_paise": line["total_paise"],
                    })
                })
                .collect()
        })
        .unwrap_or_default();
    let sum = |key: &str| -> i64 {
        note["lines"]
            .as_array()
            .map(|lines| lines.iter().map(|l| l[key].as_i64().unwrap_or(0)).sum())
            .unwrap_or(0)
    };
    json!({
        "note": {
            "number": null,
            "date": "2026-12-27",
            "supplier": {
                "name": "Typed on the screen",
                "legal_name": "Typed on the screen",
                "address": "",
                "gstin": null,
                "state": { "code": "27", "name": "Maharashtra" },
                "as_of_today": false,
            },
            "recipient": null,
            "original": { "number": bill_number, "date": "2026-12-26", "bill_of_supply": false },
            "place_of_supply": { "code": "27", "name": "Maharashtra" },
            "inter_state": false,
            "gst_reduced": note["gst_reduced"],
            "notes": [],
            "lines": lines,
            "tax_summary": [],
            "totals": {
                "taxable_paise": sum("taxable_paise"),
                "exempt_paise": 0,
                "nil_rated_paise": 0,
                "non_gst_paise": 0,
                "cgst_paise": sum("cgst_paise"),
                "sgst_paise": sum("sgst_paise"),
                "igst_paise": sum("igst_paise"),
                "cess_paise": sum("cess_paise"),
                "round_off_paise": note["round_off_paise"],
                "total_paise": note["total_paise"],
            },
            "refunds": note["refunds"],
            "exchanged_for": null,
            "signatory": "",
        },
        "levy": "SGST",
        "counter": null,
    })
}

pub(crate) fn try_save(
    conn: &mut Connection,
    note_id: &str,
    note: &Value,
    how: Try<'_>,
) -> Result<SavedNote, SaveError> {
    // Every note the screen saves carries its receipt (A7-1c): one is made
    // here for a note that doesn't, against its bill's number.
    let mut note = note.clone();
    if note.get("receipt").is_none() && note.is_object() {
        let bill_id = note["bill_id"].as_str().unwrap_or_default().to_string();
        let number: Option<String> = conn
            .query_row(
                "SELECT number FROM bills WHERE id = ?1",
                [&bill_id],
                |row| row.get(0),
            )
            .optional()
            .unwrap()
            .or_else(|| {
                how.found
                    .and_then(|found| found["number"].as_str().map(str::to_string))
            });
        if let Some(number) = number {
            note["receipt"] = receipt_for(&note, &number);
        }
    }
    let note = &note;
    save(
        conn,
        &NoteInput {
            id: note_id,
            now_ms: at(how.day),
            issued_at: &format!("{}T04:30:00.000Z", how.day),
            clock: how.clock,
            cashier_membership_id: CASHIER,
            rights: Rights {
                permissions: &how.permissions,
                limits: &how.limits,
            },
            note,
            found: how.found,
        },
    )
}

pub(crate) fn refusal(conn: &mut Connection, note_id: &str, note: &Value, how: Try<'_>) -> Refusal {
    match try_save(conn, note_id, note, how) {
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

/// A bill of the taxable line saved on 26 December, with its UUID.
pub(crate) fn with_bill() -> (Connection, String) {
    let mut conn = pulled();
    let bill_id = id(500);
    saved(&mut conn, &bill_id, "2026-12-26", &taxable());
    (conn, bill_id)
}

#[test]
fn a_typed_number_loses_its_spaces_and_holds_only_what_a_number_can() {
    assert_eq!(
        typed_number(" p1/2627/ 00001 ").as_deref(),
        Some("p1/2627/00001")
    );
    assert_eq!(typed_number(""), None);
    assert_eq!(typed_number("P1/2627/00001;"), None);
    assert_eq!(typed_number(&"1".repeat(33)), None);
}

#[test]
fn quantities_read_as_the_server_reads_them() {
    assert_eq!(milli("1"), Some(1000));
    assert_eq!(milli("0.5"), Some(500));
    assert_eq!(milli("12.500"), Some(12_500));
    assert_eq!(milli("007.25"), Some(7250));
    for bad in [
        "",
        ".5",
        "1.",
        "1.2345",
        "-1",
        "one",
        "1e3",
        "1234567890123",
    ] {
        assert_eq!(milli(bad), None, "{bad}");
    }
    assert_eq!(shown_quantity(12_500), "12.5");
    assert_eq!(shown_quantity(1000), "1");
    assert_eq!(shown_quantity(333), "0.333");
}

#[test]
fn the_cutoff_is_30_november_after_the_year_or_the_annual_return() {
    assert_eq!(last_reducing_day("2027-03-31", None), "2027-11-30");
    assert_eq!(
        last_reducing_day("2027-03-31", Some("2027-09-30")),
        "2027-09-30"
    );
    assert_eq!(
        last_reducing_day("2027-03-31", Some("2027-12-15")),
        "2027-11-30"
    );
    assert!(reduces_gst("tax_invoice", "2027-11-30", "2027-03-31", None));
    assert!(!reduces_gst(
        "tax_invoice",
        "2027-12-01",
        "2027-03-31",
        None
    ));
    assert!(!reduces_gst(
        "bill_of_supply",
        "2026-12-27",
        "2027-03-31",
        None
    ));
    assert_eq!(document_kind(&["taxable".into()]), "tax_invoice");
    assert_eq!(
        document_kind(&["taxable".into(), "exempt".into()]),
        "invoice_cum_bill_of_supply"
    );
    assert_eq!(document_kind(&["nil_rated".into()]), "bill_of_supply");
}

#[test]
fn a_bill_saved_here_is_found_by_its_number_as_typed() {
    let (conn, bill_id) = with_bill();
    for typed in ["P1/2627/00001", "p1/2627/00001", "00001", "1", "2627/00001"] {
        let found = find_local(&conn, &typed_number(typed).unwrap()).unwrap();
        let found = found.unwrap_or_else(|| panic!("{typed} wasn't found"));
        assert_eq!(found["id"], json!(bill_id), "{typed}");
    }
    assert_eq!(find_local(&conn, "P1/2627/00002").unwrap(), None);
    assert_eq!(find_local(&conn, "P2/2627/00001").unwrap(), None);
}

#[test]
fn a_bill_found_here_is_shaped_as_the_server_shapes_one() {
    let mut conn = pulled();
    let mut sold = bill("taxable", cash(11_800));
    sold["lines"][0]["variant_id"] = json!(DAL_VARIANT);
    sold["receipt"]["bill"]["lines"][0]["variant_id"] = json!(DAL_VARIANT);
    saved(&mut conn, &id(501), "2026-12-26", &sold);
    let found = local_bill(&conn, &id(501)).unwrap().unwrap();

    assert_eq!(found["number"], json!("P1/2627/00001"));
    assert_eq!(found["date"], json!("2026-12-26"));
    assert_eq!(found["document_kind"], json!("tax_invoice"));
    assert_eq!(found["place_of_supply"], json!("27"));
    assert_eq!(found["rounding"], json!("none"));
    assert_eq!(found["total_paise"], json!(11_800));
    assert_eq!(
        found["year"],
        json!({ "ends_on": "2027-03-31", "annual_return_filed_on": null })
    );
    assert_eq!(found["buyer"], Value::Null);
    assert_eq!(found["party_id"], Value::Null);
    assert_eq!(
        found["earlier"],
        json!({ "credited_paise": 0, "refunded_paise": 0 })
    );
    assert_eq!(found["refundable"], json!({ "cash": 11_800 }));
    assert_eq!(found["source"], json!("local"));
    let line = &found["lines"][0];
    assert_eq!(line["line_no"], json!(1));
    assert_eq!(
        line["item_id"],
        json!("0194f3a0-0000-7000-8000-000000000010")
    );
    assert_eq!(
        line["unit_id"],
        json!("0194f3a0-0000-7000-8000-000000000003")
    );
    assert_eq!(line["unit_symbol"], json!("pc"));
    assert_eq!(line["unit_system_key"], json!("pcs"));
    assert_eq!(line["unit_decimals"], json!(0));
    assert_eq!(line["name"], json!("Cotton kurta"));
    assert_eq!(line["hsn_code"], json!("6211"));
    assert_eq!(line["uqc_code"], json!("PCS"));
    assert_eq!(
        (&line["sold"], &line["returned"], &line["left"]),
        (&json!("1"), &json!("0"), &json!("1"))
    );
    assert_eq!(
        (
            &line["taxable_paise"],
            &line["cgst_paise"],
            &line["total_paise"]
        ),
        (&json!(10_000), &json!(900), &json!(11_800))
    );
}

#[test]
fn a_note_is_numbered_stored_and_queued_as_format_v1() {
    let (mut conn, bill_id) = with_bill();
    let note = whole_back(&bill_id, true, refund("cash", 11_800));
    let saved_note = try_save(&mut conn, &id(600), &note, Try::default()).unwrap();

    assert_eq!(saved_note.number, "P1/R2627/0001");
    let entry = &saved_note.entry;
    assert_eq!(entry["v"], json!(1));
    assert_eq!(entry["id"], json!(id(600)));
    assert_eq!(entry["prefix"], json!("P1/R2627/"));
    assert_eq!(entry["running_number"], json!(1));
    assert_eq!(entry["date"], json!("2026-12-27"));
    assert_eq!(entry["invoice_id"], json!(bill_id));
    assert_eq!(entry["cashier_membership_id"], json!(CASHIER));
    assert_eq!(entry["shift_id"], Value::Null);
    assert_eq!(entry["exchange"], Value::Null);
    assert_eq!(entry["gst_reduced"], json!(true));
    assert_eq!(entry["lines"][0]["invoice_line_no"], json!(1));
    assert_eq!(entry["lines"][0]["quantity"], json!("1"));
    assert_eq!(entry["total_paise"], json!(11_800));
    assert_eq!(entry["refunds"], refund("cash", 11_800));
    assert_eq!(entry["shop"]["name"], json!("Saanvi Fashions"));

    let (kind, data): (String, String) = conn
        .query_row(
            "SELECT kind, data FROM outbox WHERE id = ?1",
            [id(600)],
            |row| Ok((row.get(0)?, row.get(1)?)),
        )
        .unwrap();
    assert_eq!(kind, "credit_note");
    assert_eq!(serde_json::from_str::<Value>(&data).unwrap(), *entry);

    // What came back is no longer left, nor refundable.
    let after = local_bill(&conn, &bill_id).unwrap().unwrap();
    assert_eq!(
        (&after["lines"][0]["returned"], &after["lines"][0]["left"]),
        (&json!("1"), &json!("0"))
    );
    assert_eq!(
        after["earlier"],
        json!({ "credited_paise": 11_800, "refunded_paise": 11_800 })
    );
    assert_eq!(after["refundable"], json!({ "cash": 0 }));
}

#[test]
fn a_note_keeps_its_receipt_with_the_shop_written_in_from_the_store() {
    let (mut conn, bill_id) = with_bill();
    let note = whole_back(&bill_id, true, refund("cash", 11_800));
    try_save(&mut conn, &id(600), &note, Try::default()).unwrap();

    let text: String = conn
        .query_row(
            "SELECT receipt FROM credit_notes WHERE id = ?1",
            [id(600)],
            |row| row.get(0),
        )
        .unwrap();
    let saved: SavedNoteReceipt = serde_json::from_str(&text).unwrap();
    let supplier = &saved.note.supplier;
    assert_eq!(supplier.name, "Saanvi Fashions");
    assert_eq!(supplier.legal_name, "Saanvi Garments Private Limited");
    assert_eq!(supplier.gstin.as_deref(), Some("27AABCU9603R1Z5"));
    assert_eq!(saved.note.signatory, "Ramesh Gupta");
    assert_eq!(saved.counter.as_deref(), Some("P1"));
    assert_eq!(saved.levy, "SGST");
    assert_eq!(saved.note.lines.len(), 1);
    assert_eq!(saved.note.totals.total_paise, 11_800);
}

#[test]
fn a_receipt_that_isn_t_this_note_s_is_refused() {
    let (mut conn, bill_id) = with_bill();
    let note = whole_back(&bill_id, true, refund("cash", 11_800));
    let number: String = conn
        .query_row(
            "SELECT number FROM bills WHERE id = ?1",
            [&bill_id],
            |row| row.get(0),
        )
        .unwrap();
    let good = receipt_for(&note, &number);

    let mut wrong_total = good.clone();
    wrong_total["note"]["totals"]["total_paise"] = json!(11_700);
    let mut wrong_bill = good.clone();
    wrong_bill["note"]["original"]["number"] = json!("P1/2627/99999");
    let mut wrong_gst = good.clone();
    wrong_gst["note"]["gst_reduced"] = json!(false);
    let mut no_lines = good.clone();
    no_lines["note"]["lines"] = json!([]);
    let mut unreadable = good;
    unreadable["note"]["supplier"] = json!("Saanvi");

    for receipt in [wrong_total, wrong_bill, wrong_gst, no_lines, unreadable] {
        let mut sent = note.clone();
        sent["receipt"] = receipt;
        assert_eq!(
            refusal(&mut conn, &id(600), &sent, Try::default()),
            Refusal::Malformed("receipt")
        );
    }
    let mut none = note;
    none["receipt"] = Value::Null;
    assert_eq!(
        refusal(&mut conn, &id(600), &none, Try::default()),
        Refusal::Malformed("receipt")
    );
    assert_eq!(count(&conn, "credit_notes"), 0);
}

#[test]
fn the_same_uuid_gives_back_the_first_note() {
    let (mut conn, bill_id) = with_bill();
    let note = whole_back(&bill_id, true, refund("cash", 11_800));
    let first = try_save(&mut conn, &id(600), &note, Try::default()).unwrap();
    let again = try_save(
        &mut conn,
        &id(600),
        &note,
        Try {
            day: "2026-12-28",
            ..Try::default()
        },
    )
    .unwrap();
    assert_eq!(first, again);
    assert_eq!(count(&conn, "credit_notes"), 1);
    assert_eq!(count(&conn, "outbox"), 2);
}

#[test]
fn half_back_then_the_rest_then_nothing_left() {
    let mut conn = pulled();
    let mut sold = bill("exempt", cash(20_000));
    sold["lines"][0]["quantity"] = json!("2");
    sold["lines"][0]["gross_paise"] = json!(20_000);
    sold["lines"][0]["total_paise"] = json!(20_000);
    sold["total_paise"] = json!(20_000);
    sold["receipt"]["bill"]["lines"][0]["quantity"] = json!("2");
    sold["receipt"]["bill"]["lines"][0]["total_paise"] = json!(20_000);
    sold["receipt"]["bill"]["totals"]["exempt_paise"] = json!(20_000);
    sold["receipt"]["bill"]["totals"]["total_paise"] = json!(20_000);
    saved(&mut conn, &id(502), "2026-12-26", &sold);
    let one = |no: u32| {
        let mut note = whole_back(&id(502), false, refund("cash", 10_000));
        note["gst_reduced"] = json!(false);
        note["lines"][0] = json!({
            "invoice_line_no": 1, "quantity": "1", "gross_paise": 10_000, "line_discount_paise": 0,
            "bill_discount_paise": 0, "taxable_paise": 10_000, "cgst_paise": 0, "sgst_paise": 0,
            "igst_paise": 0, "cess_paise": 0, "total_paise": 10_000,
        });
        note["total_paise"] = json!(10_000);
        (id(no), note)
    };
    let (first, note) = one(601);
    assert_eq!(
        try_save(&mut conn, &first, &note, Try::default())
            .unwrap()
            .number,
        "P1/R2627/0001"
    );
    let (second, note) = one(602);
    assert_eq!(
        try_save(&mut conn, &second, &note, Try::default())
            .unwrap()
            .number,
        "P1/R2627/0002"
    );
    let (third, note) = one(603);
    assert_eq!(
        refusal(&mut conn, &third, &note, Try::default()),
        Refusal::MoreThanLeft(1)
    );
}

#[test]
fn the_cashier_needs_the_right_and_a_limit_above_the_note() {
    let (mut conn, bill_id) = with_bill();
    let note = whole_back(&bill_id, true, refund("cash", 11_800));
    let no_right = Try {
        permissions: vec!["sales.bill".into()],
        ..Try::default()
    };
    assert_eq!(
        refusal(&mut conn, &id(600), &note, no_right),
        Refusal::NotAllowed
    );
    let low = Try {
        limits: json!({ "max_return_paise": 11_799 }),
        ..Try::default()
    };
    assert_eq!(refusal(&mut conn, &id(600), &note, low), Refusal::OverLimit);
    let none = Try {
        limits: json!({}),
        ..Try::default()
    };
    assert_eq!(
        refusal(&mut conn, &id(600), &note, none),
        Refusal::OverLimit
    );
    assert_eq!(count(&conn, "credit_notes"), 0);
}

#[test]
fn refunds_add_up_within_what_the_bill_took_and_credit_needs_its_customer() {
    let (mut conn, bill_id) = with_bill();
    let cases = [
        (refund("upi", 11_800), Refusal::OverModeCap("upi".into())),
        (refund("credit", 11_800), Refusal::CreditNoCustomer),
        (refund("cash", 11_000), Refusal::RefundsDontAdd),
        (json!([]), Refusal::RefundsDontAdd),
        (refund("cheque", 11_800), Refusal::Malformed("refunds.mode")),
        (
            json!([{ "mode": "cash", "amount_paise": 11_800 }, { "mode": "cash", "amount_paise": 0 }]),
            Refusal::Malformed("refunds.amount_paise"),
        ),
    ];
    for (refunds, expected) in cases {
        let note = whole_back(&bill_id, true, refunds);
        assert_eq!(
            refusal(&mut conn, &id(600), &note, Try::default()),
            expected
        );
    }
    // Someone who approves returns may go beyond a mode's cap.
    let approver = Try {
        permissions: vec!["sales.return".into(), "sales.approve".into()],
        ..Try::default()
    };
    let note = whole_back(&bill_id, true, refund("upi", 11_800));
    assert!(try_save(&mut conn, &id(600), &note, approver).is_ok());
}

#[test]
fn gst_is_reduced_only_up_to_the_cutoff() {
    let (mut conn, bill_id) = with_bill();
    // Printed as not reducing before the cutoff: the screen works it out again.
    let note = whole_back(&bill_id, false, refund("cash", 11_800));
    assert_eq!(
        refusal(&mut conn, &id(600), &note, Try::default()),
        Refusal::WorkOutAgain
    );
    // After 30 November 2027 it reduces none, and carries no tax.
    let late = Try {
        day: "2027-12-01",
        ..Try::default()
    };
    let note = whole_back(&bill_id, true, refund("cash", 11_800));
    assert_eq!(
        refusal(&mut conn, &id(600), &note, late),
        Refusal::WorkOutAgain
    );
    let mut taxed = whole_back(&bill_id, false, refund("cash", 11_800));
    taxed["lines"][0]["cgst_paise"] = json!(900);
    taxed["lines"][0]["taxable_paise"] = json!(10_900);
    let late = Try {
        day: "2027-12-01",
        ..Try::default()
    };
    assert_eq!(
        refusal(&mut conn, &id(600), &taxed, late),
        Refusal::Malformed("lines.amounts")
    );
    let late = Try {
        day: "2027-12-01",
        ..Try::default()
    };
    let saved_note = try_save(
        &mut conn,
        &id(600),
        &whole_back(&bill_id, false, refund("cash", 11_800)),
        late,
    )
    .unwrap();
    assert_eq!(saved_note.number, "P1/R2728/0001");
    assert_eq!(saved_note.entry["gst_reduced"], json!(false));
}

#[test]
fn the_shape_and_the_day_are_checked() {
    let (mut conn, bill_id) = with_bill();
    let good = whole_back(&bill_id, true, refund("cash", 11_800));
    let mut wrong_total = good.clone();
    wrong_total["total_paise"] = json!(11_900);
    assert_eq!(
        refusal(&mut conn, &id(600), &wrong_total, Try::default()),
        Refusal::Malformed("total_paise")
    );
    let mut big_round_off = good.clone();
    big_round_off["round_off_paise"] = json!(101);
    big_round_off["total_paise"] = json!(11_901);
    assert_eq!(
        refusal(&mut conn, &id(600), &big_round_off, Try::default()),
        Refusal::Malformed("round_off_paise")
    );
    let mut twice = good.clone();
    twice["lines"] = json!([good["lines"][0].clone(), good["lines"][0].clone()]);
    assert_eq!(
        refusal(&mut conn, &id(600), &twice, Try::default()),
        Refusal::Malformed("lines.invoice_line_no")
    );
    let mut no_line = good.clone();
    no_line["lines"][0]["invoice_line_no"] = json!(2);
    assert_eq!(
        refusal(&mut conn, &id(600), &no_line, Try::default()),
        Refusal::Malformed("lines.invoice_line_no")
    );
    let mut too_much = good.clone();
    too_much["lines"][0]["quantity"] = json!("1.5");
    assert_eq!(
        refusal(&mut conn, &id(600), &too_much, Try::default()),
        Refusal::MoreThanLeft(1)
    );
    assert_eq!(
        refusal(&mut conn, "not-a-uuid", &good, Try::default()),
        Refusal::Malformed("id")
    );

    let before = Try {
        day: "2026-12-25",
        ..Try::default()
    };
    assert_eq!(
        refusal(&mut conn, &id(600), &good, before),
        Refusal::DateBehind("2026-12-26".into())
    );
    let behind = Try {
        clock: Clock::Behind,
        ..Try::default()
    };
    assert_eq!(
        refusal(&mut conn, &id(600), &good, behind),
        Refusal::ClockBehind
    );
    let expired = Try {
        clock: Clock::Expired,
        ..Try::default()
    };
    assert_eq!(
        refusal(&mut conn, &id(600), &good, expired),
        Refusal::LeaseExpired
    );

    let elsewhere = whole_back(&id(999), true, refund("cash", 11_800));
    assert_eq!(
        refusal(&mut conn, &id(600), &elsewhere, Try::default()),
        Refusal::FindAgain
    );
    assert_eq!(count(&conn, "credit_notes"), 0);
    assert_eq!(count(&conn, "outbox"), 1);
}

/// Another counter's bill as `GET /api/v1/counter/return-bill` gives it.
pub(crate) fn from_server() -> Value {
    json!({
        "id": id(900),
        "number": "P2/2627/00007",
        "date": "2026-12-20",
        "document_kind": "tax_invoice",
        "place_of_supply": "27",
        "inter_state": false,
        "prices_include_tax": false,
        "rounding": "none",
        "total_paise": 11_800,
        "year": { "ends_on": "2027-03-31", "annual_return_filed_on": null },
        "buyer": null,
        "lines": [{
            "line_no": 1, "item_id": null, "variant_id": null, "name": "Cotton Kurta", "hsn_code": "6211",
            "unit_id": "0194f3a0-0000-7000-8000-000000000003", "uqc_code": "PCS", "unit_price_paise": 10_000,
            "tax_kind": "taxable", "tax_rate": "18", "cess_rate": "0", "prices_include_tax": false,
            "sold": "1", "returned": "0", "left": "1", "gross_paise": 10_000, "line_discount_paise": 0,
            "bill_discount_paise": 0, "taxable_paise": 10_000, "cgst_paise": 900, "sgst_paise": 900,
            "igst_paise": 0, "cess_paise": 0, "total_paise": 11_800,
        }],
        "earlier": { "credited_paise": 0, "refunded_paise": 0 },
        "refundable": { "card": 11_800 },
    })
}

#[test]
fn another_counter_s_bill_found_online_takes_this_pc_s_unsent_notes_off() {
    let mut conn = pulled();
    let found = from_server();
    let merged = merge_unsent(&conn, found.clone()).unwrap();
    assert_eq!(merged["source"], json!("server"));
    assert_eq!(merged["lines"][0]["unit_symbol"], json!("pc"));
    assert_eq!(merged["lines"][0]["unit_system_key"], json!("pcs"));
    assert_eq!(merged["lines"][0]["unit_decimals"], json!(0));
    assert_eq!(merged["lines"][0]["left"], json!("1"));

    let note = whole_back(&id(900), true, refund("card", 11_800));
    let how = Try {
        found: Some(&found),
        ..Try::default()
    };
    let saved_note = try_save(&mut conn, &id(600), &note, how).unwrap();
    assert_eq!(saved_note.entry["invoice_id"], json!(id(900)));
    let kept_bill: String = conn
        .query_row(
            "SELECT bill FROM credit_notes WHERE id = ?1",
            [id(600)],
            |row| row.get(0),
        )
        .unwrap();
    assert_eq!(
        serde_json::from_str::<Value>(&kept_bill).unwrap()["number"],
        json!("P2/2627/00007")
    );

    // Until the server acknowledges it, the same answer shows it back.
    let again = merge_unsent(&conn, found.clone()).unwrap();
    assert_eq!(again["lines"][0]["left"], json!("0"));
    assert_eq!(again["refundable"], json!({ "card": 0 }));
    let how = Try {
        found: Some(&found),
        ..Try::default()
    };
    assert_eq!(
        refusal(&mut conn, &id(601), &note, how),
        Refusal::MoreThanLeft(1)
    );

    // Once it has, the server's answer counts it itself.
    conn.execute(
        "UPDATE outbox SET accepted_at = '2026-12-27T05:00:00.000Z'",
        [],
    )
    .unwrap();
    assert_eq!(
        merge_unsent(&conn, found).unwrap()["lines"][0]["left"],
        json!("1")
    );
}

#[test]
fn notes_are_kept_through_a_wipe_and_never_removed() {
    let (mut conn, bill_id) = with_bill();
    let note = whole_back(&bill_id, true, refund("cash", 11_800));
    try_save(&mut conn, &id(600), &note, Try::default()).unwrap();
    pull::wipe(&mut conn).unwrap();
    assert_eq!(count(&conn, "credit_notes"), 1);
    assert!(conn.execute("DELETE FROM credit_notes", []).is_err());
    assert_eq!(count(&conn, "credit_notes"), 1);
    // Without the shop the next note waits for a pull.
    let note = whole_back(&bill_id, true, refund("cash", 11_800));
    assert_eq!(
        refusal(&mut conn, &id(601), &note, Try::default()),
        Refusal::NoShop
    );
}

#[test]
fn the_pull_keeps_each_cashier_s_rights_with_when_it_brought_them() {
    let conn = pulled();
    let (permissions, limits, at) =
        crate::store::pins::pulled_rights(&conn, "0194f3a0-0000-7000-8000-000000000001")
            .unwrap()
            .unwrap();
    assert_eq!(
        serde_json::from_str::<Value>(&permissions).unwrap(),
        json!(["sales.bill", "sales.return", "shifts.own"])
    );
    assert_eq!(
        serde_json::from_str::<Value>(&limits).unwrap()["max_return_paise"],
        json!(200_000)
    );
    assert_eq!(at, "2026-12-26T10:15:00.000Z");
}
