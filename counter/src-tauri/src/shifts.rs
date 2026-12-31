//! The shift screen's commands (A8-3a, ADR 0047 §19): packages/ui's
//! `ShiftGate`, with its tools backed by the counter's own database
//! (`store::shifts`), offline too. Each needs a cashier signed in here who
//! doesn't have to change their PIN; opening, taking over and closing need
//! `shifts.own` in their session. What changed goes to the server at once
//! if it can be reached.
//!
//! One log line for each open, handover and close, naming nothing: never a
//! figure, a count or a cashier.

use std::collections::BTreeMap;
use std::sync::Arc;

use serde::{Deserialize, Serialize};

use crate::billing::{billing_session, clock_of, on_store};
use crate::cashiers::{Cashiers, SessionView};
use crate::device::Device;
use crate::store::bills::india_date;
use crate::store::held::Cashier;
use crate::store::shifts::{
    self, ClearInput, CloseInput, Closed, Count, OpenInput, RefusalView, ShiftError, TakeOverInput,
    TillView,
};
use crate::store::{Local, Store};

/// The right that opens, takes over and closes shifts.
pub const OWN: &str = "shifts.own";

/// What a shift command gives back: the shift as it now is, or why not.
#[derive(Debug, Clone, Serialize, PartialEq)]
pub struct ShiftAnswer {
    pub shift: Option<TillView>,
    pub refused: Option<RefusalView>,
}

/// What a close gives back: the close too.
#[derive(Debug, Clone, Serialize, PartialEq)]
pub struct CloseAnswer {
    pub shift: Option<TillView>,
    pub refused: Option<RefusalView>,
    pub closed: Option<Closed>,
}

/// A count as packages/ui's `ShiftCountRequest` sends it.
#[derive(Debug, Clone, Deserialize)]
pub struct CountRequest {
    pub id: String,
    pub cash_paise: Option<i64>,
    pub notes: Option<BTreeMap<String, i64>>,
    pub coins_paise: Option<i64>,
    pub upi_paise: Option<i64>,
    pub card_paise: Option<i64>,
}

/// Whether the session may open, take over and close shifts.
pub fn may_own(session: &SessionView) -> bool {
    session.permissions.iter().any(|held| held == OWN)
}

fn cashier(session: &SessionView) -> Cashier<'_> {
    Cashier {
        id: &session.membership_id,
        name: &session.name,
    }
}

fn view(store: &Store, session: &SessionView, now_ms: i64) -> Result<TillView, String> {
    shifts::till(
        store.connection(),
        &session.membership_id,
        may_own(session),
        &india_date(now_ms),
    )
    .map_err(|_| "read_failed".to_string())
}

/// The answer to a shift change: the shift now, or the refusal.
fn answered<T>(
    store: &Store,
    session: &SessionView,
    now_ms: i64,
    result: Result<T, ShiftError>,
) -> Result<(ShiftAnswer, Option<T>), String> {
    match result {
        Ok(done) => Ok((
            ShiftAnswer {
                shift: Some(view(store, session, now_ms)?),
                refused: None,
            },
            Some(done),
        )),
        Err(ShiftError::Refused(refusal)) => Ok((
            ShiftAnswer {
                shift: Some(view(store, session, now_ms)?),
                refused: Some(refusal.view()),
            },
            None,
        )),
        Err(ShiftError::Db(_)) => Err("save_failed".to_string()),
    }
}

fn logged(message: &str) {
    crate::log::write(
        crate::log::Level::Info,
        "shifts",
        message,
        &serde_json::Map::new(),
    );
}

/// The counter's shift as the signed-in cashier sees it.
#[tauri::command]
pub async fn shift_state(
    cashiers: tauri::State<'_, Arc<Cashiers>>,
    device: tauri::State<'_, Arc<Device>>,
    local: tauri::State<'_, Arc<Local>>,
) -> Result<TillView, String> {
    let session = billing_session(&cashiers).await?;
    let now_ms = device.now();
    on_store(&local, |store| view(store, &session, now_ms))
}

/// Opens a shift with a float, under the UUID the screen made.
#[tauri::command]
pub async fn shift_open(
    id: String,
    float_paise: i64,
    cashiers: tauri::State<'_, Arc<Cashiers>>,
    device: tauri::State<'_, Arc<Device>>,
    local: tauri::State<'_, Arc<Local>>,
) -> Result<ShiftAnswer, String> {
    let session = billing_session(&cashiers).await?;
    let identity = device.identity().ok_or("device_not_ready")?;
    let (lease, _) = device.lease_now(&identity);
    let now_ms = device.now();
    let at = crate::log::timestamp(now_ms).1;
    let (answer, done) = on_store(&local, |store| {
        let result = shifts::open(
            store.connection_mut(),
            &OpenInput {
                id: &id,
                float_paise,
                by: cashier(&session),
                may_own: may_own(&session),
                now_ms,
                at: &at,
                clock: clock_of(lease),
            },
        );
        answered(store, &session, now_ms, result)
    })?;
    if done.is_some() {
        logged("Shift opened");
        device.wake();
    }
    Ok(answer)
}

/// The signed-in cashier takes over the open shift, with an optional count.
#[tauri::command]
pub async fn shift_take_over(
    id: String,
    counted_paise: Option<i64>,
    cashiers: tauri::State<'_, Arc<Cashiers>>,
    device: tauri::State<'_, Arc<Device>>,
    local: tauri::State<'_, Arc<Local>>,
) -> Result<ShiftAnswer, String> {
    let session = billing_session(&cashiers).await?;
    let identity = device.identity().ok_or("device_not_ready")?;
    let (lease, _) = device.lease_now(&identity);
    let now_ms = device.now();
    let at = crate::log::timestamp(now_ms).1;
    let (answer, done) = on_store(&local, |store| {
        let result = shifts::take_over(
            store.connection_mut(),
            &TakeOverInput {
                id: &id,
                counted_paise,
                by: cashier(&session),
                may_own: may_own(&session),
                at: &at,
                clock: clock_of(lease),
            },
        );
        answered(store, &session, now_ms, result)
    })?;
    if done.is_some() {
        logged("Shift taken over");
        device.wake();
    }
    Ok(answer)
}

/// The holder closes the shift with their count: taken whatever the clock
/// says, so the cash is never left uncounted.
#[tauri::command]
pub async fn shift_close(
    count: CountRequest,
    cashiers: tauri::State<'_, Arc<Cashiers>>,
    device: tauri::State<'_, Arc<Device>>,
    local: tauri::State<'_, Arc<Local>>,
) -> Result<CloseAnswer, String> {
    let session = billing_session(&cashiers).await?;
    let now_ms = device.now();
    let at = crate::log::timestamp(now_ms).1;
    let count = Count {
        id: count.id,
        cash_paise: count.cash_paise,
        notes: count.notes,
        coins_paise: count.coins_paise,
        upi_paise: count.upi_paise,
        card_paise: count.card_paise,
    };
    let (answer, closed) = on_store(&local, |store| {
        let result = shifts::close(
            store.connection_mut(),
            &CloseInput {
                count: &count,
                by: cashier(&session),
                may_own: may_own(&session),
                now_ms,
                at: &at,
            },
        );
        answered(store, &session, now_ms, result)
    })?;
    if closed.is_some() {
        logged("Shift closed");
        device.wake();
    }
    Ok(CloseAnswer {
        shift: answer.shift,
        refused: answer.refused,
        closed,
    })
}

/// A bill with lines cleared unsaved, recorded in the open shift: its UUID,
/// line count and total, never its lines or customer. Answers whether it
/// was recorded (not without a shift open).
#[tauri::command]
pub async fn bill_cleared(
    id: String,
    line_count: i64,
    total_paise: i64,
    cashiers: tauri::State<'_, Arc<Cashiers>>,
    device: tauri::State<'_, Arc<Device>>,
    local: tauri::State<'_, Arc<Local>>,
) -> Result<bool, String> {
    let session = billing_session(&cashiers).await?;
    let at = crate::log::timestamp(device.now()).1;
    let recorded = on_store(&local, |store| {
        match shifts::clear_bill(
            store.connection_mut(),
            &ClearInput {
                id: &id,
                line_count,
                total_paise,
                by: &session.membership_id,
                at: &at,
            },
        ) {
            Ok(recorded) => Ok(recorded),
            Err(ShiftError::Refused(refusal)) => Err(refusal.key().to_string()),
            Err(ShiftError::Db(_)) => Err("save_failed".to_string()),
        }
    })?;
    if recorded {
        device.wake();
    }
    Ok(recorded)
}

/// On signing out, the open bill cleared with its lines is recorded as a
/// cleared bill in the open shift, as Clear the bill records it.
pub fn record_open_cleared(store: &mut Store, session: &SessionView, at: &str) {
    let summary = crate::store::held::open_summary(store.connection(), cashier(session));
    if let Ok(Some((id, line_count, total_paise))) = summary {
        // A bill that can't be recorded (no shift open) is cleared all the same.
        let _ = shifts::clear_bill(
            store.connection_mut(),
            &ClearInput {
                id: &id,
                line_count,
                total_paise,
                by: &session.membership_id,
                at,
            },
        );
    }
}
