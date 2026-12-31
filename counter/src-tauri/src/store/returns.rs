//! Returns at the counter app (A7-1a; ADR 0047 §18).
//!
//! **Finding the bill.** A bill this PC saved is found here, by `=` on its
//! number as typed, in capitals and in small letters, each as it is and
//! after this counter's prefix (up to its code and the "/" or "-" after
//! it, as the server finds one) and each of the PC's invoice and bill of
//! supply prefixes (with a number of digits alone padded to the series'
//! width), the newest first. It is
//! shaped as the server's `App\Counter\DeviceReturnBills` shapes a bill, so
//! the screen works the note out the same way (`buildReturn`) whichever
//! found it: each line as it was taxed (from the bill's entry), its name,
//! HSN and unit (from its receipt and the pulled items), what this PC's
//! credit notes already took back of it, and what each mode may still
//! refund. Returns made of it elsewhere are not known here: the server
//! holds a note that takes back more than is left (`return_exceeds_sale`)
//! and never refuses it (decision 4).
//!
//! Another counter's bill is found only online (`Server::return_bill`); the
//! answer is merged with this PC's notes against it that the server hasn't
//! acknowledged yet ([`merge_unsent`]).
//!
//! **Saving the note.** The screen sends the note `buildReturn` worked out;
//! this checks it against the bill as found and the cashier's rights, and
//! numbers, stores and queues it, in one transaction:
//!
//! - the cashier holds `sales.return` here; the note is within their
//!   `max_return_paise`; each refund mode within what the bill took in it,
//!   less earlier refunds, unless they hold `sales.approve`; no credit
//!   (A8);
//! - each line is a line of the bill, once, with no more than is left;
//!   its amounts add up, with a round-off of at most ₹1, to the total, and
//!   the refunds to the total exactly;
//! - whether it reduces GST is the s.34(2) cutoff's answer for the note's
//!   day (`CreditNoteCutoff`, by the shop's annual returns), never against
//!   a bill of supply, and a note that doesn't carries no tax;
//! - the number comes from the counter's credit note series, as a bill's
//!   does (`store::bills`); the entry is ADR 0044's format v1
//!   (`DeviceNoteData`), and the outbox carries it as a `credit_note`;
//! - what its receipt prints (A7-1c) is the note as the screen showed it,
//!   which must be this note's, with the shop's details written in from the
//!   store (`credit_notes.receipt`, printed by `store::prints`).
//!
//! An exchange's note (A7-2a, `store::exchanges`) goes through the same
//! checks, with what it sets against its new bill as its first refund, of
//! mode "exchange", uncapped; its entry carries the new bill, and its row
//! names it (`credit_notes.exchange_bill_id`). A bill found here or online
//! names its customer by ID only (`party_id`), for the new bill.
//!
//! The same UUID saved again gives back the first note. The note's date is
//! the PC's day in India; a day before the last saved bill's or note's, a
//! clock behind or a lease run out refuses it. Nothing here is logged: the
//! caller logs the note's year and running number, never an amount, a
//! line or a buyer.

use std::collections::BTreeMap;

use rusqlite::{params, params_from_iter, Connection, OptionalExtension, TransactionBehavior};
use serde::Serialize;
use serde_json::{json, Map, Value};

use super::bills::{financial_year, india_date, Clock, MAX_RECEIPT_BYTES};
use super::{series, shop};
use crate::print::escpos::SavedNoteReceipt;

/// The document type a credit note is numbered in.
pub const DOC_TYPE: &str = "credit_note";
/// The longest number a cashier may type, as the server (`ReturnBills`).
pub const MAX_TYPED: usize = 32;
pub const MAX_LINES: usize = 1000;
/// A return split more ways than this is refused, as a bill is.
pub const MAX_REFUNDS: usize = 20;
/// The most a note's round-off can be: two roundings of ₹0.50.
pub const MAX_ROUND_OFF_PAISE: i64 = 100;
/// The modes a note is refunded in here: credit (to the customer's
/// account) only for a bill with a customer (A8-2).
const MODES: [&str; 4] = ["cash", "upi", "card", "credit"];
/// The bills a return is against.
const BILL_TYPES: [&str; 2] = ["sales_invoice", "bill_of_supply"];

/// The rights of the cashier signed in, as their session carries them.
pub struct Rights<'a> {
    pub permissions: &'a [String],
    pub limits: &'a Value,
}

impl Rights<'_> {
    fn holds(&self, permission: &str) -> bool {
        self.permissions.iter().any(|held| held == permission)
    }

    pub fn may_return(&self) -> bool {
        self.holds("sales.return")
    }

    /// Whether they may bill: an exchange needs it as well (A7-2a), as
    /// `WebCounterReturns::exchange` does.
    pub fn may_bill(&self) -> bool {
        self.holds("sales.bill")
    }

    /// Whether they may refund a mode beyond its cap, as `sales.approve`
    /// allows at the web counter.
    pub fn may_exceed_caps(&self) -> bool {
        self.holds("sales.approve")
    }

    /// Their return limit; none set is nil.
    pub fn max_return_paise(&self) -> i64 {
        self.limits
            .get("max_return_paise")
            .and_then(Value::as_i64)
            .unwrap_or(0)
    }
}

/// The typed number with its spaces taken out, if it can be one.
pub fn typed_number(typed: &str) -> Option<String> {
    let text: String = typed.chars().filter(|c| !c.is_whitespace()).collect();
    (!text.is_empty()
        && text.len() <= MAX_TYPED
        && text
            .bytes()
            .all(|b| b.is_ascii_alphanumeric() || b == b'/' || b == b'-'))
    .then_some(text)
}

/// The bill this PC saved with the number typed, shaped as the server's,
/// if there is one. `typed` is [`typed_number`]'s.
pub fn find_local(conn: &Connection, typed: &str) -> rusqlite::Result<Option<Value>> {
    let candidates = candidates(conn, typed)?;
    let marks = vec!["?"; candidates.len()].join(", ");
    let id: Option<String> = conn
        .query_row(
            &format!(
                "SELECT id FROM bills WHERE number IN ({marks})
                 ORDER BY document_date DESC, id DESC LIMIT 1"
            ),
            params_from_iter(candidates.iter()),
            |row| row.get(0),
        )
        .optional()?;
    match id {
        Some(id) => local_bill(conn, &id),
        None => Ok(None),
    }
}

/// The numbers to look for: what was typed, in capitals and in small
/// letters, each as it is and after each of the PC's bill prefixes; a
/// number of digits alone is also padded to each series' width.
fn candidates(conn: &Connection, text: &str) -> rusqlite::Result<Vec<String>> {
    let mut forms = vec![
        text.to_string(),
        text.to_ascii_uppercase(),
        text.to_ascii_lowercase(),
    ];
    forms.dedup();
    let mut prefixes: Vec<(String, usize)> = series::load(conn)?
        .into_iter()
        .filter(|s| BILL_TYPES.contains(&s.doc_type.as_str()))
        .map(|s| (s.prefix, s.width as usize))
        .collect();
    let mut kept = conn.prepare(
        "SELECT prefix, width FROM series WHERE doc_type IN ('sales_invoice', 'bill_of_supply')",
    )?;
    for row in kept.query_map([], |row| {
        Ok((row.get::<_, String>(0)?, row.get::<_, i64>(1)?))
    })? {
        let (prefix, width) = row?;
        prefixes.push((prefix, usize::try_from(width).unwrap_or(0)));
    }
    // This counter's own prefix: each series' up to the counter's code and
    // the "/" or "-" after it ("P1/" of "P1/2627/"), as `ReturnBills`.
    let code = shop::load(conn)?.and_then(|shop| shop.counter_code);
    let mut counter_prefixes: Vec<String> = vec![];
    if let Some(code) = code.filter(|c| !c.is_empty()) {
        for (prefix, _) in &prefixes {
            if let Some(at) = prefix.find(code.as_str()) {
                let end = at + code.len();
                if matches!(prefix.as_bytes().get(end), Some(b'/' | b'-')) {
                    counter_prefixes.push(prefix[..=end].to_string());
                }
            }
        }
    }
    let mut found = forms.clone();
    for prefix in &counter_prefixes {
        for form in &forms {
            if !form
                .to_ascii_uppercase()
                .starts_with(&prefix.to_ascii_uppercase())
            {
                found.push(format!("{prefix}{form}"));
            }
        }
    }
    for (prefix, width) in &prefixes {
        for form in &forms {
            if !form
                .to_ascii_uppercase()
                .starts_with(&prefix.to_ascii_uppercase())
            {
                found.push(format!("{prefix}{form}"));
            }
            if form.bytes().all(|b| b.is_ascii_digit()) && form.len() < *width {
                found.push(format!("{prefix}{form:0>width$}"));
            }
        }
    }
    found.sort();
    found.dedup();
    Ok(found)
}

/// A bill this PC saved, by its UUID, shaped as the server's.
pub fn local_bill(conn: &Connection, id: &str) -> rusqlite::Result<Option<Value>> {
    let row: Option<(String, String, String, Option<String>)> = conn
        .query_row(
            "SELECT number, document_date, entry, receipt FROM bills WHERE id = ?1",
            [id],
            |row| Ok((row.get(0)?, row.get(1)?, row.get(2)?, row.get(3)?)),
        )
        .optional()?;
    let Some((number, date, entry, receipt)) = row else {
        return Ok(None);
    };
    let entry: Value = serde_json::from_str(&entry).unwrap_or(Value::Null);
    let receipt: Value = receipt
        .and_then(|text| serde_json::from_str(&text).ok())
        .unwrap_or(Value::Null);
    let shop = shop::load(conn)?;
    let empty = vec![];
    let entry_lines = entry["lines"].as_array().unwrap_or(&empty);
    let printed = receipt["bill"]["lines"].as_array().unwrap_or(&empty);
    let includes_tax = entry["prices_include_tax"].as_bool().unwrap_or(false);

    let mut kinds = Vec::with_capacity(entry_lines.len());
    let mut lines = Vec::with_capacity(entry_lines.len());
    for (index, line) in entry_lines.iter().enumerate() {
        let shown = printed.get(index).unwrap_or(&Value::Null);
        let variant = line["variant_id"].as_str().unwrap_or_default();
        let (item_id, unit_id) = item_and_unit(conn, variant, line["pack_id"].as_str())?;
        let unit = match &unit_id {
            Some(unit) => unit_shown(conn, unit)?,
            None => UnitShown::default(),
        };
        let kind = line["tax_kind"].as_str().unwrap_or("taxable");
        kinds.push(kind.to_string());
        let sold = line["quantity"].as_str().unwrap_or("0");
        lines.push(json!({
            "line_no": index + 1,
            "item_id": item_id,
            "variant_id": line["variant_id"],
            "name": shown["name"].as_str().unwrap_or_default(),
            "hsn_code": shown["hsn"],
            "unit_id": unit_id,
            "unit_symbol": unit.symbol,
            "unit_system_key": unit.system_key,
            "unit_decimals": unit.decimals,
            "uqc_code": shown["uqc"].as_str().filter(|u| !u.is_empty()),
            "unit_price_paise": line["unit_price_paise"],
            "tax_kind": kind,
            "tax_rate": line["tax_rate"],
            "cess_rate": line["cess_rate"],
            "prices_include_tax": includes_tax,
            "sold": shown_quantity(milli(sold).unwrap_or(0)),
            "returned": "0",
            "left": shown_quantity(milli(sold).unwrap_or(0)),
            "gross_paise": line["gross_paise"],
            "line_discount_paise": line["line_discount_paise"],
            "bill_discount_paise": line["bill_discount_paise"],
            "taxable_paise": line["taxable_paise"],
            "cgst_paise": line["cgst_paise"],
            "sgst_paise": line["sgst_paise"],
            "igst_paise": line["igst_paise"],
            "cess_paise": line["cess_paise"],
            "total_paise": line["total_paise"],
        }));
    }

    let ends_on = format!("{}-03-31", financial_year(&date) + 1);
    let filed = shop
        .as_ref()
        .and_then(|shop| shop::annual_return_filed_on(shop, &ends_on));
    let mut refundable = Map::new();
    for payment in entry["payments"].as_array().unwrap_or(&empty) {
        if let (Some(mode), Some(amount)) =
            (payment["mode"].as_str(), payment["amount_paise"].as_i64())
        {
            let before = refundable.get(mode).and_then(Value::as_i64).unwrap_or(0);
            refundable.insert(mode.to_string(), json!(before + amount));
        }
    }

    let mut bill = json!({
        "id": id,
        "number": number,
        "date": date,
        "document_kind": document_kind(&kinds),
        "place_of_supply": entry["place_of_supply"],
        "inter_state": entry["inter_state"],
        "prices_include_tax": includes_tax,
        "rounding": entry["rounding"],
        "total_paise": entry["total_paise"],
        "year": { "ends_on": ends_on, "annual_return_filed_on": filed },
        "buyer": buyer(&entry),
        // The customer billed, by ID only, for an exchange's new bill (A7-2a):
        // a pulled customer, or one this PC added (A8-1).
        "party_id": entry["customer"]["party_id"]
            .as_str()
            .or_else(|| entry["customer"]["counter_id"].as_str())
            .filter(|id| super::pull::is_id(id)),
        "lines": lines,
        "earlier": { "credited_paise": 0, "refunded_paise": 0 },
        "refundable": refundable,
        "source": "local",
    });
    bill["customer_name"] = json!(customer_name(conn, bill["party_id"].as_str())?);
    let notes = notes_against(conn, id, false)?;
    apply_notes(&mut bill, &notes);
    Ok(Some(bill))
}

/// The bill as the server found it (`GET /api/v1/counter/return-bill`),
/// with this PC's notes against it that the server hasn't acknowledged
/// taken off, and each line's unit (symbol, key and decimals) from the
/// pulled units.
pub fn merge_unsent(conn: &Connection, mut bill: Value) -> rusqlite::Result<Value> {
    let id = bill["id"].as_str().unwrap_or_default().to_string();
    if let Some(lines) = bill["lines"].as_array_mut() {
        for line in lines {
            let unit = match line["unit_id"].as_str() {
                Some(unit) => unit_shown(conn, unit)?,
                None => UnitShown::default(),
            };
            line["unit_symbol"] = json!(unit.symbol);
            line["unit_system_key"] = json!(unit.system_key);
            line["unit_decimals"] = json!(unit.decimals);
        }
    }
    bill["source"] = json!("server");
    let name = customer_name(conn, bill["party_id"].as_str())?;
    bill["customer_name"] = json!(name);
    let notes = notes_against(conn, &id, true)?;
    apply_notes(&mut bill, &notes);
    Ok(bill)
}

/// The bill's customer's name, as this PC has them (pulled or added here),
/// for a refund to their account (A8-2): the server's bill names them by ID
/// only.
fn customer_name(conn: &Connection, party_id: Option<&str>) -> rusqlite::Result<Option<String>> {
    let Some(id) = party_id else {
        return Ok(None);
    };
    conn.query_row(
        "SELECT name FROM customers_all WHERE id = ?1",
        [id],
        |row| row.get(0),
    )
    .optional()
}

/// The entries of this PC's notes against `bill_id`; with `unsent`, only
/// those the server hasn't acknowledged.
fn notes_against(conn: &Connection, bill_id: &str, unsent: bool) -> rusqlite::Result<Vec<Value>> {
    let sql = if unsent {
        "SELECT c.entry FROM credit_notes c JOIN outbox o ON o.seq = c.outbox_seq
         WHERE c.bill_id = ?1 AND o.accepted_at IS NULL"
    } else {
        "SELECT entry FROM credit_notes WHERE bill_id = ?1"
    };
    let mut statement = conn.prepare(sql)?;
    let rows = statement.query_map([bill_id], |row| row.get::<_, String>(0))?;
    let mut notes = vec![];
    for row in rows {
        notes.push(serde_json::from_str(&row?).unwrap_or(Value::Null));
    }
    Ok(notes)
}

/// Takes what `notes` took back off the bill: each line's quantity, what
/// they credited and refunded, and each mode's refunds.
fn apply_notes(bill: &mut Value, notes: &[Value]) {
    let mut back: BTreeMap<i64, i64> = BTreeMap::new();
    let mut credited = 0;
    let mut refunded = 0;
    let mut by_mode: BTreeMap<String, i64> = BTreeMap::new();
    for note in notes {
        for line in note["lines"].as_array().into_iter().flatten() {
            let no = line["invoice_line_no"].as_i64().unwrap_or(0);
            *back.entry(no).or_default() += line["quantity"].as_str().and_then(milli).unwrap_or(0);
            credited += line["total_paise"].as_i64().unwrap_or(0);
        }
        refunded += note["total_paise"].as_i64().unwrap_or(0);
        for refund in note["refunds"].as_array().into_iter().flatten() {
            if let Some(mode) = refund["mode"].as_str() {
                *by_mode.entry(mode.to_string()).or_default() +=
                    refund["amount_paise"].as_i64().unwrap_or(0);
            }
        }
    }
    if let Some(lines) = bill["lines"].as_array_mut() {
        for line in lines {
            let no = line["line_no"].as_i64().unwrap_or(0);
            let sold = line["sold"].as_str().and_then(milli).unwrap_or(0);
            let returned = line["returned"].as_str().and_then(milli).unwrap_or(0)
                + back.get(&no).copied().unwrap_or(0);
            line["returned"] = json!(shown_quantity(returned));
            line["left"] = json!(shown_quantity((sold - returned).max(0)));
        }
    }
    let earlier = &mut bill["earlier"];
    earlier["credited_paise"] = json!(earlier["credited_paise"].as_i64().unwrap_or(0) + credited);
    earlier["refunded_paise"] = json!(earlier["refunded_paise"].as_i64().unwrap_or(0) + refunded);
    if let Some(refundable) = bill["refundable"].as_object_mut() {
        for (mode, amount) in by_mode {
            if let Some(left) = refundable.get_mut(&mode) {
                *left = json!((left.as_i64().unwrap_or(0) - amount).max(0));
            }
        }
    }
}

/// A pulled variant's item, and the unit its line was sold in: the pack's,
/// else the item's base unit.
fn item_and_unit(
    conn: &Connection,
    variant: &str,
    pack: Option<&str>,
) -> rusqlite::Result<(Option<String>, Option<String>)> {
    let item: Option<(String, Option<String>)> = conn
        .query_row(
            "SELECT i.id, i.base_unit_id FROM item_variants v JOIN items i ON i.id = v.item_id
             WHERE v.id = ?1",
            [variant],
            |row| Ok((row.get(0)?, row.get(1)?)),
        )
        .optional()?;
    let Some((item, base)) = item else {
        return Ok((None, None));
    };
    let pack_unit: Option<Option<String>> = match pack {
        Some(pack) => conn
            .query_row(
                "SELECT unit_id FROM item_packs WHERE id = ?1",
                [pack],
                |row| row.get(0),
            )
            .optional()?,
        None => None,
    };
    Ok((Some(item), pack_unit.flatten().or(base)))
}

/// How a line's unit shows on the return screen: its symbol, its built-in
/// key (for the symbol in the reader's language) and how many decimals a
/// quantity in it may have.
#[derive(Default)]
struct UnitShown {
    symbol: Option<String>,
    system_key: Option<String>,
    decimals: i64,
}

fn unit_shown(conn: &Connection, unit: &str) -> rusqlite::Result<UnitShown> {
    Ok(conn
        .query_row(
            "SELECT symbol, system_key, decimals FROM units WHERE id = ?1",
            [unit],
            |row| {
                Ok(UnitShown {
                    symbol: row.get(0)?,
                    system_key: row.get(1)?,
                    decimals: row.get::<_, Option<i64>>(2)?.unwrap_or(0),
                })
            },
        )
        .optional()?
        .unwrap_or_default())
}

/// The buyer by name; their GSTIN, address and state only with a GSTIN.
fn buyer(entry: &Value) -> Value {
    let gstin = entry["buyer_gstin"]
        .as_str()
        .filter(|g| !g.trim().is_empty());
    let name = entry["buyer"]["name"].as_str();
    if gstin.is_none() && name.is_none() {
        return Value::Null;
    }
    json!({
        "name": name.unwrap_or_default(),
        "gstin": gstin,
        "address": if gstin.is_some() { entry["buyer"]["address"].clone() } else { Value::Null },
        "state_code": if gstin.is_some() { entry["buyer"]["state_code"].clone() } else { Value::Null },
    })
}

/// The document a bill is (`DocumentKind::of`).
pub fn document_kind(kinds: &[String]) -> &'static str {
    let taxed = kinds.iter().any(|kind| kind == "taxable");
    let not_taxed = kinds.iter().any(|kind| kind != "taxable");
    match (taxed, not_taxed) {
        (true, true) => "invoice_cum_bill_of_supply",
        (true, false) => "tax_invoice",
        _ => "bill_of_supply",
    }
}

/// The last day a note on a bill of the year ending `ends_on` reduces GST:
/// 30 November after the year, or the annual return's date if earlier
/// (`CreditNoteCutoff`).
pub fn last_reducing_day(ends_on: &str, filed: Option<&str>) -> String {
    let november = format!("{}-11-30", ends_on.get(..4).unwrap_or("0000"));
    match filed {
        Some(filed) if filed < november.as_str() => filed.to_string(),
        _ => november,
    }
}

/// Whether a note dated `date` on a bill of `kind` reduces GST.
pub fn reduces_gst(kind: &str, date: &str, ends_on: &str, filed: Option<&str>) -> bool {
    kind != "bill_of_supply" && date <= last_reducing_day(ends_on, filed).as_str()
}

/// "12.5" in thousandths (12500): a decimal of up to 12 digits and 3
/// places, as `Decimal::parse(…, 12, 3)` reads it.
pub fn milli(text: &str) -> Option<i64> {
    let mut parts = text.trim().splitn(2, '.');
    let whole = parts.next()?;
    let fraction = parts.next().unwrap_or("");
    let whole_digits = whole.trim_start_matches('0');
    let fraction = fraction.trim_end_matches('0');
    if whole.is_empty()
        || !whole.bytes().all(|b| b.is_ascii_digit())
        || !fraction.bytes().all(|b| b.is_ascii_digit())
        || whole_digits.len() > 12
        || fraction.len() > 3
        || (text.contains('.') && text.trim().ends_with('.'))
    {
        return None;
    }
    let whole: i64 = if whole_digits.is_empty() {
        0
    } else {
        whole_digits.parse().ok()?
    };
    let fraction: i64 = format!("{fraction:0<3}").parse().ok()?;
    Some(whole * 1000 + fraction)
}

/// Thousandths as a quantity: 12500 is "12.5" (`Quantity::fromMilli`).
pub fn shown_quantity(milli: i64) -> String {
    let fraction = format!("{:03}", milli.rem_euclid(1000));
    let fraction = fraction.trim_end_matches('0');
    let whole = milli.div_euclid(1000);
    if fraction.is_empty() {
        whole.to_string()
    } else {
        format!("{whole}.{fraction}")
    }
}

// --- Saving ----------------------------------------------------------------

pub struct NoteInput<'a> {
    pub id: &'a str,
    /// The PC's clock, in milliseconds since 1970.
    pub now_ms: i64,
    /// The same moment as an ISO stamp, for the entry and the outbox.
    pub issued_at: &'a str,
    pub clock: Clock,
    pub cashier_membership_id: &'a str,
    pub rights: Rights<'a>,
    /// The note as the screen worked it out (`buildReturn`).
    pub note: &'a Value,
    /// Another counter's bill as the server found it, when the note is
    /// against one; a bill this PC saved is read here.
    pub found: Option<&'a Value>,
}

/// A saved note, as the screen shows it.
#[derive(Clone, Debug, PartialEq, Serialize)]
pub struct SavedNote {
    pub id: String,
    pub number: String,
    pub entry: Value,
}

/// Why a note wasn't saved, for the screen to say.
#[derive(Clone, Debug, PartialEq, Eq)]
pub enum Refusal {
    /// The note as sent can't be read: the field, never its value.
    Malformed(&'static str),
    /// No `sales.return` in the session.
    NotAllowed,
    /// The bill isn't this PC's and wasn't found online for this note.
    FindAgain,
    /// The note's day is before its bill's.
    BeforeBill,
    /// A line asks for more than is left of it: its number on the bill.
    MoreThanLeft(i64),
    OverLimit,
    /// To the customer's account, for a bill with no customer.
    CreditNoCustomer,
    RefundsDontAdd,
    /// A refund mode beyond what the bill took in it, less earlier refunds.
    OverModeCap(String),
    /// What it reduces of GST isn't the cutoff's answer now: work it out again.
    WorkOutAgain,
    NoShop,
    NoSeries,
    SeriesFull,
    /// The PC's day is before the last saved bill's or note's.
    DateBehind(String),
    ClockBehind,
    LeaseExpired,
    /// "Bill only in an open shift" is on and no shift is open (A8-3a).
    NoShift,
    /// It is on and another cashier holds the open shift.
    ShiftNotYours,
}

impl Refusal {
    pub fn key(&self) -> &'static str {
        match self {
            Refusal::Malformed(_) => "malformed",
            Refusal::NotAllowed => "not_allowed",
            Refusal::FindAgain => "find_again",
            Refusal::BeforeBill => "before_bill",
            Refusal::MoreThanLeft(_) => "more_than_left",
            Refusal::OverLimit => "over_limit",
            Refusal::CreditNoCustomer => "credit_no_customer",
            Refusal::RefundsDontAdd => "refunds_dont_add",
            Refusal::OverModeCap(_) => "over_mode_cap",
            Refusal::WorkOutAgain => "work_out_again",
            Refusal::NoShop => "no_shop",
            Refusal::NoSeries => "no_series",
            Refusal::SeriesFull => "series_full",
            Refusal::DateBehind(_) => "date_behind",
            Refusal::ClockBehind => "clock_behind",
            Refusal::LeaseExpired => "lease_expired",
            Refusal::NoShift => "no_shift",
            Refusal::ShiftNotYours => "shift_not_yours",
        }
    }

    /// The refusal as the screen reads it: its key, and the field, date,
    /// line or mode it names.
    pub fn view(&self) -> RefusalView {
        RefusalView {
            key: self.key(),
            field: match self {
                Refusal::Malformed(field) => Some(*field),
                _ => None,
            },
            date: match self {
                Refusal::DateBehind(date) => Some(date.clone()),
                _ => None,
            },
            line_no: match self {
                Refusal::MoreThanLeft(line) => Some(*line),
                _ => None,
            },
            mode: match self {
                Refusal::OverModeCap(mode) => Some(mode.clone()),
                _ => None,
            },
        }
    }
}

#[derive(Clone, Debug, PartialEq, Eq, Serialize)]
pub struct RefusalView {
    pub key: &'static str,
    pub field: Option<&'static str>,
    pub date: Option<String>,
    pub line_no: Option<i64>,
    pub mode: Option<String>,
}

#[derive(Debug)]
pub enum SaveError {
    Refused(Refusal),
    Db(rusqlite::Error),
}

impl From<rusqlite::Error> for SaveError {
    fn from(error: rusqlite::Error) -> Self {
        SaveError::Db(error)
    }
}

impl From<Refusal> for SaveError {
    fn from(refusal: Refusal) -> Self {
        SaveError::Refused(refusal)
    }
}

fn malformed(field: &'static str) -> Refusal {
    Refusal::Malformed(field)
}

/// The saved note with this UUID, if any.
pub fn find(conn: &Connection, id: &str) -> rusqlite::Result<Option<SavedNote>> {
    conn.query_row(
        "SELECT id, number, entry FROM credit_notes WHERE id = ?1",
        [id],
        |row| {
            Ok(SavedNote {
                id: row.get(0)?,
                number: row.get(1)?,
                entry: serde_json::from_str(&row.get::<_, String>(2)?).unwrap_or(Value::Null),
            })
        },
    )
    .optional()
}

/// The last day a bill or a note was saved on, if any.
fn last_day(conn: &Connection) -> rusqlite::Result<Option<String>> {
    conn.query_row(
        "SELECT MAX(day) FROM (
             SELECT MAX(document_date) AS day FROM bills
             UNION ALL SELECT MAX(document_date) FROM credit_notes
         )",
        [],
        |row| row.get(0),
    )
}

/// Checks, numbers, stores and queues the note, or says why not.
pub fn save(conn: &mut Connection, input: &NoteInput<'_>) -> Result<SavedNote, SaveError> {
    let tx = conn.transaction_with_behavior(TransactionBehavior::Immediate)?;

    // A retry gives back the note already saved, whatever the clock says now.
    if let Some(saved) = find(&tx, input.id)? {
        return Ok(saved);
    }
    let opened = opening(&tx, input)?;
    let (today, shop) = (&opened.today, &opened.shop);
    let prepared = prepare(&tx, input, today, shop, 0)?;
    let numbered = number(&tx, financial_year(today))?;
    let entry = entry_of(input, &opened, &prepared, &numbered, Value::Null);
    store(&tx, input, &opened, &prepared, &numbered, &entry, None)?;
    tx.commit()?;

    Ok(SavedNote {
        id: input.id.to_string(),
        number: numbered.number,
        entry,
    })
}

/// What every save finds first: the PC's day in India, the shop and the
/// shift it is saved in (A8-3a).
pub(crate) struct Opening {
    pub today: String,
    pub shop: shop::Shop,
    pub shift_id: Option<String>,
}

/// What every save checks first: the UUID, the cashier's right to take a
/// return, the clock, the day against the last saved bill's or note's, the
/// shop and the shift.
pub(crate) fn opening(tx: &Connection, input: &NoteInput<'_>) -> Result<Opening, SaveError> {
    if !super::pull::is_id(input.id) {
        return Err(malformed("id").into());
    }
    if !input.rights.may_return() {
        return Err(Refusal::NotAllowed.into());
    }
    match input.clock {
        Clock::Behind => return Err(Refusal::ClockBehind.into()),
        Clock::Expired => return Err(Refusal::LeaseExpired.into()),
        Clock::Ok => {}
    }
    let today = india_date(input.now_ms);
    if let Some(last) = last_day(tx)? {
        if today < last {
            return Err(Refusal::DateBehind(last).into());
        }
    }
    let shop = match shop::load(tx)? {
        Some(shop) if shop::refusal(Some(&shop)).is_none() => shop,
        _ => return Err(Refusal::NoShop.into()),
    };
    let shift_id = match super::shifts::for_document(tx, input.cashier_membership_id)? {
        Ok(shift) => shift,
        Err(super::shifts::DocRefusal::NoShift) => return Err(Refusal::NoShift.into()),
        Err(super::shifts::DocRefusal::NotHolder) => return Err(Refusal::ShiftNotYours.into()),
    };
    Ok(Opening {
        today,
        shop,
        shift_id,
    })
}

/// A note checked against its bill and the cashier's rights, not yet
/// numbered.
pub(crate) struct Prepared {
    pub bill_id: String,
    /// The bill as found: this PC's, or the server's with this PC's
    /// unacknowledged notes taken off.
    pub bill: Value,
    pub checked: Checked,
    pub refunds: Vec<Value>,
    pub receipt: String,
}

/// Checks the note against its bill (found here, or online as `found`),
/// the s.34(2) cutoff for `today` and the cashier's rights. `exchange_paise`
/// is what an exchange's note sets against its new bill (A7-2a), recorded
/// as its first refund, of mode "exchange"; nil for any other note.
pub(crate) fn prepare(
    tx: &Connection,
    input: &NoteInput<'_>,
    today: &str,
    shop: &shop::Shop,
    exchange_paise: i64,
) -> Result<Prepared, SaveError> {
    let note = input.note.as_object().ok_or(malformed("note"))?;
    let bill_id = note
        .get("bill_id")
        .and_then(Value::as_str)
        .filter(|id| super::pull::is_id(id))
        .ok_or(malformed("bill_id"))?
        .to_ascii_lowercase();
    let bill = match local_bill(tx, &bill_id)? {
        Some(bill) => bill,
        None => match input.found {
            Some(found)
                if found["id"].as_str().map(str::to_ascii_lowercase).as_deref()
                    == Some(bill_id.as_str()) =>
            {
                merge_unsent(tx, found.clone())?
            }
            _ => return Err(Refusal::FindAgain.into()),
        },
    };
    let bill_date = bill["date"].as_str().unwrap_or_default();
    if today < bill_date {
        return Err(Refusal::BeforeBill.into());
    }

    let checked = check(note, &bill)?;
    let kind = bill["document_kind"].as_str().unwrap_or("tax_invoice");
    let reduces = reduces_gst(
        kind,
        today,
        bill["year"]["ends_on"].as_str().unwrap_or_default(),
        bill["year"]["annual_return_filed_on"].as_str(),
    );
    if checked.gst_reduced != reduces {
        return Err(Refusal::WorkOutAgain.into());
    }
    if !reduces && checked.tax_paise != 0 {
        return Err(malformed("lines.amounts").into());
    }
    if checked.total_paise > input.rights.max_return_paise() {
        return Err(Refusal::OverLimit.into());
    }
    let refunds = check_refunds(
        note,
        checked.total_paise,
        &bill,
        &input.rights,
        exchange_paise,
    )?;
    let receipt = receipt_of(note, &checked, &bill, shop)?;
    Ok(Prepared {
        bill_id,
        bill,
        checked,
        refunds,
        receipt,
    })
}

/// The note's number in the counter's credit note series, or why it has
/// none.
pub(crate) fn number(conn: &Connection, year: i32) -> Result<series::Numbered, SaveError> {
    match series::next(conn, DOC_TYPE, year)? {
        Ok(numbered) => Ok(numbered),
        Err(series::NotNumbered::NoSeries) => Err(Refusal::NoSeries.into()),
        Err(series::NotNumbered::Full) => Err(Refusal::SeriesFull.into()),
    }
}

/// The note's entry (ADR 0044 format v1, `DeviceNoteData`), carrying an
/// exchange's new bill as `exchange` (null for any other note).
pub(crate) fn entry_of(
    input: &NoteInput<'_>,
    opened: &Opening,
    prepared: &Prepared,
    numbered: &series::Numbered,
    exchange: Value,
) -> Value {
    let (today, shop) = (&opened.today, &opened.shop);
    json!({
        "v": super::bills::ENTRY_VERSION,
        "id": input.id,
        "number": numbered.number,
        "prefix": numbered.prefix,
        "running_number": numbered.running_number,
        "date": today,
        "invoice_id": prepared.bill_id,
        "issued_at": input.issued_at,
        "cashier_membership_id": input.cashier_membership_id,
        "shift_id": opened.shift_id,
        "gst_reduced": prepared.checked.gst_reduced,
        "lines": prepared.checked.lines,
        "round_off_paise": prepared.checked.round_off_paise,
        "total_paise": prepared.checked.total_paise,
        "refunds": prepared.refunds,
        "shop": {
            "name": shop.name,
            "legal_name": shop.legal_name,
            "address": shop.address,
            "signatory": shop.signatory,
        },
        "exchange": exchange,
    })
}

/// Queues the note's entry, stores its row and takes its number, in the
/// caller's transaction. Gives back the entry's place in the outbox.
pub(crate) fn store(
    tx: &Connection,
    input: &NoteInput<'_>,
    opened: &Opening,
    prepared: &Prepared,
    numbered: &series::Numbered,
    entry: &Value,
    exchange_bill_id: Option<&str>,
) -> rusqlite::Result<i64> {
    let text = entry.to_string();
    // The entry belongs to the device signed up now (store::outbox).
    tx.execute(
        &format!(
            "INSERT INTO outbox (id, kind, at, data, device_id)
             VALUES (?1, ?2, ?3, ?4, {})",
            crate::store::outbox::CURRENT_DEVICE
        ),
        params![input.id, DOC_TYPE, input.issued_at, text],
    )?;
    let outbox_seq = tx.last_insert_rowid();
    tx.execute(
        "INSERT INTO credit_notes (id, bill_id, bill_number, financial_year, number, prefix,
                                   running_number, document_date, issued_at,
                                   cashier_membership_id, line_count, total_paise, entry, bill,
                                   outbox_seq, receipt, exchange_bill_id, shift_id)
         VALUES (?1, ?2, ?3, ?4, ?5, ?6, ?7, ?8, ?9, ?10, ?11, ?12, ?13, ?14, ?15, ?16, ?17, ?18)",
        params![
            input.id,
            prepared.bill_id,
            prepared.bill["number"].as_str().unwrap_or_default(),
            numbered.financial_year,
            numbered.number,
            numbered.prefix,
            numbered.running_number,
            opened.today,
            input.issued_at,
            input.cashier_membership_id,
            prepared.checked.lines.len() as i64,
            prepared.checked.total_paise,
            text,
            prepared.bill.to_string(),
            outbox_seq,
            prepared.receipt,
            exchange_bill_id,
            opened.shift_id,
        ],
    )?;
    series::take(tx, numbered)?;
    Ok(outbox_seq)
}

/// What the note's receipt prints (A7-1c): the note as the screen showed
/// it, which must be this note (against this bill, with its line count,
/// total and whether it reduces GST), with the shop's name, legal name,
/// GSTIN, address, state, signatory and counter code written in from the
/// store, so the printed shop is the entry's.
fn receipt_of(
    note: &Map<String, Value>,
    checked: &Checked,
    bill: &Value,
    shop: &shop::Shop,
) -> Result<String, Refusal> {
    let sent = note.get("receipt").ok_or(malformed("receipt"))?;
    let mut saved: SavedNoteReceipt =
        serde_json::from_value(sent.clone()).map_err(|_| malformed("receipt"))?;
    if saved.note.lines.len() != checked.lines.len()
        || saved.note.totals.total_paise != checked.total_paise
        || saved.note.gst_reduced != checked.gst_reduced
        || Some(saved.note.original.number.as_str()) != bill["number"].as_str()
    {
        return Err(malformed("receipt"));
    }
    let supplier = &mut saved.note.supplier;
    supplier.name = shop.name.clone();
    supplier.legal_name = if shop.legal_name.trim().is_empty() {
        shop.name.clone()
    } else {
        shop.legal_name.clone()
    };
    supplier.gstin = shop.gstin.clone();
    supplier.address = shop.address.clone();
    if let Some(code) = &shop.state_code {
        supplier.state.code = code.clone();
    }
    saved.note.signatory = shop.signatory.clone();
    saved.counter = shop.counter_code.clone();
    let text = serde_json::to_string(&saved).map_err(|_| malformed("receipt"))?;
    if text.len() > MAX_RECEIPT_BYTES {
        return Err(malformed("receipt"));
    }
    Ok(text)
}

/// The note's lines and figures, checked against the bill.
pub(crate) struct Checked {
    pub lines: Vec<Value>,
    pub gst_reduced: bool,
    pub tax_paise: i64,
    pub round_off_paise: i64,
    pub total_paise: i64,
}

const AMOUNTS: [&str; 9] = [
    "gross_paise",
    "line_discount_paise",
    "bill_discount_paise",
    "taxable_paise",
    "cgst_paise",
    "sgst_paise",
    "igst_paise",
    "cess_paise",
    "total_paise",
];

fn check(note: &Map<String, Value>, bill: &Value) -> Result<Checked, Refusal> {
    let lines = note
        .get("lines")
        .and_then(Value::as_array)
        .filter(|lines| !lines.is_empty() && lines.len() <= MAX_LINES)
        .ok_or(malformed("lines"))?;
    let empty = vec![];
    let bill_lines = bill["lines"].as_array().unwrap_or(&empty);
    let mut seen = std::collections::BTreeSet::new();
    let mut kept = Vec::with_capacity(lines.len());
    let mut lines_total = 0i64;
    let mut tax = 0i64;
    for line in lines {
        let line = line.as_object().ok_or(malformed("lines"))?;
        let no = line
            .get("invoice_line_no")
            .and_then(Value::as_i64)
            .ok_or(malformed("lines.invoice_line_no"))?;
        let of_bill = bill_lines
            .iter()
            .find(|bill_line| bill_line["line_no"].as_i64() == Some(no))
            .ok_or(malformed("lines.invoice_line_no"))?;
        if !seen.insert(no) {
            return Err(malformed("lines.invoice_line_no"));
        }
        let quantity = line
            .get("quantity")
            .and_then(Value::as_str)
            .and_then(milli)
            .filter(|q| *q > 0)
            .ok_or(malformed("lines.quantity"))?;
        let left = of_bill["left"].as_str().and_then(milli).unwrap_or(0);
        if quantity > left {
            return Err(Refusal::MoreThanLeft(no));
        }
        let mut amounts = Map::new();
        for key in AMOUNTS {
            let value = line
                .get(key)
                .and_then(Value::as_i64)
                .filter(|v| *v >= 0)
                .ok_or(malformed("lines.amounts"))?;
            amounts.insert(key.into(), json!(value));
        }
        let amount = |key: &str| amounts[key].as_i64().unwrap_or(0);
        tax += amount("cgst_paise")
            + amount("sgst_paise")
            + amount("igst_paise")
            + amount("cess_paise");
        lines_total += amount("total_paise");
        let mut entry_line = Map::new();
        entry_line.insert("invoice_line_no".into(), json!(no));
        entry_line.insert("quantity".into(), json!(shown_quantity(quantity)));
        entry_line.extend(amounts);
        kept.push(Value::Object(entry_line));
    }
    let gst_reduced = note
        .get("gst_reduced")
        .and_then(Value::as_bool)
        .ok_or(malformed("gst_reduced"))?;
    let round_off = note
        .get("round_off_paise")
        .and_then(Value::as_i64)
        .filter(|r| r.abs() <= MAX_ROUND_OFF_PAISE)
        .ok_or(malformed("round_off_paise"))?;
    let total = note
        .get("total_paise")
        .and_then(Value::as_i64)
        .filter(|t| *t >= 0 && *t == lines_total + round_off)
        .ok_or(malformed("total_paise"))?;
    Ok(Checked {
        lines: kept,
        gst_reduced,
        tax_paise: tax,
        round_off_paise: round_off,
        total_paise: total,
    })
}

/// The refunds: cash, UPI and card, adding up to the note exactly, each
/// mode within what is left of it unless the cashier may go beyond. An
/// exchange's note sets `exchange_paise` against its new bill first (A7-2a),
/// uncapped, as `SalesReturns::refundProblem` does; the refunds sent are
/// the rest, if any.
fn check_refunds(
    note: &Map<String, Value>,
    total: i64,
    bill: &Value,
    rights: &Rights<'_>,
    exchange_paise: i64,
) -> Result<Vec<Value>, Refusal> {
    let refunds = note
        .get("refunds")
        .and_then(Value::as_array)
        .filter(|r| r.len() + usize::from(exchange_paise > 0) <= MAX_REFUNDS)
        .ok_or(malformed("refunds"))?;
    let mut by_mode: BTreeMap<&str, i64> = BTreeMap::new();
    let mut paid = exchange_paise;
    let mut kept = Vec::with_capacity(refunds.len() + 1);
    if exchange_paise > 0 {
        kept.push(json!({ "mode": "exchange", "amount_paise": exchange_paise }));
    }
    for refund in refunds {
        let mode = refund["mode"].as_str().ok_or(malformed("refunds.mode"))?;
        let mode = MODES
            .iter()
            .find(|known| **known == mode)
            .copied()
            .ok_or(malformed("refunds.mode"))?;
        // Credit goes back only to the bill's own customer, as
        // `SalesReturns` allows.
        if mode == "credit" && bill["party_id"].as_str().is_none() {
            return Err(Refusal::CreditNoCustomer);
        }
        let amount = refund["amount_paise"]
            .as_i64()
            .filter(|a| *a > 0)
            .ok_or(malformed("refunds.amount_paise"))?;
        *by_mode.entry(mode).or_default() += amount;
        paid += amount;
        kept.push(json!({ "mode": mode, "amount_paise": amount }));
    }
    if paid != total {
        return Err(Refusal::RefundsDontAdd);
    }
    if !rights.may_exceed_caps() {
        for (mode, amount) in by_mode {
            if amount > bill["refundable"][mode].as_i64().unwrap_or(0) {
                return Err(Refusal::OverModeCap(mode.to_string()));
            }
        }
    }
    Ok(kept)
}

#[cfg(test)]
pub(crate) mod tests;
