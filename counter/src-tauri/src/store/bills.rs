//! Saving a bill (A5-1; ADR 0047 amendment "saving a bill").
//!
//! The screen works the bill out with `buildBill` and sends it with its
//! payments; this checks its shape and money, numbers it and stores it, in
//! one transaction:
//!
//! - **the number** comes from the counter's own series for the bill's
//!   document type and financial year: one above the higher of the PC's
//!   last number (`series`) and the server's (`store::series`, from the
//!   pull), never lower. With no series from the pull for that type and
//!   year, the bill isn't saved, and the screen says which document can't
//!   be numbered and where to fix it;
//! - **the bill** keeps its entry exactly as printed (ADR 0044 format v1),
//!   with who held and recalled it (A4-2) on the PC's row only;
//! - **the outbox entry** carries the same entry, in the device's order,
//!   for A6 to push.
//!
//! The same UUID saved again gives back the first bill: a second F9, or a
//! save retried after a crash, takes no second number. The bill's date is
//! the PC's day in India; a day before the last saved bill's, a clock the
//! lease has caught going back, or a lease run out refuses the save.
//!
//! The bill also keeps what its receipt prints (A5-2, `bills.receipt`): the
//! bill as the screen showed it, with the shop's own details written in
//! from the store, so a reprint prints what was saved. Its entry's `copy`
//! is "original" for a tax invoice or an invoice-cum-bill of supply, whose
//! first print Rule 48 marks so (ADR 0044), and null for a bill of supply.
//!
//! An exchange's new bill (A7-2a, `store::exchanges`) is checked, numbered
//! and stored by the same parts, with what its credit note pays recorded
//! as its first payment, of mode "exchange"; it travels in its note's
//! outbox entry, never one of its own, and names its note
//! (`bills.exchange_note_id`).
//!
//! Nothing here is logged but the document type, year and running number
//! of what was saved (by the caller): never an amount, a line or a customer.

use rusqlite::{params, Connection, OptionalExtension, TransactionBehavior};
use serde::Serialize;
use serde_json::{json, Map, Value};

use super::series;
use super::shop;
use crate::print::escpos::{SavedReceipt, DOCUMENT_KINDS};

/// ADR 0044's entry format.
pub const ENTRY_VERSION: i64 = 1;
pub const MAX_LINES: usize = 1000;
pub const MAX_PAYMENTS: usize = 20;
/// The most a saved receipt may take, as JSON.
pub const MAX_RECEIPT_BYTES: usize = 512 * 1024;
/// Cash of ₹2,00,000 or more on one bill is refused, as at the web counter
/// (`CashReceiptLimit`, Income-tax Act s.269ST).
pub const CASH_LIMIT_PAISE: i64 = 20_000_000;
/// The modes a bill is paid in here: credit within the customer's credit
/// left (store::credit, A8-2).
const MODES: [&str; 4] = ["cash", "upi", "card", "credit"];
const TAX_KINDS: [&str; 4] = ["taxable", "exempt", "nil_rated", "non_gst"];
const ROUNDING: [&str; 3] = ["none", "0.50", "1.00"];
const DAY_MS: i64 = 86_400_000;
/// India Standard Time, which has no summer time: UTC+5:30.
const INDIA_OFFSET_MS: i64 = 19_800_000;

/// What the lease says of the PC's clock (`device::lease`).
#[derive(Clone, Copy, Debug, PartialEq, Eq)]
pub enum Clock {
    Ok,
    /// Behind a time the device has already seen.
    Behind,
    /// The lease ran out without the server.
    Expired,
}

pub struct SaveInput<'a> {
    pub id: &'a str,
    /// The PC's clock, in milliseconds since 1970.
    pub now_ms: i64,
    /// The same moment as an ISO stamp, for the entry and the outbox.
    pub issued_at: &'a str,
    pub clock: Clock,
    pub cashier_membership_id: &'a str,
    /// The bill as the screen built it (`counter/src/billing.tsx`).
    pub bill: &'a Value,
}

/// A saved bill, as the screen shows it.
#[derive(Clone, Debug, PartialEq, Serialize)]
pub struct Saved {
    pub id: String,
    pub doc_type: String,
    pub number: String,
    pub entry: Value,
}

/// Why a bill wasn't saved, for the screen to say.
#[derive(Clone, Debug, PartialEq, Eq)]
pub enum Refusal {
    /// The bill as sent can't be read: the field, never its value.
    Malformed(&'static str),
    /// Credit with no customer chosen, or one not found here.
    CreditNoCustomer,
    /// A customer this PC added: no credit until a limit is pulled.
    CreditNeedsLimit,
    /// A limit with no balance from a pull yet.
    CreditUnknown,
    /// More credit than is left.
    CreditOver {
        limit_paise: i64,
        left_paise: i64,
    },
    PaymentsDontAdd,
    CashLimit,
    NoShop,
    /// A registered buyer with no address on file and none typed.
    AddressNeeded,
    /// No series from the pull for this document type and year.
    NoSeries(&'static str),
    SeriesFull(&'static str),
    /// The PC's day is before the last saved bill's.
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
            Refusal::CreditNoCustomer => "credit_no_customer",
            Refusal::CreditNeedsLimit => "credit_needs_limit",
            Refusal::CreditUnknown => "credit_unknown",
            Refusal::CreditOver { .. } => "credit_over",
            Refusal::PaymentsDontAdd => "payments_dont_add",
            Refusal::CashLimit => "cash_limit",
            Refusal::NoShop => "no_shop",
            Refusal::AddressNeeded => "address_needed",
            Refusal::NoSeries(_) => "no_series",
            Refusal::SeriesFull(_) => "series_full",
            Refusal::DateBehind(_) => "date_behind",
            Refusal::ClockBehind => "clock_behind",
            Refusal::LeaseExpired => "lease_expired",
            Refusal::NoShift => "no_shift",
            Refusal::ShiftNotYours => "shift_not_yours",
        }
    }

    /// The refusal as the screen reads it: its key, and the document type,
    /// field or date it names.
    pub fn view(&self) -> RefusalView {
        let (doc_type, field, date) = match self {
            Refusal::Malformed(field) => (None, Some(*field), None),
            Refusal::NoSeries(doc) | Refusal::SeriesFull(doc) => (Some(*doc), None, None),
            Refusal::DateBehind(date) => (None, None, Some(date.clone())),
            _ => (None, None, None),
        };
        let (limit_paise, left_paise) = match self {
            Refusal::CreditOver {
                limit_paise,
                left_paise,
            } => (Some(*limit_paise), Some(*left_paise)),
            _ => (None, None),
        };
        RefusalView {
            key: self.key(),
            doc_type,
            field,
            date,
            limit_paise,
            left_paise,
        }
    }
}

#[derive(Clone, Debug, PartialEq, Eq, Serialize)]
pub struct RefusalView {
    pub key: &'static str,
    pub doc_type: Option<&'static str>,
    pub field: Option<&'static str>,
    pub date: Option<String>,
    /// For `credit_over`: the customer's limit and what is left of it.
    pub limit_paise: Option<i64>,
    pub left_paise: Option<i64>,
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

/// The shift a document `cashier` saves now belongs to (`store::shifts`),
/// or why it can't be saved.
pub(crate) fn shift_for(conn: &Connection, cashier: &str) -> Result<Option<String>, SaveError> {
    match super::shifts::for_document(conn, cashier)? {
        Ok(shift) => Ok(shift),
        Err(super::shifts::DocRefusal::NoShift) => Err(Refusal::NoShift.into()),
        Err(super::shifts::DocRefusal::NotHolder) => Err(Refusal::ShiftNotYours.into()),
    }
}

/// The day in India at `ms`, as YYYY-MM-DD.
pub fn india_date(ms: i64) -> String {
    let days = (ms + INDIA_OFFSET_MS).div_euclid(DAY_MS);
    // Howard Hinnant's civil_from_days.
    let z = days + 719_468;
    let era = z.div_euclid(146_097);
    let doe = z - era * 146_097;
    let yoe = (doe - doe / 1460 + doe / 36_524 - doe / 146_096) / 365;
    let doy = doe - (365 * yoe + yoe / 4 - yoe / 100);
    let mp = (5 * doy + 2) / 153;
    let day = doy - (153 * mp + 2) / 5 + 1;
    let month = if mp < 10 { mp + 3 } else { mp - 9 };
    let year = yoe + era * 400 + i64::from(month <= 2);
    format!("{year:04}-{month:02}-{day:02}")
}

/// The financial year a YYYY-MM-DD day is in: 2026 for 2026-27.
pub fn financial_year(day: &str) -> i32 {
    let year: i32 = day.get(..4).and_then(|y| y.parse().ok()).unwrap_or(0);
    let month: u32 = day.get(5..7).and_then(|m| m.parse().ok()).unwrap_or(1);
    if month >= 4 {
        year
    } else {
        year - 1
    }
}

/// The document type a bill is numbered in: a taxable line makes it a tax
/// invoice or an invoice-cum-bill of supply, both in the invoice series;
/// none makes it a bill of supply (CGST Rules 46, 46A and 49).
pub fn doc_type_of(tax_kinds: &[&str]) -> &'static str {
    if tax_kinds.contains(&"taxable") {
        "sales_invoice"
    } else {
        "bill_of_supply"
    }
}

/// The saved bill with this UUID, if any.
pub fn find(conn: &Connection, id: &str) -> rusqlite::Result<Option<Saved>> {
    conn.query_row(
        "SELECT id, doc_type, number, entry FROM bills WHERE id = ?1",
        [id],
        |row| {
            Ok(Saved {
                id: row.get(0)?,
                doc_type: row.get(1)?,
                number: row.get(2)?,
                entry: serde_json::from_str(&row.get::<_, String>(3)?).unwrap_or(Value::Null),
            })
        },
    )
    .optional()
}

/// The last saved bill's day, if any.
pub fn last_date(conn: &Connection) -> rusqlite::Result<Option<String>> {
    conn.query_row("SELECT MAX(document_date) FROM bills", [], |row| row.get(0))
}

/// Numbers, stores and queues the bill, or says why not.
pub fn save(conn: &mut Connection, input: &SaveInput<'_>) -> Result<Saved, SaveError> {
    let tx = conn.transaction_with_behavior(TransactionBehavior::Immediate)?;

    // A retry gives back the bill already saved, whatever the clock says now.
    if let Some(saved) = find(&tx, input.id)? {
        return Ok(saved);
    }
    if !super::pull::is_id(input.id) {
        return Err(Refusal::Malformed("id").into());
    }
    match input.clock {
        Clock::Behind => return Err(Refusal::ClockBehind.into()),
        Clock::Expired => return Err(Refusal::LeaseExpired.into()),
        Clock::Ok => {}
    }
    let today = india_date(input.now_ms);
    if let Some(last) = last_date(&tx)? {
        if today < last {
            return Err(Refusal::DateBehind(last).into());
        }
    }
    let shop = shop::load(&tx)?;
    let shop = match shop {
        Some(shop) if shop::refusal(Some(&shop)).is_none() => shop,
        _ => return Err(Refusal::NoShop.into()),
    };
    let shift_id = shift_for(&tx, input.cashier_membership_id)?;

    let checked = check(&tx, input.bill, 0)?;
    let receipt = receipt_of(input.bill, &checked, &shop)?;
    let numbered = number(&tx, checked.doc_type, financial_year(&today))?;
    let entry = entry_of(
        checked.entry.clone(),
        &Stamp {
            id: input.id,
            today: &today,
            issued_at: input.issued_at,
            cashier_membership_id: input.cashier_membership_id,
            shift_id: shift_id.as_deref(),
        },
        &numbered,
        &shop,
    );
    let text = entry.to_string();

    // The entry belongs to the device signed up now (store::outbox).
    tx.execute(
        &format!(
            "INSERT INTO outbox (id, kind, at, data, device_id)
             VALUES (?1, ?2, ?3, ?4, {})",
            crate::store::outbox::CURRENT_DEVICE
        ),
        params![input.id, checked.doc_type, input.issued_at, text],
    )?;
    let outbox_seq = tx.last_insert_rowid();
    insert(
        &tx,
        &Stamp {
            id: input.id,
            today: &today,
            issued_at: input.issued_at,
            cashier_membership_id: input.cashier_membership_id,
            shift_id: shift_id.as_deref(),
        },
        &checked,
        &numbered,
        &Stored {
            entry: &text,
            receipt: &receipt,
            outbox_seq,
            exchange_note_id: None,
        },
    )?;
    tx.commit()?;

    Ok(Saved {
        id: input.id.to_string(),
        doc_type: checked.doc_type.to_string(),
        number: numbered.number,
        entry,
    })
}

/// Who saved a document, and when.
pub(crate) struct Stamp<'a> {
    pub id: &'a str,
    /// The PC's day in India, YYYY-MM-DD.
    pub today: &'a str,
    pub issued_at: &'a str,
    pub cashier_membership_id: &'a str,
    /// The shift it was saved in (A8-3a), if any.
    pub shift_id: Option<&'a str>,
}

/// What a bill's row keeps beside its figures.
pub(crate) struct Stored<'a> {
    pub entry: &'a str,
    pub receipt: &'a str,
    /// The outbox entry it travels in: its own, or its exchange's note's.
    pub outbox_seq: i64,
    /// The credit note of the exchange it is the new bill of (A7-2a).
    pub exchange_note_id: Option<&'a str>,
}

/// The bill's number in its document's series, or why it has none.
pub(crate) fn number(
    conn: &Connection,
    doc_type: &'static str,
    year: i32,
) -> Result<series::Numbered, SaveError> {
    match series::next(conn, doc_type, year)? {
        Ok(numbered) => Ok(numbered),
        Err(series::NotNumbered::NoSeries) => Err(Refusal::NoSeries(doc_type).into()),
        Err(series::NotNumbered::Full) => Err(Refusal::SeriesFull(doc_type).into()),
    }
}

/// The bill's entry (ADR 0044 format v1): its checked fields, with its
/// number, date, cashier and the shop's printed details.
pub(crate) fn entry_of(
    mut entry: Map<String, Value>,
    stamp: &Stamp<'_>,
    numbered: &series::Numbered,
    shop: &shop::Shop,
) -> Value {
    entry.insert("v".into(), json!(ENTRY_VERSION));
    entry.insert("id".into(), json!(stamp.id));
    entry.insert("number".into(), json!(numbered.number));
    entry.insert("prefix".into(), json!(numbered.prefix));
    entry.insert("running_number".into(), json!(numbered.running_number));
    entry.insert("date".into(), json!(stamp.today));
    entry.insert("issued_at".into(), json!(stamp.issued_at));
    entry.insert(
        "cashier_membership_id".into(),
        json!(stamp.cashier_membership_id),
    );
    // Its shift (A8-3a). Rule 48 marks the first print of a tax invoice
    // or invoice-cum-bill of supply "Original for recipient"; a bill of
    // supply carries no marking.
    entry.insert("shift_id".into(), json!(stamp.shift_id));
    entry.insert(
        "copy".into(),
        if numbered.doc_type == "sales_invoice" {
            json!("original")
        } else {
            Value::Null
        },
    );
    entry.insert(
        "shop".into(),
        json!({
            "name": shop.name,
            "legal_name": shop.legal_name,
            "address": shop.address,
            "signatory": shop.signatory,
        }),
    );
    Value::Object(entry)
}

/// Stores the bill's row, with who held and recalled it (A4-2), and takes
/// its number, in the caller's transaction.
pub(crate) fn insert(
    tx: &Connection,
    stamp: &Stamp<'_>,
    checked: &Checked,
    numbered: &series::Numbered,
    stored: &Stored<'_>,
) -> rusqlite::Result<()> {
    let held: Option<HeldRecalled> = tx
        .query_row(
            "SELECT held_by_name, held_at, recalled_by_name, recalled_at FROM open_bill
             WHERE slot = 1 AND bill_id = ?1",
            [stamp.id],
            |row| Ok((row.get(0)?, row.get(1)?, row.get(2)?, row.get(3)?)),
        )
        .optional()?;
    let (held_by, held_at, recalled_by, recalled_at) = held.unwrap_or_default();
    tx.execute(
        "INSERT INTO bills (id, doc_type, financial_year, number, prefix, running_number,
                            document_date, issued_at, cashier_membership_id, line_count,
                            total_paise, entry, held_by_name, held_at, recalled_by_name,
                            recalled_at, outbox_seq, receipt, exchange_note_id, shift_id)
         VALUES (?1, ?2, ?3, ?4, ?5, ?6, ?7, ?8, ?9, ?10, ?11, ?12, ?13, ?14, ?15, ?16, ?17, ?18, ?19, ?20)",
        params![
            stamp.id,
            checked.doc_type,
            numbered.financial_year,
            numbered.number,
            numbered.prefix,
            numbered.running_number,
            stamp.today,
            stamp.issued_at,
            stamp.cashier_membership_id,
            checked.line_count,
            checked.total_paise,
            stored.entry,
            held_by,
            held_at,
            recalled_by,
            recalled_at,
            stored.outbox_seq,
            stored.receipt,
            stored.exchange_note_id,
            stamp.shift_id,
        ],
    )?;
    series::take(tx, numbered)
}

/// What the receipt prints (A5-2): the bill as the screen showed it, which
/// must be this bill (its kind, line count and total), with the shop's
/// name, legal name, GSTIN, address, state, signatory and counter code
/// written in from the store, so the printed shop is the entry's.
pub(crate) fn receipt_of(
    bill: &Value,
    checked: &Checked,
    shop: &shop::Shop,
) -> Result<String, Refusal> {
    let sent = bill.get("receipt").ok_or(malformed("receipt"))?;
    let mut saved: SavedReceipt =
        serde_json::from_value(sent.clone()).map_err(|_| malformed("receipt"))?;
    let kind = saved.bill.document_kind.as_str();
    let supply = checked.doc_type == "bill_of_supply";
    if !DOCUMENT_KINDS.contains(&kind)
        || (kind == "bill_of_supply") != supply
        || saved.bill.lines.len() as i64 != checked.line_count
        || saved.bill.totals.total_paise != checked.total_paise
    {
        return Err(malformed("receipt"));
    }
    saved.header.name = shop.name.clone();
    saved.header.legal_name = if shop.legal_name.trim().is_empty() {
        shop.name.clone()
    } else {
        shop.legal_name.clone()
    };
    saved.header.gstin = shop.gstin.clone();
    saved.header.address = shop.address.clone();
    saved.header.signatory = shop.signatory.clone();
    if let Some(code) = &shop.state_code {
        saved.header.state_code = code.clone();
    }
    saved.counter = shop.counter_code.clone();
    let text = serde_json::to_string(&saved).map_err(|_| malformed("receipt"))?;
    if text.len() > MAX_RECEIPT_BYTES {
        return Err(malformed("receipt"));
    }
    Ok(text)
}

/// Who held the bill and when, who recalled it and when (A4-2).
type HeldRecalled = (
    Option<String>,
    Option<String>,
    Option<String>,
    Option<String>,
);

/// The bill's fields that go into the entry as sent, checked.
pub(crate) struct Checked {
    pub doc_type: &'static str,
    pub line_count: i64,
    pub total_paise: i64,
    /// The customer it bills: a pulled customer's ID or one this PC added
    /// (A8-1), or none.
    pub party_id: Option<String>,
    pub entry: Map<String, Value>,
}

fn malformed(field: &'static str) -> Refusal {
    Refusal::Malformed(field)
}

fn int(object: &Map<String, Value>, key: &str) -> Option<i64> {
    object.get(key).and_then(Value::as_i64)
}

fn paise(object: &Map<String, Value>, key: &str, field: &'static str) -> Result<i64, Refusal> {
    int(object, key)
        .filter(|value| *value >= 0)
        .ok_or(malformed(field))
}

fn text<'v>(object: &'v Map<String, Value>, key: &str, max: usize) -> Option<&'v str> {
    object
        .get(key)
        .and_then(Value::as_str)
        .filter(|value| value.chars().count() <= max)
}

/// "12.5", "1": a decimal above 0, as `Decimal` writes it, within `whole`
/// and `places` digits (`DeviceBillData` reads quantities and factors as
/// 12 and 3).
fn positive_decimal(value: Option<&Value>, whole: usize, places: usize) -> bool {
    decimal(value, whole, places)
        && value
            .and_then(Value::as_str)
            .is_some_and(|text| text.bytes().any(|b| (b'1'..=b'9').contains(&b)))
}

/// A decimal of at most `whole` digits before the point and `places`
/// after it (rates: 3 and 4).
fn decimal(value: Option<&Value>, whole: usize, places: usize) -> bool {
    let Some(text) = value.and_then(Value::as_str) else {
        return false;
    };
    let mut parts = text.splitn(2, '.');
    let digits = parts.next().unwrap_or_default();
    let fraction = parts.next();
    !digits.is_empty()
        && digits.len() <= whole
        && digits.bytes().all(|b| b.is_ascii_digit())
        && fraction.is_none_or(|f| {
            !f.is_empty() && f.len() <= places && f.bytes().all(|b| b.is_ascii_digit())
        })
}

fn optional_id(object: &Map<String, Value>, key: &str) -> Result<Value, ()> {
    match object.get(key) {
        None | Some(Value::Null) => Ok(Value::Null),
        Some(Value::String(id)) if super::pull::is_id(id) => Ok(Value::String(id.clone())),
        _ => Err(()),
    }
}

/// Checks the bill as the screen sent it. `exchange_paise` is what an
/// exchange's credit note pays of it (A7-2a), recorded as its first
/// payment, of mode "exchange"; the payments sent then pay the rest, and
/// may be none when the note pays it all. Nil for any other bill.
pub(crate) fn check(
    conn: &Connection,
    bill: &Value,
    exchange_paise: i64,
) -> Result<Checked, Refusal> {
    let bill = bill.as_object().ok_or(malformed("bill"))?;

    // The lines, with every printed figure.
    let lines = bill
        .get("lines")
        .and_then(Value::as_array)
        .filter(|lines| !lines.is_empty() && lines.len() <= MAX_LINES)
        .ok_or(malformed("lines"))?;
    let mut kinds: Vec<&str> = Vec::with_capacity(lines.len());
    let mut kept_lines: Vec<Value> = Vec::with_capacity(lines.len());
    let mut lines_total: i64 = 0;
    for line in lines {
        let line = line.as_object().ok_or(malformed("lines"))?;
        let variant =
            optional_id(line, "variant_id").map_err(|()| malformed("lines.variant_id"))?;
        if variant.is_null() {
            return Err(malformed("lines.variant_id"));
        }
        let pack = optional_id(line, "pack_id").map_err(|()| malformed("lines.pack_id"))?;
        if !positive_decimal(line.get("quantity"), 12, 3) {
            return Err(malformed("lines.quantity"));
        }
        if !positive_decimal(line.get("factor"), 12, 3) {
            return Err(malformed("lines.factor"));
        }
        let source = text(line, "price_source", 30)
            .filter(|s| !s.is_empty())
            .ok_or(malformed("lines.price_source"))?;
        let kind = line
            .get("tax_kind")
            .and_then(Value::as_str)
            .and_then(|kind| TAX_KINDS.iter().find(|known| **known == kind).copied())
            .ok_or(malformed("lines.tax_kind"))?;
        if !decimal(line.get("tax_rate"), 3, 4) || !decimal(line.get("cess_rate"), 3, 4) {
            return Err(malformed("lines.tax_rate"));
        }
        let discount_bp = match line.get("discount_basis_points") {
            None | Some(Value::Null) => Value::Null,
            Some(value) => match value.as_i64() {
                Some(bp) if (0..=10_000).contains(&bp) => json!(bp),
                _ => return Err(malformed("lines.discount_basis_points")),
            },
        };
        let mut kept = Map::new();
        kept.insert("variant_id".into(), variant);
        kept.insert("pack_id".into(), pack);
        for key in ["quantity", "factor", "tax_rate", "cess_rate"] {
            kept.insert(key.into(), line[key].clone());
        }
        kept.insert("price_source".into(), json!(source));
        kept.insert("tax_kind".into(), json!(kind));
        kept.insert("discount_basis_points".into(), discount_bp);
        for key in [
            "unit_price_paise",
            "gross_paise",
            "line_discount_paise",
            "bill_discount_paise",
            "taxable_paise",
            "cgst_paise",
            "sgst_paise",
            "igst_paise",
            "cess_paise",
            "total_paise",
        ] {
            kept.insert(key.into(), json!(paise(line, key, "lines.amounts")?));
        }
        lines_total += paise(line, "total_paise", "lines.amounts")?;
        kinds.push(kind);
        kept_lines.push(Value::Object(kept));
    }

    // The bill's terms and total: the lines and the round-off make it.
    let place = text(bill, "place_of_supply", 2)
        .filter(|p| p.len() == 2 && p.bytes().all(|b| b.is_ascii_digit()))
        .ok_or(malformed("place_of_supply"))?;
    let inter_state = bill
        .get("inter_state")
        .and_then(Value::as_bool)
        .ok_or(malformed("inter_state"))?;
    let prices_include_tax = bill
        .get("prices_include_tax")
        .and_then(Value::as_bool)
        .ok_or(malformed("prices_include_tax"))?;
    let rounding = bill
        .get("rounding")
        .and_then(Value::as_str)
        .filter(|r| ROUNDING.contains(r))
        .ok_or(malformed("rounding"))?;
    let price_list = optional_id(bill, "price_list_id").map_err(|()| malformed("price_list_id"))?;
    let bill_bp = match bill.get("bill_discount_basis_points") {
        None | Some(Value::Null) => Value::Null,
        Some(value) => match value.as_i64() {
            Some(bp) if (0..=10_000).contains(&bp) => json!(bp),
            _ => return Err(malformed("bill_discount_basis_points")),
        },
    };
    let round_off = int(bill, "round_off_paise").ok_or(malformed("round_off_paise"))?;
    let total = paise(bill, "total_paise", "total_paise")?;
    if lines_total + round_off != total {
        return Err(malformed("total_paise"));
    }

    // The payments: cash, UPI, card and credit, adding up to the total
    // exactly, after what an exchange's note pays.
    let payments = bill
        .get("payments")
        .and_then(Value::as_array)
        .filter(|p| {
            (exchange_paise > 0 || !p.is_empty())
                && p.len() + usize::from(exchange_paise > 0) <= MAX_PAYMENTS
        })
        .ok_or(malformed("payments"))?;
    let mut paid: i64 = exchange_paise;
    let mut cash: i64 = 0;
    let mut credit: i64 = 0;
    let mut kept_payments = Vec::with_capacity(payments.len() + 1);
    if exchange_paise > 0 {
        kept_payments.push(json!({
            "mode": "exchange",
            "amount_paise": exchange_paise,
            "tendered_paise": null,
        }));
    }
    for payment in payments {
        let payment = payment.as_object().ok_or(malformed("payments"))?;
        let mode = payment
            .get("mode")
            .and_then(Value::as_str)
            .ok_or(malformed("payments.mode"))?;
        let mode = MODES
            .iter()
            .find(|known| **known == mode)
            .copied()
            .ok_or(malformed("payments.mode"))?;
        let amount = int(payment, "amount_paise")
            .filter(|a| *a > 0)
            .ok_or(malformed("payments.amount_paise"))?;
        let tendered = match payment.get("tendered_paise") {
            None | Some(Value::Null) => None,
            Some(value) => match value.as_i64() {
                Some(t) if mode == "cash" && t >= amount => Some(t),
                _ => return Err(malformed("payments.tendered_paise")),
            },
        };
        paid += amount;
        if mode == "cash" {
            cash += amount;
        }
        if mode == "credit" {
            credit += amount;
        }
        kept_payments.push(json!({
            "mode": mode,
            "amount_paise": amount,
            "tendered_paise": tendered,
        }));
    }
    if paid != total {
        return Err(Refusal::PaymentsDontAdd);
    }
    if cash >= CASH_LIMIT_PAISE {
        return Err(Refusal::CashLimit);
    }

    // The buyer: a customer by ID, with their GSTIN and address as kept;
    // what was typed (Rule 46(f), or an address not on file). One this PC
    // added and the pull hasn't brought back goes as `counter_id`, for the
    // server's link to it (A8-1); a pulled one as `party_id`.
    let typed = match bill.get("buyer") {
        None | Some(Value::Null) => None,
        Some(Value::Object(buyer)) => Some(buyer),
        Some(_) => return Err(malformed("buyer")),
    };
    let typed_text = |key: &str, max: usize| -> Result<Option<String>, Refusal> {
        match typed.and_then(|b| b.get(key)) {
            None | Some(Value::Null) => Ok(None),
            Some(Value::String(text)) if text.chars().count() <= max => {
                let text = text.trim();
                Ok((!text.is_empty()).then(|| text.to_string()))
            }
            Some(_) => Err(malformed("buyer")),
        }
    };
    let typed_name = typed_text("name", 200)?;
    let typed_address = typed_text("address", 500)?;
    let typed_delivery = typed_text("delivery_address", 500)?;
    let typed_state = typed_text("state_code", 2)?;

    let party = optional_id(bill, "party_id").map_err(|()| malformed("party_id"))?;
    let (customer, buyer_gstin, buyer) = match party.as_str() {
        None => (
            Value::Null,
            Value::Null,
            if typed.is_some() {
                json!({
                    "name": typed_name,
                    "address": typed_address,
                    "delivery_address": typed_delivery,
                    "state_code": typed_state,
                })
            } else {
                Value::Null
            },
        ),
        Some(id) => {
            let found = customer_row(conn, id).map_err(|_| malformed("party_id"))?;
            let row = found.ok_or(malformed("party_id"))?;
            let registered = row.gstin.as_deref().is_some_and(|g| !g.trim().is_empty());
            let address = typed_address.or_else(|| row.address_on_file());
            if registered && address.is_none() {
                return Err(Refusal::AddressNeeded);
            }
            (
                if row.local {
                    json!({ "counter_id": id })
                } else {
                    json!({ "party_id": id })
                },
                if registered {
                    json!(row.gstin)
                } else {
                    Value::Null
                },
                json!({
                    "name": row.name,
                    "address": address,
                    "delivery_address": typed_delivery,
                    "state_code": if registered { row.state_code.clone() } else { typed_state.or(row.state_code.clone()) },
                }),
            )
        }
    };

    // Credit, within what the customer has left here (store::credit).
    match super::credit::check(conn, party.as_str(), credit) {
        Ok(()) => {}
        Err(super::credit::CheckError::Refused(refused)) => {
            return Err(match refused {
                super::credit::Refusal::NoCustomer => Refusal::CreditNoCustomer,
                super::credit::Refusal::NeedsLimit => Refusal::CreditNeedsLimit,
                super::credit::Refusal::Unknown => Refusal::CreditUnknown,
                super::credit::Refusal::Over {
                    limit_paise,
                    left_paise,
                } => Refusal::CreditOver {
                    limit_paise,
                    left_paise,
                },
            })
        }
        Err(super::credit::CheckError::Db(_)) => return Err(malformed("credit")),
    }

    let mut entry = Map::new();
    entry.insert("customer".into(), customer);
    entry.insert("buyer_gstin".into(), buyer_gstin);
    entry.insert("buyer".into(), buyer);
    entry.insert("place_of_supply".into(), json!(place));
    entry.insert("inter_state".into(), json!(inter_state));
    entry.insert("prices_include_tax".into(), json!(prices_include_tax));
    entry.insert("rounding".into(), json!(rounding));
    entry.insert("price_list_id".into(), price_list);
    entry.insert("bill_discount_basis_points".into(), bill_bp);
    entry.insert("lines".into(), Value::Array(kept_lines));
    entry.insert("round_off_paise".into(), json!(round_off));
    entry.insert("total_paise".into(), json!(total));
    entry.insert("payments".into(), Value::Array(kept_payments));

    Ok(Checked {
        doc_type: doc_type_of(&kinds),
        line_count: lines.len() as i64,
        total_paise: total,
        party_id: party.as_str().map(str::to_string),
        entry,
    })
}

struct CustomerRow {
    /// Added on this PC (A8-1) and not yet pulled back.
    local: bool,
    name: Option<String>,
    gstin: Option<String>,
    state_code: Option<String>,
    address: Option<String>,
    city: Option<String>,
    pin_code: Option<String>,
}

impl CustomerRow {
    /// "Shop 4, Laxmi Road, Pune 411030": the address on file, if any.
    fn address_on_file(&self) -> Option<String> {
        let street = self
            .address
            .as_deref()
            .map(str::trim)
            .filter(|a| !a.is_empty())?;
        let place = [self.city.as_deref(), self.pin_code.as_deref()]
            .into_iter()
            .flatten()
            .map(str::trim)
            .filter(|part| !part.is_empty())
            .collect::<Vec<_>>()
            .join(" ");
        Some(if place.is_empty() {
            street.to_string()
        } else {
            format!("{street}, {place}")
        })
    }
}

fn customer_row(conn: &Connection, id: &str) -> rusqlite::Result<Option<CustomerRow>> {
    conn.query_row(
        "SELECT name, gstin, state_code, address, city, pin_code, local FROM customers_all
         WHERE id = ?1 AND archived_at IS NULL AND anonymised_at IS NULL",
        [id],
        |row| {
            Ok(CustomerRow {
                name: row.get(0)?,
                gstin: row.get(1)?,
                state_code: row.get(2)?,
                address: row.get(3)?,
                city: row.get(4)?,
                pin_code: row.get(5)?,
                local: row.get(6)?,
            })
        },
    )
    .optional()
}

/// Whether a pulled customer has an address on file (never the address
/// itself, for the picker).
pub fn has_address(conn: &Connection, id: &str) -> rusqlite::Result<bool> {
    Ok(customer_row(conn, id)?.is_some_and(|row| row.address_on_file().is_some()))
}

#[cfg(test)]
pub(crate) mod tests;
