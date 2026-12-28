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
use crate::store::settings::{Paper, PaymentMode, Rounding};
use crate::store::shop::{self, Shop};
use crate::store::{bill, Local, Store};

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
    })
}

/// The cashier who may bill: signed in, not made to change their PIN.
async fn billing_session(cashiers: &Cashiers) -> Result<SessionView, String> {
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
}
