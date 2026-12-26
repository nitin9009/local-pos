//! The counter app (ADR 0046, ADR 0047): one Tauri 2 window showing the
//! screens from `counter/src`, with Rust behind a short list of commands.
//!
//! A1a is the shell: one app per Windows user, the data folder, the redacted
//! log and two commands. A1b-2 adds the print service (`print`), A1c signed
//! updates (`update`), A3-1 the encrypted local database and its key
//! (`store`). Sync (A6) adds its own module and commands, each named in
//! `build.rs` and allowed in `capabilities/default.json`.

pub mod log;
pub mod print;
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
            app.manage(store::start(data.clone()));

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
            print::print_receipt,
            update::check_update,
            update::install_update,
            store::database_status,
            store::search_items
        ])
        .run(tauri::generate_context!())
        .expect("the counter app could not start");
}
