use std::fmt::Write as _;
use std::path::{Path, PathBuf};
use std::{env, fs};

fn main() {
    escrow_keys();

    // The app's own commands are listed here, so each must also be allowed in
    // capabilities/default.json: nothing reaches Rust unless it is named twice.
    tauri_build::try_build(tauri_build::Attributes::new().app_manifest(
        tauri_build::AppManifest::new().commands(&[
            "app_info",
            "client_log",
            "printers",
            "save_printer",
            "begin_print",
            "print_test",
            "bill_print",
            "note_print",
            "exchange_print",
            "last_bill",
            "bills_waiting",
            "check_update",
            "install_update",
            "database_status",
            "search_items",
            "device_status",
            "device_sign_up",
            "cashier_desk",
            "cashier_sign_in",
            "cashier_touch",
            "cashier_change_pin",
            "cashier_sign_out",
            "billing_context",
            "bill_lookup",
            "bill_catalogue",
            "find_customers",
            "customer_add",
            "credit_standing",
            "bill_open",
            "bill_keep",
            "bill_clear",
            "bill_hold",
            "held_bills",
            "bill_recall",
            "bill_discard",
            "bill_open_lines",
            "bill_hold_open",
            "bill_clear_open",
            "bill_save",
            "bill_saved",
            "return_find",
            "return_save",
            "exchange_save",
            "exchange_customer",
            "shift_state",
            "shift_open",
            "shift_take_over",
            "shift_close",
            "bill_cleared",
        ]),
    ))
    .expect("tauri-build failed");
}

/// Compiles in the escrow public keys (ADR 0047 §7): every
/// `escrow-v<N>.pub.pem` in `server/resources/escrow`, the same files the
/// server lists in `config/escrow.php`. None is fine: the app then keeps its
/// database key's blob unmade until a release carries the key the server
/// names. A file holding a private key stops the build, and so does one of
/// the server's test keys (`server/tests/Fixtures/escrow`): no build, debug
/// or release, carries a test key as an escrow key.
fn escrow_keys() {
    let manifest = PathBuf::from(env::var("CARGO_MANIFEST_DIR").expect("CARGO_MANIFEST_DIR"));
    let dir = manifest.join("../../server/resources/escrow");
    println!("cargo:rerun-if-changed={}", dir.display());
    let fixtures = test_keys(&manifest.join("../../server/tests/Fixtures/escrow"));

    let mut keys: Vec<(u32, PathBuf)> = Vec::new();
    if let Ok(entries) = fs::read_dir(&dir) {
        for entry in entries.flatten() {
            let name = entry.file_name().to_string_lossy().into_owned();
            if let Some(number) = key_number(&name) {
                keys.push((number, entry.path()));
            }
        }
    }
    keys.sort();

    let mut out = String::from(
        "/// The escrow public keys compiled into this build: (key ID, PEM).\n\
         pub const COMPILED_KEYS: &[(&str, &str)] = &[\n",
    );
    for (number, path) in &keys {
        let pem = fs::read_to_string(path).expect("an escrow key file can't be read");
        assert!(
            !pem.contains("PRIVATE KEY"),
            "{} holds a private key: remove it now. Only escrow public keys belong there.",
            path.display()
        );
        assert!(
            pem.contains("-----BEGIN PUBLIC KEY-----"),
            "{} isn't a PEM public key.",
            path.display()
        );
        assert!(
            !fixtures.contains(&pem_body(&pem)),
            "{} is one of the server's test keys (server/tests/Fixtures/escrow). Only a real escrow public key belongs there.",
            path.display()
        );
        println!("cargo:rerun-if-changed={}", path.display());
        let _ = writeln!(
            out,
            "    (\"v{number}\", include_str!({:?})),",
            absolute(path)
        );
    }
    out.push_str("];\n");

    let target = PathBuf::from(env::var("OUT_DIR").expect("OUT_DIR")).join("escrow_keys.rs");
    fs::write(target, out).expect("escrow_keys.rs can't be written");
}

/// The base64 bodies of the server's test keys, to refuse as escrow keys.
fn test_keys(dir: &Path) -> Vec<String> {
    println!("cargo:rerun-if-changed={}", dir.display());
    let mut bodies = Vec::new();
    if let Ok(entries) = fs::read_dir(dir) {
        for entry in entries.flatten() {
            if let Ok(pem) = fs::read_to_string(entry.path()) {
                println!("cargo:rerun-if-changed={}", entry.path().display());
                bodies.push(pem_body(&pem));
            }
        }
    }
    bodies
}

/// A PEM's base64 body without its armour or whitespace, so line endings
/// and wrapping don't hide a copied key.
fn pem_body(pem: &str) -> String {
    pem.lines()
        .filter(|line| !line.starts_with("-----"))
        .flat_map(|line| line.chars())
        .filter(|c| !c.is_whitespace())
        .collect()
}

/// `escrow-v12.pub.pem` → 12. Anything else is not a key file.
fn key_number(name: &str) -> Option<u32> {
    let digits = name.strip_prefix("escrow-v")?.strip_suffix(".pub.pem")?;
    if digits.is_empty() || digits.starts_with('0') || !digits.bytes().all(|b| b.is_ascii_digit()) {
        return None;
    }
    digits.parse().ok()
}

fn absolute(path: &Path) -> String {
    fs::canonicalize(path)
        .unwrap_or_else(|_| path.to_path_buf())
        .to_string_lossy()
        .into_owned()
}
