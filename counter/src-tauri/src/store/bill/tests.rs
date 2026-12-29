//! The billing screen's reads, on the recorded pull answers
//! (`server/tests/Fixtures/sync/pull-answers.json`): the full pull's two
//! pages, as the server sends them.

use rusqlite::Connection;
use serde_json::Value;

use super::*;
use crate::store::migrations::migrate;
use crate::store::{pull, shop};

const ANSWERS: &str = include_str!("../../../../../server/tests/Fixtures/sync/pull-answers.json");
const NOW: &str = "2026-12-28T10:15:00.000Z";

fn id(n: usize) -> String {
    format!("0194f3a0-0000-7000-8000-{n:012}")
}

/// A database holding the recorded full pull.
fn pulled() -> Connection {
    let answers: Value = serde_json::from_str(ANSWERS).unwrap();
    let mut conn = Connection::open_in_memory().unwrap();
    migrate(&mut conn).unwrap();
    for page in answers["pages"].as_array().unwrap().iter().take(2) {
        pull::apply(&mut conn, &page["answer"], NOW).unwrap();
    }
    conn
}

#[test]
fn the_first_page_keeps_the_shop_and_a_wipe_forgets_it() {
    let mut conn = pulled();
    let kept = shop::load(&conn).unwrap().unwrap();
    assert_eq!(kept.name, "Saanvi Fashions");
    assert_eq!(kept.legal_name, "Saanvi Garments Private Limited");
    assert_eq!(kept.gstin.as_deref(), Some("27AABCU9603R1Z5"));
    assert_eq!(kept.state_code.as_deref(), Some("27"));
    assert_eq!(
        (kept.branch_code.as_str(), kept.counter_code.as_deref()),
        ("PUN", Some("P1"))
    );
    assert_eq!(shop::refusal(Some(&kept)), None);

    assert_eq!(crate::store::series::load(&conn).unwrap().len(), 6);

    pull::wipe(&mut conn).unwrap();
    assert_eq!(shop::load(&conn).unwrap(), None);
    assert_eq!(shop::refusal(None), Some("no_shop"));
    assert!(
        crate::store::series::load(&conn).unwrap().is_empty(),
        "the series go with the shop"
    );
}

#[test]
fn a_first_page_without_series_forgets_them_and_malformed_ones_change_nothing() {
    let answers: Value = serde_json::from_str(ANSWERS).unwrap();
    let mut conn = pulled();

    let mut bad = answers["pages"][0]["answer"].clone();
    bad["series"][0]["prefix"] = Value::from("P1 2627/");
    let refused = pull::apply(&mut conn, &bad, NOW).unwrap_err();
    assert_eq!(
        refused.to_string(),
        pull::PullError::Malformed("series.prefix".into()).to_string()
    );
    assert!(
        !refused.to_string().contains("P1 2627"),
        "the value is never named"
    );
    assert_eq!(
        crate::store::series::load(&conn).unwrap().len(),
        6,
        "a refused page changes nothing"
    );

    let mut without = answers["pages"][0]["answer"].clone();
    without.as_object_mut().unwrap().remove("series");
    pull::apply(&mut conn, &without, NOW).unwrap();
    assert!(crate::store::series::load(&conn).unwrap().is_empty());
}

#[test]
fn a_first_page_without_a_shop_forgets_the_old_one_and_a_malformed_one_changes_nothing() {
    let answers: Value = serde_json::from_str(ANSWERS).unwrap();
    let mut conn = pulled();

    let mut bad = answers["pages"][0]["answer"].clone();
    bad["shop"]["state_code"] = Value::from("Maharashtra");
    let refused = pull::apply(&mut conn, &bad, NOW).unwrap_err();
    assert_eq!(
        refused.to_string(),
        pull::PullError::Malformed("shop.state_code".into()).to_string()
    );
    assert!(
        !refused.to_string().contains("Maharashtra"),
        "the value is never named"
    );
    assert!(
        shop::load(&conn).unwrap().is_some(),
        "a refused page changes nothing"
    );

    let mut without = answers["pages"][0]["answer"].clone();
    without.as_object_mut().unwrap().remove("shop");
    pull::apply(&mut conn, &without, NOW).unwrap();
    assert_eq!(shop::load(&conn).unwrap(), None);
}

#[test]
fn a_barcode_or_sku_is_exact_and_names_the_options_and_units() {
    let conn = pulled();

    let rice = lookup(&conn, "8901234567890").unwrap();
    assert!(rice.exact);
    assert_eq!(rice.matches.len(), 1);
    let rice = &rice.matches[0];
    assert_eq!(rice.variant_id, id(12));
    assert_eq!(rice.name, "बासमती चावल (5 kg)");
    assert_eq!(rice.sku.as_deref(), Some("RICE-5KG"));
    assert_eq!(
        rice.unit,
        UnitRow {
            symbol: "kg".into(),
            system_key: Some("kg".into()),
            uqc: "KGS".into(),
            decimals: 3
        }
    );
    assert_eq!((rice.pack_id.as_deref(), rice.packs.len()), (None, 0));

    // A pack's barcode names the pack; its packs are listed with their factor trimmed.
    let dal = lookup(&conn, "8901234500002").unwrap();
    assert!(dal.exact);
    assert_eq!(dal.matches[0].pack_id.as_deref(), Some(id(18).as_str()));
    assert_eq!(
        dal.matches[0].packs,
        vec![MatchPack {
            id: id(18),
            unit: UnitRow {
                symbol: "pc".into(),
                system_key: Some("pcs".into()),
                uqc: "PCS".into(),
                decimals: 0
            },
            factor: "12".into(),
        }]
    );

    let by_sku = lookup(&conn, "krt-m-blu").unwrap();
    assert!(by_sku.exact);
    assert_eq!(by_sku.matches[0].name, "Cotton Kurta (M, Blue)");
}

#[test]
fn a_name_search_is_not_exact_and_nothing_found_is_empty() {
    let conn = pulled();
    let found = lookup(&conn, "toor").unwrap();
    assert!(!found.exact);
    assert_eq!(
        found
            .matches
            .iter()
            .map(|m| m.name.as_str())
            .collect::<Vec<_>>(),
        vec!["Toor Dal"]
    );

    let none = lookup(&conn, "9999999999999").unwrap();
    assert!(!none.exact);
    assert!(none.matches.is_empty());
}

#[test]
fn the_catalogue_carries_each_variant_pack_and_the_customers_list_prices() {
    let conn = pulled();
    let catalogue = catalogue(
        &conn,
        &[id(13), id(12), id(13), id(999)],
        &[id(18)],
        Some(&id(26)),
    )
    .unwrap();

    // Each asked once; one the counter doesn't have is left out.
    assert_eq!(
        catalogue
            .variants
            .iter()
            .map(|v| v.id.clone())
            .collect::<Vec<_>>(),
        vec![id(12), id(13)]
    );
    let rice = &catalogue.variants[0];
    assert_eq!(rice.options, vec!["5 kg".to_string()]);
    assert_eq!(rice.sale_paise, 55_000);
    assert_eq!(rice.item.hsn.as_deref(), Some("1006"));
    assert_eq!(rice.item.tax_kind, "gst");
    assert!(rice.item.prices_include_tax);
    assert_eq!(
        rice.item.versions,
        vec![Version {
            effective_from: "2017-07-01".into(),
            rate: "5.000".into(),
            cess_rate: "0.000".into(),
            slab_threshold_paise: None,
            rate_above: None,
        }]
    );

    assert_eq!(
        catalogue.packs,
        vec![CataloguePack {
            id: id(18),
            item_id: id(10),
            unit: UnitRow {
                symbol: "pc".into(),
                system_key: Some("pcs".into()),
                uqc: "PCS".into(),
                decimals: 0
            },
            factor: "12".into(),
            price_paise: Some(190_000),
            purpose: "sale".into(),
            archived: false,
        }]
    );

    let asha = catalogue.customer.unwrap();
    assert_eq!(
        (
            asha.name.as_str(),
            asha.gstin.as_deref(),
            asha.state_code.as_deref()
        ),
        ("Asha Traders", Some("27AAPFU0939F1ZV"), Some("27"))
    );
    let list = asha.list.unwrap();
    assert_eq!(
        (
            list.id.clone(),
            list.discount_basis_points,
            list.round_to_rupee
        ),
        (id(23), Some(500), true)
    );
    assert_eq!(
        list.fixed.get(&id(13)).and_then(|prices| prices.get("")),
        Some(&15_500)
    );
    assert!(!list.fixed.contains_key(&id(12)));
}

#[test]
fn a_customer_on_no_list_or_not_on_the_counter() {
    let conn = pulled();
    let meena = catalogue(&conn, &[id(13)], &[], Some(&id(27)))
        .unwrap()
        .customer
        .unwrap();
    assert_eq!(meena.list, None);
    // Not a customer: dropped by the pull, so not found.
    assert_eq!(
        catalogue(&conn, &[], &[], Some(&id(28))).unwrap().customer,
        None
    );
}

#[test]
fn customers_are_found_by_phone_or_gstin_only_with_the_phone_masked() {
    let conn = pulled();
    for typed in ["98765 00002", "+91 98765-00002", "098765 00002"] {
        let query = customer_query(typed).unwrap();
        let found = customers(&conn, &query).unwrap();
        assert_eq!(found.len(), 1, "{typed}");
        assert_eq!(found[0].name, "Meena Joshi");
        assert_eq!(found[0].phone.as_deref(), Some("98xxxxxx02"));
    }
    let by_gstin = customers(&conn, &customer_query("27aapfu0939f1zv").unwrap()).unwrap();
    assert_eq!(by_gstin[0].name, "Asha Traders");
    // Whether an address is on file, never the address (A5-1).
    assert!(by_gstin[0].has_address);
    assert!(!customers(&conn, &customer_query("98765 00002").unwrap()).unwrap()[0].has_address);

    // Never by name.
    assert_eq!(customer_query("Meena"), None);
    assert_eq!(customer_query("98765"), None);
}

#[test]
fn phones_normalise_and_mask_as_the_server_does() {
    for (typed, e164) in [
        ("9812345621", Some("+919812345621")),
        ("09812345621", Some("+919812345621")),
        ("919812345621", Some("+919812345621")),
        ("0919812345621", Some("+919812345621")),
        ("+91 (98123) 45621", Some("+919812345621")),
        ("+1 2025550123", None),
        ("0812345621", None),
        ("98123 4562a", None),
        ("98+12345621", None),
        ("", None),
    ] {
        assert_eq!(normalise_phone(typed).as_deref(), e164, "{typed}");
    }
    assert_eq!(mask_phone("+919812345621"), "98xxxxxx21");
    assert_eq!(mask_phone("+911234"), "xxxx");
}

#[test]
fn decimals_trim_and_order_without_floats() {
    assert_eq!(trim_decimal("12.000"), "12");
    assert_eq!(trim_decimal("0.500"), "0.5");
    assert_eq!(trim_decimal("007"), "7");
    assert_eq!(compare_decimal("12", "2.5"), Ordering::Greater);
    assert_eq!(compare_decimal("0.25", "0.3"), Ordering::Less);
    assert_eq!(compare_decimal("1.50", "1.5"), Ordering::Equal);
}
