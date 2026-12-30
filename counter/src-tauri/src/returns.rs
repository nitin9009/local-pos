//! The returns screen's commands (A7-1a; ADR 0047 §18).
//!
//! `return_find` finds the bill a return is against: one this PC saved, in
//! its own database, whether the server can be reached or not; another
//! counter's only online, through the cashier's session
//! (`Cashiers::return_bill`), merged with this PC's notes against it that
//! the server hasn't acknowledged. A bill found online is kept in memory
//! for this run, by its UUID, so the save can check the note against it.
//!
//! `return_save` saves the note the screen worked out (`buildReturn`)
//! through `store::returns::save`, which checks it against the bill and
//! the cashier's rights, numbers it in the counter's credit note series and
//! queues it for the push.
//!
//! `exchange_save` (A7-2a) saves an exchange, the note and the new bill
//! together, through `store::exchanges::save`, as one entry, the note's;
//! it needs `sales.bill` too. `exchange_customer` (A7-2b) reads the
//! returned bill's customer from this PC's pulled customers, by the ID the
//! bill names, for the new bill: never the phone.
//!
//! All three need a cashier signed in here who doesn't have to change
//! their PIN and holds `sales.return`, and the shop the counter bills as.
//! Nothing typed, found or saved is logged but a saved document's type,
//! year and running number. A refusal is a key the screen translates, with the server's own
//! sentence when the server refused.

use std::sync::{Arc, Mutex};

use serde::Serialize;
use serde_json::{Map, Value};

use crate::billing::{billing_session, clock_of, on_store};
use crate::cashiers::Cashiers;
use crate::device::Device;
use crate::store::exchanges::{self, ExchangeInput, SavedExchange};
use crate::store::returns::{self, NoteInput, RefusalView, Rights, SaveError, SavedNote};
use crate::store::{shop, Local};

/// The most bills found online kept for this run: the oldest go first.
const MOST_FOUND: usize = 50;

/// Other counters' bills found online in this run, by UUID, in the order
/// found: in memory only, never logged.
#[derive(Default)]
pub struct FoundBills(Mutex<Vec<(String, Value)>>);

impl FoundBills {
    fn keep(&self, id: &str, bill: &Value) {
        let mut found = self
            .0
            .lock()
            .unwrap_or_else(std::sync::PoisonError::into_inner);
        found.retain(|(kept, _)| kept != id);
        found.push((id.to_string(), bill.clone()));
        let over = found.len().saturating_sub(MOST_FOUND);
        found.drain(..over);
    }

    fn get(&self, id: &str) -> Option<Value> {
        self.0
            .lock()
            .unwrap_or_else(std::sync::PoisonError::into_inner)
            .iter()
            .find(|(kept, _)| kept == id)
            .map(|(_, bill)| bill.clone())
    }
}

/// What a search for a bill gives back: the bill, or why not.
#[derive(Debug, Clone, Serialize, PartialEq)]
pub struct FindAnswer {
    pub bill: Option<Value>,
    pub refused: Option<FindRefusal>,
}

#[derive(Debug, Clone, Serialize, PartialEq, Eq)]
pub struct FindRefusal {
    /// `type_number`, `not_allowed`, `needs_server` (another counter's
    /// bill while the server can't be reached), `not_found` (with the
    /// server's sentence), `session_ended`, or a shop's refusal.
    pub key: &'static str,
    /// The server's own sentence, already translated.
    pub message: Option<String>,
}

fn refused(key: &'static str, message: Option<String>) -> Result<FindAnswer, String> {
    Ok(FindAnswer {
        bill: None,
        refused: Some(FindRefusal { key, message }),
    })
}

/// Where a search goes once it isn't found here: online, or nowhere.
pub fn when_not_here(online: bool) -> Option<&'static str> {
    (!online).then_some("needs_server")
}

/// The key a refusal from the online search shows as.
pub fn online_refusal(refused: &'static str) -> &'static str {
    match refused {
        "offline" | "needs_online" | "device_not_ready" => "needs_server",
        "not_found" | "not_allowed" | "session_ended" | "paused" => refused,
        _ => "server_error",
    }
}

#[tauri::command]
pub async fn return_find(
    number: String,
    cashiers: tauri::State<'_, Arc<Cashiers>>,
    local: tauri::State<'_, Arc<Local>>,
    found: tauri::State<'_, Arc<FoundBills>>,
) -> Result<FindAnswer, String> {
    let session = billing_session(&cashiers).await?;
    let rights = Rights {
        permissions: &session.permissions,
        limits: &session.limits,
    };
    if !rights.may_return() {
        return refused("not_allowed", None);
    }
    let Some(typed) = returns::typed_number(&number) else {
        return refused("type_number", None);
    };
    let here = on_store(&local, |store| {
        let shop = store.shop().map_err(|_| "read_failed".to_string())?;
        if let Some(refusal) = shop::refusal(shop.as_ref()) {
            return Ok(Err(refusal));
        }
        returns::find_local(store.connection(), &typed)
            .map(Ok)
            .map_err(|_| "read_failed".to_string())
    })?;
    match here {
        Err(shop_refusal) => return refused(shop_refusal, None),
        Ok(Some(bill)) => {
            return Ok(FindAnswer {
                bill: Some(bill),
                refused: None,
            })
        }
        Ok(None) => {}
    }
    if let Some(key) = when_not_here(session.online) {
        return refused(key, None);
    }
    let bill = match cashiers.return_bill(&typed).await {
        Ok(bill) => bill,
        Err(refusal) => return refused(online_refusal(refusal.refused), refusal.message),
    };
    let Some(id) = bill["id"]
        .as_str()
        .filter(|id| crate::store::pull::is_id(id))
        .map(str::to_ascii_lowercase)
    else {
        return refused("server_error", None);
    };
    found.keep(&id, &bill);
    let merged = on_store(&local, |store| {
        returns::merge_unsent(store.connection(), bill).map_err(|_| "read_failed".to_string())
    })?;
    Ok(FindAnswer {
        bill: Some(merged),
        refused: None,
    })
}

/// What the save gives back: the note, or why not.
#[derive(Debug, Clone, Serialize, PartialEq)]
pub struct NoteAnswer {
    pub saved: Option<SavedNote>,
    pub refused: Option<RefusalView>,
}

#[tauri::command]
pub async fn return_save(
    note: Value,
    cashiers: tauri::State<'_, Arc<Cashiers>>,
    device: tauri::State<'_, Arc<Device>>,
    local: tauri::State<'_, Arc<Local>>,
    found: tauri::State<'_, Arc<FoundBills>>,
) -> Result<NoteAnswer, String> {
    let session = billing_session(&cashiers).await?;
    let identity = device.identity().ok_or("device_not_ready")?;
    let (lease, _) = device.lease_now(&identity);
    let now_ms = device.now();
    let issued_at = crate::log::timestamp(now_ms).1;
    let id = note["id"].as_str().unwrap_or_default().to_string();
    let bill_id = note["bill_id"]
        .as_str()
        .unwrap_or_default()
        .to_ascii_lowercase();
    let found_bill = found.get(&bill_id);
    let answer = on_store(&local, |store| {
        let input = NoteInput {
            id: &id,
            now_ms,
            issued_at: &issued_at,
            clock: clock_of(lease),
            cashier_membership_id: &session.membership_id,
            rights: Rights {
                permissions: &session.permissions,
                limits: &session.limits,
            },
            note: &note,
            found: found_bill.as_ref(),
        };
        match returns::save(store.connection_mut(), &input) {
            Ok(saved) => Ok(NoteAnswer {
                saved: Some(saved),
                refused: None,
            }),
            Err(SaveError::Refused(refusal)) => Ok(NoteAnswer {
                saved: None,
                refused: Some(refusal.view()),
            }),
            Err(SaveError::Db(_)) => Err("save_failed".to_string()),
        }
    })?;
    if let Some(saved) = &answer.saved {
        let mut fields = Map::new();
        fields.insert("doc_type".into(), returns::DOC_TYPE.into());
        fields.insert(
            "financial_year".into(),
            crate::store::bills::financial_year(saved.entry["date"].as_str().unwrap_or_default())
                .into(),
        );
        fields.insert(
            "running_number".into(),
            saved.entry["running_number"].clone(),
        );
        crate::log::write(
            crate::log::Level::Info,
            "returns",
            "Credit note saved",
            &fields,
        );
        // The note goes to the server at once if it can (A6-1).
        device.wake();
    }
    Ok(answer)
}

/// What an exchange's save gives back: the pair, or why not.
#[derive(Debug, Clone, Serialize, PartialEq)]
pub struct ExchangeAnswer {
    pub saved: Option<SavedExchange>,
    pub refused: Option<exchanges::RefusalView>,
}

/// Saves an exchange (A7-2a): the note and the new bill the screen worked
/// out, through `store::exchanges::save`, numbered in both series and
/// queued as one entry, the note's. It needs `sales.bill` as well.
#[tauri::command]
pub async fn exchange_save(
    note: Value,
    bill: Value,
    cashiers: tauri::State<'_, Arc<Cashiers>>,
    device: tauri::State<'_, Arc<Device>>,
    local: tauri::State<'_, Arc<Local>>,
    found: tauri::State<'_, Arc<FoundBills>>,
) -> Result<ExchangeAnswer, String> {
    let session = billing_session(&cashiers).await?;
    let identity = device.identity().ok_or("device_not_ready")?;
    let (lease, _) = device.lease_now(&identity);
    let now_ms = device.now();
    let issued_at = crate::log::timestamp(now_ms).1;
    let id = note["id"].as_str().unwrap_or_default().to_string();
    let bill_id = note["bill_id"]
        .as_str()
        .unwrap_or_default()
        .to_ascii_lowercase();
    let found_bill = found.get(&bill_id);
    let answer = on_store(&local, |store| {
        let input = ExchangeInput {
            note: NoteInput {
                id: &id,
                now_ms,
                issued_at: &issued_at,
                clock: clock_of(lease),
                cashier_membership_id: &session.membership_id,
                rights: Rights {
                    permissions: &session.permissions,
                    limits: &session.limits,
                },
                note: &note,
                found: found_bill.as_ref(),
            },
            bill: &bill,
        };
        match exchanges::save(store.connection_mut(), &input) {
            Ok(saved) => Ok(ExchangeAnswer {
                saved: Some(saved),
                refused: None,
            }),
            Err(exchanges::SaveError::Refused(refusal)) => Ok(ExchangeAnswer {
                saved: None,
                refused: Some(refusal.view()),
            }),
            Err(exchanges::SaveError::Db(_)) => Err("save_failed".to_string()),
        }
    })?;
    if let Some(saved) = &answer.saved {
        crate::log::write(
            crate::log::Level::Info,
            "returns",
            "Exchange saved",
            &exchange_fields(saved),
        );
        // The pair goes to the server at once if it can (A6-1).
        device.wake();
    }
    Ok(answer)
}

/// The returned bill's customer for an exchange's new bill (A7-2b), from
/// this PC's pulled customers by the ID the bill names: their GSTIN, state
/// and whether an address is on file, never the phone. `customer_not_here`
/// when the PC hasn't pulled them yet.
#[tauri::command]
pub async fn exchange_customer(
    party_id: String,
    cashiers: tauri::State<'_, Arc<Cashiers>>,
    local: tauri::State<'_, Arc<Local>>,
) -> Result<crate::store::bill::CustomerFound, String> {
    let session = billing_session(&cashiers).await?;
    if !crate::billing::may_exchange(&session) {
        return Err("not_allowed".into());
    }
    on_store(&local, |store| {
        crate::store::bill::customer_by_id(store.connection(), &party_id.to_ascii_lowercase())
            .map_err(|_| "read_failed".to_string())?
            .map(|customer| crate::store::bill::CustomerFound {
                phone: None,
                ..customer
            })
            .ok_or_else(|| "customer_not_here".to_string())
    })
}

/// What the log says of a saved exchange: each document's type, year and
/// running number, nothing else.
fn exchange_fields(saved: &SavedExchange) -> Map<String, Value> {
    let year = |entry: &Value| {
        Value::from(crate::store::bills::financial_year(
            entry["date"].as_str().unwrap_or_default(),
        ))
    };
    let mut fields = Map::new();
    fields.insert("doc_type".into(), returns::DOC_TYPE.into());
    fields.insert("financial_year".into(), year(&saved.note.entry));
    fields.insert(
        "running_number".into(),
        saved.note.entry["running_number"].clone(),
    );
    fields.insert("bill_doc_type".into(), saved.bill.doc_type.clone().into());
    fields.insert("bill_financial_year".into(), year(&saved.bill.entry));
    fields.insert(
        "bill_running_number".into(),
        saved.bill.entry["running_number"].clone(),
    );
    fields
}

#[cfg(test)]
mod tests {
    use serde_json::json;

    use super::*;

    #[test]
    fn another_counter_s_bill_needs_the_server() {
        assert_eq!(when_not_here(false), Some("needs_server"));
        assert_eq!(when_not_here(true), None);
    }

    #[test]
    fn the_online_search_s_refusals_show_as_the_screen_knows_them() {
        assert_eq!(online_refusal("offline"), "needs_server");
        assert_eq!(online_refusal("needs_online"), "needs_server");
        assert_eq!(online_refusal("not_found"), "not_found");
        assert_eq!(online_refusal("not_allowed"), "not_allowed");
        assert_eq!(online_refusal("session_ended"), "session_ended");
        assert_eq!(online_refusal("failed"), "server_error");
    }

    #[test]
    fn bills_found_online_are_kept_newest_last_and_at_most_50() {
        let found = FoundBills::default();
        for n in 0..60 {
            found.keep(&format!("bill-{n}"), &json!({ "n": n }));
        }
        assert_eq!(found.get("bill-9"), None);
        assert_eq!(found.get("bill-10"), Some(json!({ "n": 10 })));
        found.keep("bill-10", &json!({ "n": 100 }));
        assert_eq!(found.get("bill-10"), Some(json!({ "n": 100 })));
        assert_eq!(found.0.lock().unwrap().len(), 50);
    }

    #[test]
    fn a_saved_exchange_is_logged_by_its_documents_types_years_and_running_numbers_only() {
        let saved = SavedExchange {
            note: SavedNote {
                id: "note".into(),
                number: "P1/R2627/0001".into(),
                entry: json!({ "date": "2026-12-27", "running_number": 1, "total_paise": 11_800 }),
            },
            bill: crate::store::bills::Saved {
                id: "bill".into(),
                doc_type: "sales_invoice".into(),
                number: "P1/2627/00002".into(),
                entry: json!({ "date": "2026-12-27", "running_number": 2, "total_paise": 23_600 }),
            },
        };
        assert_eq!(
            Value::Object(exchange_fields(&saved)),
            json!({
                "doc_type": "credit_note",
                "financial_year": 2026,
                "running_number": 1,
                "bill_doc_type": "sales_invoice",
                "bill_financial_year": 2026,
                "bill_running_number": 2,
            })
        );
    }
}
