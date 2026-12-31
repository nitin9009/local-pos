//! Shifts at the counter app (A8-3a, ADR 0047 §19), on the rules the web
//! counter and the server already keep (ADR 0042; ADR 0044 amendment
//! S7b-3a).
//!
//! - **Rows and entries.** A shift's open, each handover, its close and a
//!   bill cleared in it are rows written only here, each with its outbox
//!   entry in one transaction (`shift_open`, `shift_handover`,
//!   `shift_close`, `bill_cleared`, format v1), so the open always goes
//!   before any bill that names the shift. The rows are insert-only
//!   (migration 14): who holds a shift is its last handover, and it is
//!   closed once it has a close. Kept through a revoke, for the push.
//! - **One open shift** at a time, of the device signed up now: an older
//!   device's shift left open stays as it was (#222).
//! - **Rights.** Opening, taking over and closing need `shifts.own` in the
//!   cashier's session. Opening and taking over are refused on a clock
//!   behind a time already seen or a lease run out, as a bill is; a close
//!   is always taken, so the cash is never left uncounted. The close is the
//!   holder's, and waits while their open bill has lines.
//! - **Documents.** A bill, return or exchange takes its shift inside its
//!   own save ([`for_document`]): with "Bill only in an open shift" on,
//!   only the holder of the open shift saves; with it off, a document
//!   carries the open shift if there is one.
//! - **Expected figures** ([`Totals`], cases in `shift-totals.json`, read
//!   by `App\Shifts\ShiftTotals` too): the float, plus cash taken, less
//!   cash refunded; UPI and card taken less refunded; credit shown, never
//!   counted. Worked out from this PC's own documents of the shift. The
//!   server works its own out from the books when the shift settles.
//!
//! Never logged: a figure, a count or a cashier.

use std::collections::BTreeMap;

use rusqlite::{params, Connection, OptionalExtension, Transaction, TransactionBehavior};
use serde::Serialize;
use serde_json::{json, Map, Value};

use super::bills::{india_date, Clock};
use super::held::{self, Cashier};
use super::outbox::CURRENT_DEVICE;
use super::pull::is_id;
use super::settings::CounterSettings;

/// The entries' format (ADR 0044 format v1).
pub const ENTRY_VERSION: i64 = 1;
/// The largest amount a shift takes (`CounterShifts::MAX_PAISE`).
pub const MAX_PAISE: i64 = 100_000_000_000;
/// Notes counted one by one (`ShiftCountInput::NOTES`); coins as one amount.
pub const NOTES: [i64; 6] = [500, 200, 100, 50, 20, 10];
/// The most notes of one kind a count takes (`ShiftCountInput`).
const MAX_NOTES: i64 = 100_000;
/// A cleared bill's lines (`DeviceShiftEntries::clearBill`).
const MAX_CLEARED_LINES: i64 = 1_000;

/// What a shift's documents and cash moves add up to, in paise
/// (`App\Shifts\ShiftTotals`).
#[derive(Debug, Clone, Default, PartialEq, Eq)]
pub struct Totals {
    pub float_paise: i64,
    /// By mode: cash, upi, card, credit, exchange.
    pub paid: BTreeMap<String, i64>,
    pub refunded: BTreeMap<String, i64>,
    pub cash_in_paise: i64,
    pub cash_out_paise: i64,
}

/// What a drawer and the machines are expected to hold.
#[derive(Debug, Clone, Copy, Default, PartialEq, Eq, Serialize)]
pub struct Expected {
    pub cash_paise: i64,
    pub upi_paise: i64,
    pub card_paise: i64,
    /// Shown, never counted.
    pub credit_paise: i64,
}

impl Totals {
    fn paid(&self, mode: &str) -> i64 {
        self.paid.get(mode).copied().unwrap_or(0)
    }

    fn refunded(&self, mode: &str) -> i64 {
        self.refunded.get(mode).copied().unwrap_or(0)
    }

    pub fn expected(&self) -> Expected {
        Expected {
            cash_paise: self.float_paise + self.paid("cash") - self.refunded("cash")
                + self.cash_in_paise
                - self.cash_out_paise,
            upi_paise: self.paid("upi") - self.refunded("upi"),
            card_paise: self.paid("card") - self.refunded("card"),
            credit_paise: self.paid("credit") - self.refunded("credit"),
        }
    }
}

/// The shift open on this PC.
#[derive(Debug, Clone, PartialEq, Eq)]
pub struct Shift {
    pub id: String,
    pub business_date: String,
    pub opened_at: String,
    /// The cashier who opened it, by membership.
    pub opened_by: String,
    pub opened_by_name: String,
    /// Who holds it now: the last handover's, or the opener.
    pub holder: String,
    pub holder_name: String,
    pub float_paise: i64,
}

/// Why something about a shift was refused: the field it belongs to and a
/// key the screen translates.
#[derive(Debug, Clone, PartialEq, Eq)]
pub enum Refusal {
    /// What was sent can't be read: the field, never its value.
    Malformed(&'static str),
    /// No `shifts.own` in the session.
    NotAllowed,
    ClockBehind,
    LeaseExpired,
    /// A shift is open here already, held by this cashier.
    AlreadyOpen(String),
    NoShift,
    /// The close is the holder's.
    NotHolder(String),
    /// The cashier's open bill has lines.
    OpenBill,
    Float,
    Counted,
    Cash,
    Notes(i64),
    Coins,
    Upi,
    Card,
}

/// A refusal as the screen takes it.
#[derive(Debug, Clone, PartialEq, Eq, Serialize)]
pub struct RefusalView {
    /// The field it shows by (`counter_id` for the form as a whole).
    pub field: String,
    pub reason: &'static str,
    /// The holder's name, for `already_open` and `not_holder`.
    pub holder: Option<String>,
}

impl Refusal {
    pub fn key(&self) -> &'static str {
        match self {
            Refusal::Malformed(_) => "malformed",
            Refusal::NotAllowed => "not_allowed",
            Refusal::ClockBehind => "clock_behind",
            Refusal::LeaseExpired => "lease_expired",
            Refusal::AlreadyOpen(_) => "already_open",
            Refusal::NoShift => "no_shift",
            Refusal::NotHolder(_) => "not_holder",
            Refusal::OpenBill => "open_bill",
            Refusal::Float => "float",
            Refusal::Counted => "counted",
            Refusal::Cash => "cash",
            Refusal::Notes(_) => "notes",
            Refusal::Coins => "coins",
            Refusal::Upi => "upi",
            Refusal::Card => "card",
        }
    }

    pub fn view(&self) -> RefusalView {
        let field = match self {
            Refusal::Float => "float_paise".to_string(),
            Refusal::Counted => "counted_paise".to_string(),
            Refusal::Cash => "cash_paise".to_string(),
            Refusal::Notes(note) => format!("notes.{note}"),
            Refusal::Coins => "coins_paise".to_string(),
            Refusal::Upi => "upi_paise".to_string(),
            Refusal::Card => "card_paise".to_string(),
            _ => "counter_id".to_string(),
        };
        let holder = match self {
            Refusal::AlreadyOpen(name) | Refusal::NotHolder(name) => Some(name.clone()),
            _ => None,
        };
        RefusalView {
            field,
            reason: self.key(),
            holder,
        }
    }
}

#[derive(Debug)]
pub enum ShiftError {
    Refused(Refusal),
    Db(rusqlite::Error),
}

impl From<rusqlite::Error> for ShiftError {
    fn from(error: rusqlite::Error) -> Self {
        ShiftError::Db(error)
    }
}

impl From<Refusal> for ShiftError {
    fn from(refusal: Refusal) -> Self {
        ShiftError::Refused(refusal)
    }
}

fn immediate(conn: &mut Connection) -> rusqlite::Result<Transaction<'_>> {
    conn.transaction_with_behavior(TransactionBehavior::Immediate)
}

fn amount(paise: i64, min: i64) -> bool {
    (min..=MAX_PAISE).contains(&paise)
}

fn clock_refusal(clock: Clock) -> Option<Refusal> {
    match clock {
        Clock::Ok => None,
        Clock::Behind => Some(Refusal::ClockBehind),
        Clock::Expired => Some(Refusal::LeaseExpired),
    }
}

const SHIFT_COLUMNS: &str = "s.id, s.business_date, s.opened_at, s.opened_by, s.opened_by_name, s.float_paise,
     COALESCE((SELECT h.to_membership_id FROM shift_handovers h WHERE h.shift_id = s.id ORDER BY h.n DESC LIMIT 1), s.opened_by),
     COALESCE((SELECT h.to_name FROM shift_handovers h WHERE h.shift_id = s.id ORDER BY h.n DESC LIMIT 1), s.opened_by_name)";

fn shift_row(row: &rusqlite::Row<'_>) -> rusqlite::Result<Shift> {
    Ok(Shift {
        id: row.get(0)?,
        business_date: row.get(1)?,
        opened_at: row.get(2)?,
        opened_by: row.get(3)?,
        opened_by_name: row.get(4)?,
        float_paise: row.get(5)?,
        holder: row.get(6)?,
        holder_name: row.get(7)?,
    })
}

/// The open shift of the device signed up now, if any.
pub fn current(conn: &Connection) -> rusqlite::Result<Option<Shift>> {
    conn.query_row(
        &format!(
            "SELECT {SHIFT_COLUMNS} FROM shifts s
             WHERE s.device_id = {CURRENT_DEVICE}
               AND NOT EXISTS (SELECT 1 FROM shift_closes c WHERE c.shift_id = s.id)
             ORDER BY s.opened_at DESC LIMIT 1"
        ),
        [],
        shift_row,
    )
    .optional()
}

fn by_id(conn: &Connection, id: &str) -> rusqlite::Result<Option<Shift>> {
    conn.query_row(
        &format!("SELECT {SHIFT_COLUMNS} FROM shifts s WHERE s.id = ?1"),
        [id],
        shift_row,
    )
    .optional()
}

/// What `shift`'s documents on this PC add up to. Cash moves come with
/// A8-3b.
pub fn totals(conn: &Connection, shift: &Shift) -> rusqlite::Result<Totals> {
    let by_mode = |sql: &str| -> rusqlite::Result<BTreeMap<String, i64>> {
        let mut statement = conn.prepare(sql)?;
        let rows = statement.query_map([&shift.id], |row| {
            Ok((row.get::<_, String>(0)?, row.get::<_, i64>(1)?))
        })?;
        rows.collect()
    };
    Ok(Totals {
        float_paise: shift.float_paise,
        paid: by_mode(
            "SELECT json_extract(p.value, '$.mode'), SUM(json_extract(p.value, '$.amount_paise'))
             FROM bills b, json_each(b.entry, '$.payments') p
             WHERE b.shift_id = ?1 GROUP BY 1",
        )?,
        refunded: by_mode(
            "SELECT json_extract(r.value, '$.mode'), SUM(json_extract(r.value, '$.amount_paise'))
             FROM credit_notes n, json_each(n.entry, '$.refunds') r
             WHERE n.shift_id = ?1 GROUP BY 1",
        )?,
        cash_in_paise: 0,
        cash_out_paise: 0,
    })
}

/// Why a document can't be saved for want of a shift.
#[derive(Debug, Clone, Copy, PartialEq, Eq)]
pub enum DocRefusal {
    /// "Bill only in an open shift" is on and none is open.
    NoShift,
    /// It is on and someone else holds the open shift.
    NotHolder,
}

/// The shift a document `cashier` saves now belongs to, in the save's own
/// transaction: the open shift, if any; with "Bill only in an open shift"
/// on, only its holder saves.
pub fn for_document(
    conn: &Connection,
    cashier: &str,
) -> rusqlite::Result<Result<Option<String>, DocRefusal>> {
    let required = CounterSettings::load(conn)?.shifts_required();
    Ok(match (required, current(conn)?) {
        (true, None) => Err(DocRefusal::NoShift),
        (true, Some(shift)) if shift.holder != cashier => Err(DocRefusal::NotHolder),
        (_, shift) => Ok(shift.map(|shift| shift.id)),
    })
}

fn queue(tx: &Connection, id: &str, kind: &str, at: &str, data: &Value) -> rusqlite::Result<()> {
    // The entry belongs to the device signed up now (store::outbox).
    tx.execute(
        &format!(
            "INSERT INTO outbox (id, kind, at, data, device_id)
             VALUES (?1, ?2, ?3, ?4, {CURRENT_DEVICE})"
        ),
        params![id, kind, at, data.to_string()],
    )?;
    Ok(())
}

/// What `open` takes.
pub struct OpenInput<'a> {
    /// The UUID the screen made: sent again, the same shift comes back.
    pub id: &'a str,
    pub float_paise: i64,
    pub by: Cashier<'a>,
    pub may_own: bool,
    /// The PC's clock, in milliseconds since 1970, and as an ISO stamp.
    pub now_ms: i64,
    pub at: &'a str,
    pub clock: Clock,
}

/// Opens a shift with a float, dated the PC's day in India.
pub fn open(conn: &mut Connection, input: &OpenInput<'_>) -> Result<Shift, ShiftError> {
    let tx = immediate(conn)?;
    if !is_id(input.id) {
        return Err(Refusal::Malformed("id").into());
    }
    let id = input.id.to_ascii_lowercase();
    if let Some(same) = by_id(&tx, &id)? {
        return if same.opened_by == input.by.id {
            Ok(same)
        } else {
            Err(Refusal::Malformed("id").into())
        };
    }
    if !input.may_own {
        return Err(Refusal::NotAllowed.into());
    }
    if let Some(refusal) = clock_refusal(input.clock) {
        return Err(refusal.into());
    }
    if !amount(input.float_paise, 0) {
        return Err(Refusal::Float.into());
    }
    if let Some(open) = current(&tx)? {
        return Err(Refusal::AlreadyOpen(open.holder_name).into());
    }

    let business_date = india_date(input.now_ms);
    tx.execute(
        &format!(
            "INSERT INTO shifts (id, business_date, opened_by, opened_by_name, opened_at, float_paise, device_id)
             VALUES (?1, ?2, ?3, ?4, ?5, ?6, {CURRENT_DEVICE})"
        ),
        params![
            id,
            business_date,
            input.by.id,
            input.by.name,
            input.at,
            input.float_paise
        ],
    )?;
    queue(
        &tx,
        &id,
        "shift_open",
        input.at,
        &json!({
            "v": ENTRY_VERSION,
            "shift_id": id,
            "cashier_membership_id": input.by.id,
            "opened_at": input.at,
            "business_date": business_date,
            "float_paise": input.float_paise,
        }),
    )?;
    let shift = by_id(&tx, &id)?.ok_or(rusqlite::Error::QueryReturnedNoRows)?;
    tx.commit()?;
    Ok(shift)
}

/// What `take_over` takes.
pub struct TakeOverInput<'a> {
    /// The handover's UUID, made by the screen.
    pub id: &'a str,
    /// The cash counted, if typed: recorded with what was expected, never
    /// posted.
    pub counted_paise: Option<i64>,
    pub by: Cashier<'a>,
    pub may_own: bool,
    pub at: &'a str,
    pub clock: Clock,
}

/// `by` takes over the open shift. The holder taking it again changes
/// nothing.
pub fn take_over(conn: &mut Connection, input: &TakeOverInput<'_>) -> Result<Shift, ShiftError> {
    let tx = immediate(conn)?;
    if !is_id(input.id) {
        return Err(Refusal::Malformed("id").into());
    }
    let id = input.id.to_ascii_lowercase();
    let done: Option<String> = tx
        .query_row(
            "SELECT shift_id FROM shift_handovers WHERE id = ?1",
            [&id],
            |row| row.get(0),
        )
        .optional()?;
    if let Some(shift_id) = done {
        let shift = by_id(&tx, &shift_id)?.ok_or(rusqlite::Error::QueryReturnedNoRows)?;
        tx.commit()?;
        return Ok(shift);
    }
    if !input.may_own {
        return Err(Refusal::NotAllowed.into());
    }
    if let Some(refusal) = clock_refusal(input.clock) {
        return Err(refusal.into());
    }
    if input.counted_paise.is_some_and(|paise| !amount(paise, 0)) {
        return Err(Refusal::Counted.into());
    }
    let shift = current(&tx)?.ok_or(Refusal::NoShift)?;
    if shift.holder == input.by.id {
        return Ok(shift);
    }

    let expected = match input.counted_paise {
        Some(_) => Some(totals(&tx, &shift)?.expected().cash_paise),
        None => None,
    };
    tx.execute(
        "INSERT INTO shift_handovers (id, shift_id, from_membership_id, to_membership_id, to_name,
                                      handed_at, counted_cash_paise, expected_cash_paise)
         VALUES (?1, ?2, ?3, ?4, ?5, ?6, ?7, ?8)",
        params![
            id,
            shift.id,
            shift.holder,
            input.by.id,
            input.by.name,
            input.at,
            input.counted_paise,
            expected
        ],
    )?;
    queue(
        &tx,
        &id,
        "shift_handover",
        input.at,
        &json!({
            "v": ENTRY_VERSION,
            "shift_id": shift.id,
            "from_membership_id": shift.holder,
            "to_membership_id": input.by.id,
            "handed_at": input.at,
            "counted_cash_paise": input.counted_paise,
            "expected_cash_paise": expected,
        }),
    )?;
    let shift = by_id(&tx, &shift.id)?.ok_or(rusqlite::Error::QueryReturnedNoRows)?;
    tx.commit()?;
    Ok(shift)
}

/// A count as the screen sends it: one amount, or notes by count and coins.
#[derive(Debug, Clone, Default, PartialEq, Eq)]
pub struct Count {
    /// The count's UUID, made by the screen.
    pub id: String,
    pub cash_paise: Option<i64>,
    pub notes: Option<BTreeMap<String, i64>>,
    pub coins_paise: Option<i64>,
    pub upi_paise: Option<i64>,
    pub card_paise: Option<i64>,
}

/// What `close` takes.
pub struct CloseInput<'a> {
    pub count: &'a Count,
    pub by: Cashier<'a>,
    pub may_own: bool,
    pub now_ms: i64,
    pub at: &'a str,
}

/// A close just saved, as the screen shows it.
#[derive(Debug, Clone, PartialEq, Eq, Serialize)]
pub struct Closed {
    pub shift_id: String,
    pub cash_paise: i64,
    pub upi_paise: Option<i64>,
    pub card_paise: Option<i64>,
    pub expected: Expected,
    /// Counted less expected cash: below nil is short.
    pub difference_paise: i64,
    /// Beyond the tolerance: the back office approves it once it settles.
    pub needs_approval: bool,
}

/// The cash counted and, by notes, its denominations (`"500"` to `"10"`
/// by count, `"coins"` in paise).
fn counted(count: &Count) -> Result<(i64, Option<Map<String, Value>>), Refusal> {
    let Some(notes) = &count.notes else {
        let cash = count.cash_paise.ok_or(Refusal::Cash)?;
        return if amount(cash, 0) {
            Ok((cash, None))
        } else {
            Err(Refusal::Cash)
        };
    };
    if notes
        .keys()
        .any(|key| !NOTES.iter().any(|note| note.to_string() == *key))
    {
        return Err(Refusal::Malformed("notes"));
    }
    let mut denominations = Map::new();
    let mut cash = 0i64;
    for note in NOTES {
        let n = notes.get(&note.to_string()).copied().unwrap_or(0);
        if !(0..=MAX_NOTES).contains(&n) {
            return Err(Refusal::Notes(note));
        }
        denominations.insert(note.to_string(), json!(n));
        cash += n * note * 100;
    }
    let coins = count.coins_paise.unwrap_or(0);
    if !amount(coins, 0) {
        return Err(Refusal::Coins);
    }
    denominations.insert("coins".into(), json!(coins));
    cash += coins;
    if !amount(cash, 0) {
        return Err(Refusal::Cash);
    }
    Ok((cash, Some(denominations)))
}

fn closed_of(conn: &Connection, count_id: &str) -> rusqlite::Result<Option<Closed>> {
    conn.query_row(
        "SELECT shift_id, cash_paise, upi_paise, card_paise, expected_cash_paise,
                expected_upi_paise, expected_card_paise, credit_paise, tolerance_paise
         FROM shift_closes WHERE count_id = ?1",
        [count_id],
        |row| {
            let cash: i64 = row.get(1)?;
            let expected = Expected {
                cash_paise: row.get(4)?,
                upi_paise: row.get(5)?,
                card_paise: row.get(6)?,
                credit_paise: row.get(7)?,
            };
            let tolerance: i64 = row.get(8)?;
            Ok(Closed {
                shift_id: row.get(0)?,
                cash_paise: cash,
                upi_paise: row.get(2)?,
                card_paise: row.get(3)?,
                expected,
                difference_paise: cash - expected.cash_paise,
                needs_approval: (cash - expected.cash_paise).abs() > tolerance,
            })
        },
    )
    .optional()
}

/// The holder closes the open shift with their count, against what this
/// PC expected; with blind counting the screen shows that only now. The
/// tolerance and blind counting are the counter's settings.
pub fn close(conn: &mut Connection, input: &CloseInput<'_>) -> Result<Closed, ShiftError> {
    let tx = immediate(conn)?;
    let count = input.count;
    if !is_id(&count.id) {
        return Err(Refusal::Malformed("id").into());
    }
    let count_id = count.id.to_ascii_lowercase();
    if let Some(closed) = closed_of(&tx, &count_id)? {
        tx.commit()?;
        return Ok(closed);
    }
    if !input.may_own {
        return Err(Refusal::NotAllowed.into());
    }
    let shift = current(&tx)?.ok_or(Refusal::NoShift)?;
    if shift.holder != input.by.id {
        return Err(Refusal::NotHolder(shift.holder_name).into());
    }
    if held::open_line_count(&tx, input.by)? > 0 {
        return Err(Refusal::OpenBill.into());
    }
    let (cash, denominations) = counted(count)?;
    if count.upi_paise.is_some_and(|paise| !amount(paise, 0)) {
        return Err(Refusal::Upi.into());
    }
    if count.card_paise.is_some_and(|paise| !amount(paise, 0)) {
        return Err(Refusal::Card.into());
    }

    let settings = CounterSettings::load(&tx)?;
    let blind = settings.blind_count();
    let tolerance = settings.close_tolerance_paise();
    let expected = totals(&tx, &shift)?.expected();
    let closed_on = india_date(input.now_ms);
    let denominations = denominations.map(Value::Object);
    tx.execute(
        "INSERT INTO shift_closes (shift_id, count_id, closed_by, closed_at, closed_on, blind,
                                   cash_paise, denominations, upi_paise, card_paise,
                                   expected_cash_paise, expected_upi_paise, expected_card_paise,
                                   credit_paise, tolerance_paise)
         VALUES (?1, ?2, ?3, ?4, ?5, ?6, ?7, ?8, ?9, ?10, ?11, ?12, ?13, ?14, ?15)",
        params![
            shift.id,
            count_id,
            input.by.id,
            input.at,
            closed_on,
            blind,
            cash,
            denominations.as_ref().map(Value::to_string),
            count.upi_paise,
            count.card_paise,
            expected.cash_paise,
            expected.upi_paise,
            expected.card_paise,
            expected.credit_paise,
            tolerance
        ],
    )?;
    queue(
        &tx,
        &count_id,
        "shift_close",
        input.at,
        &json!({
            "v": ENTRY_VERSION,
            "shift_id": shift.id,
            "count_id": count_id,
            "membership_id": input.by.id,
            "closed_at": input.at,
            "closed_on": closed_on,
            "blind": blind,
            "cash_paise": cash,
            "denominations": denominations,
            "upi_paise": count.upi_paise,
            "card_paise": count.card_paise,
            "expected_cash_paise": expected.cash_paise,
            "expected_upi_paise": expected.upi_paise,
            "expected_card_paise": expected.card_paise,
            "credit_paise": expected.credit_paise,
        }),
    )?;
    let closed = closed_of(&tx, &count_id)?.ok_or(rusqlite::Error::QueryReturnedNoRows)?;
    tx.commit()?;
    Ok(closed)
}

/// What `clear_bill` takes: a bill with lines cleared unsaved, by its
/// UUID, line count and total, never its lines or customer.
pub struct ClearInput<'a> {
    pub id: &'a str,
    pub line_count: i64,
    pub total_paise: i64,
    pub by: &'a str,
    pub at: &'a str,
}

/// Records a bill cleared in the open shift, for its report. Answers
/// whether it was recorded: with no shift open there is nothing to record
/// it in.
pub fn clear_bill(conn: &mut Connection, input: &ClearInput<'_>) -> Result<bool, ShiftError> {
    let tx = immediate(conn)?;
    if !is_id(input.id) {
        return Err(Refusal::Malformed("id").into());
    }
    let id = input.id.to_ascii_lowercase();
    let done: bool = tx.query_row(
        "SELECT EXISTS (SELECT 1 FROM cleared_bills WHERE id = ?1)",
        [&id],
        |row| row.get(0),
    )?;
    if done {
        return Ok(true);
    }
    if !(1..=MAX_CLEARED_LINES).contains(&input.line_count) {
        return Err(Refusal::Malformed("line_count").into());
    }
    if !amount(input.total_paise, 0) {
        return Err(Refusal::Malformed("total_paise").into());
    }
    let Some(shift) = current(&tx)? else {
        return Ok(false);
    };
    tx.execute(
        "INSERT INTO cleared_bills (id, shift_id, cleared_by, cleared_at, line_count, total_paise)
         VALUES (?1, ?2, ?3, ?4, ?5, ?6)",
        params![
            id,
            shift.id,
            input.by,
            input.at,
            input.line_count,
            input.total_paise
        ],
    )?;
    queue(
        &tx,
        &id,
        "bill_cleared",
        input.at,
        &json!({
            "v": ENTRY_VERSION,
            "shift_id": shift.id,
            "clear_id": id,
            "line_count": input.line_count,
            "total_paise": input.total_paise,
            "membership_id": input.by,
            "cleared_at": input.at,
        }),
    )?;
    tx.commit()?;
    Ok(true)
}

/// The open shift as the screen shows it (packages/ui's `OpenShift`).
#[derive(Debug, Clone, PartialEq, Eq, Serialize)]
pub struct OpenView {
    pub id: String,
    pub business_date: String,
    pub opened_at: String,
    /// Names, as the screen shows them.
    pub opened_by: String,
    pub holder: String,
    pub held_by_me: bool,
    pub float_paise: i64,
    /// Cash moves come with A8-3b.
    pub moves: Vec<Value>,
    /// Only with blind counting off, to the holder.
    pub expected: Option<Expected>,
    /// The X report comes with A8-3b.
    pub may_report: bool,
}

/// What the screen may record of pay-outs: none until A8-3b.
#[derive(Debug, Clone, PartialEq, Eq, Serialize)]
pub struct PayView {
    pub reasons: Vec<String>,
    pub accounts: Vec<Value>,
    pub warn_above_paise: i64,
}

/// The counter's shift as this cashier sees it (packages/ui's `TillShift`).
#[derive(Debug, Clone, PartialEq, Eq, Serialize)]
pub struct TillView {
    pub required: bool,
    pub blind_count: bool,
    pub may_own: bool,
    /// The back office approves a device's close once it settles.
    pub may_approve: bool,
    pub open: Option<OpenView>,
    pub awaiting: Vec<Value>,
    /// The PC's day in India.
    pub today: String,
    pub pay: PayView,
    /// Cash to and from the safe come with A8-3b.
    pub cash_moves: bool,
}

/// The shift as `me` (by membership) sees it, today being `today`.
pub fn till(conn: &Connection, me: &str, may_own: bool, today: &str) -> rusqlite::Result<TillView> {
    let settings = CounterSettings::load(conn)?;
    let blind = settings.blind_count();
    let open = match current(conn)? {
        Some(shift) => {
            let mine = shift.holder == me;
            let expected = if mine && !blind {
                Some(totals(conn, &shift)?.expected())
            } else {
                None
            };
            Some(OpenView {
                id: shift.id,
                business_date: shift.business_date,
                opened_at: shift.opened_at,
                opened_by: shift.opened_by_name,
                holder: shift.holder_name,
                held_by_me: mine,
                float_paise: shift.float_paise,
                moves: Vec::new(),
                expected,
                may_report: false,
            })
        }
        None => None,
    };
    Ok(TillView {
        required: settings.shifts_required(),
        blind_count: blind,
        may_own,
        may_approve: false,
        open,
        awaiting: Vec::new(),
        today: today.to_string(),
        pay: PayView {
            reasons: Vec::new(),
            accounts: Vec::new(),
            warn_above_paise: 0,
        },
        cash_moves: false,
    })
}

#[cfg(test)]
pub(crate) mod tests;
