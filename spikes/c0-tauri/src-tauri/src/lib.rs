//! C0 spike: the counter app's shell in Tauri 2 (throwaway).
//!
//! The window shows packages/ui's BillingScreen in WebView2. Lookups come
//! from a SQLCipher database whose key is wrapped by the TPM (or DPAPI), and
//! a saved bill prints as ESC/POS through the Windows spooler as RAW.

pub mod escpos;
pub mod keys;
pub mod printer;
pub mod store;

use std::fs;
use std::io::Write;
use std::path::{Path, PathBuf};
use std::sync::Mutex;
use std::time::{Duration, Instant};

use serde_json::{json, Value};

/// The test printer: Generic / Text Only on FILE: (added for C0).
pub const TEST_PRINTER: &str = "C0 Generic Text (FILE)";

/// The spike's results folder (database, wrapped key, bytes, logs).
pub fn results_dir() -> PathBuf {
    let dir = Path::new(env!("CARGO_MANIFEST_DIR")).join("..").join("results");
    fs::create_dir_all(&dir).expect("results folder");
    dir.canonicalize().unwrap_or(dir)
}

/// The path as Windows APIs want it, without the `\\?\` prefix.
pub fn plain(path: &Path) -> String {
    path.display().to_string().trim_start_matches(r"\\?\").to_string()
}

/// Waits for the spooler to finish writing `path`, then compares it.
pub fn spooled_matches(path: &Path, sent: &[u8]) -> Value {
    let started = Instant::now();
    let mut last = None;
    while started.elapsed() < Duration::from_secs(15) {
        if let Ok(bytes) = fs::read(path) {
            if bytes.len() >= sent.len() || last == Some(bytes.len()) {
                let same = bytes == sent;
                let first_difference = bytes.iter().zip(sent).position(|(a, b)| a != b);
                return json!({
                    "file": plain(path),
                    "bytes_in_file": bytes.len(),
                    "identical": same,
                    "first_difference_at": first_difference,
                    "waited_ms": started.elapsed().as_millis(),
                });
            }
            last = Some(bytes.len());
        }
        std::thread::sleep(Duration::from_millis(100));
    }
    json!({ "file": plain(path), "identical": false, "error": "the spooler wrote nothing within 15 s" })
}

struct AppState {
    conn: Mutex<rusqlite::Connection>,
    startup: Value,
}

#[tauri::command]
fn lookup(state: tauri::State<'_, AppState>, text: String) -> Result<store::CounterLookup, String> {
    let conn = state.conn.lock().map_err(|e| e.to_string())?;
    store::lookup(&conn, &text).map_err(|e| e.to_string())
}

#[tauri::command]
fn item_terms(state: tauri::State<'_, AppState>, ids: Vec<String>) -> Result<Vec<store::ItemTerms>, String> {
    let conn = state.conn.lock().map_err(|e| e.to_string())?;
    store::terms(&conn, &ids).map_err(|e| e.to_string())
}

#[tauri::command]
fn startup(state: tauri::State<'_, AppState>) -> Value {
    state.startup.clone()
}

#[tauri::command]
fn print_receipt(receipt: escpos::Receipt, paper: String) -> Result<Value, String> {
    let paper = escpos::paper(&paper);
    let bytes = escpos::receipt(&receipt, paper, true);
    let dir = results_dir();
    let bin = dir.join(format!("app-receipt-{}.bin", paper.name));
    let prn = dir.join(format!("app-receipt-{}.prn", paper.name));
    fs::write(&bin, &bytes).map_err(|e| e.to_string())?;
    let _ = fs::remove_file(&prn);
    let printed = printer::print_raw(TEST_PRINTER, &format!("C0 receipt {}", receipt.number), Some(&plain(&prn)), &bytes)?;
    let compared = spooled_matches(&prn, &bytes);
    Ok(json!({ "paper": paper.name, "printed": printed, "spooled": compared }))
}

/// The UPI payment QR as SVG, made offline: the same link the web counter
/// makes (pa, pn, am, cu), to the counter's UPI ID.
#[tauri::command]
fn upi_qr(upi_id: String, name: String, amount_paise: i64) -> Result<String, String> {
    let encoded: String = name
        .bytes()
        .map(|b| if b.is_ascii_alphanumeric() || b"-_.~".contains(&b) { (b as char).to_string() } else { format!("%{b:02X}") })
        .collect();
    let link = format!("upi://pay?pa={upi_id}&pn={encoded}&am={}.{:02}&cu=INR", amount_paise / 100, amount_paise % 100);
    let code = qrcode::QrCode::new(link.as_bytes()).map_err(|e| e.to_string())?;
    Ok(code.render::<qrcode::render::svg::Color<'_>>().min_dimensions(240, 240).build())
}

#[tauri::command]
fn log_scan(entry: Value) -> Result<(), String> {
    let mut file = fs::OpenOptions::new()
        .create(true)
        .append(true)
        .open(results_dir().join("scan-log.jsonl"))
        .map_err(|e| e.to_string())?;
    writeln!(file, "{entry}").map_err(|e| e.to_string())
}

pub const ITEMS: u64 = 50_000;

fn open_database() -> Result<(rusqlite::Connection, Value), String> {
    let dir = results_dir();
    let key_path = dir.join("app.key.json");
    let stored = fs::read_to_string(&key_path).ok().and_then(|t| serde_json::from_str(&t).ok());

    let started = Instant::now();
    let (key, wrapped, created) = keys::database_key(stored)?;
    let key_ms = started.elapsed().as_secs_f64() * 1000.0;
    if created {
        fs::write(&key_path, serde_json::to_string_pretty(&wrapped).map_err(|e| e.to_string())?)
            .map_err(|e| e.to_string())?;
    }

    let started = Instant::now();
    let mut conn = store::open(&dir.join("app.db"), &key).map_err(|e| e.to_string())?;
    let open_ms = started.elapsed().as_secs_f64() * 1000.0;
    conn.execute_batch(store::SCHEMA).map_err(|e| e.to_string())?;
    let count: i64 = conn.query_row("SELECT count(*) FROM items", [], |r| r.get(0)).map_err(|e| e.to_string())?;
    let seed_ms = if count == 0 { Some(store::seed(&mut conn, ITEMS).map_err(|e| e.to_string())?) } else { None };
    let info = store::cipher_info(&conn).map_err(|e| e.to_string())?;

    Ok((
        conn,
        json!({
            "key_method": wrapped.method,
            "key_created": created,
            "key_ms": key_ms,
            "open_ms": open_ms,
            "seeded_ms": seed_ms,
            "cipher": info,
            "items": if count == 0 { ITEMS as i64 } else { count },
            "scan_barcode": store::barcode_for(1),
        }),
    ))
}

pub fn run() {
    let (conn, info) = open_database().expect("the spike's database");
    tauri::Builder::default()
        .manage(AppState { conn: Mutex::new(conn), startup: info })
        .invoke_handler(tauri::generate_handler![lookup, item_terms, startup, print_receipt, upi_qr, log_scan])
        .run(tauri::generate_context!())
        .expect("the spike's window");
}
