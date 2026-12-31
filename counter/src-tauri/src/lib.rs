//! The counter app (ADR 0046, ADR 0047): one Tauri 2 window showing the
//! screens from `counter/src`, with Rust behind a short list of commands.
//!
//! A1a is the shell: one app per Windows user, the data folder, the redacted
//! log and two commands. A1b-2 adds the print service (`print`), A1c signed
//! updates (`update`), A3-1 the encrypted local database and its key
//! (`store`), A2-1 the device: sign-up, tokens and live pulls (`device`),
//! A2-2 the cashiers' PIN sign-in, online and offline (`cashiers`).
//! Sync (A6) adds its own module and commands, each named in
//! `build.rs` and allowed in `capabilities/default.json`.

pub mod billing;
pub mod cashiers;
pub mod device;
pub mod log;
pub mod print;
pub mod returns;
pub mod shifts;
pub mod store;
pub mod update;

use serde::Serialize;
use serde_json::{Map, Value};
use tauri::{AppHandle, Manager};

/// The one window's label, as in `tauri.conf.json` and the capability.
pub const MAIN_WINDOW: &str = "main";

/// Most fields the screens may send with one log line.
const CLIENT_LOG_FIELDS: usize = 20;

#[derive(Serialize)]
struct AppInfo {
    version: String,
}

/// What the screens show about the app: its version, nothing about the PC.
#[tauri::command]
fn app_info(app: AppHandle) -> AppInfo {
    AppInfo {
        version: app.package_info().version.to_string(),
    }
}

/// A line from the screens, redacted by `log` like every other line.
#[tauri::command]
fn client_log(level: String, message: String, fields: Option<Map<String, Value>>) {
    let fields: Map<String, Value> = fields
        .unwrap_or_default()
        .into_iter()
        .take(CLIENT_LOG_FIELDS)
        .collect();
    log::write(log::Level::parse(&level), "screens", &message, &fields);
}

/// Now, in milliseconds since 1970.
pub(crate) fn now_millis() -> i64 {
    std::time::SystemTime::now()
        .duration_since(std::time::UNIX_EPOCH)
        .map(|elapsed| elapsed.as_millis() as i64)
        .unwrap_or(0)
}

fn focus_main_window(app: &AppHandle) {
    if let Some(window) = app.get_webview_window(MAIN_WINDOW) {
        let _ = window.unminimize();
        let _ = window.show();
        let _ = window.set_focus();
    }
}

pub fn run() {
    tauri::Builder::default()
        // First, so a second launch hands over to the open app and exits
        // before anything else starts (ADR 0047 §2). Its arguments are never
        // logged: they could carry anything.
        .plugin(tauri_plugin_single_instance::init(|app, _args, _cwd| {
            log::write(
                log::Level::Info,
                "app",
                "A second launch focused the open window",
                &Map::new(),
            );
            focus_main_window(app);
        }))
        // Signed updates from our host (ADR 0047 §10), reached only through
        // update::check_update and update::install_update.
        .plugin(tauri_plugin_updater::Builder::new().build())
        .manage(update::Pending::default())
        .manage(std::sync::Arc::new(returns::FoundBills::default()))
        .setup(|app| {
            // %LOCALAPPDATA%\com.adaptiveenterprisesolutions.localpos.counter:
            // per Windows user, never shared between users (ADR 0047 §3).
            let data = app.path().app_local_data_dir()?;
            log::init(&data.join("logs"))?;
            log::install_panic_hook();
            let mut fields = Map::new();
            fields.insert(
                "version".into(),
                Value::String(app.package_info().version.to_string()),
            );
            log::write(log::Level::Info, "app", "Counter app started", &fields);

            // The encrypted local database (A3-1), opened on its own thread;
            // the screens ask for its state with `database_status`.
            let local = store::start(data.clone());
            app.manage(std::sync::Arc::clone(&local));

            // The device (A2-1): sign-up, approval, tokens and live pulls,
            // on their own thread once the database is open.
            #[cfg(windows)]
            {
                let write: device::LogFn = Box::new(|level, message: &str, fields| {
                    log::write(level, "device", message, &fields);
                });
                let device = std::sync::Arc::new(device::Device::new(
                    local,
                    Box::new(device::keys::WinKeys),
                    device::server::Server::new(
                        device::SERVER,
                        &app.package_info().version.to_string(),
                    )?,
                    app.package_info().version.to_string(),
                    Box::new(now_millis),
                    write,
                ));
                device::start(std::sync::Arc::clone(&device));
                // The cashiers (A2-2): lockouts run on the monotonic clock,
                // from the app's start.
                let started = std::time::Instant::now();
                app.manage(std::sync::Arc::new(cashiers::Cashiers::new(
                    std::sync::Arc::clone(&device),
                    Box::new(move || started.elapsed()),
                )));
                app.manage(device);
            }

            // The print service; a default printer left moved by a job the
            // app never finished is put back first (ADR 0047 §5).
            #[cfg(windows)]
            {
                let service = print::service(&data);
                service.restore_after_restart();
                app.manage(service);
            }
            Ok(())
        })
        .invoke_handler(tauri::generate_handler![
            app_info,
            client_log,
            print::printers,
            print::save_printer,
            print::begin_print,
            print::print_test,
            print::bill_print,
            print::note_print,
            print::exchange_print,
            print::last_bill,
            print::bills_waiting,
            update::check_update,
            update::install_update,
            store::database_status,
            store::search_items,
            device::device_status,
            device::device_sign_up,
            cashiers::cashier_desk,
            cashiers::cashier_sign_in,
            cashiers::cashier_touch,
            cashiers::cashier_change_pin,
            cashiers::cashier_sign_out,
            billing::billing_context,
            billing::bill_lookup,
            billing::bill_catalogue,
            billing::find_customers,
            billing::customer_add,
            billing::credit_standing,
            billing::bill_open,
            billing::bill_keep,
            billing::bill_clear,
            billing::bill_hold,
            billing::held_bills,
            billing::bill_recall,
            billing::bill_discard,
            billing::bill_open_lines,
            billing::bill_hold_open,
            billing::bill_clear_open,
            billing::bill_save,
            billing::bill_saved,
            returns::return_find,
            returns::return_save,
            returns::exchange_save,
            returns::exchange_customer,
            shifts::shift_state,
            shifts::shift_open,
            shifts::shift_take_over,
            shifts::shift_close,
            shifts::bill_cleared
        ])
        .run(tauri::generate_context!())
        .expect("the counter app could not start");
}
