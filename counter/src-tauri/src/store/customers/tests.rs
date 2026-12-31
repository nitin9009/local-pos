//! Customers added at billing, on the recorded pull answers: the shop P1
//! of Saanvi Fashions (Maharashtra), with Asha Traders (GSTIN
//! 27AAPFU0939F1ZV, phone +919876500001) and Meena Joshi (+919876500002).

use rusqlite::Connection;
use serde_json::{json, Value};

use super::*;
use crate::store::bill::{customer_by_id, customer_query, customers};
use crate::store::bills::tests::{bill, cash, id, pulled, saved, ASHA, CASHIER};

/// The PC's sample customer entries and the bills naming them, read and
/// checked by the server's own classes (`CustomerEntryFixtureTest`).
const FIXTURE: &str = include_str!("../../../../../server/tests/Fixtures/sync/customer-entry.json");

const NOW: &str = "2026-12-26T04:30:00.000Z";
const SUNITA: u32 = 900;
const PATIL: u32 = 901;
/// A GSTIN no recorded customer has, with its check character.
const NEW_GSTIN: &str = "27AABCS1429B1ZU";

fn try_add(
    conn: &mut Connection,
    n: u32,
    name: &str,
    text: &str,
) -> Result<CustomerFound, AddError> {
    let query = customer_query(text).expect("a phone or GSTIN");
    add(
        conn,
        &NewCustomer {
            id: &id(n),
            name,
            query: &query,
            shop_state: "27",
            added_by: CASHIER,
            now: NOW,
        },
    )
}

fn added(conn: &mut Connection, n: u32, name: &str, text: &str) -> CustomerFound {
    try_add(conn, n, name, text).unwrap()
}

fn refused(conn: &mut Connection, n: u32, name: &str, text: &str) -> Refusal {
    match try_add(conn, n, name, text) {
        Err(AddError::Refused(refusal)) => refusal,
        other => panic!("expected a refusal, got {other:?}"),
    }
}

fn entry(conn: &Connection, n: u32) -> Value {
    let (kind, data): (String, String) = conn
        .query_row(
            "SELECT kind, data FROM outbox WHERE id = ?1",
            [id(n)],
            |row| Ok((row.get(0)?, row.get(1)?)),
        )
        .unwrap();
    assert_eq!(kind, "customer");
    serde_json::from_str(&data).unwrap()
}

fn count(conn: &Connection, sql: &str) -> i64 {
    conn.query_row(sql, [], |row| row.get(0)).unwrap()
}

fn found(conn: &Connection, text: &str) -> Vec<String> {
    customers(conn, &customer_query(text).unwrap())
        .unwrap()
        .into_iter()
        .map(|one| one.name)
        .collect()
}

/// A bill of one ₹118 line to customer `n`, with what was typed of the buyer.
fn billed_to(conn: &mut Connection, bill_n: u32, customer: u32, buyer: Value) -> Value {
    let mut sold = bill("taxable", cash(11_800));
    sold["party_id"] = json!(id(customer));
    sold["buyer"] = buyer;
    saved(conn, &id(bill_n), "2026-12-26", &sold);
    let text: String = conn
        .query_row(
            "SELECT entry FROM bills WHERE id = ?1",
            [id(bill_n)],
            |row| row.get(0),
        )
        .unwrap();
    serde_json::from_str(&text).unwrap()
}

#[test]
fn a_phone_customer_is_a_consumer_in_the_shop_state_queued_with_their_save() {
    let mut conn = pulled();
    let sunita = added(&mut conn, SUNITA, "  Sunita   Rao ", "98220 12345");

    assert_eq!(sunita.id, id(SUNITA));
    assert_eq!(sunita.name, "Sunita Rao");
    assert_eq!(sunita.phone.as_deref(), Some("98xxxxxx45"));
    assert_eq!(sunita.gstin, None);
    assert_eq!(sunita.state_code.as_deref(), Some("27"));
    assert!(!sunita.has_address);
    assert_eq!(
        entry(&conn, SUNITA),
        json!({
            "id": id(SUNITA),
            "name": "Sunita Rao",
            "phone": "+919822012345",
            "gstin": null,
            "state_code": "27",
            "registration_type": "consumer",
        })
    );
    assert_eq!(found(&conn, "+91 98220-12345"), vec!["Sunita Rao"]);
    assert_eq!(
        count(&conn, "SELECT COUNT(*) FROM counter_customers WHERE added_by = '0194f3a0-0000-7000-8000-000000000101'"),
        1
    );
}

#[test]
fn a_phone_another_customer_has_is_added_beside_them() {
    let mut conn = pulled();
    added(&mut conn, SUNITA, "Meena J", "9876500002");

    let mut names = found(&conn, "9876500002");
    names.sort();
    assert_eq!(names, vec!["Meena J", "Meena Joshi"]);
}

#[test]
fn a_gstin_customer_is_regular_in_the_gstin_state() {
    let mut conn = pulled();
    let patil = added(&mut conn, PATIL, "Patil Stores", "27aabcs1429b1zu");

    assert_eq!(patil.gstin.as_deref(), Some(NEW_GSTIN));
    assert_eq!(patil.state_code.as_deref(), Some("27"));
    assert_eq!(patil.phone, None);
    assert_eq!(entry(&conn, PATIL)["registration_type"], "regular");
    assert_eq!(entry(&conn, PATIL)["state_code"], "27");
    assert_eq!(found(&conn, NEW_GSTIN), vec!["Patil Stores"]);
}

#[test]
fn refuses_what_the_server_would_refuse_and_a_gstin_already_on_file() {
    let mut conn = pulled();
    assert_eq!(
        refused(&mut conn, SUNITA, "   ", "9822012345"),
        Refusal::NameNeeded
    );
    assert_eq!(
        refused(&mut conn, SUNITA, &"a".repeat(NAME_MAX + 1), "9822012345"),
        Refusal::NameTooLong
    );
    // The last character doesn't match; nor does a 13th that is 0.
    assert_eq!(
        refused(&mut conn, PATIL, "Patil Stores", "27AABCS1429B1ZV"),
        Refusal::GstinCheck
    );
    assert_eq!(
        refused(&mut conn, PATIL, "Patil Stores", "27AABCS1429B0ZU"),
        Refusal::GstinFormat
    );
    // Asha Traders has it: found, never added again.
    assert_eq!(
        refused(&mut conn, PATIL, "Asha again", "27AAPFU0939F1ZV"),
        Refusal::GstinOnFile
    );
    added(&mut conn, PATIL, "Patil Stores", NEW_GSTIN);
    assert_eq!(
        refused(&mut conn, 902, "Patil again", NEW_GSTIN),
        Refusal::GstinOnFile
    );
    assert_eq!(count(&conn, "SELECT COUNT(*) FROM outbox"), 1);
}

#[test]
fn the_same_uuid_gives_back_the_first_customer_and_queues_nothing_more() {
    let mut conn = pulled();
    added(&mut conn, SUNITA, "Sunita Rao", "9822012345");
    let again = added(&mut conn, SUNITA, "Someone else", "9822099999");

    assert_eq!(again.name, "Sunita Rao");
    assert_eq!(count(&conn, "SELECT COUNT(*) FROM counter_customers"), 1);
    assert_eq!(count(&conn, "SELECT COUNT(*) FROM outbox"), 1);
}

#[test]
fn a_bill_names_the_customer_by_counter_id_until_the_pull_brings_them_back() {
    let mut conn = pulled();
    added(&mut conn, SUNITA, "Sunita Rao", "9822012345");

    let first = billed_to(&mut conn, 810, SUNITA, Value::Null);
    assert_eq!(first["customer"], json!({ "counter_id": id(SUNITA) }));
    assert_eq!(first["buyer"]["name"], "Sunita Rao");
    // The customer's entry goes before the bill's.
    let order: Vec<String> = conn
        .prepare("SELECT kind FROM outbox ORDER BY seq")
        .unwrap()
        .query_map([], |row| row.get(0))
        .unwrap()
        .collect::<Result<_, _>>()
        .unwrap();
    assert_eq!(order, vec!["customer", "sales_invoice"]);

    // The server kept the PC's UUID; the pull brings them back.
    conn.execute(
        "INSERT INTO customers (id, name, registration_type, state_code, phone, sync_generation)
         VALUES (?1, 'Sunita Rao', 'consumer', '27', '+919822012345', 1)",
        [id(SUNITA)],
    )
    .unwrap();
    assert_eq!(found(&conn, "9822012345"), vec!["Sunita Rao"]);
    let later = billed_to(&mut conn, 811, SUNITA, Value::Null);
    assert_eq!(later["customer"], json!({ "party_id": id(SUNITA) }));
}

#[test]
fn one_whose_gstin_the_server_linked_is_found_under_that_customer_but_kept_for_its_bills() {
    let mut conn = pulled();
    added(&mut conn, PATIL, "Patil Stores", NEW_GSTIN);
    conn.execute(
        "INSERT INTO customers (id, name, registration_type, gstin, state_code, sync_generation)
         VALUES (?1, 'Patil Stores Pvt Ltd', 'regular', ?2, '27', 1)",
        [id(950), NEW_GSTIN.to_string()],
    )
    .unwrap();

    assert_eq!(found(&conn, NEW_GSTIN), vec!["Patil Stores Pvt Ltd"]);
    // A held bill naming the PC's customer still finds them.
    assert_eq!(
        customer_by_id(&conn, &id(PATIL))
            .unwrap()
            .map(|one| one.name),
        Some("Patil Stores".into())
    );
}

#[test]
fn a_gstin_customer_without_an_address_has_it_typed_on_the_bill() {
    let mut conn = pulled();
    added(&mut conn, PATIL, "Patil Stores", NEW_GSTIN);
    let mut sold = bill("taxable", cash(11_800));
    sold["party_id"] = json!(id(PATIL));
    let refused = crate::store::bills::save(
        &mut conn,
        &crate::store::bills::SaveInput {
            id: &id(812),
            now_ms: crate::device::lease::parse_iso("2026-12-26T04:30:00Z").unwrap(),
            issued_at: NOW,
            clock: crate::store::bills::Clock::Ok,
            cashier_membership_id: CASHIER,
            bill: &sold,
        },
    );
    assert!(matches!(
        refused,
        Err(crate::store::bills::SaveError::Refused(
            crate::store::bills::Refusal::AddressNeeded
        ))
    ));

    let entry = billed_to(
        &mut conn,
        811,
        PATIL,
        json!({ "name": null, "address": "Plot 7, MIDC Bhosari, Pune 411026", "delivery_address": null, "state_code": null }),
    );
    assert_eq!(entry["customer"], json!({ "counter_id": id(PATIL) }));
    assert_eq!(entry["buyer_gstin"], NEW_GSTIN);
    assert_eq!(
        entry["buyer"]["address"],
        "Plot 7, MIDC Bhosari, Pune 411026"
    );
}

#[test]
fn a_revoke_keeps_only_the_customers_the_server_has_not_acknowledged() {
    let mut conn = pulled();
    added(&mut conn, SUNITA, "Sunita Rao", "9822012345");
    added(&mut conn, PATIL, "Patil Stores", NEW_GSTIN);
    conn.execute(
        "UPDATE outbox SET accepted_at = ?1 WHERE id = ?2",
        [NOW.to_string(), id(SUNITA)],
    )
    .unwrap();

    let wiped = crate::store::pull::wipe(&mut conn).unwrap();
    assert_eq!(wiped.customers, 1);
    let left: Vec<String> = conn
        .prepare("SELECT id FROM counter_customers")
        .unwrap()
        .query_map([], |row| row.get(0))
        .unwrap()
        .collect::<Result<_, _>>()
        .unwrap();
    assert_eq!(left, vec![id(PATIL)]);
    assert_eq!(count(&conn, "SELECT COUNT(*) FROM outbox"), 2);
}

#[test]
fn the_entries_are_the_sample_the_server_reads() {
    let mut conn = pulled();
    added(&mut conn, SUNITA, "Sunita Rao", "9822012345");
    added(&mut conn, PATIL, "Patil Stores", NEW_GSTIN);
    let to_sunita = billed_to(&mut conn, 810, SUNITA, Value::Null);
    let to_patil = billed_to(
        &mut conn,
        811,
        PATIL,
        json!({ "name": null, "address": "Plot 7, MIDC Bhosari, Pune 411026", "delivery_address": null, "state_code": null }),
    );
    let made = json!({
        "customers": [entry(&conn, SUNITA), entry(&conn, PATIL)],
        "bills": [to_sunita, to_patil],
    });
    let fixture: Value = serde_json::from_str(FIXTURE).unwrap();
    for key in ["customers", "bills"] {
        assert_eq!(
            fixture[key],
            made[key],
            "the customer entries changed: update the fixture's \"{key}\" with\n{}",
            serde_json::to_string_pretty(&made[key]).unwrap()
        );
    }
}

#[test]
fn the_check_character_is_the_servers() {
    assert_eq!(check_character("27AAPFU0939F1Z"), Some('V'));
    assert_eq!(check_character("27AABCS1429B1Z"), Some('U'));
    assert_eq!(gstin_refusal(ASHA), Some(Refusal::GstinFormat));
    assert_eq!(gstin_refusal("27AAPFU0939F1ZV"), None);
}
