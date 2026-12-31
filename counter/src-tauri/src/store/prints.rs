//! The prints of saved bills (A5-2; ADR 0047 amendment "printing bills").
//!
//! A bill's receipt is built from what the bill saved (`bills.receipt`)
//! and its entry: the number, the date, the buyer as saved (with the
//! address on file or typed, Rule 46) and the payments. Every print is a
//! row of `bill_prints`, insert-only, written with the bill's
//! `print_count` in one transaction, each by its print number: a receipt
//! once the printer has taken the job, an A4 or A5 copy as its dialog
//! opens. A reprint records whether the cashier said nothing came out of
//! the print before it, since on many USB drivers a job leaving the queue
//! doesn't prove paper came out.
//!
//! A credit note prints the same way (A7-1c, ADR 0047 §18): from what it
//! saved (`credit_notes.receipt`) with its number, date and refunds, each
//! print a row of `credit_note_prints` with the note's `print_count`.
//!
//! An exchange's two documents (A7-2b) print in one job, the note then the
//! bill, and both prints are recorded in one transaction (`record_all`).
//! Each names the other (`Printable::exchange`): the bill's receipt says
//! which credit note paid it, and the note's which bill it was set against.
//!
//! Kept through a revoke for A6 to send (ADR 0039 §4), and never logged.

use rusqlite::{params, Connection, OptionalExtension, TransactionBehavior};
use serde::Serialize;
use serde_json::Value;

use crate::print::escpos::{
    shown_date, Buyer, NoteReceipt, Payment, Receipt, Refund, SavedNoteReceipt, SavedReceipt, State,
};

/// What prints: a saved bill, or a saved credit note.
#[derive(Clone, Copy, Debug, PartialEq, Eq)]
pub enum Document {
    Bill,
    CreditNote,
}

impl Document {
    fn table(self) -> &'static str {
        match self {
            Document::Bill => "bills",
            Document::CreditNote => "credit_notes",
        }
    }

    fn prints(self) -> &'static str {
        match self {
            Document::Bill => "bill_prints",
            Document::CreditNote => "credit_note_prints",
        }
    }

    /// The column that names the document, in its prints and in the log.
    pub fn id_name(self) -> &'static str {
        match self {
            Document::Bill => "bill_id",
            Document::CreditNote => "note_id",
        }
    }
}

/// A saved bill or credit note as printing needs it.
#[derive(Clone, Debug, PartialEq)]
pub struct Printable {
    pub document: Document,
    pub id: String,
    pub doc_type: String,
    pub financial_year: i64,
    pub running_number: i64,
    pub number: String,
    pub document_date: String,
    pub issued_at: String,
    /// None for a bill saved before A5-2, or a note before A7-1c: it can't
    /// be printed here.
    pub receipt: Option<String>,
    pub entry: Value,
    pub print_count: i64,
    /// The exchange's other document (A7-2b): a note's new bill, a bill's
    /// credit note. None outside an exchange.
    pub exchange: Option<Partner>,
}

/// The other document of an exchange.
#[derive(Clone, Debug, PartialEq, Eq)]
pub struct Partner {
    pub id: String,
    pub number: String,
}

/// The bill a reprint after a restart offers: the last one saved here.
#[derive(Clone, Debug, PartialEq, Eq, Serialize)]
pub struct LastBill {
    pub id: String,
    pub number: String,
    pub prints: i64,
    /// False for a bill saved before printing came (A5-1).
    pub printable: bool,
}

/// What printed, or opened in the print dialog.
#[derive(Clone, Copy, Debug, PartialEq, Eq)]
pub enum Format {
    Receipt,
    A4,
    A5,
}

impl Format {
    pub fn parse(text: &str) -> Option<Self> {
        match text {
            "receipt" => Some(Format::Receipt),
            "A4" => Some(Format::A4),
            "A5" => Some(Format::A5),
            _ => None,
        }
    }

    pub fn name(self) -> &'static str {
        match self {
            Format::Receipt => "receipt",
            Format::A4 => "A4",
            Format::A5 => "A5",
        }
    }
}

/// One print to record.
pub struct Print<'a> {
    pub document: Document,
    pub id: &'a str,
    pub format: Format,
    pub reprint: bool,
    /// Which print of the bill this is: 1 for the original.
    pub print_number: i64,
    /// The cashier said nothing came out of the print before this one.
    pub nothing_came_out: bool,
    pub printer: Option<&'a str>,
    pub membership_id: &'a str,
    pub cashier_name: &'a str,
    pub printed_at: &'a str,
}

pub fn printable(
    conn: &Connection,
    document: Document,
    id: &str,
) -> rusqlite::Result<Option<Printable>> {
    let (doc_type, partner) = match document {
        Document::Bill => (
            "d.doc_type",
            "LEFT JOIN credit_notes x ON x.id = d.exchange_note_id",
        ),
        Document::CreditNote => (
            "'credit_note'",
            "LEFT JOIN bills x ON x.id = d.exchange_bill_id",
        ),
    };
    conn.query_row(
        &format!(
            "SELECT d.id, {doc_type}, d.financial_year, d.running_number, d.number, d.document_date,
                    d.issued_at, d.receipt, d.entry, d.print_count, x.id, x.number
             FROM {} d {partner} WHERE d.id = ?1",
            document.table()
        ),
        [id],
        |row| {
            Ok(Printable {
                document,
                id: row.get(0)?,
                doc_type: row.get(1)?,
                financial_year: row.get(2)?,
                running_number: row.get(3)?,
                number: row.get(4)?,
                document_date: row.get(5)?,
                issued_at: row.get(6)?,
                receipt: row.get(7)?,
                entry: serde_json::from_str(&row.get::<_, String>(8)?).unwrap_or(Value::Null),
                print_count: row.get(9)?,
                exchange: match (row.get(10)?, row.get(11)?) {
                    (Some(id), Some(number)) => Some(Partner { id, number }),
                    _ => None,
                },
            })
        },
    )
    .optional()
}

/// The last bill saved on this PC, by its place in the outbox.
pub fn last(conn: &Connection) -> rusqlite::Result<Option<LastBill>> {
    conn.query_row(
        "SELECT id, number, print_count, receipt IS NOT NULL FROM bills
         ORDER BY outbox_seq DESC LIMIT 1",
        [],
        |row| {
            Ok(LastBill {
                id: row.get(0)?,
                number: row.get(1)?,
                prints: row.get(2)?,
                printable: row.get(3)?,
            })
        },
    )
    .optional()
}

/// Records one print. It moves the document's count on to its print number,
/// from the count it printed from: a count that moved meanwhile
/// fails the transaction rather than count twice.
pub fn record(conn: &mut Connection, print: &Print<'_>) -> rusqlite::Result<()> {
    record_all(conn, &[print])
}

/// Records the prints of one job (an exchange's two documents, A7-2b) in
/// one transaction: all of them, or none.
pub fn record_all(conn: &mut Connection, prints: &[&Print<'_>]) -> rusqlite::Result<()> {
    let tx = conn.transaction_with_behavior(TransactionBehavior::Immediate)?;
    for print in prints {
        insert(&tx, print)?;
    }
    tx.commit()
}

fn insert(tx: &rusqlite::Transaction<'_>, print: &Print<'_>) -> rusqlite::Result<()> {
    // Recorded with the device signed up now: only it ever sends a reprint.
    tx.execute(
        &format!(
            "INSERT INTO {} ({}, format, reprint, print_number, nothing_came_out,
                             printer, membership_id, cashier_name, printed_at, device_id)
             VALUES (?1, ?2, ?3, ?4, ?5, ?6, ?7, ?8, ?9, {})",
            print.document.prints(),
            print.document.id_name(),
            crate::store::outbox::CURRENT_DEVICE
        ),
        params![
            print.id,
            print.format.name(),
            print.reprint,
            print.print_number,
            print.nothing_came_out,
            print.printer,
            print.membership_id,
            print.cashier_name,
            print.printed_at,
        ],
    )?;
    let number = print.print_number;
    let moved = tx.execute(
        &format!(
            "UPDATE {} SET print_count = ?2 WHERE id = ?1 AND print_count = ?3",
            print.document.table()
        ),
        params![print.id, number, number - 1],
    )?;
    if moved != 1 {
        return Err(rusqlite::Error::QueryReturnedNoRows);
    }
    Ok(())
}

/// How many entries wait to reach the server (A6 sends them).
pub fn waiting(conn: &Connection) -> rusqlite::Result<i64> {
    conn.query_row(
        "SELECT COUNT(*) FROM outbox WHERE accepted_at IS NULL",
        [],
        |row| row.get(0),
    )
}

/// Whether the bill took cash, alone or in a split: the drawer opens.
pub fn took_cash(entry: &Value) -> bool {
    entry["payments"].as_array().is_some_and(|payments| {
        payments.iter().any(|payment| {
            payment["mode"] == "cash" && payment["amount_paise"].as_i64().unwrap_or(0) > 0
        })
    })
}

/// Whether the note refunded cash, alone or in a split: the drawer opens.
pub fn refunded_cash(entry: &Value) -> bool {
    entry["refunds"].as_array().is_some_and(|refunds| {
        refunds.iter().any(|refund| {
            refund["mode"] == "cash" && refund["amount_paise"].as_i64().unwrap_or(0) > 0
        })
    })
}

/// A note's receipt to print: what was saved, with the number, the date
/// and the refunds from the entry. None when the note saved no receipt
/// (before A7-1c), or it can't be read.
pub fn note_receipt_of(note: &Printable) -> Option<NoteReceipt> {
    let saved: SavedNoteReceipt = serde_json::from_str(note.receipt.as_deref()?).ok()?;
    let refunds: Vec<Refund> = serde_json::from_value(note.entry["refunds"].clone()).ok()?;
    Some(NoteReceipt {
        saved,
        number: note.number.clone(),
        date: shown_date(&note.document_date),
        refunds,
        exchange_bill: note.exchange.as_ref().map(|bill| bill.number.clone()),
    })
}

fn text(value: &Value) -> Option<String> {
    value
        .as_str()
        .map(str::trim)
        .filter(|text| !text.is_empty())
        .map(str::to_string)
}

/// The receipt to print: what was saved, with the number, the date, the
/// buyer and the payments from the entry. None when the bill saved no
/// receipt, or it can't be read.
pub fn receipt_of(bill: &Printable) -> Option<Receipt> {
    let saved: SavedReceipt = serde_json::from_str(bill.receipt.as_deref()?).ok()?;
    let entry = &bill.entry;
    let gstin = text(&entry["buyer_gstin"]);
    let buyer = match &entry["buyer"] {
        Value::Object(_) => {
            let typed = &entry["buyer"];
            let state = text(&typed["state_code"]).map(|code| {
                let shown = saved
                    .bill
                    .buyer
                    .as_ref()
                    .and_then(|b| b.state.as_ref())
                    .filter(|s| s.code == code)
                    .or(Some(&saved.bill.place_of_supply).filter(|s| s.code == code))
                    .map(|s| s.name.clone())
                    .or_else(|| {
                        (saved.header.state_code == code).then(|| saved.header.state_name.clone())
                    });
                State {
                    name: shown.unwrap_or_else(|| code.clone()),
                    code,
                }
            });
            Some(Buyer {
                name: text(&typed["name"]),
                gstin,
                address: text(&typed["address"]),
                delivery_address: text(&typed["delivery_address"]),
                state,
            })
        }
        _ => None,
    };
    let payments: Vec<Payment> = serde_json::from_value(entry["payments"].clone()).ok()?;
    Some(Receipt {
        saved,
        number: bill.number.clone(),
        date: shown_date(&bill.document_date),
        buyer,
        payments,
        exchange_note: bill.exchange.as_ref().map(|note| note.number.clone()),
    })
}

#[cfg(test)]
mod tests;
