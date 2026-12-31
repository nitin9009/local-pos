//! The sale screen's reads (A4-1b; ADR 0035 amendment of 28 Dec 2026, the
//! bill builder for the counter app).
//!
//! The screen works a bill out itself, with the ported `buildBill` and
//! `InvoiceMath` (`packages/ui/src/calc`), on what these commands read from
//! the counter's own database: never a call to the server. Each one needs a
//! cashier signed in here who doesn't have to change their PIN, and the
//! shop the counter bills as: without its company, GSTIN or state the
//! counter refuses to bill and says why, rather than guess the tax.
//!
//! Nothing searched for is ever logged: not the text, not what was found.
//! A refusal is a key the screen translates.

use std::sync::Arc;

use serde::Serialize;

use crate::cashiers::{Cashiers, SessionView};
use crate::device::lease::Lease;
use crate::device::Device;
use crate::store::bills::{self, Clock, RefusalView, SaveError, SaveInput};
use crate::store::held::{self, BillInput, Cashier, HeldError, HeldSummary};
use crate::store::returns::Rights;
use crate::store::settings::{Paper, PaymentMode, Rounding};
use crate::store::shop::{self, Shop};
use crate::store::{bill, now_stamp, Local, Store};

/// What the sale screen needs before the first line.
#[derive(Debug, Clone, Serialize, PartialEq)]
pub struct Context {
    pub shop: Option<Shop>,
    /// `no_shop`, `no_gstin` or `no_state` when the counter can't bill.
    pub refusal: Option<&'static str>,
    pub rounding: Rounding,
    pub payment_modes: Vec<PaymentMode>,
    pub paper: Paper,
    pub upi_id: String,
    /// The signed-in cashier's discount limit (`max_discount_basis_points`,
    /// none meaning no discount).
    pub max_discount_basis_points: i64,
    /// What the cashier may return (A7-1b): none without `sales.return`
    /// in their session.
    pub returns: Option<TillReturns>,
    /// Whether the cashier may take an exchange (A7-2b): `sales.return`
    /// and `sales.bill` in their session.
    pub exchanges: bool,
}

/// A cashier's return rights as the return screen takes them.
#[derive(Debug, Clone, Serialize, PartialEq, Eq)]
pub struct TillReturns {
    pub max_return_paise: i64,
    /// `sales.approve`: a mode's refund may go beyond what the bill took
    /// in it.
    pub may_exceed_mode_caps: bool,
}

/// The cashier's return rights from their session.
pub fn return_rights(session: &SessionView) -> Option<TillReturns> {
    let rights = Rights {
        permissions: &session.permissions,
        limits: &session.limits,
    };
    rights.may_return().then(|| TillReturns {
        max_return_paise: rights.max_return_paise(),
        may_exceed_mode_caps: rights.may_exceed_caps(),
    })
}

/// Whether the cashier may take an exchange: return and bill, both.
pub fn may_exchange(session: &SessionView) -> bool {
    let rights = Rights {
        permissions: &session.permissions,
        limits: &session.limits,
    };
    rights.may_return() && rights.may_bill()
}

/// The cashier's discount limit from their session's limits.
pub fn discount_limit(session: &SessionView) -> i64 {
    session
        .limits
        .get("max_discount_basis_points")
        .and_then(serde_json::Value::as_i64)
        .filter(|bp| *bp >= 0)
        .unwrap_or(0)
}

/// The context for `session`, from the store.
pub fn context(store: &Store, session: &SessionView) -> rusqlite::Result<Context> {
    let settings = store.settings()?;
    let shop = store.shop()?;
    Ok(Context {
        refusal: shop::refusal(shop.as_ref()),
        shop,
        rounding: settings.rounding(),
        payment_modes: settings.payment_modes(),
        paper: settings.paper(),
        upi_id: settings.upi_id(),
        max_discount_basis_points: discount_limit(session),
        returns: return_rights(session),
        exchanges: may_exchange(session),
    })
}

/// The cashier who may bill: signed in, not made to change their PIN.
pub(crate) async fn billing_session(cashiers: &Cashiers) -> Result<SessionView, String> {
    match cashiers.current().await {
        None => Err("signed_out".into()),
        Some(session) if session.must_change => Err("must_change".into()),
        Some(session) => Ok(session),
    }
}

/// Runs `work` on the store once the shop can be billed as.
fn with_shop<T>(
    local: &Local,
    work: impl FnOnce(&Store) -> rusqlite::Result<T>,
) -> Result<T, String> {
    local
        .with_store(|store| {
            let shop = store.shop().map_err(|_| "read_failed".to_string())?;
            if let Some(refused) = shop::refusal(shop.as_ref()) {
                return Err(refused.to_string());
            }
            work(store).map_err(|_| "read_failed".to_string())
        })
        .ok_or_else(|| "database_not_ready".to_string())?
}

#[tauri::command]
pub async fn billing_context(
    cashiers: tauri::State<'_, Arc<Cashiers>>,
    local: tauri::State<'_, Arc<Local>>,
) -> Result<Context, String> {
    let session = billing_session(&cashiers).await?;
    local
        .with_store(|store| context(store, &session))
        .ok_or_else(|| "database_not_ready".to_string())?
        .map_err(|_| "read_failed".to_string())
}

/// What a scan or typed text finds: exact for a barcode or SKU.
#[tauri::command]
pub async fn bill_lookup(
    text: String,
    cashiers: tauri::State<'_, Arc<Cashiers>>,
    local: tauri::State<'_, Arc<Local>>,
) -> Result<bill::Lookup, String> {
    billing_session(&cashiers).await?;
    with_shop(&local, |store| bill::lookup(store.connection(), &text))
}

/// The masters a preview needs: the bill's variants and packs, and its
/// customer with their price list.
#[tauri::command]
pub async fn bill_catalogue(
    variant_ids: Vec<String>,
    pack_ids: Vec<String>,
    party_id: Option<String>,
    cashiers: tauri::State<'_, Arc<Cashiers>>,
    local: tauri::State<'_, Arc<Local>>,
) -> Result<bill::Catalogue, String> {
    billing_session(&cashiers).await?;
    with_shop(&local, |store| {
        bill::catalogue(
            store.connection(),
            &variant_ids,
            &pack_ids,
            party_id.as_deref(),
        )
    })
}

/// Customers by phone or GSTIN only (`=`), the phone masked; anything else
/// is refused as `not_phone_or_gstin`.
#[tauri::command]
pub async fn find_customers(
    text: String,
    cashiers: tauri::State<'_, Arc<Cashiers>>,
    local: tauri::State<'_, Arc<Local>>,
) -> Result<Vec<bill::CustomerFound>, String> {
    billing_session(&cashiers).await?;
    let query = bill::customer_query(text.trim()).ok_or("not_phone_or_gstin")?;
    with_shop(&local, |store| bill::customers(store.connection(), &query))
}

/// What a customer may have on credit here (A8-2, `store::credit`): none
/// for an ID no customer has. Never logs the customer or a figure.
#[tauri::command]
pub async fn credit_standing(
    party_id: String,
    cashiers: tauri::State<'_, Arc<Cashiers>>,
    local: tauri::State<'_, Arc<Local>>,
) -> Result<Option<crate::store::credit::Standing>, String> {
    billing_session(&cashiers).await?;
    with_shop(&local, |store| {
        crate::store::credit::standing(store.connection(), &party_id)
    })
}

/// What adding a customer answers: the customer as the picker shows them,
/// or why not (a key the screen translates).
#[derive(Debug, Clone, Serialize, PartialEq)]
pub struct AddedCustomer {
    pub customer: Option<bill::CustomerFound>,
    pub refused: Option<&'static str>,
}

/// Adds a customer with the phone or GSTIN the search found no one by, and
/// a name (A8-1, `store::customers`): saved here with their outbox entry,
/// under the UUID the screen made, and sent at once if the server can be
/// reached. Never logs what was typed.
#[tauri::command]
pub async fn customer_add(
    id: String,
    name: String,
    text: String,
    cashiers: tauri::State<'_, Arc<Cashiers>>,
    device: tauri::State<'_, Arc<Device>>,
    local: tauri::State<'_, Arc<Local>>,
) -> Result<AddedCustomer, String> {
    use crate::store::customers::{self, AddError, NewCustomer};

    let session = billing_session(&cashiers).await?;
    let query = bill::customer_query(text.trim()).ok_or("not_phone_or_gstin")?;
    let now = crate::log::timestamp(device.now()).1;
    let answer = on_store(&local, |store| {
        let shop = store.shop().map_err(|_| "read_failed".to_string())?;
        if let Some(refused) = shop::refusal(shop.as_ref()) {
            return Err(refused.to_string());
        }
        let shop_state = shop.and_then(|shop| shop.state_code).unwrap_or_default();
        let input = NewCustomer {
            id: &id,
            name: &name,
            query: &query,
            shop_state: &shop_state,
            added_by: &session.membership_id,
            now: &now,
        };
        match customers::add(store.connection_mut(), &input) {
            Ok(found) => Ok(AddedCustomer {
                customer: Some(found),
                refused: None,
            }),
            Err(AddError::Refused(refusal)) => Ok(AddedCustomer {
                customer: None,
                refused: Some(refusal.key()),
            }),
            Err(AddError::Db(_)) => Err("save_failed".to_string()),
        }
    })?;
    if answer.customer.is_some() {
        // The customer goes to the server at once if it can, as a bill does.
        device.wake();
    }
    Ok(answer)
}

// Hold and recall (A4-2; ADR 0047 amendment of 28 Dec 2026). The open bill
// and held bills are the screen's own JSON (`{id, lines, billDiscount,
// customerId}`): the customer only by ID, given back with what the picker
// shows. Nothing here is logged.

/// A bill as the screen gets it back, with its customer as the picker shows them.
#[derive(Debug, Clone, Serialize, PartialEq)]
pub struct BillBack {
    #[serde(flatten)]
    pub open: held::OpenBill,
    pub customer: Option<bill::CustomerFound>,
}

/// What signing in finds: the cashier's own open bill, or the name of the
/// cashier whose open bill was held instead.
#[derive(Debug, Clone, Serialize, PartialEq)]
pub struct OpenAnswer {
    pub open: Option<BillBack>,
    pub held_from: Option<String>,
}

fn cashier(session: &SessionView) -> Cashier<'_> {
    Cashier {
        id: &session.membership_id,
        name: &session.name,
    }
}

fn input(bill: serde_json::Value, figures: Option<serde_json::Value>) -> BillInput {
    BillInput {
        id: bill
            .get("id")
            .and_then(serde_json::Value::as_str)
            .unwrap_or_default()
            .to_string(),
        bill,
        figures,
    }
}

fn refused(error: HeldError) -> String {
    match error {
        HeldError::Refused(refusal) => refusal.key().to_string(),
        HeldError::Db(_) => "read_failed".to_string(),
    }
}

/// The open bill with its customer looked up again by ID.
pub fn with_customer(store: &Store, open: held::OpenBill) -> rusqlite::Result<BillBack> {
    let customer = match open
        .bill
        .get("customerId")
        .and_then(serde_json::Value::as_str)
    {
        Some(id) => bill::customer_by_id(store.connection(), id)?,
        None => None,
    };
    Ok(BillBack { open, customer })
}

pub(crate) fn on_store<T>(
    local: &Local,
    work: impl FnOnce(&mut Store) -> Result<T, String>,
) -> Result<T, String> {
    local
        .with_store(work)
        .ok_or_else(|| "database_not_ready".to_string())?
}

/// The cashier's open bill, back after a restart; another cashier's is held.
#[tauri::command]
pub async fn bill_open(
    cashiers: tauri::State<'_, Arc<Cashiers>>,
    local: tauri::State<'_, Arc<Local>>,
) -> Result<OpenAnswer, String> {
    let session = billing_session(&cashiers).await?;
    on_store(&local, |store| {
        let (open, held_from) =
            held::load_open(store.connection_mut(), cashier(&session), &now_stamp())
                .map_err(|_| "read_failed".to_string())?;
        let open = match open {
            Some(open) => Some(with_customer(store, open).map_err(|_| "read_failed".to_string())?),
            None => None,
        };
        Ok(OpenAnswer { open, held_from })
    })
}

/// Keeps the open bill as it now is.
#[tauri::command]
pub async fn bill_keep(
    bill: serde_json::Value,
    figures: Option<serde_json::Value>,
    cashiers: tauri::State<'_, Arc<Cashiers>>,
    local: tauri::State<'_, Arc<Local>>,
) -> Result<(), String> {
    let session = billing_session(&cashiers).await?;
    let input = input(bill, figures);
    on_store(&local, |store| {
        held::keep_open(
            store.connection_mut(),
            cashier(&session),
            &input,
            &now_stamp(),
        )
        .map_err(refused)
    })
}

/// Forgets the open bill: emptied or cleared.
#[tauri::command]
pub async fn bill_clear(
    cashiers: tauri::State<'_, Arc<Cashiers>>,
    local: tauri::State<'_, Arc<Local>>,
) -> Result<(), String> {
    let session = billing_session(&cashiers).await?;
    on_store(&local, |store| {
        held::clear_open(store.connection_mut(), cashier(&session))
            .map_err(|_| "read_failed".to_string())
    })
}

/// Holds this bill (Shift+F2): `held_limit` at the limit.
#[tauri::command]
pub async fn bill_hold(
    bill: serde_json::Value,
    figures: Option<serde_json::Value>,
    cashiers: tauri::State<'_, Arc<Cashiers>>,
    local: tauri::State<'_, Arc<Local>>,
) -> Result<(), String> {
    let session = billing_session(&cashiers).await?;
    let input = input(bill, figures);
    on_store(&local, |store| {
        held::hold(
            store.connection_mut(),
            cashier(&session),
            &input,
            &now_stamp(),
        )
        .map_err(refused)
    })
}

/// The held bills, oldest first (Shift+F9).
#[tauri::command]
pub async fn held_bills(
    cashiers: tauri::State<'_, Arc<Cashiers>>,
    local: tauri::State<'_, Arc<Local>>,
) -> Result<Vec<HeldSummary>, String> {
    billing_session(&cashiers).await?;
    on_store(&local, |store| {
        held::list(store.connection()).map_err(|_| "read_failed".to_string())
    })
}

/// Recalls a held bill into the cashier's open bill.
#[tauri::command]
pub async fn bill_recall(
    id: String,
    cashiers: tauri::State<'_, Arc<Cashiers>>,
    local: tauri::State<'_, Arc<Local>>,
) -> Result<BillBack, String> {
    let session = billing_session(&cashiers).await?;
    on_store(&local, |store| {
        let open = held::recall(store.connection_mut(), cashier(&session), &id, &now_stamp())
            .map_err(refused)?;
        with_customer(store, open).map_err(|_| "read_failed".to_string())
    })
}

/// Discards a held bill, recording who, when, its line count and total.
#[tauri::command]
pub async fn bill_discard(
    id: String,
    cashiers: tauri::State<'_, Arc<Cashiers>>,
    local: tauri::State<'_, Arc<Local>>,
) -> Result<(), String> {
    let session = billing_session(&cashiers).await?;
    on_store(&local, |store| {
        held::discard(store.connection_mut(), cashier(&session), &id, &now_stamp()).map_err(refused)
    })
}

/// How many lines the signed-in cashier's open bill has: signing out asks
/// to hold or clear it when there are any. Any session, even one that
/// must change its PIN.
#[tauri::command]
pub async fn bill_open_lines(
    cashiers: tauri::State<'_, Arc<Cashiers>>,
    local: tauri::State<'_, Arc<Local>>,
) -> Result<i64, String> {
    let session = cashiers.current().await.ok_or("signed_out")?;
    on_store(&local, |store| {
        held::open_line_count(store.connection(), cashier(&session))
            .map_err(|_| "read_failed".to_string())
    })
}

/// Holds the open bill on signing out: `held_limit` at the limit.
#[tauri::command]
pub async fn bill_hold_open(
    cashiers: tauri::State<'_, Arc<Cashiers>>,
    local: tauri::State<'_, Arc<Local>>,
) -> Result<bool, String> {
    let session = cashiers.current().await.ok_or("signed_out")?;
    on_store(&local, |store| {
        held::hold_open(store.connection_mut(), cashier(&session), &now_stamp()).map_err(refused)
    })
}

/// Clears the open bill on signing out, recorded as a cleared bill in the
/// open shift when it has lines (A8-3a).
#[tauri::command]
pub async fn bill_clear_open(
    cashiers: tauri::State<'_, Arc<Cashiers>>,
    device: tauri::State<'_, Arc<Device>>,
    local: tauri::State<'_, Arc<Local>>,
) -> Result<(), String> {
    let session = cashiers.current().await.ok_or("signed_out")?;
    let at = crate::log::timestamp(device.now()).1;
    on_store(&local, |store| {
        crate::shifts::record_open_cleared(store, &session, &at);
        held::clear_open(store.connection_mut(), cashier(&session))
            .map_err(|_| "read_failed".to_string())
    })
}

// Saving a bill (A5-1; ADR 0047 amendment "saving a bill"). The screen
// sends the bill as `buildBill` worked it out, with its payments; the
// counter numbers it in its own series and stores it with its outbox entry
// (`store::bills`). One log line a save: the document type, year and
// running number, never an amount, a line or a customer.

/// What the save gives back: the bill, or why not.
#[derive(Debug, Clone, Serialize, PartialEq)]
pub struct SaveAnswer {
    pub saved: Option<bills::Saved>,
    pub refused: Option<RefusalView>,
}

/// What the lease says of the clock: no lease, or one run out, fails closed.
pub fn clock_of(lease: Lease) -> Clock {
    match lease {
        Lease::Valid => Clock::Ok,
        Lease::ClockBehind => Clock::Behind,
        Lease::Expired | Lease::None => Clock::Expired,
    }
}

#[tauri::command]
pub async fn bill_save(
    bill: serde_json::Value,
    cashiers: tauri::State<'_, Arc<Cashiers>>,
    device: tauri::State<'_, Arc<Device>>,
    local: tauri::State<'_, Arc<Local>>,
) -> Result<SaveAnswer, String> {
    let session = billing_session(&cashiers).await?;
    let identity = device.identity().ok_or("device_not_ready")?;
    let (lease, _) = device.lease_now(&identity);
    let now_ms = device.now();
    let issued_at = crate::log::timestamp(now_ms).1;
    let id = bill
        .get("id")
        .and_then(serde_json::Value::as_str)
        .unwrap_or_default()
        .to_string();
    let answer = on_store(&local, |store| {
        let input = SaveInput {
            id: &id,
            now_ms,
            issued_at: &issued_at,
            clock: clock_of(lease),
            cashier_membership_id: &session.membership_id,
            bill: &bill,
        };
        // The open bill stays until the screen has shown the saved bill and
        // clears it: a crash in between finds the bill by its UUID.
        match bills::save(store.connection_mut(), &input) {
            Ok(saved) => Ok(SaveAnswer {
                saved: Some(saved),
                refused: None,
            }),
            Err(SaveError::Refused(refusal)) => Ok(SaveAnswer {
                saved: None,
                refused: Some(refusal.view()),
            }),
            Err(SaveError::Db(_)) => Err("save_failed".to_string()),
        }
    })?;
    if let Some(saved) = &answer.saved {
        let mut fields = serde_json::Map::new();
        fields.insert("doc_type".into(), saved.doc_type.clone().into());
        fields.insert(
            "financial_year".into(),
            bills::financial_year(saved.entry["date"].as_str().unwrap_or_default()).into(),
        );
        fields.insert(
            "running_number".into(),
            saved.entry["running_number"].clone(),
        );
        crate::log::write(crate::log::Level::Info, "billing", "Bill saved", &fields);
        // The bill goes to the server at once if it can (A6-1).
        device.wake();
    }
    Ok(answer)
}

/// A bill saved before the screen showed it (a crash between the two):
/// the open bill's UUID finds it on restart, and the open bill goes.
#[tauri::command]
pub async fn bill_saved(
    id: String,
    cashiers: tauri::State<'_, Arc<Cashiers>>,
    local: tauri::State<'_, Arc<Local>>,
) -> Result<Option<bills::Saved>, String> {
    let session = billing_session(&cashiers).await?;
    on_store(&local, |store| {
        let saved = bills::find(store.connection(), &id).map_err(|_| "read_failed".to_string())?;
        if saved.is_some() {
            let _ = held::clear_open(store.connection_mut(), cashier(&session));
        }
        Ok(saved)
    })
}

#[cfg(test)]
mod tests {
    use serde_json::json;

    use super::*;

    fn session(limits: serde_json::Value) -> SessionView {
        SessionView {
            membership_id: "0194f3a0-0000-7000-8000-000000000101".into(),
            name: "Priya".into(),
            online: true,
            must_change: false,
            permissions: vec![],
            limits,
            idle_seconds: 300,
        }
    }

    #[test]
    fn the_discount_limit_comes_from_the_session_and_defaults_to_none() {
        assert_eq!(
            discount_limit(&session(json!({"max_discount_basis_points": 1000}))),
            1000
        );
        assert_eq!(discount_limit(&session(json!({}))), 0);
        assert_eq!(discount_limit(&session(json!(null))), 0);
        assert_eq!(
            discount_limit(&session(json!({"max_discount_basis_points": -5}))),
            0
        );
        assert_eq!(
            discount_limit(&session(json!({"max_discount_basis_points": "1000"}))),
            0
        );
    }

    #[test]
    fn return_rights_come_from_the_session_only_with_sales_return() {
        let mut cashier = session(json!({"max_return_paise": 500_000}));
        assert_eq!(return_rights(&cashier), None);

        cashier.permissions = vec!["sales.bill".into(), "sales.return".into()];
        assert_eq!(
            return_rights(&cashier),
            Some(TillReturns {
                max_return_paise: 500_000,
                may_exceed_mode_caps: false
            })
        );

        assert!(may_exchange(&cashier));
        cashier.permissions = vec!["sales.return".into()];
        assert!(!may_exchange(&cashier));
        cashier.permissions = vec!["sales.bill".into()];
        assert!(!may_exchange(&cashier));
        cashier.permissions = vec!["sales.bill".into(), "sales.return".into()];

        cashier.permissions.push("sales.approve".into());
        cashier.limits = json!({});
        assert_eq!(
            return_rights(&cashier),
            Some(TillReturns {
                max_return_paise: 0,
                may_exceed_mode_caps: true
            })
        );
    }

    #[test]
    fn the_lease_fails_closed_for_a_save() {
        assert_eq!(clock_of(Lease::Valid), Clock::Ok);
        assert_eq!(clock_of(Lease::ClockBehind), Clock::Behind);
        assert_eq!(clock_of(Lease::Expired), Clock::Expired);
        assert_eq!(clock_of(Lease::None), Clock::Expired);
    }
}
