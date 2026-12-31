//! Saving a bill on the recorded pull answers: the shop P1 of Saanvi
//! Fashions, its series for 2026-27 and 2027-28, and the customers Asha
//! Traders (with a GSTIN and an address) and Meena Joshi (a consumer).

use std::path::PathBuf;

use rusqlite::Connection;
use serde_json::{json, Value};

use super::*;
use crate::device::lease::parse_iso;
use crate::store::migrations::migrate;
use crate::store::pull;

const ANSWERS: &str = include_str!("../../../../../server/tests/Fixtures/sync/pull-answers.json");
const NOW: &str = "2026-12-26T10:15:00.000Z";
pub(crate) const CASHIER: &str = "0194f3a0-0000-7000-8000-000000000101";
pub(crate) const ASHA: &str = "0194f3a0-0000-7000-8000-000000000026";
pub(crate) const MEENA: &str = "0194f3a0-0000-7000-8000-000000000027";
const VARIANT: &str = "0194f3a0-0000-7000-8000-000000000011";

fn pull_first_two(conn: &mut Connection) {
    let answers: Value = serde_json::from_str(ANSWERS).unwrap();
    for page in answers["pages"].as_array().unwrap().iter().take(2) {
        pull::apply(conn, &page["answer"], NOW).unwrap();
    }
}

pub(crate) fn pulled() -> Connection {
    let mut conn = Connection::open_in_memory().unwrap();
    migrate(&mut conn).unwrap();
    pull_first_two(&mut conn);
    // The recorded settings bill only in an open shift; the store's own
    // tests save without one, and store::shifts' tests turn it back on.
    shifts_required(&conn, false);
    conn
}

/// Turns "Bill only in an open shift" on or off, as a pull would.
pub(crate) fn shifts_required(conn: &Connection, on: bool) {
    conn.execute(
        "INSERT INTO settings (key, value) VALUES ('shifts.required', ?1)
         ON CONFLICT (key) DO UPDATE SET value = excluded.value",
        [on.to_string()],
    )
    .unwrap();
}

/// Milliseconds at 10 am in India on `day`.
fn at(day: &str) -> i64 {
    parse_iso(&format!("{day}T04:30:00Z")).unwrap()
}

pub(crate) fn id(n: u32) -> String {
    format!("0194f3a0-0000-7000-8000-{n:012}")
}

/// One line of ₹100 at 18% inside the state, paid as given.
pub(crate) fn bill(tax_kind: &str, payments: Value) -> Value {
    let (cgst, sgst, total) = if tax_kind == "taxable" {
        (900, 900, 11_800)
    } else {
        (0, 0, 10_000)
    };
    json!({
        "party_id": null,
        "buyer": null,
        "place_of_supply": "27",
        "inter_state": false,
        "prices_include_tax": false,
        "rounding": "none",
        "price_list_id": null,
        "bill_discount_basis_points": null,
        "lines": [{
            "variant_id": VARIANT,
            "pack_id": null,
            "quantity": "1",
            "factor": "1",
            "unit_price_paise": 10_000,
            "price_source": "item_price",
            "tax_kind": tax_kind,
            "tax_rate": if tax_kind == "taxable" { "18" } else { "0" },
            "cess_rate": "0",
            "discount_basis_points": null,
            "gross_paise": 10_000,
            "line_discount_paise": 0,
            "bill_discount_paise": 0,
            "taxable_paise": if tax_kind == "taxable" { 10_000 } else { 0 },
            "cgst_paise": cgst,
            "sgst_paise": sgst,
            "igst_paise": 0,
            "cess_paise": 0,
            "total_paise": total,
        }],
        "round_off_paise": 0,
        "total_paise": total,
        "payments": payments,
        "receipt": receipt_for(tax_kind, total),
    })
}

/// The receipt the screen sends with the bill (A5-2): the bill as shown,
/// with a header the save overwrites from the shop.
fn receipt_for(tax_kind: &str, total: i64) -> Value {
    let taxed = tax_kind == "taxable";
    json!({
        "header": {
            "name": "Whatever the screen had",
            "legal_name": "",
            "gstin": null,
            "address": "",
            "state_code": "27",
            "state_name": "Maharashtra",
            "intra_state_levy": "SGST",
            "signatory": ""
        },
        "counter": null,
        "bill": {
            "document_kind": if taxed { "tax_invoice" } else { "bill_of_supply" },
            "place_of_supply": { "code": "27", "name": "Maharashtra" },
            "buyer": null,
            "lines": [{
                "variant_id": VARIANT,
                "name": "Cotton kurta",
                "hsn": "6211",
                "uqc": "PCS",
                "quantity": "1",
                "tax_kind": tax_kind,
                "price_paise": 10_000,
                "discount_paise": 0,
                "taxable_paise": 10_000,
                "rate": if taxed { "18" } else { "0" },
                "cess_rate": "0",
                "total_paise": total,
            }],
            "tax_summary": [],
            "totals": {
                "discount_paise": 0,
                "taxable_paise": if taxed { 10_000 } else { 0 },
                "exempt_paise": if taxed { 0 } else { 10_000 },
                "cgst_paise": if taxed { 900 } else { 0 },
                "sgst_paise": if taxed { 900 } else { 0 },
                "igst_paise": 0,
                "round_off_paise": 0,
                "total_paise": total,
            },
        },
    })
}

pub(crate) fn cash(amount: i64) -> Value {
    json!([{ "mode": "cash", "amount_paise": amount, "tendered_paise": null }])
}

pub(crate) fn taxable() -> Value {
    bill("taxable", cash(11_800))
}

pub(crate) fn try_save(
    conn: &mut Connection,
    bill_id: &str,
    day: &str,
    clock: Clock,
    bill: &Value,
) -> Result<Saved, SaveError> {
    save(
        conn,
        &SaveInput {
            id: bill_id,
            now_ms: at(day),
            issued_at: &format!("{day}T04:30:00.000Z"),
            clock,
            cashier_membership_id: CASHIER,
            bill,
        },
    )
}

pub(crate) fn saved(conn: &mut Connection, bill_id: &str, day: &str, bill: &Value) -> Saved {
    try_save(conn, bill_id, day, Clock::Ok, bill).unwrap()
}

pub(crate) fn refusal(
    conn: &mut Connection,
    bill_id: &str,
    day: &str,
    clock: Clock,
    bill: &Value,
) -> Refusal {
    match try_save(conn, bill_id, day, clock, bill) {
        Err(SaveError::Refused(refusal)) => refusal,
        other => panic!("expected a refusal, got {other:?}"),
    }
}

pub(crate) fn count(conn: &Connection, table: &str) -> i64 {
    conn.query_row(&format!("SELECT COUNT(*) FROM {table}"), [], |row| {
        row.get(0)
    })
    .unwrap()
}

fn set_server_series(conn: &Connection, series: Value) {
    pull::set_meta(conn, series::SERIES, &series.to_string()).unwrap();
}

fn scratch(name: &str) -> PathBuf {
    let dir = std::env::temp_dir().join(format!("local-pos-bills-{name}-{}", std::process::id()));
    let _ = std::fs::remove_dir_all(&dir);
    std::fs::create_dir_all(&dir).unwrap();
    dir.join("counter.db")
}

#[test]
fn the_day_and_year_are_india_s() {
    assert_eq!(india_date(at("2026-12-29")), "2026-12-29");
    // 7 pm UTC on 31 March is past midnight in India.
    assert_eq!(
        india_date(parse_iso("2027-03-31T19:00:00Z").unwrap()),
        "2027-04-01"
    );
    assert_eq!(financial_year("2027-03-31"), 2026);
    assert_eq!(financial_year("2027-04-01"), 2027);
    assert_eq!(doc_type_of(&["exempt", "taxable"]), "sales_invoice");
    assert_eq!(doc_type_of(&["exempt", "nil_rated"]), "bill_of_supply");
}

#[test]
fn numbers_run_on_in_their_series_across_a_restart() {
    let path = scratch("restart");
    {
        let mut conn = Connection::open(&path).unwrap();
        migrate(&mut conn).unwrap();
        pull_first_two(&mut conn);
        shifts_required(&conn, false);
        assert_eq!(
            saved(&mut conn, &id(1), "2026-12-29", &taxable()).number,
            "P1/2627/00001"
        );
        assert_eq!(
            saved(&mut conn, &id(2), "2026-12-29", &taxable()).number,
            "P1/2627/00002"
        );
        let supply = saved(
            &mut conn,
            &id(3),
            "2026-12-29",
            &bill("exempt", cash(10_000)),
        );
        assert_eq!(
            (supply.doc_type.as_str(), supply.number.as_str()),
            ("bill_of_supply", "P1/B2627/0001")
        );
    }
    let mut conn = Connection::open(&path).unwrap();
    migrate(&mut conn).unwrap();
    assert_eq!(
        saved(&mut conn, &id(4), "2026-12-30", &taxable()).number,
        "P1/2627/00003"
    );

    // In the device's order, each bill once, with its entry as printed.
    let outbox: Vec<(i64, String, String)> = conn
        .prepare("SELECT seq, id, kind FROM outbox ORDER BY seq")
        .unwrap()
        .query_map([], |row| Ok((row.get(0)?, row.get(1)?, row.get(2)?)))
        .unwrap()
        .collect::<Result<_, _>>()
        .unwrap();
    assert_eq!(
        outbox,
        [
            (1, id(1), "sales_invoice".to_string()),
            (2, id(2), "sales_invoice".to_string()),
            (3, id(3), "bill_of_supply".to_string()),
            (4, id(4), "sales_invoice".to_string()),
        ]
    );
    let entry = find(&conn, &id(4)).unwrap().unwrap().entry;
    assert_eq!(entry["v"], 1);
    assert_eq!(entry["prefix"], "P1/2627/");
    assert_eq!(entry["running_number"], 3);
    assert_eq!(entry["date"], "2026-12-30");
    assert_eq!(entry["cashier_membership_id"], CASHIER);
    assert_eq!(entry["shop"]["name"], "Saanvi Fashions");
    assert_eq!(entry["shift_id"], Value::Null);
    assert_eq!(entry["lines"][0]["cgst_paise"], 900);
    drop(conn);
    let _ = std::fs::remove_dir_all(path.parent().unwrap());
}

#[test]
fn the_number_follows_the_higher_of_the_pc_s_and_the_server_s() {
    let mut conn = pulled();
    let mut series = series::load(&conn).unwrap();
    series[0].last_number = 41;
    set_server_series(&conn, serde_json::to_value(&series).unwrap());
    assert_eq!(series[0].doc_type, "sales_invoice");
    assert_eq!(
        saved(&mut conn, &id(1), "2026-12-29", &taxable()).number,
        "P1/2627/00042"
    );

    // A pull that hasn't caught up yet never takes the counter back.
    series[0].last_number = 10;
    set_server_series(&conn, serde_json::to_value(&series).unwrap());
    assert_eq!(
        saved(&mut conn, &id(2), "2026-12-29", &taxable()).number,
        "P1/2627/00043"
    );
}

#[test]
fn a_type_the_pull_sent_no_series_for_is_refused_by_name() {
    let mut conn = pulled();
    let only_invoices: Vec<_> = series::load(&conn)
        .unwrap()
        .into_iter()
        .filter(|s| s.doc_type == "sales_invoice")
        .collect();
    set_server_series(&conn, serde_json::to_value(&only_invoices).unwrap());

    assert_eq!(
        refusal(
            &mut conn,
            &id(1),
            "2026-12-29",
            Clock::Ok,
            &bill("exempt", cash(10_000))
        ),
        Refusal::NoSeries("bill_of_supply")
    );
    assert_eq!(
        Refusal::NoSeries("bill_of_supply").view().doc_type,
        Some("bill_of_supply")
    );
    assert_eq!(count(&conn, "bills") + count(&conn, "outbox"), 0);
    assert_eq!(
        saved(&mut conn, &id(2), "2026-12-29", &taxable()).number,
        "P1/2627/00001"
    );

    // A series at its highest number takes no more.
    let full: Vec<_> = only_invoices
        .into_iter()
        .map(|mut s| {
            s.last_number = s.highest();
            s
        })
        .collect();
    set_server_series(&conn, serde_json::to_value(&full).unwrap());
    assert_eq!(
        refusal(&mut conn, &id(3), "2026-12-29", Clock::Ok, &taxable()),
        Refusal::SeriesFull("sales_invoice")
    );
}

#[test]
fn the_same_bill_saved_again_takes_no_second_number() {
    let mut conn = pulled();
    let first = saved(&mut conn, &id(1), "2026-12-29", &taxable());
    // Even later, with the clock caught going back: a retry finds the bill.
    let again = try_save(&mut conn, &id(1), "2026-12-30", Clock::Behind, &taxable()).unwrap();
    assert_eq!(again, first);
    assert_eq!((count(&conn, "bills"), count(&conn, "outbox")), (1, 1));
}

#[test]
fn a_day_before_the_last_bill_s_or_a_clock_gone_back_refuses_the_save() {
    let mut conn = pulled();
    saved(&mut conn, &id(1), "2026-12-29", &taxable());

    assert_eq!(
        refusal(&mut conn, &id(2), "2026-12-28", Clock::Ok, &taxable()),
        Refusal::DateBehind("2026-12-29".into())
    );
    assert_eq!(
        Refusal::DateBehind("2026-12-29".into())
            .view()
            .date
            .as_deref(),
        Some("2026-12-29")
    );
    assert_eq!(
        refusal(&mut conn, &id(2), "2026-12-29", Clock::Behind, &taxable()),
        Refusal::ClockBehind
    );
    assert_eq!(
        refusal(&mut conn, &id(2), "2026-12-29", Clock::Expired, &taxable()),
        Refusal::LeaseExpired
    );
    assert_eq!(count(&conn, "bills"), 1, "nothing more was saved");
    assert_eq!(
        saved(&mut conn, &id(2), "2026-12-29", &taxable()).number,
        "P1/2627/00002"
    );
}

#[test]
fn a_bill_on_1_april_starts_next_year_s_series_at_1() {
    let mut conn = pulled();
    assert_eq!(
        saved(&mut conn, &id(1), "2027-03-31", &taxable()).number,
        "P1/2627/00001"
    );
    let april = saved(&mut conn, &id(2), "2027-04-01", &taxable());
    assert_eq!(april.number, "P1/2728/00001");
    assert_eq!(april.entry["date"], "2027-04-01");
    assert_eq!(
        saved(&mut conn, &id(3), "2027-04-01", &taxable()).number,
        "P1/2728/00002"
    );
}

#[test]
fn payments_must_add_up_stay_under_the_cash_limit_and_take_credit_only_for_a_customer() {
    let mut conn = pulled();
    assert_eq!(
        refusal(
            &mut conn,
            &id(1),
            "2026-12-29",
            Clock::Ok,
            &bill("taxable", cash(11_000))
        ),
        Refusal::PaymentsDontAdd
    );
    let credit = json!([{ "mode": "credit", "amount_paise": 11_800, "tendered_paise": null }]);
    assert_eq!(
        refusal(
            &mut conn,
            &id(1),
            "2026-12-29",
            Clock::Ok,
            &bill("taxable", credit)
        ),
        Refusal::CreditNoCustomer
    );

    // ₹2,00,000 in cash on one bill is refused; split with UPI it isn't.
    let mut big = bill("exempt", cash(CASH_LIMIT_PAISE));
    for key in ["unit_price_paise", "gross_paise", "total_paise"] {
        big["lines"][0][key] = json!(CASH_LIMIT_PAISE);
    }
    big["total_paise"] = json!(CASH_LIMIT_PAISE);
    big["receipt"] = receipt_for("exempt", CASH_LIMIT_PAISE);
    assert_eq!(
        refusal(&mut conn, &id(1), "2026-12-29", Clock::Ok, &big),
        Refusal::CashLimit
    );
    big["payments"] = json!([
        { "mode": "cash", "amount_paise": CASH_LIMIT_PAISE - 1, "tendered_paise": null },
        { "mode": "upi", "amount_paise": 1, "tendered_paise": null },
    ]);
    assert_eq!(
        saved(&mut conn, &id(1), "2026-12-29", &big).doc_type,
        "bill_of_supply"
    );

    // Change is recorded with the cash, never posted.
    let change = json!([{ "mode": "cash", "amount_paise": 11_800, "tendered_paise": 20_000 }]);
    let with_change = saved(&mut conn, &id(2), "2026-12-29", &bill("taxable", change));
    assert_eq!(with_change.entry["payments"][0]["tendered_paise"], 20_000);
}

#[test]
fn a_registered_buyer_s_address_comes_from_file_or_is_typed() {
    let mut conn = pulled();
    let mut to_asha = taxable();
    to_asha["party_id"] = json!(ASHA);
    let entry = saved(&mut conn, &id(1), "2026-12-29", &to_asha).entry;
    assert_eq!(entry["customer"], json!({ "party_id": ASHA }));
    assert_eq!(entry["buyer_gstin"], "27AAPFU0939F1ZV");
    assert_eq!(entry["buyer"]["name"], "Asha Traders");
    assert_eq!(entry["buyer"]["address"], "Shop 4, Laxmi Road, Pune 411030");
    assert!(has_address(&conn, ASHA).unwrap());

    // None on file: it must be typed, and goes on this bill only.
    conn.execute(
        "UPDATE customers SET address = NULL, city = NULL, pin_code = NULL WHERE id = ?1",
        [ASHA],
    )
    .unwrap();
    assert!(!has_address(&conn, ASHA).unwrap());
    assert_eq!(
        refusal(&mut conn, &id(2), "2026-12-29", Clock::Ok, &to_asha),
        Refusal::AddressNeeded
    );
    to_asha["buyer"] = json!({ "name": "", "address": " 9 MG Road, Pune ", "delivery_address": "", "state_code": "" });
    let typed = saved(&mut conn, &id(2), "2026-12-29", &to_asha).entry;
    assert_eq!(typed["buyer"]["address"], "9 MG Road, Pune");
    assert!(
        !has_address(&conn, ASHA).unwrap(),
        "the customer isn't changed"
    );

    // A consumer needs none, and their address never comes from the pull.
    let mut to_meena = taxable();
    to_meena["party_id"] = json!(MEENA);
    let consumer = saved(&mut conn, &id(3), "2026-12-29", &to_meena).entry;
    assert_eq!(consumer["buyer_gstin"], Value::Null);
    assert_eq!(consumer["buyer"]["address"], Value::Null);
}

#[test]
fn who_held_and_recalled_the_bill_stay_on_the_pc_s_row() {
    let mut conn = pulled();
    conn.execute(
        "INSERT INTO open_bill (slot, membership_id, name, bill_id, bill, line_count,
                                held_by_name, held_at, recalled_by_name, recalled_at, kept_at)
         VALUES (1, ?1, 'Chhaya', ?2, '{}', 1, 'Ravi', '2026-12-29T04:00:00.000Z',
                 'Chhaya', '2026-12-29T04:20:00.000Z', '2026-12-29T04:20:00.000Z')",
        [CASHIER, id(1).as_str()],
    )
    .unwrap();
    let saved_bill = saved(&mut conn, &id(1), "2026-12-29", &taxable());
    let row: (String, String) = conn
        .query_row(
            "SELECT held_by_name, recalled_by_name FROM bills WHERE id = ?1",
            [id(1)],
            |row| Ok((row.get(0)?, row.get(1)?)),
        )
        .unwrap();
    assert_eq!(row, ("Ravi".to_string(), "Chhaya".to_string()));
    assert!(
        saved_bill.entry.get("held").is_none(),
        "format v1 is unchanged"
    );
}

#[test]
fn a_malformed_bill_names_the_field_never_a_value() {
    let mut conn = pulled();
    let mut bad = taxable();
    bad["lines"][0]["quantity"] = json!("0");
    assert_eq!(
        refusal(&mut conn, &id(1), "2026-12-29", Clock::Ok, &bad),
        Refusal::Malformed("lines.quantity")
    );
    // As DeviceBillData reads them: quantities to 3 places, rates to 4.
    for (key, value) in [
        ("quantity", "1.0001"),
        ("factor", "1234567890123"),
        ("tax_rate", "1000"),
    ] {
        let mut bad = taxable();
        bad["lines"][0][key] = json!(value);
        assert!(
            matches!(
                refusal(&mut conn, &id(1), "2026-12-29", Clock::Ok, &bad),
                Refusal::Malformed(_)
            ),
            "{key} {value}"
        );
    }
    let mut bad = taxable();
    bad["total_paise"] = json!(11_900);
    bad["payments"] = cash(11_900);
    assert_eq!(
        refusal(&mut conn, &id(1), "2026-12-29", Clock::Ok, &bad),
        Refusal::Malformed("total_paise"),
        "the lines and round-off make the total"
    );
    assert_eq!(
        refusal(&mut conn, "not-a-uuid", "2026-12-29", Clock::Ok, &taxable()),
        Refusal::Malformed("id")
    );
}

#[test]
fn a_save_that_fails_uses_no_number() {
    let mut conn = pulled();
    // Something already holds the next number: the insert fails and rolls back.
    conn.execute(
        "INSERT INTO bills (id, doc_type, financial_year, number, prefix, running_number,
                            document_date, issued_at, cashier_membership_id, line_count,
                            total_paise, entry, outbox_seq)
         VALUES (?1, 'sales_invoice', 2026, 'P1/2627/00001', 'P1/2627/', 1, '2026-12-01',
                 '2026-12-01T04:30:00.000Z', ?2, 1, 100, '{}', 0)",
        [id(99).as_str(), CASHIER],
    )
    .unwrap();
    assert!(matches!(
        try_save(&mut conn, &id(1), "2026-12-29", Clock::Ok, &taxable()),
        Err(SaveError::Db(_))
    ));
    assert_eq!(count(&conn, "outbox"), 0);
    assert_eq!(count(&conn, "series"), 0);
    assert!(find(&conn, &id(1)).unwrap().is_none());
}

#[test]
fn saved_bills_their_series_and_the_outbox_stay_through_a_wipe() {
    let mut conn = pulled();
    saved(&mut conn, &id(1), "2026-12-29", &taxable());
    pull::wipe(&mut conn).unwrap();
    assert_eq!(
        (
            count(&conn, "bills"),
            count(&conn, "outbox"),
            count(&conn, "series")
        ),
        (1, 1, 1)
    );
    assert!(
        series::load(&conn).unwrap().is_empty(),
        "the server's series go with the pull"
    );
}

#[test]
fn a_saved_open_bill_is_found_by_its_uuid_and_never_held() {
    use crate::store::held::{load_open, Cashier};

    let mut conn = pulled();
    let put_open = |conn: &Connection| {
        conn.execute(
            "INSERT INTO open_bill (slot, membership_id, name, bill_id, bill, line_count, kept_at)
             VALUES (1, ?1, 'Chhaya', ?2, '{\"id\":\"x\",\"lines\":[]}', 1, '2026-12-29T04:20:00.000Z')",
            [CASHIER, id(1).as_str()],
        )
        .unwrap();
    };
    put_open(&conn);
    // Saved, then the app stopped before the screen cleared the open bill.
    saved(&mut conn, &id(1), "2026-12-29", &taxable());

    // Its own cashier gets it back, and finds it saved by its UUID.
    let me = Cashier {
        id: CASHIER,
        name: "Chhaya",
    };
    let (open, _) = load_open(&mut conn, me, NOW).unwrap();
    assert_eq!(open.map(|open| open.id), Some(id(1)));
    assert_eq!(
        find(&conn, &id(1)).unwrap().unwrap().number,
        "P1/2627/00001"
    );

    // Another cashier gets nothing to hold.
    let other = Cashier {
        id: "0194f3a0-0000-7000-8000-000000000102",
        name: "Ravi",
    };
    assert_eq!(load_open(&mut conn, other, NOW).unwrap(), (None, None));
    assert_eq!(count(&conn, "open_bill") + count(&conn, "held_bills"), 0);
}

#[test]
fn keeps_the_receipt_with_the_shop_s_own_details_and_marks_the_original() {
    let mut conn = pulled();
    let invoice = saved(&mut conn, &id(1), "2026-12-26", &taxable());
    assert_eq!(invoice.entry["copy"], json!("original"));
    let supply = saved(
        &mut conn,
        &id(2),
        "2026-12-26",
        &bill("exempt", cash(10_000)),
    );
    assert_eq!(
        supply.entry["copy"],
        Value::Null,
        "a bill of supply has no marking"
    );

    let receipt: String = conn
        .query_row("SELECT receipt FROM bills WHERE id = ?1", [id(1)], |row| {
            row.get(0)
        })
        .unwrap();
    let receipt: Value = serde_json::from_str(&receipt).unwrap();
    assert_eq!(receipt["header"]["name"], json!("Saanvi Fashions"));
    assert_eq!(
        receipt["header"]["legal_name"],
        json!("Saanvi Garments Private Limited")
    );
    assert_eq!(receipt["header"]["gstin"], json!("27AABCU9603R1Z5"));
    assert_eq!(
        receipt["header"]["address"],
        json!("12 FC Road, Pune 411004")
    );
    assert_eq!(receipt["header"]["signatory"], json!("Ramesh Gupta"));
    assert_eq!(receipt["counter"], json!("P1"));
    assert_eq!(receipt["bill"]["lines"][0]["name"], json!("Cotton kurta"));
    assert_eq!(receipt["bill"]["lines"][0]["hsn"], json!("6211"));
}

#[test]
fn refuses_a_receipt_that_isn_t_this_bill_s() {
    let mut conn = pulled();
    let mut missing = taxable();
    missing.as_object_mut().unwrap().remove("receipt");
    let mut other_total = taxable();
    other_total["receipt"]["bill"]["totals"]["total_paise"] = json!(11_900);
    let mut other_kind = taxable();
    other_kind["receipt"]["bill"]["document_kind"] = json!("bill_of_supply");
    let mut more_lines = taxable();
    let line = more_lines["receipt"]["bill"]["lines"][0].clone();
    more_lines["receipt"]["bill"]["lines"]
        .as_array_mut()
        .unwrap()
        .push(line);
    for (n, wrong) in [missing, other_total, other_kind, more_lines]
        .iter()
        .enumerate()
    {
        assert_eq!(
            refusal(
                &mut conn,
                &id(10 + n as u32),
                "2026-12-26",
                Clock::Ok,
                wrong
            ),
            Refusal::Malformed("receipt")
        );
    }
    assert_eq!(count(&conn, "bills"), 0, "nothing saved, no number used");
}
