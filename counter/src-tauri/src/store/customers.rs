//! Customers added at billing on this PC (A8-1, ADR 0047 §19).
//!
//! - **Added** only after a search by phone or GSTIN found no one: a name
//!   with that phone (a consumer, in the shop's state) or that GSTIN (a
//!   regular taxpayer, in the GSTIN's state), under a UUID the PC makes.
//!   The row and its `customer` outbox entry are saved in one transaction,
//!   both or neither, so the entry always goes before any bill that names
//!   the customer. The server's `CounterCustomers` keeps the PC's UUID, or
//!   links a GSTIN it already has; it never refuses the bill.
//! - **Checked** as `PartyService` checks a counter's customer, so the
//!   server takes what the PC added: a name of 1 to 120 characters, an
//!   Indian phone (E.164) and a GSTIN with its check character. A GSTIN
//!   already on file here is found, never added again.
//! - **Read** through `customers_all` (migration 12): this PC's own until
//!   the pull brings the customer back under the same UUID. One whose
//!   GSTIN the server linked to a customer it had is found under that
//!   customer instead (`store::bill::customers`).
//! - **No credit** until the back office sets a limit and it is pulled
//!   (the plan's decision 2), and no change once added: the server takes
//!   no change to a counter's customer.
//!
//! Never logged: a name, phone or GSTIN.

use rusqlite::{params, Connection, OptionalExtension, TransactionBehavior};
use serde_json::json;

use super::bill::{self, CustomerFound, CustomerQuery};

/// The longest name a party takes (`Party::NAME_MAX`).
pub const NAME_MAX: usize = 120;

/// What `add` takes.
pub struct NewCustomer<'a> {
    pub id: &'a str,
    pub name: &'a str,
    /// What was searched for: the phone or GSTIN the customer gets.
    pub query: &'a CustomerQuery,
    /// The shop's state: a phone customer's (`PartyService` takes the
    /// business's own state for a consumer without an address).
    pub shop_state: &'a str,
    pub added_by: &'a str,
    pub now: &'a str,
}

/// Why a customer wasn't added: a key the screen translates.
#[derive(Debug, Clone, PartialEq, Eq)]
pub enum Refusal {
    Malformed(&'static str),
    NameNeeded,
    NameTooLong,
    GstinFormat,
    GstinCheck,
    /// A customer here already has this GSTIN: find them.
    GstinOnFile,
}

impl Refusal {
    pub fn key(&self) -> &'static str {
        match self {
            Refusal::Malformed(_) => "malformed",
            Refusal::NameNeeded => "name_needed",
            Refusal::NameTooLong => "name_too_long",
            Refusal::GstinFormat => "gstin_format",
            Refusal::GstinCheck => "gstin_check",
            Refusal::GstinOnFile => "gstin_on_file",
        }
    }
}

#[derive(Debug)]
pub enum AddError {
    Refused(Refusal),
    Db(rusqlite::Error),
}

impl From<rusqlite::Error> for AddError {
    fn from(error: rusqlite::Error) -> Self {
        AddError::Db(error)
    }
}

impl From<Refusal> for AddError {
    fn from(refusal: Refusal) -> Self {
        AddError::Refused(refusal)
    }
}

/// The name as `PartyService` keeps it: trimmed, inner spaces made one.
pub fn tidy_name(name: &str) -> String {
    name.split_whitespace().collect::<Vec<_>>().join(" ")
}

const CHARACTERS: &[u8; 36] = b"0123456789ABCDEFGHIJKLMNOPQRSTUVWXYZ";

/// The GSTN check character for the first 14 characters
/// (`Gstin::checkCharacter`).
pub fn check_character(first14: &str) -> Option<char> {
    let mut sum = 0usize;
    for (position, byte) in first14.bytes().enumerate() {
        let value = CHARACTERS.iter().position(|c| *c == byte)?;
        let product = value * if position % 2 == 0 { 1 } else { 2 };
        sum += product / 36 + product % 36;
    }
    Some(CHARACTERS[(36 - sum % 36) % 36] as char)
}

/// Why a GSTIN can't be a party's (`Gstin::formatRefusal`), if it can't.
pub fn gstin_refusal(gstin: &str) -> Option<Refusal> {
    let b = gstin.as_bytes();
    let format = b.len() == 15
        && b[..2].iter().all(u8::is_ascii_digit)
        && b[2..7].iter().all(u8::is_ascii_uppercase)
        && b[7..11].iter().all(u8::is_ascii_digit)
        && b[11].is_ascii_uppercase()
        && (b[12].is_ascii_uppercase() || (b'1'..=b'9').contains(&b[12]))
        && b[13] == b'Z'
        && (b[14].is_ascii_uppercase() || b[14].is_ascii_digit());
    if !format {
        return Some(Refusal::GstinFormat);
    }
    (check_character(&gstin[..14]) != Some(b[14] as char)).then_some(Refusal::GstinCheck)
}

/// Adds the customer and queues them for the server, in one transaction.
/// The same UUID again gives back the customer first added.
pub fn add(conn: &mut Connection, input: &NewCustomer<'_>) -> Result<CustomerFound, AddError> {
    let tx = conn.transaction_with_behavior(TransactionBehavior::Immediate)?;
    if !super::pull::is_id(input.id) {
        return Err(Refusal::Malformed("id").into());
    }
    let id = input.id.to_ascii_lowercase();
    let added: Option<String> = tx
        .query_row(
            "SELECT id FROM counter_customers WHERE id = ?1",
            [&id],
            |row| row.get(0),
        )
        .optional()?;
    if added.is_some() {
        let found = bill::customer_by_id(&tx, &id)?;
        tx.commit()?;
        return found.ok_or(AddError::Db(rusqlite::Error::QueryReturnedNoRows));
    }

    let name = tidy_name(input.name);
    if name.is_empty() {
        return Err(Refusal::NameNeeded.into());
    }
    if name.chars().count() > NAME_MAX {
        return Err(Refusal::NameTooLong.into());
    }
    let (phone, gstin, state, registration) = match input.query {
        CustomerQuery::Phone(phone) => {
            if input.shop_state.len() != 2 {
                return Err(Refusal::Malformed("state").into());
            }
            (
                Some(phone.as_str()),
                None,
                input.shop_state.to_string(),
                "consumer",
            )
        }
        CustomerQuery::Gstin(gstin) => {
            if let Some(refusal) = gstin_refusal(gstin) {
                return Err(refusal.into());
            }
            let on_file: bool = tx.query_row(
                "SELECT EXISTS (SELECT 1 FROM customers WHERE gstin = ?1 AND archived_at IS NULL)
                     OR EXISTS (SELECT 1 FROM counter_customers WHERE gstin = ?1)",
                [gstin],
                |row| row.get(0),
            )?;
            if on_file {
                return Err(Refusal::GstinOnFile.into());
            }
            (
                None,
                Some(gstin.as_str()),
                gstin[..2].to_string(),
                "regular",
            )
        }
    };

    let data = json!({
        "id": id,
        "name": name,
        "phone": phone,
        "gstin": gstin,
        "state_code": state,
        "registration_type": registration,
    });
    // The entry belongs to the device signed up now (store::outbox), under
    // the customer's own UUID.
    tx.execute(
        &format!(
            "INSERT INTO counter_customers
                 (id, name, phone, gstin, state_code, registration_type, added_by, added_at, device_id)
             VALUES (?1, ?2, ?3, ?4, ?5, ?6, ?7, ?8, {})",
            super::outbox::CURRENT_DEVICE
        ),
        params![id, name, phone, gstin, state, registration, input.added_by, input.now],
    )?;
    tx.execute(
        &format!(
            "INSERT INTO outbox (id, kind, at, data, device_id)
             VALUES (?1, 'customer', ?2, ?3, {})",
            super::outbox::CURRENT_DEVICE
        ),
        params![id, input.now, data.to_string()],
    )?;
    let found = bill::customer_by_id(&tx, &id)?;
    tx.commit()?;
    found.ok_or(AddError::Db(rusqlite::Error::QueryReturnedNoRows))
}

/// On a revoke (`store::pull::wipe`): this PC's customers the server has
/// acknowledged go; those it hasn't stay with their entries, to be sent.
pub fn wipe_sent(conn: &Connection) -> rusqlite::Result<usize> {
    conn.execute(
        "DELETE FROM counter_customers
         WHERE id IN (SELECT id FROM outbox WHERE kind = 'customer' AND accepted_at IS NOT NULL)",
        [],
    )
}

#[cfg(test)]
pub(crate) mod tests;
