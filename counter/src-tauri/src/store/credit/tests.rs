//! Credit on the recorded pull answers: Asha Traders has a limit of
//! ₹50,000 and owed ₹12,500 when the first page was read; Meena Joshi has
//! no limit.

use rusqlite::Connection;
use serde_json::{json, Value};

use super::*;
use crate::store::bills::tests::{
    bill, cash, count, id, pulled, refusal, saved, shifts_required, ASHA, MEENA,
};
use crate::store::bills::{Clock, Refusal as BillRefusal};
use crate::store::pull;
use crate::store::returns::tests::{refund, try_save as try_return, whole_back, Try};
use crate::store::returns::Refusal as ReturnRefusal;

const DAY: &str = "2026-12-29";
/// When `pulled()` asked for its first page (the recorded pages' time).
const ASKED: &str = "2026-12-26T10:15:00.000Z";

fn credit(amount: i64) -> Value {
    json!([{ "mode": "credit", "amount_paise": amount, "tendered_paise": null }])
}

/// A ₹118 bill to `party`, paid as given.
fn to(party: &str, payments: Value) -> Value {
    let mut bill = bill("taxable", payments);
    bill["party_id"] = json!(party);
    bill
}

fn owed(conn: &Connection, party: &str, paise: i64) {
    conn.execute(
        "UPDATE credit_balances SET balance_paise = ?2 WHERE party_id = ?1",
        rusqlite::params![party, paise],
    )
    .unwrap();
}

fn acknowledge(conn: &Connection, bill_id: &str, at: &str) {
    conn.execute(
        "UPDATE outbox SET accepted_at = ?2 WHERE id = ?1",
        rusqlite::params![bill_id, at],
    )
    .unwrap();
}

fn left(conn: &Connection, party: &str) -> i64 {
    match standing(conn, party).unwrap() {
        Some(Standing::Limited { left_paise, .. }) => left_paise,
        other => panic!("expected a limit, got {other:?}"),
    }
}

/// A customer this PC added and the pull hasn't brought back.
fn added_here(conn: &Connection) -> String {
    let added = id(900);
    conn.execute(
        "INSERT INTO counter_customers (id, name, phone, state_code, registration_type, added_by, added_at)
         VALUES (?1, 'Sunita Rao', '+919822012345', '27', 'consumer', 'x', ?2)",
        rusqlite::params![added, ASKED],
    )
    .unwrap();
    added
}

#[test]
fn the_first_page_s_balance_less_the_limit_is_what_is_left() {
    let conn = pulled();
    assert_eq!(
        standing(&conn, ASHA).unwrap(),
        Some(Standing::Limited {
            limit_paise: 5_000_000,
            balance_paise: 1_250_000,
            unsent_paise: 0,
            left_paise: 3_750_000,
            as_of: "2026-12-28T04:30:00Z".into(),
        })
    );
    assert_eq!(pull::meta(&conn, ASKED_AT).unwrap().as_deref(), Some(ASKED));
    // No limit: no check, as at the web counter.
    assert_eq!(standing(&conn, MEENA).unwrap(), Some(Standing::Open));
    // Added here: none until a limit is pulled (decision 2).
    let added = added_here(&conn);
    assert_eq!(standing(&conn, &added).unwrap(), Some(Standing::NeedsLimit));
    assert_eq!(standing(&conn, &id(999)).unwrap(), None);

    // Owing more than the limit leaves nil, never less.
    owed(&conn, ASHA, 5_100_000);
    assert_eq!(left(&conn, ASHA), 0);
}

#[test]
fn a_limit_with_no_balance_yet_waits_for_a_first_page_that_brings_one() {
    let mut conn = pulled();
    conn.execute("DELETE FROM credit_balances", []).unwrap();
    assert_eq!(standing(&conn, ASHA).unwrap(), Some(Standing::Unknown));

    // A first page with no credit forgets the last one.
    let answers: Value = serde_json::from_str(include_str!(
        "../../../../../server/tests/Fixtures/sync/pull-answers.json"
    ))
    .unwrap();
    let mut first = answers["pages"][0]["answer"].clone();
    first.as_object_mut().unwrap().remove("credit");
    pull::apply(&mut conn, &first, ASKED).unwrap();
    shifts_required(&conn, false);
    assert_eq!(pull::meta(&conn, AS_OF).unwrap(), None);
    assert_eq!(standing(&conn, ASHA).unwrap(), Some(Standing::Unknown));
    assert_eq!(
        refusal(&mut conn, &id(1), DAY, Clock::Ok, &to(ASHA, credit(11_800))),
        BillRefusal::CreditUnknown
    );

    // One that brings it replaces them all.
    let later = answers["pages"][2]["answer"].clone();
    pull::apply_at(
        &mut conn,
        &later,
        "2026-12-31T05:14:00.000Z",
        "2026-12-31T05:16:00.000Z",
    )
    .unwrap();
    assert_eq!(count(&conn, "credit_balances"), 1);
    assert_eq!(left(&conn, ASHA), 5_000_000 - 830_000);
    assert_eq!(
        pull::meta(&conn, ASKED_AT).unwrap().as_deref(),
        Some("2026-12-31T05:14:00.000Z")
    );
}

#[test]
fn a_bill_takes_credit_up_to_what_is_left_and_then_counts_against_it() {
    let mut conn = pulled();
    owed(&conn, ASHA, 4_990_000);
    assert_eq!(left(&conn, ASHA), 10_000);

    assert_eq!(
        refusal(&mut conn, &id(1), DAY, Clock::Ok, &to(ASHA, credit(11_800))),
        BillRefusal::CreditOver {
            limit_paise: 5_000_000,
            left_paise: 10_000,
        }
    );
    let view = BillRefusal::CreditOver {
        limit_paise: 5_000_000,
        left_paise: 10_000,
    }
    .view();
    assert_eq!(
        (view.key, view.limit_paise, view.left_paise),
        ("credit_over", Some(5_000_000), Some(10_000))
    );

    // Split: what is left on credit, the rest in cash.
    let split = json!([
        { "mode": "credit", "amount_paise": 10_000, "tendered_paise": null },
        { "mode": "cash", "amount_paise": 1_800, "tendered_paise": null },
    ]);
    let entry = saved(&mut conn, &id(1), DAY, &to(ASHA, split)).entry;
    assert_eq!(entry["payments"][0]["mode"], "credit");
    assert_eq!(entry["customer"], json!({ "party_id": ASHA }));
    assert_eq!(unsent_paise(&conn, ASHA, ASKED).unwrap(), 10_000);
    assert_eq!(left(&conn, ASHA), 0);
    assert_eq!(
        refusal(&mut conn, &id(2), DAY, Clock::Ok, &to(ASHA, credit(11_800))),
        BillRefusal::CreditOver {
            limit_paise: 5_000_000,
            left_paise: 0,
        }
    );

    // No limit: any amount, no check.
    saved(&mut conn, &id(3), DAY, &to(MEENA, credit(11_800)));
    // Walk-in, or a customer added here: refused.
    assert_eq!(
        refusal(
            &mut conn,
            &id(4),
            DAY,
            Clock::Ok,
            &bill("taxable", credit(11_800))
        ),
        BillRefusal::CreditNoCustomer
    );
    let added = added_here(&conn);
    assert_eq!(
        refusal(
            &mut conn,
            &id(4),
            DAY,
            Clock::Ok,
            &to(&added, credit(11_800))
        ),
        BillRefusal::CreditNeedsLimit
    );
}

#[test]
fn a_bill_the_server_had_before_the_page_was_asked_for_is_in_the_balance() {
    let mut conn = pulled();
    saved(&mut conn, &id(1), DAY, &to(ASHA, credit(11_800)));
    let part = json!([
        { "mode": "credit", "amount_paise": 5_000, "tendered_paise": null },
        { "mode": "upi", "amount_paise": 6_800, "tendered_paise": null },
    ]);
    saved(&mut conn, &id(2), DAY, &to(ASHA, part));
    saved(&mut conn, &id(3), DAY, &to(ASHA, cash(11_800)));
    assert_eq!(unsent_paise(&conn, ASHA, ASKED).unwrap(), 16_800);

    // Acknowledged before the balance's page was asked for: in it.
    acknowledge(&conn, &id(1), "2026-12-26T10:14:59.000Z");
    // Acknowledged after: the balance may not hold it yet.
    acknowledge(&conn, &id(2), "2026-12-26T10:15:00.000Z");
    assert_eq!(unsent_paise(&conn, ASHA, ASKED).unwrap(), 5_000);
    assert_eq!(left(&conn, ASHA), 3_750_000 - 5_000);

    // A later first page holds both.
    let answers: Value = serde_json::from_str(include_str!(
        "../../../../../server/tests/Fixtures/sync/pull-answers.json"
    ))
    .unwrap();
    pull::apply_at(
        &mut conn,
        &answers["pages"][0]["answer"],
        "2026-12-26T10:20:00.000Z",
        "2026-12-26T10:20:01.000Z",
    )
    .unwrap();
    assert_eq!(left(&conn, ASHA), 3_750_000);
}

#[test]
fn a_return_goes_to_the_account_of_the_bill_s_own_customer_within_its_credit() {
    let mut conn = pulled();
    let bill_id = id(500);
    saved(&mut conn, &bill_id, "2026-12-26", &to(ASHA, credit(11_800)));
    let paid_cash = id(501);
    saved(&mut conn, &paid_cash, "2026-12-26", &to(ASHA, cash(11_800)));

    // A bill paid in cash refunds nothing to the account, as at the web
    // counter, unless the cashier may approve beyond.
    let over = whole_back(&paid_cash, true, refund("credit", 11_800));
    match try_return(&mut conn, &id(600), &over, Try::default()) {
        Err(crate::store::returns::SaveError::Refused(refused)) => {
            assert_eq!(refused, ReturnRefusal::OverModeCap("credit".into()));
        }
        other => panic!("expected a refusal, got {other:?}"),
    }

    let back = whole_back(&bill_id, true, refund("credit", 11_800));
    let note = try_return(&mut conn, &id(601), &back, Try::default()).unwrap();
    assert_eq!(note.entry["refunds"][0]["mode"], "credit");
    // The customer is named for the refund panel.
    let found = crate::store::returns::find_local(&conn, &note_bill_number(&conn, &bill_id))
        .unwrap()
        .unwrap();
    assert_eq!(found["customer_name"], "Asha Traders");
    assert_eq!(found["party_id"], ASHA);
    assert_eq!(found["refundable"]["credit"], 0);
}

fn note_bill_number(conn: &Connection, bill_id: &str) -> String {
    conn.query_row("SELECT number FROM bills WHERE id = ?1", [bill_id], |row| {
        row.get(0)
    })
    .unwrap()
}

#[test]
fn a_revoke_wipes_the_balances() {
    let mut conn = pulled();
    let wiped = pull::wipe(&mut conn).unwrap();
    assert_eq!(wiped.balances, 1);
    assert_eq!(count(&conn, "credit_balances"), 0);
    assert_eq!(pull::meta(&conn, AS_OF).unwrap(), None);
    assert_eq!(pull::meta(&conn, ASKED_AT).unwrap(), None);
}
