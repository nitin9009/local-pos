//! The shop the counter bills as (A4-1b; ADR 0038 amendment of 28 Dec
//! 2026): the pull's `shop`, sent in full on every pull's first page. It is
//! the company of the counter's own branch, with what a bill prints, its
//! GSTIN and state, the branch and counter codes, whether HSN codes need 6
//! digits by financial year, and when e-invoicing starts.
//!
//! Kept whole in `meta` and replaced by each first page. A first page
//! without one forgets it, so the counter refuses to bill rather than use
//! an old one; a wipe forgets it too. A malformed one refuses the page,
//! naming the field, never a value.

use rusqlite::Connection;
use serde::{Deserialize, Serialize};
use serde_json::Value;

/// Where it is kept in `meta`.
pub const SHOP: &str = "sync.shop";

/// One financial year's HSN rule: 2026 for 2026-27.
#[derive(Clone, Debug, PartialEq, Eq, Serialize, Deserialize)]
pub struct HsnYear {
    pub financial_year: i32,
    pub required: bool,
}

#[derive(Clone, Debug, PartialEq, Eq, Serialize, Deserialize)]
pub struct Shop {
    pub company_id: String,
    pub name: String,
    pub legal_name: String,
    pub address: String,
    pub signatory: String,
    pub gstin: Option<String>,
    pub state_code: Option<String>,
    pub branch_code: String,
    pub counter_code: Option<String>,
    pub six_digit_hsn: Vec<HsnYear>,
    pub einvoicing_from: Option<String>,
}

/// Why the counter can't bill as this shop, if it can't: no shop pulled
/// yet, no GSTIN (ADR 0035 §9), or no state.
pub fn refusal(shop: Option<&Shop>) -> Option<&'static str> {
    match shop {
        None => Some("no_shop"),
        Some(shop) if shop.gstin.as_deref().is_none_or(|g| g.trim().is_empty()) => Some("no_gstin"),
        Some(shop)
            if shop
                .state_code
                .as_deref()
                .is_none_or(|s| s.trim().is_empty()) =>
        {
            Some("no_state")
        }
        Some(_) => None,
    }
}

/// The page's `shop`, checked: the field that's wrong if it isn't.
pub fn parse(value: &Value) -> Result<Shop, &'static str> {
    let object = value.as_object().ok_or("shop")?;
    for field in [
        "company_id",
        "name",
        "legal_name",
        "address",
        "signatory",
        "branch_code",
    ] {
        if !object.get(field).is_some_and(Value::is_string) {
            return Err(field_name(field));
        }
    }
    let shop: Shop = serde_json::from_value(value.clone()).map_err(|_| "shop")?;
    if !super::pull::is_id(&shop.company_id) {
        return Err("shop.company_id");
    }
    if shop.gstin.as_deref().is_some_and(|g| !is_gstin(g)) {
        return Err("shop.gstin");
    }
    if shop
        .state_code
        .as_deref()
        .is_some_and(|s| s.len() != 2 || !s.bytes().all(|b| b.is_ascii_digit()))
    {
        return Err("shop.state_code");
    }
    if shop.einvoicing_from.as_deref().is_some_and(|d| !is_date(d)) {
        return Err("shop.einvoicing_from");
    }
    Ok(shop)
}

fn field_name(field: &str) -> &'static str {
    match field {
        "company_id" => "shop.company_id",
        "name" => "shop.name",
        "legal_name" => "shop.legal_name",
        "address" => "shop.address",
        "signatory" => "shop.signatory",
        _ => "shop.branch_code",
    }
}

fn is_gstin(text: &str) -> bool {
    text.len() == 15
        && text
            .bytes()
            .all(|b| b.is_ascii_digit() || b.is_ascii_uppercase())
        && text.as_bytes()[..2].iter().all(u8::is_ascii_digit)
}

fn is_date(text: &str) -> bool {
    let bytes = text.as_bytes();
    bytes.len() == 10
        && bytes.iter().enumerate().all(|(i, b)| {
            if i == 4 || i == 7 {
                *b == b'-'
            } else {
                b.is_ascii_digit()
            }
        })
}

/// The shop kept, if any. One kept in an older form reads as none.
pub fn load(conn: &Connection) -> rusqlite::Result<Option<Shop>> {
    Ok(super::pull::meta(conn, SHOP)?.and_then(|text| serde_json::from_str(&text).ok()))
}

/// Whether HSN codes need 6 digits in `financial_year`; None when the
/// shop doesn't say (the bill is then refused until the next pull).
pub fn six_digit_hsn(shop: &Shop, financial_year: i32) -> Option<bool> {
    shop.six_digit_hsn
        .iter()
        .find(|year| year.financial_year == financial_year)
        .map(|year| year.required)
}

#[cfg(test)]
mod tests {
    use super::*;
    use serde_json::json;

    fn page_shop() -> Value {
        json!({
            "company_id": "0194f3a0-0000-7000-8000-0000000000a1",
            "name": "Saanvi Fashions",
            "legal_name": "Saanvi Garments Private Limited",
            "address": "12 FC Road, Pune 411004",
            "signatory": "Ramesh Gupta",
            "gstin": "27AABCU9603R1Z5",
            "state_code": "27",
            "branch_code": "PUN",
            "counter_code": "P1",
            "six_digit_hsn": [
                {"financial_year": 2026, "required": false},
                {"financial_year": 2027, "required": true}
            ],
            "einvoicing_from": null
        })
    }

    #[test]
    fn a_shop_from_the_pull_is_read_with_each_field() {
        let shop = parse(&page_shop()).unwrap();
        assert_eq!(shop.gstin.as_deref(), Some("27AABCU9603R1Z5"));
        assert_eq!(shop.counter_code.as_deref(), Some("P1"));
        assert_eq!(six_digit_hsn(&shop, 2026), Some(false));
        assert_eq!(six_digit_hsn(&shop, 2027), Some(true));
        assert_eq!(six_digit_hsn(&shop, 2028), None);
        assert_eq!(refusal(Some(&shop)), None);
    }

    #[test]
    fn it_refuses_to_bill_without_a_shop_a_gstin_or_a_state() {
        assert_eq!(refusal(None), Some("no_shop"));
        let mut shop = parse(&page_shop()).unwrap();
        shop.state_code = None;
        assert_eq!(refusal(Some(&shop)), Some("no_state"));
        shop.gstin = None;
        assert_eq!(refusal(Some(&shop)), Some("no_gstin"));
        shop.gstin = Some("  ".into());
        assert_eq!(refusal(Some(&shop)), Some("no_gstin"));
    }

    #[test]
    fn a_malformed_shop_names_the_field_never_a_value() {
        let cases: Vec<(&str, Value, &str)> = vec![
            ("not an object", json!("Saanvi"), "shop"),
            (
                "no name",
                json!({"company_id": "0194f3a0-0000-7000-8000-0000000000a1"}),
                "shop.name",
            ),
            (
                "a company that isn't an ID",
                {
                    let mut s = page_shop();
                    s["company_id"] = json!("company-1");
                    s
                },
                "shop.company_id",
            ),
            (
                "a GSTIN that isn't one",
                {
                    let mut s = page_shop();
                    s["gstin"] = json!("27aabcu9603r1z5");
                    s
                },
                "shop.gstin",
            ),
            (
                "a state that isn't two digits",
                {
                    let mut s = page_shop();
                    s["state_code"] = json!("MH");
                    s
                },
                "shop.state_code",
            ),
            (
                "an e-invoicing day that isn't a date",
                {
                    let mut s = page_shop();
                    s["einvoicing_from"] = json!("1 April");
                    s
                },
                "shop.einvoicing_from",
            ),
            (
                "HSN years that aren't a list",
                {
                    let mut s = page_shop();
                    s["six_digit_hsn"] = json!(true);
                    s
                },
                "shop",
            ),
        ];
        for (about, value, field) in cases {
            assert_eq!(parse(&value).unwrap_err(), field, "{about}");
        }
    }
}
