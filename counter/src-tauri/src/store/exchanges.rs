//! Exchanges at the counter app (A7-2a; ADR 0047 §18).
//!
//! An exchange is a return and a new sale to the same customer, saved
//! together, as at the web counter (`WebCounterReturns::exchange`, ADR 0041
//! §7). The screen sends the credit note `buildReturn` worked out and the
//! new bill `buildBill` worked out, each with what the customer is
//! refunded or pays of the difference; this checks both, numbers both and
//! stores both, in one transaction, with one outbox entry: the note's,
//! carrying the new bill as its `exchange` (ADR 0044 amendment, S7b-2).
//!
//! - **Who:** the cashier holds `sales.return` and `sales.bill`.
//! - **The money:** the smaller of the two totals is set against the other,
//!   as the note's first refund and the bill's first payment, both of mode
//!   "exchange". The rest is refunded (the note is the larger) or paid (the
//!   bill is), never both; an even exchange has neither.
//! - **The customer:** the new bill's is the returned bill's, or none for a
//!   walk-in. To bill anyone else, the cashier takes a return, then a new
//!   sale.
//! - **The note** is checked as any note is (`store::returns`): the bill
//!   found here, or online only, the cashier's return limit and each
//!   mode's cap on what is refunded, the s.34(2) cutoff. **The bill** is
//!   checked as any bill is (`store::bills`): its figures and payments, the
//!   cash limit on what is paid, a registered buyer's address. Both carry
//!   their receipts, with the shop written in from the store.
//! - **The numbers:** the note's from the credit note series, the bill's
//!   from its document's series, both or neither.
//!
//! The note's UUID is the exchange's key: saved again, it gives back the
//! pair. A bill already saved under the new bill's UUID, or a note saved
//! on its own under the note's, refuses the exchange. The bill carries the
//! note's date, cashier and time. Nothing here is logged: the caller logs
//! the two documents' types, years and running numbers.

use rusqlite::{Connection, OptionalExtension, TransactionBehavior};
use serde::Serialize;
use serde_json::{json, Value};

use super::bills::{self, financial_year, Stamp, Stored};
use super::returns::{self, NoteInput, SavedNote};

pub struct ExchangeInput<'a> {
    /// The credit note, its UUID the exchange's key, its refunds what the
    /// customer gets back of the difference (none unless the note is the
    /// larger).
    pub note: NoteInput<'a>,
    /// The new bill as the screen built it, with its own UUID as `id`, its
    /// payments what the customer pays of the difference (none unless the
    /// bill is the larger).
    pub bill: &'a Value,
}

/// A saved exchange: its note and its new bill.
#[derive(Clone, Debug, PartialEq, Serialize)]
pub struct SavedExchange {
    pub note: SavedNote,
    pub bill: bills::Saved,
}

/// Why an exchange wasn't saved, for the screen to say.
#[derive(Clone, Debug, PartialEq, Eq)]
pub enum Refusal {
    /// The note's refusal, as a return's.
    Return(returns::Refusal),
    /// The new bill's refusal, as a bill's.
    Bill(bills::Refusal),
    /// No `sales.bill` in the session.
    NotAllowed,
    /// Part of this exchange was saved already: start a new one.
    PartSaved,
    /// The new bill names another customer than the returned bill.
    OtherCustomer,
    /// The return covers the new bill: refund the difference instead.
    PaymentsNotNeeded,
    /// The new bill is more than the return: take the difference as payment.
    RefundsNotNeeded,
}

impl Refusal {
    pub fn key(&self) -> &'static str {
        match self {
            Refusal::Return(refusal) => refusal.key(),
            Refusal::Bill(refusal) => refusal.key(),
            Refusal::NotAllowed => "not_allowed",
            Refusal::PartSaved => "part_saved",
            Refusal::OtherCustomer => "other_customer",
            Refusal::PaymentsNotNeeded => "payments_not_needed",
            Refusal::RefundsNotNeeded => "refunds_not_needed",
        }
    }

    /// The refusal as the screen reads it: its key, which document it is
    /// about (`return` or `bill`, none for both), and the field, document
    /// type, date, line or mode it names.
    pub fn view(&self) -> RefusalView {
        match self {
            Refusal::Return(refusal) => {
                let view = refusal.view();
                let both = matches!(
                    refusal,
                    returns::Refusal::ClockBehind
                        | returns::Refusal::LeaseExpired
                        | returns::Refusal::DateBehind(_)
                        | returns::Refusal::NoShop
                );
                RefusalView {
                    key: view.key,
                    document: (!both).then_some("return"),
                    field: view.field,
                    doc_type: matches!(
                        refusal,
                        returns::Refusal::NoSeries | returns::Refusal::SeriesFull
                    )
                    .then_some(returns::DOC_TYPE),
                    date: view.date,
                    line_no: view.line_no,
                    mode: view.mode,
                    limit_paise: None,
                    left_paise: None,
                }
            }
            Refusal::Bill(refusal) => {
                let view = refusal.view();
                RefusalView {
                    key: view.key,
                    document: Some("bill"),
                    field: view.field,
                    doc_type: view.doc_type,
                    date: view.date,
                    line_no: None,
                    mode: None,
                    limit_paise: view.limit_paise,
                    left_paise: view.left_paise,
                }
            }
            _ => RefusalView {
                key: self.key(),
                document: None,
                field: None,
                doc_type: None,
                date: None,
                line_no: None,
                mode: None,
                limit_paise: None,
                left_paise: None,
            },
        }
    }
}

#[derive(Clone, Debug, PartialEq, Eq, Serialize)]
pub struct RefusalView {
    pub key: &'static str,
    /// `return` or `bill`: which document it is about.
    pub document: Option<&'static str>,
    pub field: Option<&'static str>,
    pub doc_type: Option<&'static str>,
    pub date: Option<String>,
    pub line_no: Option<i64>,
    pub mode: Option<String>,
    /// For the new bill's `credit_over`: the customer's limit and what is
    /// left of it (A8-2).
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

impl From<returns::SaveError> for SaveError {
    fn from(error: returns::SaveError) -> Self {
        match error {
            returns::SaveError::Refused(refusal) => SaveError::Refused(Refusal::Return(refusal)),
            returns::SaveError::Db(error) => SaveError::Db(error),
        }
    }
}

impl From<bills::SaveError> for SaveError {
    fn from(error: bills::SaveError) -> Self {
        match error {
            bills::SaveError::Refused(refusal) => SaveError::Refused(Refusal::Bill(refusal)),
            bills::SaveError::Db(error) => SaveError::Db(error),
        }
    }
}

fn bill_refusal(refusal: bills::Refusal) -> SaveError {
    SaveError::Refused(Refusal::Bill(refusal))
}

/// Whether `value[key]` is a list with something in it.
fn any(value: &Value, key: &str) -> bool {
    value
        .get(key)
        .and_then(Value::as_array)
        .is_some_and(|list| !list.is_empty())
}

/// The exchange saved with this note UUID, if any; a note saved on its own
/// under it refuses.
fn saved(conn: &Connection, note_id: &str) -> Result<Option<SavedExchange>, SaveError> {
    let Some(note) = returns::find(conn, note_id)? else {
        return Ok(None);
    };
    let bill_id: Option<String> = conn
        .query_row(
            "SELECT exchange_bill_id FROM credit_notes WHERE id = ?1",
            [note_id],
            |row| row.get(0),
        )
        .optional()?
        .flatten();
    match bill_id {
        Some(bill_id) => match bills::find(conn, &bill_id)? {
            Some(bill) => Ok(Some(SavedExchange { note, bill })),
            None => Err(Refusal::PartSaved.into()),
        },
        None => Err(Refusal::PartSaved.into()),
    }
}

/// Checks, numbers, stores and queues the exchange, or says why not.
pub fn save(conn: &mut Connection, input: &ExchangeInput<'_>) -> Result<SavedExchange, SaveError> {
    let tx = conn.transaction_with_behavior(TransactionBehavior::Immediate)?;
    let note_id = input.note.id;

    // A retry gives back the pair already saved, whatever the clock says now.
    if let Some(pair) = saved(&tx, note_id)? {
        return Ok(pair);
    }
    let bill_id = input
        .bill
        .get("id")
        .and_then(Value::as_str)
        .filter(|id| super::pull::is_id(id))
        .map(str::to_ascii_lowercase)
        .filter(|id| *id != note_id.to_ascii_lowercase())
        .ok_or(bill_refusal(bills::Refusal::Malformed("id")))?;
    if bills::find(&tx, &bill_id)?.is_some() {
        return Err(Refusal::PartSaved.into());
    }

    let opened = returns::opening(&tx, &input.note)?;
    let (today, shop) = (opened.today.clone(), &opened.shop);
    if !input.note.rights.may_bill() {
        return Err(Refusal::NotAllowed.into());
    }

    // The smaller total is set against the other; the rest is refunded or
    // paid, never both (the checks below hold each total to its lines).
    let note_total = input.note.note["total_paise"]
        .as_i64()
        .filter(|total| *total > 0)
        .ok_or(SaveError::Refused(Refusal::Return(
            returns::Refusal::Malformed("total_paise"),
        )))?;
    let bill_total = input.bill["total_paise"]
        .as_i64()
        .filter(|total| *total > 0)
        .ok_or(bill_refusal(bills::Refusal::Malformed("total_paise")))?;
    if note_total >= bill_total && any(input.bill, "payments") {
        return Err(Refusal::PaymentsNotNeeded.into());
    }
    if bill_total >= note_total && any(input.note.note, "refunds") {
        return Err(Refusal::RefundsNotNeeded.into());
    }
    let set = note_total.min(bill_total);

    let prepared = returns::prepare(&tx, &input.note, &today, shop, set)?;
    let checked = bills::check(&tx, input.bill, set).map_err(bill_refusal)?;
    let returned_to = prepared.bill["party_id"]
        .as_str()
        .map(str::to_ascii_lowercase);
    if checked.party_id.as_deref().map(str::to_ascii_lowercase) != returned_to {
        return Err(Refusal::OtherCustomer.into());
    }
    let receipt = bills::receipt_of(input.bill, &checked, shop).map_err(bill_refusal)?;

    let year = financial_year(&today);
    let note_number = returns::number(&tx, year)?;
    let bill_number = bills::number(&tx, checked.doc_type, year)?;

    let stamp = Stamp {
        id: &bill_id,
        today: &today,
        issued_at: input.note.issued_at,
        cashier_membership_id: input.note.cashier_membership_id,
        shift_id: opened.shift_id.as_deref(),
    };
    let bill_entry = bills::entry_of(checked.entry.clone(), &stamp, &bill_number, shop);
    let mut carried = bill_entry.clone();
    carried["doc_type"] = json!(checked.doc_type);
    let note_entry = returns::entry_of(&input.note, &opened, &prepared, &note_number, carried);
    let outbox_seq = returns::store(
        &tx,
        &input.note,
        &opened,
        &prepared,
        &note_number,
        &note_entry,
        Some(&bill_id),
    )?;
    bills::insert(
        &tx,
        &stamp,
        &checked,
        &bill_number,
        &Stored {
            entry: &bill_entry.to_string(),
            receipt: &receipt,
            outbox_seq,
            exchange_note_id: Some(note_id),
        },
    )?;
    tx.commit()?;

    Ok(SavedExchange {
        note: SavedNote {
            id: note_id.to_string(),
            number: note_number.number,
            entry: note_entry,
        },
        bill: bills::Saved {
            id: bill_id,
            doc_type: checked.doc_type.to_string(),
            number: bill_number.number,
            entry: bill_entry,
        },
    })
}

#[cfg(test)]
mod tests;
