//! A customer's credit at the counter app (A8-2, ADR 0047 §20).
//!
//! - **The balance** is what a pull's first page says the customer owes at
//!   the counter's company (`credit`, A8-0: every customer with a credit
//!   limit, by ID, and when it was read), kept in `credit_balances` and
//!   replaced in full on every first page (`store::pull`).
//! - **Credit left** is the limit, less that balance, less this PC's credit
//!   bills the balance may not hold yet: those the server hasn't
//!   acknowledged, and those it acknowledged after the page was asked for
//!   (both times on this PC's clock, so they compare). Refunds to the
//!   customer's account count only once a pull brings them (decision 3).
//! - **Who may have credit:** a pulled customer with no limit, with no
//!   check, as at the web counter; one with a limit, up to what is left;
//!   one this PC added, none until the back office sets a limit and the
//!   pull brings it (decision 2). A limit with no balance yet is refused
//!   until a first page brings one.
//! - Offline, the last balance stands, however old: the server flags a
//!   bill that turns out over the limit (`over_credit_limit`), never
//!   refuses it.
//!
//! Never logged: a customer, a balance or a figure.

use rusqlite::{params, Connection, OptionalExtension};
use serde::Serialize;

/// When the balances were read on the server (its `as_of`).
pub const AS_OF: &str = "credit.as_of";
/// When this PC asked for the page that brought them (its own clock).
pub const ASKED_AT: &str = "credit.asked_at";

/// What a customer may have on credit here, as the payment panel shows it.
#[derive(Clone, Debug, PartialEq, Eq, Serialize)]
#[serde(tag = "kind", rename_all = "snake_case")]
pub enum Standing {
    /// A pulled customer with no credit limit: no check, as at the web
    /// counter.
    Open,
    /// Added on this PC and not yet pulled back with a limit.
    NeedsLimit,
    /// A limit, but no balance from a first page yet.
    Unknown,
    /// A limit, what they owed when it was read, this PC's credit since,
    /// and what is left (never below nil).
    Limited {
        limit_paise: i64,
        balance_paise: i64,
        unsent_paise: i64,
        left_paise: i64,
        as_of: String,
    },
}

/// Why credit on a bill was refused.
#[derive(Clone, Debug, PartialEq, Eq)]
pub enum Refusal {
    /// Credit with no customer, or one not found here.
    NoCustomer,
    NeedsLimit,
    Unknown,
    /// More than is left.
    Over {
        limit_paise: i64,
        left_paise: i64,
    },
}

/// The customer's credit standing, or None if no customer has this ID.
pub fn standing(conn: &Connection, party_id: &str) -> rusqlite::Result<Option<Standing>> {
    let row: Option<(bool, Option<i64>)> = conn
        .query_row(
            "SELECT local, credit_limit_paise FROM customers_all WHERE id = ?1",
            [party_id],
            |row| Ok((row.get::<_, i64>(0)? == 1, row.get(1)?)),
        )
        .optional()?;
    let Some((local, limit)) = row else {
        return Ok(None);
    };
    if local {
        return Ok(Some(Standing::NeedsLimit));
    }
    let Some(limit) = limit else {
        return Ok(Some(Standing::Open));
    };
    let balance: Option<i64> = conn
        .query_row(
            "SELECT balance_paise FROM credit_balances WHERE party_id = ?1",
            [party_id],
            |row| row.get(0),
        )
        .optional()?;
    let as_of = super::pull::meta(conn, AS_OF)?;
    let (Some(balance), Some(as_of)) = (balance, as_of) else {
        return Ok(Some(Standing::Unknown));
    };
    let asked_at = super::pull::meta(conn, ASKED_AT)?.unwrap_or_default();
    let unsent = unsent_paise(conn, party_id, &asked_at)?;
    Ok(Some(Standing::Limited {
        limit_paise: limit,
        balance_paise: balance,
        unsent_paise: unsent,
        left_paise: (limit - balance - unsent).max(0),
        as_of,
    }))
}

/// This PC's credit to the customer that the balance may not hold: on
/// bills (an exchange's new bill too) whose entry the server hasn't
/// acknowledged, or acknowledged at or after `asked_at`.
pub fn unsent_paise(conn: &Connection, party_id: &str, asked_at: &str) -> rusqlite::Result<i64> {
    conn.query_row(
        "SELECT COALESCE(SUM(json_extract(p.value, '$.amount_paise')), 0)
         FROM bills b
         JOIN outbox o ON o.seq = b.outbox_seq,
              json_each(b.entry, '$.payments') p
         WHERE json_extract(p.value, '$.mode') = 'credit'
           AND (o.accepted_at IS NULL OR o.accepted_at >= ?2)
           AND (json_extract(b.entry, '$.customer.party_id') = ?1
                OR json_extract(b.entry, '$.customer.counter_id') = ?1)",
        params![party_id, asked_at],
        |row| row.get(0),
    )
}

/// Whether a bill may take `credit_paise` on credit for `party_id`. Nil
/// credit always may.
pub fn check(
    conn: &Connection,
    party_id: Option<&str>,
    credit_paise: i64,
) -> Result<(), CheckError> {
    if credit_paise <= 0 {
        return Ok(());
    }
    let Some(party_id) = party_id else {
        return Err(Refusal::NoCustomer.into());
    };
    match standing(conn, party_id)? {
        None => Err(Refusal::NoCustomer.into()),
        Some(Standing::Open) => Ok(()),
        Some(Standing::NeedsLimit) => Err(Refusal::NeedsLimit.into()),
        Some(Standing::Unknown) => Err(Refusal::Unknown.into()),
        Some(Standing::Limited {
            limit_paise,
            left_paise,
            ..
        }) if credit_paise > left_paise => Err(Refusal::Over {
            limit_paise,
            left_paise,
        }
        .into()),
        Some(Standing::Limited { .. }) => Ok(()),
    }
}

#[derive(Debug)]
pub enum CheckError {
    Refused(Refusal),
    Db(rusqlite::Error),
}

impl From<Refusal> for CheckError {
    fn from(refusal: Refusal) -> Self {
        CheckError::Refused(refusal)
    }
}

impl From<rusqlite::Error> for CheckError {
    fn from(error: rusqlite::Error) -> Self {
        CheckError::Db(error)
    }
}

#[cfg(test)]
mod tests;
